<?php

declare(strict_types=1);

namespace App\Tests\Support\Csv;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * A GET of a CSV export in a functional test: the kernel browser collects the streamed file into its internal response.
 */
final class CsvExportRequest
{
    public static function get(KernelBrowser $client, string $path, string $token): string
    {
        $client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        return (string) $client->getInternalResponse()->getContent();
    }

    /**
     * The data rows of a file (without the BOM line of the header), each as it was written.
     *
     * @return list<string>
     */
    public static function rows(string $body): array
    {
        $lines = explode("\r\n", rtrim($body, "\r\n"));

        return \array_slice($lines, 1);
    }
}
