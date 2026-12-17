<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Mail;

use Twig\Environment;

/**
 * The HTML part of every e-mail of an order (docs/features/checkout/spec.md, P11): the plain text of the e-mail in the
 * one Twig template of order e-mails, with the brand of the store and the link to the order status as a button. The
 * text part stays the e-mail itself; the HTML only lays the same words out. Paragraphs are separated by an empty line,
 * and lines that start with „- ” (the lines of an order) become a list. Every text is escaped by Twig.
 */
final readonly class OrderMailHtml
{
    private const string TEMPLATE = 'ordering/order-mail.html.twig';

    public function __construct(private Environment $twig)
    {
    }

    public function render(string $subject, string $text, string $link): string
    {
        return $this->twig->render(self::TEMPLATE, [
            'subject' => $subject,
            'blocks' => self::blocks($text),
            'link' => $link,
        ]);
    }

    /**
     * The blocks of the text: runs of lines separated by an empty line, and within them every run of lines that start
     * with „- ” as a list.
     *
     * @return list<array{list: bool, lines: list<string>}>
     */
    private static function blocks(string $text): array
    {
        $blocks = [];
        $list = null;
        $lines = [];
        foreach (explode("\n", trim(str_replace("\r\n", "\n", $text))) as $line) {
            $kind = '' === $line ? null : str_starts_with($line, '- ');
            if ($kind !== $list && null !== $list && [] !== $lines) {
                $blocks[] = ['list' => $list, 'lines' => $lines];
                $lines = [];
            }
            if (null !== $kind) {
                $lines[] = $kind ? substr($line, 2) : $line;
            }
            $list = $kind;
        }
        if (null !== $list) {
            $blocks[] = ['list' => $list, 'lines' => $lines];
        }

        return $blocks;
    }
}
