<?php

declare(strict_types=1);

namespace App\Tests\Support\Import;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends the parts of an import to their presigned addresses as the browser does. The addresses are signed for the
 * public origin of Garage (GARAGE_S3_PUBLIC_URL, the host's port), which the container does not reach: the request
 * goes to the internal endpoint with the signed Host header, so the signature still holds.
 */
final class ImportUploads
{
    public static function sha256(string $content): string
    {
        return base64_encode(hash('sha256', $content, true));
    }

    /**
     * @return string the ETag of the part
     */
    public static function put(string $url, string $content, string $sha256): string
    {
        $response = self::send($url, $content, $sha256);
        if (200 !== $response->getStatusCode()) {
            throw new \RuntimeException(\sprintf('Garage refused the part: %d %s', $response->getStatusCode(), $response->getContent(false)));
        }

        return $response->getHeaders()['etag'][0] ?? throw new \RuntimeException('Garage returned no ETag.');
    }

    public static function status(string $url, string $content, string $sha256): int
    {
        return self::send($url, $content, $sha256)->getStatusCode();
    }

    private static function send(string $url, string $content, string $sha256): ResponseInterface
    {
        $public = self::env('GARAGE_S3_PUBLIC_URL');
        if (!str_starts_with($url, $public)) {
            throw new \LogicException('The address is not for the public origin of Garage: '.$url);
        }
        $host = parse_url($public, \PHP_URL_HOST).(null !== ($port = parse_url($public, \PHP_URL_PORT)) ? ':'.$port : '');

        return HttpClient::create()->request('PUT', rtrim(self::env('GARAGE_S3_ENDPOINT'), '/').substr($url, \strlen(rtrim($public, '/'))), [
            'headers' => ['Host' => $host, 'Content-Type' => 'text/csv', 'x-amz-checksum-sha256' => $sha256],
            'body' => $content,
        ]);
    }

    private static function env(string $name): string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);
        if (!\is_string($value) || '' === $value) {
            throw new \LogicException($name.' is not set.');
        }

        return $value;
    }
}
