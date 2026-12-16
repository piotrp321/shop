<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Audit;

use App\Backoffice\Application\Audit\AuditEntryExportPage;
use App\Backoffice\Application\Audit\AuditEntryView;
use App\Backoffice\Application\Audit\ExportAuditEntries;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use App\Shared\Infrastructure\Export\ShortLivedExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the audit trail (docs/features/audit-log/spec.md, "Eksport"): a row per entry of the filters of the
 * list, newest first, recorded up to the start of the job; the values as recorded (personal data of customers only as
 * a marker). The job and the file are kept 7 days.
 *
 * @implements ExportSource<AuditExportQuery>
 */
final class AuditExportSource implements ExportSource, ShortLivedExportSource
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'audit';
    }

    public function attribute(): string
    {
        return PermissionCatalog::SYSTEM_AUDIT_EXPORT;
    }

    public function retention(): string
    {
        return '+7 days';
    }

    public function fileName(): string
    {
        return 'dziennik-zmian';
    }

    public function header(): array
    {
        return ['czas', 'typ_aktora', 'id_aktora', 'aktor', 'uprawnienie', 'trasa', 'adres_ip', 'id_korelacji',
            'typ_zasobu', 'id_zasobu', 'zasob', 'czynnosc', 'przed', 'po', 'podsumowanie'];
    }

    public function filtersClass(): string
    {
        return AuditExportQuery::class;
    }

    public function check(object $filters): void
    {
        // The filters are checked by the validation of the class; the actor and the resource may no longer exist.
    }

    public function describe(object $filters): array
    {
        $labels = [];
        foreach (['actorId' => 'Pracownik', 'resourceType' => 'Typ zasobu', 'resourceId' => 'Zasób', 'action' => 'Czynność', 'from' => 'Od', 'to' => 'Do'] as $field => $label) {
            if (\is_string($filters->{$field})) {
                $labels[] = $label.': '.$filters->{$field};
            }
        }

        return $labels;
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        $page = $this->handle(new ExportAuditEntries($filters->list()->filter(), $startedAt, $cursor, $limit));
        \assert($page instanceof AuditEntryExportPage);

        return new ExportPage(array_map(self::row(...), $page->items), $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(AuditEntryView $entry): array
    {
        return [
            CsvFormat::polishTime($entry->occurredAt),
            $entry->actorType,
            $entry->actorId,
            $entry->actorName,
            $entry->permission,
            $entry->route,
            $entry->clientIp,
            $entry->correlationId,
            $entry->resourceType,
            $entry->resourceId,
            $entry->resourceLabel,
            $entry->action,
            self::json($entry->before),
            self::json($entry->after),
            self::json($entry->summary),
        ];
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private static function json(?array $data): ?string
    {
        return null === $data ? null : json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }
}
