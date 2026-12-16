<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

/**
 * The query parameters of the content of the home page: the version a deletion of a banner or of a section is based on.
 */
final class ContentCases
{
    /**
     * @return iterable<InputCase>
     */
    public static function all(): iterable
    {
        $title = 'Wersja musi być dodatnią liczbą całkowitą.';
        yield ValidatorRows::ofAnotherKind('DELETE /api/v1/admin/content/banners/{id}', InputCase::STAFF, 'contentBanner', 'version', 'version=1', $title);
        yield ValidatorRows::ofAnotherKind('DELETE /api/v1/admin/content/home-sections/{id}', InputCase::STAFF, 'contentSection', 'version', 'version=1', $title);
    }
}
