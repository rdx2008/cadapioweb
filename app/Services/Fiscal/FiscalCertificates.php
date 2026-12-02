<?php

namespace App\Services\Fiscal;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use NFePHP\Common\Certificate;
use Throwable;

/**
 * Keeps each store's A1 certificate encrypted at rest and checks it before accepting it.
 */
class FiscalCertificates
{
    /**
     * Validates the uploaded file and replaces the store certificate.
     *
     * @return array{subject: string, cnpj: string, valid_until: string}
     */
    public function store(object $settings, string $content, string $password): array
    {
        $certificate = $this->read($content, $password);
        $cnpj = $this->cnpjOf($certificate);
        if ($certificate->isExpired()) {
            throw new FiscalException('Este certificado está vencido. Envie um certificado dentro da validade.');
        }
        if (strlen($cnpj) !== 14) {
            throw new FiscalException('O certificado não traz um CNPJ. Envie um certificado A1 de pessoa jurídica.');
        }
        if ($settings->cnpj && substr($cnpj, 0, 8) !== substr($settings->cnpj, 0, 8)) {
            throw new FiscalException('O CNPJ do certificado não pertence à mesma empresa do CNPJ cadastrado para a loja.');
        }
        $path = 'tenants/'.$settings->tenant_id.'/fiscal/certificates/store-'.$settings->store_id.'-'.bin2hex(random_bytes(8)).'.pfx.enc';
        Storage::disk('local')->put($path, Crypt::encrypt($content));
        $old = $settings->certificate_path;
        $subject = mb_substr((string) $certificate->getCompanyName(), 0, 200);
        $validUntil = $certificate->getValidTo()->format('Y-m-d H:i:s');
        DB::table('store_fiscal_settings')->where('id', $settings->id)->update(['certificate_path' => $path, 'certificate_password' => Crypt::encryptString($password), 'certificate_cnpj' => $cnpj, 'certificate_subject' => $subject, 'certificate_valid_until' => $validUntil, 'updated_at' => now()]);
        if ($old && $old !== $path) {
            Storage::disk('local')->delete($old);
        }

        return ['subject' => $subject, 'cnpj' => $cnpj, 'valid_until' => $validUntil];
    }

    /**
     * @return array{content: string, password: string}
     */
    public function load(object $settings): array
    {
        if (! $settings->certificate_path || ! $settings->certificate_password || ! Storage::disk('local')->exists($settings->certificate_path)) {
            throw new FiscalException('Envie o certificado digital A1 da loja antes de emitir.');
        }
        try {
            return ['content' => Crypt::decrypt(Storage::disk('local')->get($settings->certificate_path)), 'password' => Crypt::decryptString($settings->certificate_password)];
        } catch (DecryptException) {
            throw new FiscalException('Não foi possível abrir o certificado guardado. Envie o certificado novamente.');
        }
    }

    /**
     * ICP-Brasil certificates carry the CNPJ in a dedicated field and also after a colon in the common name.
     */
    private function cnpjOf(Certificate $certificate): string
    {
        $cnpj = FiscalCatalog::digits((string) $certificate->getCnpj());
        if (strlen($cnpj) === 14) {
            return $cnpj;
        }

        return preg_match('/:(\d{14})/', (string) $certificate->getCompanyName(), $match) === 1 ? $match[1] : '';
    }

    private function read(string $content, string $password): Certificate
    {
        try {
            return Certificate::readPfx($content, $password);
        } catch (Throwable) {
            throw new FiscalException('Não foi possível abrir o certificado. Confira a senha e se o arquivo é um certificado A1 (.pfx ou .p12).');
        }
    }
}
