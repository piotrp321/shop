<?php

declare(strict_types=1);

namespace App\Shared\UI\Http\Csv;

use App\Shared\Infrastructure\Csv\CsvFormat;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The one way the panel's lists are exported (docs/features/product-csv/spec.md, "Eksport"): the list is read page by
 * page with its own query, filters and sort, and every page is written to the response as soon as it is read, so the
 * memory of a request holds one page, never the file. The export stops after LIMIT objects of the list, the number the
 * list's counter counts up to (BoundedCount), so the panel knows before the download whether the file holds all of them.
 *
 * The first page is read before the response starts: a bad filter or an unknown category still gives its 400 or 404
 * as JSON. A failure of a later page ends the stream (the status is already sent), so the file is cut short and the
 * error is in the log and in Sentry.
 */
final class CsvDownload
{
    public const int LIMIT = 10_000;
    public const string CONTENT_TYPE = 'text/csv; charset=utf-8';
    /** The most objects asked of one page: the largest page of the panel's lists. */
    public const int PAGE = 100;

    /**
     * @param string                          $fileName the name the browser saves the file under, without a path
     * @param list<string>                    $header   the names of the columns
     * @param \Closure(?string, int): CsvPage $page     reads the page after the cursor (null for the first) with at
     *                                                  most the given number of objects (1 or more)
     * @param int                             $limit    the most objects of the list the file holds
     */
    public static function of(string $fileName, array $header, \Closure $page, int $limit = self::LIMIT): StreamedResponse
    {
        $first = $page(null, min(self::PAGE, $limit));

        $response = new StreamedResponse(static function () use ($first, $header, $page, $limit): void {
            $output = fopen('php://output', 'w');
            \assert(false !== $output);
            fwrite($output, CsvFormat::BOM);
            CsvFormat::writeRow($output, $header);

            $current = $first;
            $objects = 0;
            while (true) {
                foreach ($current->rows as $row) {
                    CsvFormat::writeRow($output, $row);
                }
                $objects += $current->objects;
                fflush($output);
                flush();

                if (null === $current->next || $objects >= $limit) {
                    break;
                }
                $current = $page($current->next, min(self::PAGE, $limit - $objects));
            }
            fclose($output);
        });
        $response->headers->set('Content-Type', self::CONTENT_TYPE);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName, self::asciiFallback($fileName)));

        return $response;
    }

    private static function asciiFallback(string $fileName): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);

        return \is_string($ascii) ? $ascii : 'export.csv';
    }
}
