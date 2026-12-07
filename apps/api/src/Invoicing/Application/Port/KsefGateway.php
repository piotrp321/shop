<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

/**
 * KSeF as the module talks to it (docs/features/invoicing/spec.md, D9): a sending of a document and a check of its
 * state. The shop has only a local fake; the real protocol (session, encryption, tokens) is out of the scope.
 */
interface KsefGateway
{
    /**
     * Sends the XML FA(3) of a document of the seller; the reference of the sending.
     *
     * @throws \RuntimeException when KSeF does not take the document now; a retry may succeed
     */
    public function submit(string $sellerNip, string $xml): string;

    /**
     * @throws \RuntimeException when KSeF does not answer now or does not know the reference
     */
    public function status(string $reference): KsefAnswer;
}
