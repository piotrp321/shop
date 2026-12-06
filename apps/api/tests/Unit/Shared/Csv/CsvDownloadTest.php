<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Csv;

use App\Shared\UI\Http\Csv\CsvDownload;
use App\Shared\UI\Http\Csv\CsvPage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CsvDownloadTest extends TestCase
{
    public function testItWritesTheBomTheHeaderAndEveryPageUntilTheLastAsAnAttachment(): void
    {
        /** @var \ArrayObject<int, array{?string, int}> $asked */
        $asked = new \ArrayObject();
        $response = CsvDownload::of('ceny 2026.csv', ['sku', 'nazwa'], static function (?string $after, int $max) use ($asked): CsvPage {
            $asked[] = [$after, $max];

            return null === $after
                ? new CsvPage([['A', 'Namiot'], ['B', '=x']], 1, 'p2')
                : new CsvPage([['C', 'Kurtka']], 1, null);
        });

        self::assertSame([[null, 100], ['p2', 100]], $asked->getArrayCopy(), 'Every page is read before the response starts.');
        self::assertSame("\xEF\xBB\xBFsku;nazwa\r\nA;Namiot\r\nB;'=x\r\nC;Kurtka\r\n", self::body($response));
        self::assertSame('41', $response->headers->get('Content-Length'));
        self::assertSame('text/csv; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertSame('attachment; filename=ceny_2026.csv; filename*=utf-8\'\'ceny%202026.csv', $response->headers->get('Content-Disposition'));
    }

    public function testItStopsAtTheLimitOfObjectsAndAsksTheLastPageForWhatIsLeft(): void
    {
        $asked = [];
        $response = CsvDownload::of('x.csv', ['n'], static function (?string $after, int $max) use (&$asked): CsvPage {
            $asked[] = $max;
            $from = (int) ($after ?? 0);

            return new CsvPage(array_map(static fn (int $n): array => [$n], range($from, $from + $max - 1)), $max, (string) ($from + $max));
        }, 250);

        $lines = explode("\r\n", rtrim(self::body($response), "\r\n"));

        self::assertSame([100, 100, 50], $asked);
        self::assertCount(251, $lines);
        self::assertSame('249', $lines[250]);
    }

    public function testAListWithLargerPagesIsReadInPagesOfItsSize(): void
    {
        $asked = [];
        $response = CsvDownload::of('x.csv', ['n'], static function (?string $after, int $max) use (&$asked): CsvPage {
            $asked[] = $max;
            $from = (int) ($after ?? 0);

            return new CsvPage(array_map(static fn (int $n): array => [$n], range($from, $from + $max - 1)), $max, (string) ($from + $max));
        }, 2_500, pageSize: 1_000);

        self::assertCount(2_501, explode("\r\n", rtrim(self::body($response), "\r\n")));
        self::assertSame([1_000, 1_000, 500], $asked);
    }

    public function testAFailureOfALaterPageIsAnErrorOfTheRequestNotACutFile(): void
    {
        $this->expectExceptionObject(new \RuntimeException('page 2'));

        CsvDownload::of('x.csv', ['n'], static fn (?string $after, int $max): CsvPage => null === $after
            ? new CsvPage([['1']], 1, 'p2')
            : throw new \RuntimeException('page 2'));
    }

    private static function body(StreamedResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }
}
