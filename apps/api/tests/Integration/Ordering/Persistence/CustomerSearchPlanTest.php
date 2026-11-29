<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Application\Query\BackofficeCustomerSort;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalCustomerReader;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use App\Tests\Support\AnalyzedPlan;
use App\Tests\Support\RecordingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The plan of the search of the customer list by fragment on 100 000 customers, as the planner chooses it on its own
 * statistics (after ANALYZE), not steered by switches. A fragment with a trigram is read through the trigram indexes of
 * the email and of the name, as before (`a.b`, `ab-cd` and `@wp.pl` too); a fragment from which pg_trgm extracts no
 * trigram at all (`#!#`, `---`) through the indexes of the bigrams of the same two expressions, and the rows the table
 * reads are bounded by the variable of that class: the rows that hold all the bigrams of the fragment in the email or in
 * the name (a dense fragment may be answered by a walk of the sort instead).
 *
 * The customers are in a temporary table that takes the place of ordering_customer for the connection of the test (a
 * copy of its definition with its indexes), so the table of the test database is not filled with rows that the
 * rollback leaves behind as garbage.
 */
final class CustomerSearchPlanTest extends KernelTestCase
{
    private const int CUSTOMERS = 100_000;
    private const string UNIQUE_SURNAME = 'Wiśniewski-Kowalczyk';

    private Connection $connection;
    private RecordingConnection $recording;
    private DbalCustomerReader $reader;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $this->connection->executeStatement('CREATE TEMP TABLE ordering_customer (LIKE public.ordering_customer INCLUDING ALL)');
        $this->fill();
        $this->connection->executeStatement('ANALYZE ordering_customer');
        $this->recording = RecordingConnection::like($this->connection);
        $this->reader = new DbalCustomerReader($this->recording, new BoundedCounter($this->recording));
    }

    /**
     * One test for all of them, so the 100 000 customers are written and analysed once. The rows that hold `!?!` are 30
     * emails, the ones that hold `---` 20 names, a fifth of the table holds `~~~` in the name (a fragment from which
     * pg_trgm extracts no trigram, dense).
     */
    public function testAFragmentWithoutATrigramReadsOnlyTheRowsThatHoldItsBigramsNotTheTable(): void
    {
        [$emailTrigrams, $nameTrigrams] = $this->indexes('gin_trgm_ops');
        self::assertSame(self::CUSTOMERS, $this->connection->fetchOne('SELECT count(*) FROM ordering_customer'));

        foreach (['#!#', '!?!', '---', '~~~'] as $fragment) {
            $hits = $this->hits($fragment);
            foreach ([BackofficeCustomerSort::LastOrderDescending, BackofficeCustomerSort::Name, BackofficeCustomerSort::PaidGrossDescending] as $sort) {
                $label = $fragment.' by '.$sort->value;
                $page = $this->reader->page($fragment, $sort, null, 26);
                self::assertCount(min($hits, 26), $page, $label);
                $pagePlan = AnalyzedPlan::ofTheLastQuery($this->recording, $this->connection);
                self::assertSame(min($hits, 10_000), $this->reader->count($fragment)->value, $label);
                $countPlan = AnalyzedPlan::ofTheLastQuery($this->recording, $this->connection);

                foreach ([$pagePlan, $countPlan] as $plan) {
                    self::assertFalse($plan->hasSequentialScanOf('ordering_customer') && $hits < 1_000, $label."\n".$plan->text);
                    // What the table reads is the rows that hold the bigrams (a few more for a lossy bitmap), never the table.
                    self::assertLessThanOrEqual($hits + 20, $plan->rowsRead('ordering_customer'), $label."\n".$plan->text);
                    self::assertSame([], array_values(array_intersect($plan->indexes(), [$emailTrigrams, $nameTrigrams])), $label."\n".$plan->text);
                    if ($hits < 1_000) {
                        [$emailBigrams, $nameBigrams] = $this->indexes('ordering_text_bigrams');
                        self::assertEqualsCanonicalizing([$emailBigrams, $nameBigrams], array_values(array_intersect($plan->bitmapIndexes(), [$emailBigrams, $nameBigrams])), $label."\n".$plan->text);
                    }
                }
            }
        }
    }

    /**
     * A fragment with a trigram, selective or not (`a.b` and `ab-cd` have only the padded edge of a short word, `@wp.pl`
     * is in a fifth of the rows), is sent as it was before the bigram route: the same condition, which the trigram
     * indexes answer, and never a bigram index. The selective ones are read through the two trigram indexes.
     */
    public function testAFragmentWithATrigramIsSentAsBeforeAndNeverReadsThroughTheBigrams(): void
    {
        [$emailTrigrams, $nameTrigrams] = $this->indexes('gin_trgm_ops');
        [$emailBigrams, $nameBigrams] = $this->indexes('ordering_text_bigrams');
        $reference = "(lower(c.email) LIKE '%' || lower(:fragment) || '%' OR lower(c.full_name) LIKE '%' || lower(:fragment) || '%')";

        foreach (['wiśniewski-kow' => true, 'hieronim.zielonka@' => true, 'WIŚNIEWSKI' => true, 'a.b' => false, 'ab-cd' => false, '@wp.pl' => false] as $fragment => $selective) {
            $fragment = (string) $fragment;
            self::assertNotSame(0, $this->hits($fragment), $fragment);
            $page = $this->reader->page($fragment, BackofficeCustomerSort::LastOrderDescending, null, 26);
            self::assertNotSame([], $page, $fragment);
            $pageSql = $this->recording->queries[array_key_last($this->recording->queries)][0];
            $pagePlan = AnalyzedPlan::ofTheLastQuery($this->recording, $this->connection);
            $this->reader->count($fragment);
            $countSql = $this->recording->queries[array_key_last($this->recording->queries)][0];
            $countPlan = AnalyzedPlan::ofTheLastQuery($this->recording, $this->connection);

            foreach ([[$pageSql, $pagePlan], [$countSql, $countPlan]] as [$sql, $plan]) {
                self::assertStringContainsString(' WHERE '.$reference.' ', $sql, $fragment);
                self::assertStringNotContainsString('ordering_text_bigrams', $sql, $fragment);
                self::assertSame([], array_values(array_intersect($plan->indexes(), [$emailBigrams, $nameBigrams])), $fragment."\n".$plan->text);
                if ($selective) {
                    self::assertEqualsCanonicalizing([$emailTrigrams, $nameTrigrams], array_values(array_intersect($plan->bitmapIndexes(), [$emailTrigrams, $nameTrigrams])), $fragment."\n".$plan->text);
                    self::assertFalse($plan->hasSequentialScanOf('ordering_customer'), $fragment."\n".$plan->text);
                }
            }
        }
    }

    /**
     * The rows that hold the fragment, by the condition the readers had before the bigram route.
     */
    private function hits(string $fragment): int
    {
        $hits = $this->connection->fetchOne(
            "SELECT count(*) FROM ordering_customer c WHERE lower(c.email) LIKE '%' || lower(:fragment) || '%' OR lower(c.full_name) LIKE '%' || lower(:fragment) || '%'",
            ['fragment' => strtr($fragment, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_'])],
        );
        self::assertIsInt($hits);

        return $hits;
    }

    /**
     * @return array{string, string} the names of the two GIN indexes of the temporary table on the email and on the name, which hold $needle in their definition
     */
    private function indexes(string $needle): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            "SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'ordering_customer' AND schemaname LIKE 'pg_temp%' AND indexdef LIKE ? ORDER BY indexdef",
            ['%'.$needle.'%'],
        );
        $email = $name = null;
        foreach ($rows as $index => $definition) {
            self::assertIsString($definition);
            str_contains($definition, '(email)') ? $email = (string) $index : $name = (string) $index;
        }
        self::assertNotNull($email, $needle);
        self::assertNotNull($name, $needle);

        return [$email, $name];
    }

    /**
     * 100 000 customers of emails and names of many different characters, one with a surname nobody else has (and an
     * email of its own), 30 emails with `!?!`, 20 names with `---`, 30 + 25 emails with `a.b` and `ab-cd` and 20 + 25
     * names with them, a fifth with the domain wp.pl and a fifth whose name ends with `~~~`.
     */
    private function fill(): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO ordering_customer (customer_id, email, full_name, phone, order_count, paid_count, paid_gross, first_order_at, last_order_at, last_order_id)
                SELECT 'plan-'||n,
                       CASE WHEN n = 77777 THEN 'hieronim.zielonka@example.org'
                            WHEN n BETWEEN 5001 AND 5030 THEN 'x'||n||'!?!@example.com'
                            WHEN n BETWEEN 10001 AND 10030 THEN 'x'||n||'a.b@example.com'
                            WHEN n BETWEEN 20001 AND 20025 THEN 'y'||n||'ab-cd@example.com'
                            ELSE substr(md5('e'||n), 1, 12)||'@'||(ARRAY['gmail.com', 'wp.pl', 'example.com', 'onet.pl', 'o2.pl'])[1 + n % 5] END,
                       CASE WHEN n = 77777 THEN 'Hieronim '||:surname
                            WHEN n BETWEEN 6001 AND 6020 THEN 'Zed ---'
                            WHEN n BETWEEN 30001 AND 30020 THEN 'Zed a.b'
                            WHEN n BETWEEN 40001 AND 40025 THEN 'Ola ab-cd'
                            ELSE (ARRAY['Anna', 'Jan', 'Piotr', 'Maria', 'Krzysztof', 'Zofia', 'Tomasz', 'Ewa'])[1 + n % 8]||' '||substr(md5('n'||n), 1, 3)||(ARRAY['ski', 'wicz', 'czyk', 'ak', 'ek'])[1 + n % 5] END
                            || CASE WHEN n % 5 = 3 THEN ' ~~~' ELSE '' END,
                       '+48600100200', 1 + n % 7, 0, (n * 37) % 100000,
                       timestamptz '2026-01-01 00:00:00+00', timestamptz '2026-01-01 00:00:00+00' + n * interval '5 minutes', gen_random_uuid()
                FROM generate_series(1, :customers) AS n
                SQL,
            ['surname' => self::UNIQUE_SURNAME, 'customers' => self::CUSTOMERS],
        );
    }
}
