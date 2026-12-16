<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

/**
 * The descriptions of the problem responses the endpoints of the panel of Content share.
 */
final class ContentProblems
{
    public const string FORBIDDEN = 'The staff member lacks the `marketing.content.manage` permission (problem details).';
    public const string INVALID_JSON = 'The body is not valid JSON, also a text that is not valid UTF-8 (problem details).';
    public const string CHANGED = 'The object changed since the given version (`about:blank`) or was changed at the same moment. Nothing is changed.';
    public const string NO_BANNER = 'No such banner, also an id that is not a UUID (problem details).';
    public const string NO_SECTION = 'No such section, also an id that is not a UUID (problem details).';
    public const string NO_PAGE = 'No such page, also one that was never saved (problem details).';
    public const string INVALID_BANNER = 'A field is invalid, a key is missing or of a wrong type, the photo does not exist (at `imageKey`) (problem details with `violations`, each at its field, with a Polish `title`).';
    public const string INVALID_SECTION = 'A field is invalid, a key is missing or of a wrong type, the category does not exist (at `categoryId`) (problem details with `violations`, each at its field, with a Polish `title`).';
    public const string INVALID = 'A field is invalid, a key is missing or of a wrong type (problem details with `violations`, each at its field, with a Polish `title`).';
}
