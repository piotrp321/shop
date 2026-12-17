<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Import\ImportBatch;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Infrastructure\Import\ImportBatchHandler;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionType;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrinePromotionRepository;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Factory\VariantPriceRecordFactory;
use App\Tests\Support\Import\ImportUploads;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use AsyncAws\S3\S3Client;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The endpoints of the CSV imports (docs/features/csv-transfer/spec.md, I1–I4, I13, U2, S2, S6) on shop_test (rolled
 * back after each test) and the test bucket of Garage, with the import of prices (administrators only). The file goes
 * to Garage by its presigned addresses as the browser sends it; the batches are handled by the handler as the worker
 * would (ranges of 96 bytes and batches of 2 units in `test`).
 */
final class ImportsEndpointTest extends WebTestCase
{
    use Factories;
    use GrantsStaffAccess;

    private const string PATH = '/api/v1/admin/imports';
    private const string OTHER_ADMIN = '9d6f0a51-3c5e-4a8f-9d55-1c3a5b7e2f10';

    private KernelBrowser $client;
    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->jobsTransport()->reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $id) {
            foreach ([$id, $id.'.errors'] as $key) {
                $this->s3()->deleteObject(['Bucket' => 'imports-test', 'Key' => $key])->resolve();
            }
        }
        parent::tearDown();
    }

    public function testAFileIsValidatedThenAppliedAfterTheApprovalAndItsErrorsAreReported(): void
    {
        $changed = $this->pricedVariant('IMP-ZMIANA', 10000);
        $same = $this->pricedVariant('IMP-BEZ-ZMIAN', 5000);
        $twice = $this->pricedVariant('IMP-DUBEL', 300);
        $this->pricedVariant('IMP-TRZECI', 700);
        $csv = "sku;cena_brutto;produkt\r\n"
            ."imp-zmiana;129,99;Koszulka\r\n"
            ."IMP-BEZ-ZMIAN;50,00;Kubek\r\n"
            ."IMP-NIE-MA;10,00;Nic\r\n"
            ."IMP-DUBEL;1,00;Raz\r\n"
            ."imp-dubel;2,00;Dwa\r\n"
            ."IMP-TRZECI;abc;Trzeci\r\n";

        $job = $this->upload($csv);
        self::assertSame('validating', $job['status']);
        $this->drain();

        $job = $this->job(self::text($job['id']));
        self::assertSame('awaiting_approval', $job['status']);
        self::assertEquals(['rows' => 6, 'invalidRows' => 4, 'created' => 0, 'changed' => 1, 'unchanged' => 1, 'hasReport' => true], array_intersect_key($job, array_flip(['rows', 'invalidRows', 'created', 'changed', 'unchanged', 'hasReport'])));
        self::assertSame(10000, $this->gross($changed), 'the validation changes nothing');
        self::assertSame([
            ['wiersz', 'kolumna', 'przyczyna'],
            ['4', 'sku', 'Nie ma wariantu o tym SKU.'],
            ['5', 'sku', 'Wartość IMP-DUBEL w kolumnie sku powtarza się w wierszu 6.'],
            ['6', 'sku', 'Wartość IMP-DUBEL w kolumnie sku powtarza się w wierszu 5.'],
            ['7', 'cena_brutto', 'Cena brutto musi być kwotą w złotych, np. 129,99.'],
        ], $this->report(self::text($job['id'])));

        $approved = $this->send('POST', self::PATH.'/'.self::text($job['id']).'/approve');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('running', $approved['status']);
        self::assertSame('ewa', $approved['approvedByName']);
        $this->drain();

        $job = $this->job(self::text($job['id']));
        self::assertSame('completed_with_errors', $job['status']);
        self::assertSame(1, $job['appliedRows']);
        self::assertSame(4, $job['failedRows']);
        self::assertSame(12999, $this->gross($changed));
        self::assertSame(5000, $this->gross($same));
        self::assertSame(300, $this->gross($twice));
        self::assertSame(1, $this->rowCount('SELECT count(*) FROM pricing_price_history WHERE variant_id = ?', [$changed]));
        self::assertSame(0, $this->rowCount('SELECT count(*) FROM pricing_price_history WHERE variant_id = ?', [$same]));
        $this->send('POST', self::PATH.'/'.self::text($job['id']).'/approve');
        self::assertResponseStatusCodeSame(409);
    }

    public function testAFileWithoutErrorsCompletesAndHasNoReport(): void
    {
        $variant = $this->pricedVariant('IMP-JEDEN', 2000);

        $id = self::text($this->upload("\u{FEFF}cena_brutto;sku\r\n25;IMP-JEDEN\r\n")['id']);
        $this->drain();
        $this->send('POST', self::PATH.'/'.$id.'/approve');
        $this->drain();

        $job = $this->job($id);
        self::assertSame('completed', $job['status']);
        self::assertFalse($job['hasReport']);
        self::assertSame(2500, $this->gross($variant));
        $problem = $this->send('POST', self::PATH.'/'.$id.'/errors/download');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('Ten import nie ma raportu błędów.', $problem['detail']);
    }

    public function testAPriceInAPromotionIsNotChangedByTheImport(): void
    {
        $variant = $this->pricedVariant('IMP-PROMO', 4000);
        $this->entityManager()->clear();
        new DoctrinePromotionRepository($this->entityManager())->save(Promotion::plan(
            PromotionId::fromString(Uuid::v7()->toRfc4122()),
            PromotionType::Catalog,
            'Jesień',
            PromotionBenefit::percent(PercentOff::of(20)),
            new \DateTimeImmutable('-1 day'),
            new \DateTimeImmutable('+1 day'),
            [VariantId::fromString($variant)],
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            new \DateTimeImmutable('-30 days'),
        ));
        $this->entityManager()->clear();

        $id = self::text($this->upload("sku;cena_brutto\r\nIMP-PROMO;45,00\r\n")['id']);
        $this->drain();

        self::assertSame(['wiersz', 'kolumna', 'przyczyna'], $this->report($id)[0]);
        self::assertSame('2', $this->report($id)[1][0]);
        self::assertSame('cena_brutto', $this->report($id)[1][1]);
        self::assertSame(1, $this->job($id)['invalidRows']);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     */
    public static function refusedFiles(): iterable
    {
        yield 'a missing column' => ["sku;produkt\r\nA;1\r\n", 'cena_brutto'];
        yield 'an unknown column' => ["sku;cena\r\nA;1\r\n", 'Nieznana kolumna cena.'];
        yield 'a comma separator' => ["sku,cena_brutto\r\nA,1\r\n", 'Kolumny rozdziela średnik (;)'];
        yield 'not UTF-8' => ["sku;cena_brutto;\xE6\xF3\xB3\r\nA;1;b\r\n", 'UTF-8'];
        yield 'a column without its pair' => ["kod_produktu;sku;os_1\r\nA;B;C\r\n", 'Kolumna os_1 wymaga kolumny wartosc_1.', 'products'];
    }

    #[DataProvider('refusedFiles')]
    public function testAFileWithAWrongHeaderIsRefusedAtTheFileAndItsJobFails(string $csv, string $reason, string $type = 'prices'): void
    {
        $id = $this->started(\strlen($csv), type: $type);
        $etag = $this->sendPart($id, $csv);

        $problem = $this->send('POST', self::PATH.'/'.$id.'/complete', ['parts' => [['number' => 1, 'etag' => $etag]]]);

        self::assertResponseStatusCodeSame(422);
        $violations = $this->violations($problem);
        self::assertSame('file', $violations[0]['propertyPath']);
        self::assertStringContainsString($reason, self::text($violations[0]['title']));
        $job = $this->job($id);
        self::assertSame('failed', $job['status']);
        self::assertSame($violations[0]['title'], $job['error']);
        self::assertSame(1, $this->rowCount("SELECT count(*) FROM backoffice_notification WHERE type = 'import_failed' AND subject_id = ? AND recipient_staff_id IS NOT NULL", [$id]), 'the owner is told the import failed');
        self::assertSame([], $this->jobsTransport()->getSent());
        self::assertSame([], iterator_to_array($this->s3()->listObjectsV2(['Bucket' => 'imports-test', 'Prefix' => $id])->getContents()));
    }

    public function testAFileOfAnotherSizeThanDeclaredIsRefused(): void
    {
        $csv = "sku;cena_brutto\r\nA;1\r\n";
        $id = $this->started(\strlen($csv) + 1);
        $etag = $this->sendPart($id, $csv);

        $problem = $this->send('POST', self::PATH.'/'.$id.'/complete', ['parts' => [['number' => 1, 'etag' => $etag]]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([['propertyPath' => 'file', 'title' => 'Wysłany plik ma inny rozmiar niż wybrany. Wyślij go jeszcze raz.']], $this->violations($problem));
        $this->send('POST', self::PATH.'/'.$id.'/complete', ['parts' => [['number' => 1, 'etag' => $etag]]]);
        self::assertResponseStatusCodeSame(409);
    }

    public function testCompletingWithAPartThatNeverArrivedIsA422AndTheJobStaysPending(): void
    {
        $id = $this->started(10);

        $problem = $this->send('POST', self::PATH.'/'.$id.'/complete', ['parts' => [['number' => 1, 'etag' => '"0123456789abcdef0123456789abcdef"']]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Nie wszystkie części pliku dotarły. Wyślij plik jeszcze raz.', $problem['detail']);
        self::assertSame('pending', $this->job($id)['status']);
    }

    public function testACreatedImportGivesItsPartsAndTheAddressesOfThePartsAreSigned(): void
    {
        $created = $this->send('POST', self::PATH, ['type' => 'prices', 'fileName' => 'ceny.csv', 'size' => 40 * 1024 * 1024]);

        self::assertResponseStatusCodeSame(201);
        $import = self::map($created['import']);
        $this->created[] = self::text($import['id']);
        self::assertEquals(['status' => 'pending', 'type' => 'prices', 'fileName' => 'ceny.csv', 'size' => 40 * 1024 * 1024], array_intersect_key($import, array_flip(['status', 'type', 'fileName', 'size'])));
        self::assertSame(16 * 1024 * 1024, $created['partSize']);
        self::assertSame(3, $created['partCount']);

        $urls = $this->send('POST', self::PATH.'/'.self::text($import['id']).'/parts', ['parts' => [['number' => 2, 'sha256' => ImportUploads::sha256('b')], ['number' => 1, 'sha256' => ImportUploads::sha256('a')]]]);
        self::assertResponseStatusCodeSame(200);
        $parts = self::map($urls['parts']);
        self::assertSame([1, 2], array_column($parts, 'number'));
        $first = self::text(self::map($parts[0])['url']);
        self::assertStringContainsString('/imports-test/'.self::text($import['id']), $first);
        self::assertStringContainsString('partNumber=1', $first);
        self::assertStringContainsString('X-Amz-Expires=60', $first);

        // A number past the parts of the file is refused, so the upload holds no more than the declared size.
        $problem = $this->send('POST', self::PATH.'/'.self::text($import['id']).'/parts', ['parts' => [['number' => 3, 'sha256' => ImportUploads::sha256('c')], ['number' => 4, 'sha256' => ImportUploads::sha256('d')]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([['propertyPath' => 'parts[1].number', 'title' => 'Numer części musi wynosić od 1 do 3, bo tyle części ma plik.']], $this->violations($problem));
    }

    /**
     * @return iterable<string, array{array<mixed>, string, string}>
     */
    public static function invalidCreations(): iterable
    {
        yield 'unknown type' => [['type' => 'planets', 'fileName' => 'a.csv', 'size' => 1], 'type', 'Nie ma takiego rodzaju importu.'];
        yield 'empty file' => [['type' => 'prices', 'fileName' => 'a.csv', 'size' => 0], 'size', 'Plik jest pusty.'];
        yield 'blank name' => [['type' => 'prices', 'fileName' => ' ', 'size' => 1], 'fileName', 'Nazwa pliku jest wymagana.'];
    }

    /**
     * @param array<mixed> $body
     */
    #[DataProvider('invalidCreations')]
    public function testAnInvalidCreationIsA422AtItsField(array $body, string $path, string $title): void
    {
        $problem = $this->send('POST', self::PATH, $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([['propertyPath' => $path, 'title' => $title]], $this->violations($problem));
        self::assertSame(0, $this->jobCount());
    }

    public function testAFileOverTheLimitIsA422(): void
    {
        $this->send('POST', self::PATH, ['type' => 'prices', 'fileName' => 'a.csv', 'size' => 2147483649]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->jobCount());
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidParts(): iterable
    {
        yield 'no parts' => [['parts' => []]];
        yield 'a number twice' => [['parts' => [['number' => 1, 'sha256' => ImportUploads::sha256('a')], ['number' => 1, 'sha256' => ImportUploads::sha256('b')]]]];
        yield 'a number 0' => [['parts' => [['number' => 0, 'sha256' => ImportUploads::sha256('a')]]]];
        yield 'a short sum' => [['parts' => [['number' => 1, 'sha256' => 'YWJj']]]];
        yield 'too many parts' => [['parts' => array_map(static fn (int $number): array => ['number' => $number, 'sha256' => ImportUploads::sha256('a')], range(1, 101))]];
    }

    /**
     * @param array<mixed> $body
     */
    #[DataProvider('invalidParts')]
    public function testAnInvalidListOfPartsIsA422AtTheParts(array $body): void
    {
        $id = $this->started(10);

        $problem = $this->send('POST', self::PATH.'/'.$id.'/parts', $body);

        self::assertResponseStatusCodeSame(422);
        self::assertStringStartsWith('parts', self::text($this->violations($problem)[0]['propertyPath']));
    }

    public function testTheThirdActiveImportOfAStaffMemberIsA429(): void
    {
        $this->started(10);
        $this->started(10);

        $problem = $this->send('POST', self::PATH, ['type' => 'prices', 'fileName' => 'a.csv', 'size' => 10]);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('Masz już 2 importy w toku. Poczekaj, aż któryś się zakończy, albo anuluj go.', $problem['detail']);
    }

    public function testOnlyAnAdministratorImportsPrices(): void
    {
        $this->send('POST', self::PATH, ['type' => 'prices', 'fileName' => 'a.csv', 'size' => 10], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE, DefaultStaffRoles::MARKETING, DefaultStaffRoles::WAREHOUSE]));
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', self::PATH.'/templates/prices', null, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->jobCount());
    }

    public function testThePermissionOfTheTypeComesBeforeTheValidationOfTheBody(): void
    {
        // 403 before the body: the type without its permission, and any type without the permission of some import.
        $this->send('POST', self::PATH, ['type' => 'prices', 'fileName' => '', 'size' => 0], self::staff([DefaultStaffRoles::WAREHOUSE]));
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', self::PATH, ['type' => 'planets', 'fileName' => '', 'size' => 0], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', self::PATH, ['fileName' => 'a.csv'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', self::PATH, ['type' => 'planets', 'fileName' => 'a.csv', 'size' => 1], self::staff([DefaultStaffRoles::WAREHOUSE]));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->jobCount());
    }

    public function testTheWarehouseImportsStockAndNoOtherRoleDoes(): void
    {
        $this->send('POST', self::PATH, ['type' => 'stock', 'fileName' => 'stany.csv', 'size' => 10], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE, DefaultStaffRoles::MARKETING]));
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', self::PATH.'/templates/stock', null, self::staff([DefaultStaffRoles::MARKETING]));
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->jobCount());

        $created = $this->send('POST', self::PATH, ['type' => 'stock', 'fileName' => 'stany.csv', 'size' => 10], self::staff([DefaultStaffRoles::WAREHOUSE]));
        self::assertResponseStatusCodeSame(201);
        $import = self::map($created['import']);
        $this->created[] = self::text($import['id']);
        self::assertSame('stock', $import['type']);
        self::assertSame(1, $this->jobCount());

        $this->client->request('GET', self::PATH.'/templates/stock', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff([DefaultStaffRoles::WAREHOUSE])]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame("\u{FEFF}sku;magazyn;stan_fizyczny\r\nKOSZULKA-CZARNA-M;GLOWNY;25\r\n", $this->client->getResponse()->getContent());
    }

    public function testTheTemplateIsACsvAttachmentWithTheColumnsOfTheType(): void
    {
        $this->client->request('GET', self::PATH.'/templates/prices', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff([DefaultStaffRoles::ADMINISTRATOR])]);

        self::assertResponseStatusCodeSame(200);
        $response = $this->client->getResponse();
        self::assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        self::assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        self::assertSame("\u{FEFF}sku;cena_brutto\r\nKOSZULKA-CZARNA-M;129,99\r\n", $response->getContent());

        $this->send('GET', self::PATH.'/templates/planets');
        self::assertResponseStatusCodeSame(404);
    }

    public function testACancelledImportIsDeletedWithItsFileAndARunningOneIsNot(): void
    {
        $this->pricedVariant('IMP-ANULUJ', 100);
        $id = self::text($this->upload("sku;cena_brutto\r\nIMP-ANULUJ;2\r\n")['id']);

        $this->send('DELETE', self::PATH.'/'.$id);
        self::assertResponseStatusCodeSame(409);
        $cancelled = $this->send('POST', self::PATH.'/'.$id.'/cancel');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('cancelled', $cancelled['status']);
        $this->drain();
        self::assertSame('cancelled', $this->job($id)['status']);
        $this->send('POST', self::PATH.'/'.$id.'/cancel');
        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, $this->rowCount("SELECT count(*) FROM backoffice_notification WHERE type = 'import_cancelled' AND subject_id = ? AND recipient_staff_id IS NOT NULL", [$id]), 'the owner is told once');

        $this->send('DELETE', self::PATH.'/'.$id);
        self::assertResponseStatusCodeSame(204);
        $this->send('GET', self::PATH.'/'.$id);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->rowCount('SELECT count(*) FROM backoffice_transfer_audit WHERE transfer_id = ?', [$id]));
        self::assertSame([], iterator_to_array($this->s3()->listObjectsV2(['Bucket' => 'imports-test', 'Prefix' => $id])->getContents()));
    }

    public function testTheReportIsDownloadedByASignedAddressAndTheAuditIsTheAdministrators(): void
    {
        $id = self::text($this->upload("sku;cena_brutto\r\nIMP-NIKT;2\r\n")['id']);
        $this->drain();

        $download = $this->send('POST', self::PATH.'/'.$id.'/errors/download', server: ['REMOTE_ADDR' => '203.0.113.7']);

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('/imports-test/'.$id.'.errors', self::text($download['url']));
        $details = $this->send('GET', self::PATH.'/'.$id);
        self::assertSame('awaiting_approval', self::map($details['import'])['status']);
        $kinds = array_column(self::map($details['audit']), 'kind');
        self::assertSame(['upload', 'upload_completed', 'errors'], $kinds);
    }

    /**
     * @return iterable<string, array{string, string, array<mixed>|null}>
     */
    public static function actionsOnAJob(): iterable
    {
        yield 'detail' => ['GET', '', null];
        yield 'parts' => ['POST', '/parts', ['parts' => [['number' => 1, 'sha256' => ImportUploads::sha256('a')]]]];
        yield 'complete' => ['POST', '/complete', ['parts' => [['number' => 1, 'etag' => '"a"']]]];
        yield 'approve' => ['POST', '/approve', null];
        yield 'cancel' => ['POST', '/cancel', null];
        yield 'report' => ['POST', '/errors/download', null];
        yield 'delete' => ['DELETE', '', null];
    }

    /**
     * @param array<mixed>|null $body
     */
    #[DataProvider('actionsOnAJob')]
    public function testAJobIsA404ForAStaffMemberWithoutThePermissionOfItsType(string $method, string $suffix, ?array $body): void
    {
        $id = $this->started(10);

        $problem = $this->send($method, self::PATH.'/'.$id.$suffix, $body, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE, DefaultStaffRoles::MARKETING]));
        self::assertResponseStatusCodeSame(404);
        self::assertSame('Nie ma takiego importu.', $problem['detail']);
        self::assertSame('pending', $this->job($id)['status']);
    }

    public function testSeeingTheJobsOfOthersDoesNotLetContinueApproveCancelOrDeleteThem(): void
    {
        $this->pricedVariant('IMP-CUDZY', 100);
        $pending = $this->started(10);
        $id = self::text($this->upload("sku;cena_brutto\r\nIMP-CUDZY;2\r\n")['id']);
        $this->drain();
        $viewer = static fn (): string => self::staffWithPermissions([PermissionCatalog::PRICING_PRICES_IMPORT, PermissionCatalog::SYSTEM_TRANSFERS_VIEW_ALL], ['sub' => self::OTHER_ADMIN, 'preferred_username' => 'jan']);

        $details = $this->send('GET', self::PATH.'/'.$id, null, $viewer());
        self::assertResponseStatusCodeSame(200);
        self::assertFalse(self::map($details['import'])['canManage']);
        self::assertSame([false, false], array_column(self::map($this->send('GET', self::PATH, null, $viewer())['items']), 'canManage'));

        $refused = [
            [$pending, '/parts', ['parts' => [['number' => 1, 'sha256' => ImportUploads::sha256('a')]]]],
            [$pending, '/complete', ['parts' => [['number' => 1, 'etag' => '"a"']]]],
            [$id, '/approve', null],
            [$id, '/cancel', null],
        ];
        foreach ($refused as [$job, $suffix, $body]) {
            $problem = $this->send('POST', self::PATH.'/'.$job.$suffix, $body, $viewer());
            self::assertResponseStatusCodeSame(403, $suffix);
            self::assertSame('Brak dostępu.', $problem['detail']);
        }
        $this->send('DELETE', self::PATH.'/'.$id, null, $viewer());
        self::assertResponseStatusCodeSame(403);
        self::assertSame('awaiting_approval', $this->job($id)['status']);
        self::assertSame('pending', $this->job($pending)['status']);
        self::assertTrue(self::map($this->send('GET', self::PATH.'/'.$id)['import'])['canManage'], 'the author manages their own');

        $manager = self::staffWithPermissions([PermissionCatalog::PRICING_PRICES_IMPORT, PermissionCatalog::SYSTEM_TRANSFERS_VIEW_ALL, PermissionCatalog::SYSTEM_TRANSFERS_MANAGE_ALL], ['sub' => self::OTHER_ADMIN, 'preferred_username' => 'jan']);
        self::assertTrue(self::map($this->send('GET', self::PATH.'/'.$id, null, $manager)['import'])['canManage']);
        $this->send('POST', self::PATH.'/'.$id.'/approve', null, $manager);
        self::assertResponseStatusCodeSame(200);
    }

    public function testTheListShowsTheOwnJobsAndAnAdministratorEveryonesOnRequest(): void
    {
        $mine = [$this->started(10)];
        $theirs = $this->started(10, self::staff([DefaultStaffRoles::ADMINISTRATOR], self::OTHER_ADMIN));

        self::assertSame([$theirs, $mine[0]], array_column(self::map($this->send('GET', self::PATH)['items']), 'id'));
        self::assertSame($mine, array_column(self::map($this->send('GET', self::PATH.'?author=mine')['items']), 'id'));
        self::assertSame([], self::map($this->send('GET', self::PATH, null, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))['items']));
        $stock = $this->started(10, null, 'stock');
        self::assertSame([$stock], array_column(self::map($this->send('GET', self::PATH.'?type=stock&status=pending')['items']), 'id'));
        self::assertSame([], self::map($this->send('GET', self::PATH.'?status=awaiting_approval')['items']));
        $this->send('GET', self::PATH.'?after=nonsense');
        self::assertResponseStatusCodeSame(400);
    }

    public function testWithoutAStaffTokenItIs401(): void
    {
        $this->send('POST', self::PATH, ['type' => 'prices', 'fileName' => 'a.csv', 'size' => 1], TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * Creates the job, sends the file in one part and completes it.
     *
     * @return array<mixed> the job
     */
    private function upload(string $csv): array
    {
        $id = $this->started(\strlen($csv));
        $etag = $this->sendPart($id, $csv);
        $job = $this->send('POST', self::PATH.'/'.$id.'/complete', ['parts' => [['number' => 1, 'etag' => $etag]]]);
        self::assertResponseStatusCodeSame(200, json_encode($job, \JSON_THROW_ON_ERROR));

        return $job;
    }

    private function started(int $size, ?string $token = null, string $type = 'prices'): string
    {
        $created = $this->send('POST', self::PATH, ['type' => $type, 'fileName' => 'ceny.csv', 'size' => $size], $token);
        self::assertResponseStatusCodeSame(201, json_encode($created, \JSON_THROW_ON_ERROR));
        $id = self::text(self::map($created['import'])['id']);
        $this->created[] = $id;

        return $id;
    }

    private function sendPart(string $id, string $content): string
    {
        $sha256 = ImportUploads::sha256($content);
        $urls = $this->send('POST', self::PATH.'/'.$id.'/parts', ['parts' => [['number' => 1, 'sha256' => $sha256]]]);
        self::assertResponseStatusCodeSame(200);

        return ImportUploads::put(self::text(self::map(self::map($urls['parts'])[0])['url']), $content, $sha256);
    }

    private function drain(): void
    {
        for ($handled = 0; [] !== $sent = $this->jobsTransport()->getSent(); ++$handled) {
            self::assertLessThan(100, $handled);
            $this->jobsTransport()->reset();
            foreach ($sent as $envelope) {
                $message = $envelope->getMessage();
                \assert($message instanceof ImportBatch);
                ($this->handler())($message);
            }
        }
    }

    /**
     * @return array<mixed>
     */
    private function job(string $id): array
    {
        $details = $this->send('GET', self::PATH.'/'.$id);
        self::assertResponseStatusCodeSame(200);

        return self::map($details['import']);
    }

    /**
     * @return list<list<string|null>>
     */
    private function report(string $id): array
    {
        $body = $this->s3()->getObject(['Bucket' => 'imports-test', 'Key' => $id.'.errors'])->getBody()->getContentAsString();
        self::assertStringStartsWith("\u{FEFF}", $body);
        $lines = array_values(array_filter(explode("\r\n", substr($body, 3)), static fn (string $line): bool => '' !== $line));

        return array_map(static fn (string $line): array => str_getcsv($line, ';', '"', ''), $lines);
    }

    private function pricedVariant(string $sku, int $gross): string
    {
        $manager = $this->entityManager();
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($manager, new SystemClock())->save($category);
        $variantId = Uuid::v4()->toRfc4122();
        $product = ProductFactory::createOne(['mainCategory' => $category, 'variants' => [['id' => $variantId, 'values' => [], 'sku' => $sku]]]);
        new DoctrineProductRepository($manager)->save($product, null, null, new \DateTimeImmutable());
        VariantPriceRecordFactory::store($manager, ['variantId' => $variantId, 'gross' => $gross]);
        $manager->clear();

        return $variantId;
    }

    private function gross(string $variantId): int
    {
        return $this->rowCount('SELECT gross_amount FROM pricing_variant_price WHERE variant_id = ?', [$variantId]);
    }

    /**
     * @param list<mixed> $params
     */
    private function rowCount(string $sql, array $params = []): int
    {
        $count = $this->connection()->fetchOne($sql, $params);
        self::assertIsInt($count);

        return $count;
    }

    private function jobCount(): int
    {
        return $this->rowCount('SELECT count(*) FROM backoffice_import');
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @param array<mixed>|null     $body
     * @param array<string, string> $server
     *
     * @return array<mixed>
     */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null, array $server = []): array
    {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.($token ?? self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        if (null !== $body) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $this->client->request($method, $path, server: $server, content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $content = (string) $this->client->getResponse()->getContent();
        if (str_starts_with((string) $this->client->getResponse()->headers->get('Content-Type'), 'text/csv')) {
            return [];
        }
        $decoded = '' === $content ? [] : json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param list<string> $roles
     */
    private static function staff(array $roles, string $id = TestTokenFactory::STAFF_ID): string
    {
        return self::staffWithRoles($roles, ['sub' => $id, 'preferred_username' => TestTokenFactory::STAFF_ID === $id ? 'ewa' : 'jan']);
    }

    /**
     * @param array<mixed> $problem
     *
     * @return list<array{propertyPath: mixed, title: mixed}>
     */
    private function violations(array $problem): array
    {
        self::assertIsArray($problem['violations'] ?? null, json_encode($problem, \JSON_THROW_ON_ERROR));

        return array_values(array_map(static fn (mixed $violation): array => ['propertyPath' => self::map($violation)['propertyPath'] ?? null, 'title' => self::map($violation)['title'] ?? null], $problem['violations']));
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($manager instanceof EntityManagerInterface);

        return $manager;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }

    private function jobsTransport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.jobs');
        \assert($transport instanceof InMemoryTransport);

        return $transport;
    }

    private function handler(): ImportBatchHandler
    {
        $handler = self::getContainer()->get(ImportBatchHandler::class);
        \assert($handler instanceof ImportBatchHandler);

        return $handler;
    }

    private function s3(): S3Client
    {
        $s3 = self::getContainer()->get('app.s3_client');
        \assert($s3 instanceof S3Client);

        return $s3;
    }
}
