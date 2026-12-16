<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Console;

use App\Backoffice\Application\Export\CancelExport;
use App\Backoffice\Application\Export\CreateExport;
use App\Backoffice\Application\Export\DeleteExport;
use App\Backoffice\Application\Export\ExportJobs;
use App\Backoffice\Application\Export\ExportNotActive;
use App\Backoffice\Application\Export\ExportStatus;
use App\Backoffice\Application\Import\ApproveImport;
use App\Backoffice\Application\Import\CancelImport;
use App\Backoffice\Application\Import\CompleteImport;
use App\Backoffice\Application\Import\CreateImport;
use App\Backoffice\Application\Import\DeleteImport;
use App\Backoffice\Application\Import\ImportJobs;
use App\Backoffice\Application\Import\ImportStatus;
use App\Backoffice\Application\Port\StaffAccounts;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportSource;
use AsyncAws\S3\S3Client;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The demo exports and imports of the System tabs (docs/features/csv-transfer/spec.md, "Dane demo"), run at the end of
 * bin/generate-demo. A few jobs of the demo staff accounts, the same number in every profile, made with the commands of
 * the panel and done by worker-jobs, like the jobs of a staff member: the imports send back the files of the demo
 * exports (F5) with one change, a price 1 zł higher and one unit more of stock in a warehouse, so that the result shows
 * saved rows. The jobs have fixed ids; a new run cancels and deletes the ones of the last.
 */
#[AsCommand(name: 'backoffice:transfers:seed-demo', description: 'Makes the demo exports and imports of the panel (worker-jobs does them).')]
final readonly class TransfersSeedDemoCommand
{
    /** The ids of the demo jobs, so that a new run finds the ones of the last. */
    private const array EXPORTS = [
        'prices' => '0193f000-0000-7000-8000-00000000e001',
        'stock' => '0193f000-0000-7000-8000-00000000e002',
        'warehouses' => '0193f000-0000-7000-8000-00000000e003',
        'sales' => '0193f000-0000-7000-8000-00000000e004',
        'promotions' => '0193f000-0000-7000-8000-00000000e005',
        'cancelled' => '0193f000-0000-7000-8000-00000000e006',
    ];
    private const array IMPORTS = [
        'prices' => '0193f000-0000-7000-8000-00000000d001',
        'stock' => '0193f000-0000-7000-8000-00000000d002',
        'header' => '0193f000-0000-7000-8000-00000000d003',
        'cancelled' => '0193f000-0000-7000-8000-00000000d004',
        'waiting' => '0193f000-0000-7000-8000-00000000d005',
    ];
    /** The demo accounts of the realm backoffice (infra/keycloak/realms/backoffice.json), whose roles the authors need. */
    private const array AUTHORS = ['admin', 'warehouse', 'marketing'];
    /** The code no variant has: the row of the stock file with it ends the import with an error in that row. */
    private const string UNKNOWN_CODE = 'DEMO-BRAK-KODU';
    private const string BAD_HEADER = "nazwa;opis\nKurtka;Ciepła\n";
    private const string TIME_ZONE = 'Europe/Warsaw';

    /**
     * @param iterable<ExportSource<object>> $sources
     */
    public function __construct(
        #[Autowire(service: 'command.bus')]
        private MessageBusInterface $commandBus,
        private ExportJobs $exports,
        private ImportJobs $imports,
        private StaffAccounts $staff,
        #[AutowireIterator(ExportSource::TAG)]
        private iterable $sources,
        #[Autowire(service: 'app.s3_client')]
        private S3Client $s3,
        #[Autowire('%app.exports_bucket%')]
        private string $exportsBucket,
        #[Autowire('%app.imports_bucket%')]
        private string $importsBucket,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Seconds to wait for worker-jobs.')] int $wait = 300): int
    {
        $this->removeLastRun((float) $wait);
        $authors = self::authors($this->staff);
        $sku = $this->firstSku();

        // Exports: the small ones end on their own; the export of every product is cancelled at once.
        $this->export(self::EXPORTS['prices'], 'prices', ['q' => $sku], $authors['admin']);
        $this->export(self::EXPORTS['stock'], 'stock', ['q' => $sku], $authors['warehouse']);
        $this->export(self::EXPORTS['warehouses'], 'warehouses', [], $authors['warehouse']);
        $today = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIME_ZONE));
        $this->export(self::EXPORTS['sales'], 'sales_report', ['from' => $today->modify('-6 days')->format('Y-m-d'), 'to' => $today->format('Y-m-d')], $authors['admin']);
        $this->export(self::EXPORTS['promotions'], 'promotions', [], $authors['marketing']);
        $this->export(self::EXPORTS['cancelled'], 'products', [], $authors['admin']);
        try {
            $this->commandBus->dispatch(new CancelExport(self::EXPORTS['cancelled']));
        } catch (ExportNotActive) {
            // A small catalog can be written before the cancellation: the export stays completed.
        }
        foreach (\array_slice(self::EXPORTS, 0, 5) as $id) {
            $this->awaitExport($id, (float) $wait);
        }
        $this->awaitCleanedUp(self::EXPORTS['cancelled'], (float) $wait);

        // Imports: the files of the exports back, one with a row of an unknown code, one with a bad header.
        $prices = self::changeFirstRow($this->file(self::EXPORTS['prices']), 'cena_brutto', static fn (string $price): string => CsvFormat::amount((CsvFormat::parseAmount($price) ?? throw new \RuntimeException('The first variant of the price list has no price.')) + 100));
        $stock = self::changeFirstRow($this->file(self::EXPORTS['stock']), 'stan_fizyczny', static fn (string $units): string => (string) ((int) $units + 1));
        $this->import(self::IMPORTS['prices'], 'prices', 'ceny-demo.csv', $prices, $authors['admin']);
        $this->import(self::IMPORTS['stock'], 'stock', 'stany-demo.csv', $stock.self::rowOfUnknownCode($stock), $authors['warehouse']);
        $this->import(self::IMPORTS['cancelled'], 'prices', 'ceny-anulowany.csv', $prices, $authors['admin']);
        $this->import(self::IMPORTS['waiting'], 'stock', 'stany-do-zatwierdzenia.csv', $stock, $authors['warehouse']);
        // The header is refused at the completion of the upload: the job is failed, as for a staff member.
        $this->import(self::IMPORTS['header'], 'products', 'produkty-zly-naglowek.csv', self::BAD_HEADER, $authors['marketing']);
        foreach (['prices', 'stock', 'cancelled', 'waiting'] as $key) {
            $this->awaitImport(self::IMPORTS[$key], [ImportStatus::AwaitingApproval], (float) $wait);
        }
        $this->commandBus->dispatch(new ApproveImport(self::IMPORTS['prices'], ...$authors['admin']));
        $this->commandBus->dispatch(new ApproveImport(self::IMPORTS['stock'], ...$authors['warehouse']));
        $this->commandBus->dispatch(new CancelImport(self::IMPORTS['cancelled'], $authors['admin'][0], $authors['admin'][1], null));
        $this->awaitImport(self::IMPORTS['prices'], [ImportStatus::Completed], (float) $wait);
        $this->awaitImport(self::IMPORTS['stock'], [ImportStatus::CompletedWithErrors], (float) $wait);

        $io->writeln(\sprintf('Demo transfers: %d exports, %d imports.', \count(self::EXPORTS), \count(self::IMPORTS)));

        return Command::SUCCESS;
    }

    private function removeLastRun(float $wait): void
    {
        foreach (self::EXPORTS as $id) {
            $job = $this->exports->find($id);
            if (null === $job) {
                continue;
            }
            if (ExportStatus::Pending === $job->status || ExportStatus::Running === $job->status) {
                try {
                    $this->commandBus->dispatch(new CancelExport($id));
                } catch (ExportNotActive) {
                }
            }
            // The next batch of a cancelled job aborts its upload: a job of the same id made before would be taken for it.
            $this->awaitCleanedUp($id, $wait);
            $this->commandBus->dispatch(new DeleteExport($id));
        }
        foreach (self::IMPORTS as $id) {
            $job = $this->imports->find($id);
            if (null === $job) {
                continue;
            }
            if (!\in_array($job->status, [ImportStatus::Completed, ImportStatus::CompletedWithErrors, ImportStatus::Failed, ImportStatus::Cancelled], true)) {
                $this->commandBus->dispatch(new CancelImport($id, $job->staffId, $job->staffName, null));
            }
            $this->commandBus->dispatch(new DeleteImport($id));
        }
    }

    /**
     * The authors of the demo jobs: the demo account of the realm of the compose stack, or the test account of the same
     * role (test-<name>) in the realm of the cluster, which has no demo accounts. A disabled account does: the job only
     * names its author.
     *
     * @return array<string, array{string, string}> name => [id, username]
     */
    public static function authors(StaffAccounts $staff): array
    {
        $authors = [];
        foreach (self::AUTHORS as $name) {
            foreach ([$name, 'test-'.$name] as $username) {
                $id = $staff->idByUsername($username);
                if (null !== $id) {
                    $authors[$name] = [$id, $username];
                    continue 2;
                }
            }

            throw new \RuntimeException(\sprintf('The demo staff account %s (or test-%1$s) is not in the realm backoffice.', $name));
        }

        return $authors;
    }

    /** The code of the first variant of the price list: the demo exports of prices and stock name only it. */
    private function firstSku(): string
    {
        foreach ($this->sources as $source) {
            if ('prices' !== $source->type()) {
                continue;
            }
            $class = $source->filtersClass();
            $page = $source->page(new $class(), null, $this->clock->now(), 1);
            $source->close($page->cursor);
            $sku = $page->rows[0][0] ?? null;
            if (!\is_string($sku) || '' === $sku) {
                throw new \RuntimeException('The catalog has no variant with a price: generate the products first.');
            }

            return $sku;
        }

        throw new \LogicException('No export source of prices.');
    }

    /**
     * @param array<string, string> $filters
     * @param array{string, string} $author
     */
    private function export(string $id, string $type, array $filters, array $author): void
    {
        $this->commandBus->dispatch(new CreateExport($id, $type, $filters, ...$author));
    }

    private function awaitExport(string $id, float $seconds): void
    {
        $this->await(function () use ($id): bool {
            $status = $this->exports->find($id)?->status;
            if (ExportStatus::Failed === $status || ExportStatus::Cancelled === $status) {
                throw new \RuntimeException(\sprintf('The demo export %s ended %s.', $id, $status->value));
            }

            return ExportStatus::Completed === $status;
        }, $seconds, 'export '.$id);
    }

    /**
     * @param list<ImportStatus> $statuses
     */
    private function awaitImport(string $id, array $statuses, float $seconds): void
    {
        $this->await(function () use ($id, $statuses): bool {
            $job = $this->imports->find($id);
            $status = $job?->status;
            if (null !== $job && ImportStatus::Failed === $job->status) {
                throw new \RuntimeException(\sprintf('The demo import %s failed: %s', $id, $job->error));
            }

            return \in_array($status, $statuses, true);
        }, $seconds, 'import '.$id);
    }

    /** Till the batch after the cancellation has aborted the upload of the file (spec E7). */
    private function awaitCleanedUp(string $id, float $seconds): void
    {
        $this->await(fn (): bool => null === $this->exports->uploadOf($id), $seconds, 'cancelled export '.$id);
    }

    private function await(\Closure $done, float $seconds, string $what): void
    {
        $until = hrtime(true) + (int) ($seconds * 1e9);
        while (!$done()) {
            if (hrtime(true) > $until) {
                throw new \RuntimeException(\sprintf('The demo %s did not end in %d s: is worker-jobs running?', $what, (int) $seconds));
            }
            usleep(200_000);
        }
    }

    private function file(string $exportId): string
    {
        return $this->s3->getObject(['Bucket' => $this->exportsBucket, 'Key' => $exportId])->getBody()->getContentAsString();
    }

    /**
     * The upload of the panel (I1), with the client of the storage instead of the presigned URL of the browser.
     *
     * @param array{string, string} $author
     */
    private function import(string $id, string $type, string $fileName, string $content, array $author): void
    {
        $this->commandBus->dispatch(new CreateImport($id, $type, $fileName, \strlen($content), $author[0], $author[1], null));
        $part = $this->s3->uploadPart([
            'Bucket' => $this->importsBucket,
            'Key' => $id,
            'UploadId' => $this->imports->uploadOf($id) ?? throw new \LogicException('The demo import has no upload.'),
            'PartNumber' => 1,
            'Body' => $content,
            'ChecksumSHA256' => base64_encode(hash('sha256', $content, true)),
        ]);
        $this->commandBus->dispatch(new CompleteImport($id, [1 => $part->getEtag() ?? throw new \RuntimeException('Garage returned no ETag.')], $author[0], $author[1], null));
    }

    /** The first row of the stock file with a code no variant has, in the same warehouse. */
    private static function rowOfUnknownCode(string $csv): string
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        \assert(false !== $in && false !== $out);
        fwrite($in, str_starts_with($csv, CsvFormat::BOM) ? substr($csv, \strlen(CsvFormat::BOM)) : $csv);
        rewind($in);
        $header = fgetcsv($in, null, CsvFormat::SEPARATOR, CsvFormat::ENCLOSURE, CsvFormat::ESCAPE);
        $row = fgetcsv($in, null, CsvFormat::SEPARATOR, CsvFormat::ENCLOSURE, CsvFormat::ESCAPE);
        if (!\is_array($header) || !\is_array($row) || \count($header) !== \count($row)) {
            throw new \RuntimeException('The demo export of stock has no row.');
        }
        $cells = array_combine(array_map(strval(...), $header), array_map(static fn (?string $cell): string => CsvFormat::unguard((string) $cell), $row));
        $cells['sku'] = self::UNKNOWN_CODE;
        $cells['id_wariantu'] = '';
        CsvFormat::writeRow($out, array_values($cells));
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * The file with the cell of the column in its first row changed, written back in the format of the exports.
     *
     * @param \Closure(string): string $change
     */
    private static function changeFirstRow(string $csv, string $column, \Closure $change): string
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        \assert(false !== $in && false !== $out);
        fwrite($in, str_starts_with($csv, CsvFormat::BOM) ? substr($csv, \strlen(CsvFormat::BOM)) : $csv);
        rewind($in);
        fwrite($out, CsvFormat::BOM);
        $header = fgetcsv($in, null, CsvFormat::SEPARATOR, CsvFormat::ENCLOSURE, CsvFormat::ESCAPE);
        $at = \is_array($header) ? array_search($column, $header, true) : false;
        if (!\is_array($header) || !\is_int($at)) {
            throw new \RuntimeException(\sprintf('The demo export has no column %s.', $column));
        }
        CsvFormat::writeRow($out, array_map(strval(...), $header));
        for ($number = 0; \is_array($row = fgetcsv($in, null, CsvFormat::SEPARATOR, CsvFormat::ENCLOSURE, CsvFormat::ESCAPE)); ++$number) {
            $row = array_map(static fn (?string $cell): string => CsvFormat::unguard((string) $cell), $row);
            if (0 === $number) {
                $row[$at] = $change($row[$at] ?? '');
            }
            CsvFormat::writeRow($out, array_values($row));
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
