<?php

declare(strict_types=1);

namespace App\DemoData\Photo;

/**
 * The most bytes the HTTP client of the photo pool may receive for one download. It is the `on_progress` option of that
 * client (config/services.yaml), so it acts on the transfer itself: the S3 adapter of Flysystem copies the whole body into
 * `php://temp` before readStream() returns, so a limit applied to the returned stream comes after the disk (or memory) is full.
 * The size announced by the server (Content-Length) stops the download before the first byte of the body; without it, or
 * when the body is longer than announced, the transfer stops at the first progress report over the limit. Requests that
 * have no body (HEAD) are not measured. Unlimited until the loader sets a limit.
 */
final class PhotoTransferLimit
{
    private int $limit = \PHP_INT_MAX;
    private bool $exceeded = false;

    /**
     * @param int $limit the bytes allowed; a following call to release() lifts it
     */
    public function limitTo(int $limit): void
    {
        $this->limit = $limit;
        $this->exceeded = false;
    }

    public function release(): void
    {
        $this->limit = \PHP_INT_MAX;
    }

    /**
     * Whether the transfer was stopped by the limit since limitTo().
     */
    public function exceeded(): bool
    {
        return $this->exceeded;
    }

    /**
     * @param array<string, mixed> $info
     *
     * @throws \RuntimeException when the body announced or received is over the limit (the client aborts the request)
     */
    public function __invoke(int $downloaded, int $total, array $info = []): void
    {
        if ('HEAD' === ($info['http_method'] ?? null)) {
            return;
        }
        if ($downloaded > $this->limit || $total > $this->limit) {
            $this->exceeded = true;

            throw new \RuntimeException('The download is over the limit of the photo pool.');
        }
    }
}
