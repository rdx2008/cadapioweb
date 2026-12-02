<?php

namespace App\Services\Fiscal;

use NFePHP\Common\Certificate;
use NFePHP\NFe\Complements;
use NFePHP\NFe\Tools;

class NfePhpGateway implements SefazGateway
{
    private ?Tools $tools = null;

    public function __construct(private object $settings, private string $pfxContent, private string $pfxPassword) {}

    private function tools(): Tools
    {
        if (! $this->tools) {
            $config = json_encode([
                'atualizacao' => now()->format('Y-m-d H:i:s'),
                'tpAmb' => FiscalCatalog::ENVIRONMENTS[$this->settings->environment] ?? 2,
                'razaosocial' => $this->settings->legal_name,
                'cnpj' => $this->settings->cnpj,
                'siglaUF' => $this->settings->state_code,
                'schemes' => config('fiscal.schema'),
                'versao' => '4.00',
                'CSC' => $this->settings->csc_plain ?? '',
                'CSCid' => $this->settings->csc_id,
            ], JSON_THROW_ON_ERROR);
            $this->tools = new Tools($config, Certificate::readPfx($this->pfxContent, $this->pfxPassword));
            $this->tools->model(65);
        }

        return $this->tools;
    }

    public function status(): string
    {
        return $this->tools()->sefazStatus($this->settings->state_code);
    }

    public function sign(string $xml): string
    {
        return $this->tools()->signNFe($xml);
    }

    public function send(string $signedXml, string $batchId): string
    {
        return $this->tools()->sefazEnviaLote([$signedXml], $batchId, 1);
    }

    public function consult(string $accessKey): string
    {
        return $this->tools()->sefazConsultaChave($accessKey);
    }

    public function cancel(string $accessKey, string $reason, string $protocol): string
    {
        return $this->tools()->sefazCancela($accessKey, $reason, $protocol);
    }

    public function authorize(string $signedXml, string $answer): string
    {
        return Complements::toAuthorize($signedXml, $answer);
    }
}
