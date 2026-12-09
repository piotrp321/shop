<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The addresses of the parts of the source (I1, S6), each signed with the sum of its content, for a pending job.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class IssueImportPartUrlsHandler
{
    public function __construct(private ImportJobs $jobs, private ImportFiles $files)
    {
    }

    /**
     * @return array<int, string> number => address
     *
     * @throws ImportNotFound
     * @throws ImportNotPending
     */
    public function __invoke(IssueImportPartUrls $command): array
    {
        $job = $this->jobs->find($command->id) ?? throw new ImportNotFound();
        $uploadId = $this->jobs->uploadOf($job->id);
        if (ImportStatus::Pending !== $job->status || null === $uploadId) {
            throw new ImportNotPending();
        }

        $urls = [];
        foreach ($command->parts as $number => $sha256) {
            $urls[$number] = $this->files->partUrl($job->id, $uploadId, $number, $sha256);
        }

        return $urls;
    }
}
