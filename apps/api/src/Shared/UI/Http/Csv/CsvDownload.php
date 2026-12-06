<?php

declare(strict_types=1);

namespace App\Shared\UI\Http\Csv;

use App\Shared\Infrastructure\Csv\CsvFormat;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The one way the panel's lists are exported (docs/features/product-csv/spec.md, "Eksport"): the list is read page by
 * page with its own query, filters and sort, and every page is written to a temporary file as soon as it is read, so
 * the memory of a request holds one page, never the file (php://temp keeps its first 2 MB in memory and the rest on
 * the disk of the container). The export stops after LIMIT objects of the list, the number the list's counter counts
 * up to (BoundedCount), so the panel knows before the download whether the file holds all of them.
 *
 * Every page is read before the response starts: a failure of any page (a bad filter, an unknown category, an
 * overloaded list, a lost connection) is the request's error as JSON, in the log and in Sentry, never a cut file that
 * looks whole.
 */
final class CsvDownload
{
    public const int LIMIT = 10_000;
    public const string CONTENT_TYPE = 'text/csv; charset=utf-8';
    /** The most objects asked of one page by default: the largest page of the panel's lists. */
    public const int PAGE = 100;

    /**
     * @param string                          $fileName the name the browser saves the file under, without a path
     * @param list<string>                    $header   the names of the columns
     * @param \Closure(?string, int): CsvPage $page     reads the page after the cursor (null for the first) with at
     *                                                  most the given number of objects (1 or more)
     * @param int                             $limit    the most objects of the list the file holds
     * @param positive-int                    $pageSize the most objects asked of one page: PAGE, or more for a list whose
     *                                                  pages are cheap rows read by one query (the orders)
     */
    public static function of(string $fileName, array $header, \Closure $page, int $limit = self::LIMIT, int $pageSize = self::PAGE): StreamedResponse
    {
        $file = fopen('php://temp', 'w+');
        \assert(false !== $file);
        try {
            fwrite($file, CsvFormat::BOM);
            CsvFormat::writeRow($file, $header);
            $after = null;
            $objects = 0;
            do {
                $current = $page($after, min($pageSize, $limit - $objects));
                foreach ($current->rows as $row) {
                    CsvFormat::writeRow($file, $row);
                }
                $objects += $current->objects;
                $after = $current->next;
            } while (null !== $after && $objects < $limit);
        } catch (\Throwable $e) {
            fclose($file);

            throw $e;
        }
        $size = ftell($file);
        rewind($file);

        $response = new StreamedResponse(static function () use ($file): void {
            $output = fopen('php://output', 'w');
            \assert(false !== $output);
            stream_copy_to_stream($file, $output);
            fclose($output);
            fclose($file);
        });
        $response->headers->set('Content-Type', self::CONTENT_TYPE);
        $response->headers->set('Content-Length', (string) $size);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName, self::asciiFallback($fileName)));

        return $response;
    }

    private static function asciiFallback(string $fileName): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);

        return \is_string($ascii) ? $ascii : 'export.csv';
    }
}
