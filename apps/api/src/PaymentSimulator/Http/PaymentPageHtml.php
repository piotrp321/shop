<?php

declare(strict_types=1);

namespace App\PaymentSimulator\Http;

use App\PaymentSimulator\Amounts;
use App\PaymentSimulator\Transaction;
use Symfony\Component\HttpFoundation\Response;

/**
 * The HTML of the payment page: plain markup and a little CSS, no script, no template engine. Every value that comes
 * from a transaction goes through {@see self::e()}.
 */
final class PaymentPageHtml
{
    private const string ABOUT = 'To symulacja: żadne pieniądze nie zostaną pobrane.';

    /**
     * The look of the store (apps/store/src/styles/tokens.css: the ink, the blue of the buttons, the page and border
     * greys, 8 px buttons 44 px high, the card with 24 px corners), so the payment does not look like a broken page.
     */
    private const string CSS = 'body{font-family:Inter,system-ui,sans-serif;font-size:1rem;line-height:1.6;color:#142038;background:#f6f7f9;margin:0}'
        .'header{display:flex;align-items:center;gap:.625rem;max-width:30rem;margin:2rem auto 0;padding:0 1.25rem;font-weight:700;font-size:1.125rem;letter-spacing:-.01em}'
        .'.mark{width:1.75rem;height:1.75rem;border-radius:.5rem;background:#2453c4}'
        .'main{max-width:30rem;margin:1rem auto 3rem;padding:1.75rem;background:#fff;border-radius:1.5rem;box-shadow:0 0 0 1px rgba(20,32,56,.08),0 12px 32px -22px rgba(20,32,56,.16)}'
        .'h1{font-size:1.5rem;line-height:1.2;letter-spacing:-.02em;margin:1.25rem 0 1rem}'
        .'.about{margin:0;background:#eef2fb;color:#142038;padding:.625rem .875rem;border-radius:.625rem;font-size:.9375rem}'
        .'dl{margin:0 0 1.5rem}dt{color:#5f6675;font-size:.9375rem}dd{margin:0 0 .75rem;font-weight:600}'
        .'form{display:flex;flex-wrap:wrap;gap:.75rem}'
        .'button{font:inherit;font-size:.9375rem;font-weight:600;min-height:2.75rem;padding:0 1.25rem;border:1px solid #2453c4;border-radius:.5rem;background:#2453c4;color:#fff;cursor:pointer}'
        .'button:hover{background:#1c47ad;border-color:#1c47ad}'
        .'button.secondary{background:#fff;color:#142038;border-color:#d7dbe2}button.secondary:hover{border-color:#142038}'
        .':focus-visible{outline:2px solid #2453c4;outline-offset:2px}'
        .'a{color:#2453c4;font-weight:600;text-underline-offset:3px}'
        .'.closed{font-weight:600}';

    /** The page of an open transaction: the choices and the way back. */
    public static function open(Transaction $transaction, string $action, string $csrfToken): Response
    {
        $form = \sprintf(
            '<form method="post" action="%s"><input type="hidden" name="_token" value="%s"><button type="submit" name="decision" value="pay">Zapłać</button> <button type="submit" name="decision" value="reject" class="secondary">Odrzuć płatność</button></form>',
            self::e($action),
            self::e($csrfToken),
        );

        return self::page(Response::HTTP_OK, $transaction->provider->label(), self::summary($transaction).$form.self::backLink($transaction));
    }

    /** The page of a transaction that was decided, cancelled or has expired: no choices, the way back. */
    public static function closed(Transaction $transaction): Response
    {
        return self::page(Response::HTTP_OK, $transaction->provider->label(), self::summary($transaction).'<p class="closed">Ta płatność jest już zamknięta.</p>'.self::backLink($transaction));
    }

    public static function notFound(): Response
    {
        return self::page(Response::HTTP_NOT_FOUND, 'Płatność', '<p>Nie znaleźliśmy tej płatności.</p>');
    }

    public static function unavailable(): Response
    {
        return self::page(Response::HTTP_SERVICE_UNAVAILABLE, 'Płatność', '<p>Płatność jest teraz niedostępna. Spróbuj ponownie później.</p>');
    }

    public static function badToken(): Response
    {
        return self::page(Response::HTTP_FORBIDDEN, 'Płatność', '<p>Nieprawidłowy token formularza. Odśwież stronę płatności i spróbuj ponownie.</p>');
    }

    public static function badDecision(): Response
    {
        return self::page(Response::HTTP_BAD_REQUEST, 'Płatność', '<p>Nieznana decyzja. Odśwież stronę płatności i spróbuj ponownie.</p>');
    }

    private static function summary(Transaction $transaction): string
    {
        return \sprintf(
            '<dl><dt>Zamówienie</dt><dd>%s</dd><dt>Kwota</dt><dd>%s %s</dd></dl>',
            self::e($transaction->reference),
            self::e(str_replace('.', ',', Amounts::format($transaction->amount))),
            self::e($transaction->currency),
        );
    }

    private static function backLink(Transaction $transaction): string
    {
        return \sprintf('<p><a href="%s">Wróć do sklepu</a></p>', self::e($transaction->returnUrl));
    }

    private static function page(int $status, string $title, string $content): Response
    {
        $html = \sprintf(
            '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>%1$s</title><style>%2$s</style></head><body><header><span class="mark" aria-hidden="true"></span>Symulator płatności</header><main><p class="about">%3$s</p><h1>%1$s</h1>%4$s</main></body></html>',
            self::e($title),
            self::CSS,
            self::ABOUT,
            $content,
        );

        return new Response($html, $status, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
