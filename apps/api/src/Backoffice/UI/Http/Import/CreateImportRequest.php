<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/imports. All keys are required; the size is checked against the limit by the command.
 */
#[OA\Schema(description: 'A new CSV import: the file is sent next, in parts, straight to the storage.', required: ['type', 'fileName', 'size'])]
final readonly class CreateImportRequest
{
    public const int MAX_FILE_NAME = 255;

    public function __construct(
        #[OA\Property(type: 'string', description: 'What the file changes: `products`, `prices` or `stock`.', example: 'prices')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Rodzaj importu jest wymagany.'),
            new Assert\Type('string', message: 'Rodzaj importu musi być tekstem.'),
        ])]
        public mixed $type,
        #[OA\Property(type: 'string', minLength: 1, maxLength: self::MAX_FILE_NAME, description: 'The name of the chosen file, shown in the list of imports.', example: 'ceny.csv')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Nazwa pliku jest wymagana.'),
            new Assert\Type('string', message: 'Nazwa pliku musi być tekstem.'),
            new TextCharacters(message: 'Nazwa pliku zawiera niedozwolone znaki.'),
            new Assert\NotBlank(message: 'Nazwa pliku jest wymagana.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: self::MAX_FILE_NAME, maxMessage: 'Nazwa pliku może mieć najwyżej 255 znaków.', charsetMessage: 'Nazwa pliku zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $fileName,
        #[OA\Property(type: 'integer', minimum: 1, description: 'The size of the file in bytes.', example: 1048576)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Rozmiar pliku jest wymagany.'),
            new Assert\Type('integer', message: 'Rozmiar pliku musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Plik jest pusty.'),
        ])]
        public mixed $size,
    ) {
    }
}
