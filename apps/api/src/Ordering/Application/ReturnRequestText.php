<?php

declare(strict_types=1);

namespace App\Ordering\Application;

use App\Ordering\Application\View\OrderView;
use App\Ordering\Application\View\ReturnRequestView;
use App\Ordering\Domain\ReturnRequestKind;

/**
 * The subjects and the plain texts of the emails of a return or complaint request, in Polish
 * (docs/features/post-sale/spec.md, D9): its receipt with the pieces requested, and its rejection with the reason. Its
 * acceptance sends the email of the return it registered (ReturnReceivedText).
 */
final readonly class ReturnRequestText
{
    public function receivedSubject(ReturnRequestView $request): string
    {
        return 'Otrzymaliśmy zgłoszenie '.$request->number;
    }

    public function receivedBody(OrderView $order, ReturnRequestView $request): string
    {
        $lines = [
            'Dzień dobry '.$order->fullName.',',
            '',
            'Otrzymaliśmy zgłoszenie '.$request->number.' ('.ReturnRequestKind::from($request->kind)->label().') do zamówienia '.$order->number.':',
        ];
        foreach ($order->lines as $line) {
            $pieces = $request->quantities[$line->variantId] ?? 0;
            if ($pieces > 0) {
                $lines[] = '- '.('' === $line->variantLabel ? $line->productName : $line->productName.', '.$line->variantLabel).' × '.$pieces;
            }
        }
        $lines[] = '';
        $lines[] = 'Odpowiemy po sprawdzeniu.';

        return implode("\n", $lines)."\n";
    }

    public function rejectedSubject(ReturnRequestView $request): string
    {
        return 'Zgłoszenie '.$request->number.' zostało odrzucone';
    }

    public function rejectedBody(OrderView $order, ReturnRequestView $request): string
    {
        return implode("\n", [
            'Dzień dobry '.$order->fullName.',',
            '',
            'Zgłoszenie '.$request->number.' ('.ReturnRequestKind::from($request->kind)->label().') do zamówienia '.$order->number.' zostało odrzucone.',
            'Powód: '.$request->rejectionReason,
        ])."\n";
    }
}
