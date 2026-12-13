<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health\Probe;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ElasticsearchProbe extends HttpProbe
{
    public function __construct(
        HttpClientInterface $client,
        string $baseUrl,
        private readonly ?string $username = null,
        #[\SensitiveParameter]
        private readonly ?string $password = null,
    ) {
        parent::__construct($client, $baseUrl);
    }

    public function name(): string
    {
        return 'elasticsearch';
    }

    protected function path(): string
    {
        return '/_cluster/health?wait_for_status=yellow&timeout=500ms';
    }

    protected function options(): array
    {
        return null === $this->username || null === $this->password || '' === $this->username || '' === $this->password
            ? []
            : ['auth_basic' => [$this->username, $this->password]];
    }
}
