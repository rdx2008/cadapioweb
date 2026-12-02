<?php

namespace App\Services\Fiscal;

/**
 * Transport to the state SEFAZ web services. Every method returns the raw XML answer, or throws on transport failure.
 */
interface SefazGateway
{
    /**
     * Checks that the authorizer answers and that the certificate is accepted.
     */
    public function status(): string;

    /**
     * Signs the XML and adds the QR code when the document is an NFC-e.
     */
    public function sign(string $xml): string;

    /**
     * Sends one signed document and waits for the synchronous answer.
     */
    public function send(string $signedXml, string $batchId): string;

    public function consult(string $accessKey): string;

    public function cancel(string $accessKey, string $reason, string $protocol): string;

    /**
     * Joins the signed document and the authorization answer into the distributable XML.
     */
    public function authorize(string $signedXml, string $answer): string;
}
