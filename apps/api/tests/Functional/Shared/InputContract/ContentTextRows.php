<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

/**
 * Rows of the contract of texts of the operations of Content (TextRow): the texts of a banner, of a section of the home
 * page and of an information page, in their creation and their change. The link of a banner and the key of its image
 * are formats of their own (TextFieldExceptions).
 */
final class ContentTextRows
{
    private const string BANNER = 'SELECT %s FROM content_banner WHERE id = :id';
    private const string SECTION = 'SELECT title FROM content_home_section WHERE id = :id';
    private const string PAGE = 'SELECT %s FROM content_page WHERE slug = :slug';

    /**
     * @return iterable<TextRow>
     */
    public static function all(): iterable
    {
        $staff = InputCase::STAFF;
        $banner = [
            'position' => 1,
            'imageKey' => '{imageKey}',
            'imageAlt' => 'Wędrowcy na szlaku',
            'eyebrow' => null,
            'title' => 'Ruszaj w góry',
            'text' => null,
            'linkPath' => null,
            'linkLabel' => null,
            'active' => true,
            'visibleFrom' => null,
            'visibleUntil' => null,
        ];

        foreach (['POST /api/v1/admin/content/banners' => ['contentImage', ['id' => '{response.id}']], 'PUT /api/v1/admin/content/banners/{id}' => ['contentBanner', ['id' => '{id}']]] as $operation => [$fixture, $id]) {
            $request = 'POST' === explode(' ', $operation)[0] ? $banner : [...$banner, 'version' => 1];
            yield TextRow::required($operation, $staff, $fixture, 'imageAlt', 'Wędrowcy na szlaku', $request,
                empty: 'Pole „Tekst alternatywny zdjęcia” jest wymagane.',
                forbidden: 'Pole „Tekst alternatywny zdjęcia” zawiera niedozwolone znaki.',
                wrongType: 'Tekst alternatywny zdjęcia jest wymagany.',
                stored: TextRow::column(\sprintf(self::BANNER, 'image_alt'), $id));
            yield TextRow::optional($operation, $staff, $fixture, 'eyebrow', 'Nowa kolekcja', $request,
                noValue: null,
                forbidden: 'Pole „Etykieta” zawiera niedozwolone znaki.',
                wrongType: 'Etykieta musi być tekstem.',
                stored: TextRow::column(\sprintf(self::BANNER, 'eyebrow'), $id));
            yield TextRow::required($operation, $staff, $fixture, 'title', 'Ruszaj w góry', $request,
                empty: 'Pole „Tytuł” jest wymagane.',
                forbidden: 'Pole „Tytuł” zawiera niedozwolone znaki.',
                wrongType: 'Tytuł jest wymagany.',
                stored: TextRow::column(\sprintf(self::BANNER, 'title'), $id));
            yield TextRow::optional($operation, $staff, $fixture, 'text', 'Namioty i plecaki na wyprawę', $request,
                noValue: null,
                forbidden: 'Pole „Tekst” zawiera niedozwolone znaki.',
                wrongType: 'Tekst musi być tekstem.',
                stored: TextRow::column(\sprintf(self::BANNER, 'text'), $id));
            yield TextRow::optional($operation, $staff, $fixture, 'linkLabel', 'Zobacz ofertę', $request,
                noValue: null,
                forbidden: 'Pole „Etykieta przycisku” zawiera niedozwolone znaki.',
                wrongType: 'Etykieta przycisku musi być tekstem.',
                stored: TextRow::column(\sprintf(self::BANNER, 'link_label'), $id));
        }

        $section = ['kind' => 'new', 'title' => 'Nowości', 'categoryId' => null, 'position' => 1, 'active' => true];
        foreach (['POST /api/v1/admin/content/home-sections' => [InputContractFixtures::NONE, $section, ['id' => '{response.id}']], 'PUT /api/v1/admin/content/home-sections/{id}' => ['contentSection', [...$section, 'version' => 1], ['id' => '{id}']]] as $operation => [$fixture, $request, $id]) {
            yield TextRow::required($operation, $staff, $fixture, 'title', 'Nowości', $request,
                empty: 'Pole „Tytuł” jest wymagane.',
                forbidden: 'Pole „Tytuł” zawiera niedozwolone znaki.',
                wrongType: 'Tytuł jest wymagany.',
                stored: TextRow::column(self::SECTION, $id));
        }

        $operation = 'PUT /api/v1/admin/content/pages/{slug}';
        $page = ['title' => 'Kontakt', 'lead' => 'Zapowiedź', 'sections' => [['heading' => 'Adres', 'body' => 'ul. Przykładowa 1']], 'version' => 1];
        $slug = ['slug' => '{slug}'];
        yield TextRow::required($operation, $staff, 'contentPage', 'title', 'Kontakt', $page,
            empty: 'Pole „Tytuł” jest wymagane.',
            forbidden: 'Pole „Tytuł” zawiera niedozwolone znaki.',
            wrongType: 'Tytuł jest wymagany.',
            stored: TextRow::column(\sprintf(self::PAGE, 'title'), $slug));
        yield TextRow::optional($operation, $staff, 'contentPage', 'lead', 'Odpowiadamy w dni robocze.', $page,
            noValue: '',
            forbidden: 'Pole „Zapowiedź” zawiera niedozwolone znaki.',
            wrongType: 'Wstęp jest wymagany.',
            stored: TextRow::column(\sprintf(self::PAGE, 'lead'), $slug),
            allowed: "\n");
        yield TextRow::required($operation, $staff, 'contentPage', 'sections[0].heading', 'Adres', $page,
            empty: 'Pole „Nagłówek” jest wymagane.',
            forbidden: 'Pole „Nagłówek” zawiera niedozwolone znaki.',
            wrongType: 'Nagłówek musi być tekstem.',
            stored: TextRow::column(\sprintf(self::PAGE, "sections->0->>'heading'"), $slug));
        yield TextRow::required($operation, $staff, 'contentPage', 'sections[0].body', 'ul. Przykładowa 1', $page,
            empty: 'Pole „Treść” jest wymagane.',
            forbidden: 'Pole „Treść” zawiera niedozwolone znaki.',
            wrongType: 'Treść musi być tekstem.',
            stored: TextRow::column(\sprintf(self::PAGE, "sections->0->>'body'"), $slug),
            allowed: "\n");
    }
}
