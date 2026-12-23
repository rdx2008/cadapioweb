<?php

namespace App\Services\Fiscal;

use SimpleXMLElement;

/**
 * Reads the fields the system needs from a SEFAZ answer, ignoring the XML namespaces of each authorizer.
 */
class SefazAnswer
{
    /**
     * @param  array{code: string, message: string}  $envelope  status of the request itself
     * @param  array{code: string, message: string, protocol: string|null, key: string|null, received_at: string|null}|null  $protocol  status of the document, when the answer carries one
     */
    private function __construct(public array $envelope, public ?array $protocol) {}

    public static function parse(string $xml): self
    {
        $root = @simplexml_load_string($xml);
        if (! $root instanceof SimpleXMLElement) {
            throw new FiscalException('A SEFAZ respondeu com um documento ilegível.');
        }
        $first = fn (SimpleXMLElement $node, string $name): ?string => ($found = $node->xpath('.//*[local-name()="'.$name.'"]')) ? trim((string) $found[0]) : null;
        $nodes = $root->xpath('//*[local-name()="protNFe"]/*[local-name()="infProt"]');
        $protocol = null;
        if ($nodes) {
            $info = $nodes[0];
            $protocol = ['code' => (string) $first($info, 'cStat'), 'message' => (string) $first($info, 'xMotivo'), 'protocol' => $first($info, 'nProt') ?: null, 'key' => $first($info, 'chNFe') ?: null, 'received_at' => $first($info, 'dhRecbto') ?: null];
        }
        $envelopeNode = $root->xpath('/*/*[local-name()="cStat"]');
        $envelopeMessage = $root->xpath('/*/*[local-name()="xMotivo"]');
        $code = $envelopeNode ? trim((string) $envelopeNode[0]) : ($protocol['code'] ?? '');
        $message = $envelopeMessage ? trim((string) $envelopeMessage[0]) : ($protocol['message'] ?? '');
        if ($code === '' && $protocol === null) {
            $event = $root->xpath('//*[local-name()="infEvento"]');
            if ($event) {
                $code = (string) $first($event[0], 'cStat');
                $message = (string) $first($event[0], 'xMotivo');
            }
        }

        return new self(['code' => $code, 'message' => $message], $protocol);
    }

    /**
     * Status of the cancellation event, when the answer carries one.
     *
     * @return array{code: string, message: string, protocol: string|null}|null
     */
    public static function event(string $xml): ?array
    {
        $root = @simplexml_load_string($xml);
        $nodes = $root instanceof SimpleXMLElement ? $root->xpath('//*[local-name()="retEvento"]/*[local-name()="infEvento"]') : false;
        if (! $nodes) {
            return null;
        }
        $first = fn (string $name): ?string => ($found = $nodes[0]->xpath('./*[local-name()="'.$name.'"]')) ? trim((string) $found[0]) : null;

        return ['code' => (string) $first('cStat'), 'message' => (string) $first('xMotivo'), 'protocol' => $first('nProt') ?: null];
    }
}
