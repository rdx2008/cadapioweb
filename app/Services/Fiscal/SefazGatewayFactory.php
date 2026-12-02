<?php

namespace App\Services\Fiscal;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

class SefazGatewayFactory
{
    public function __construct(private FiscalCertificates $certificates) {}

    public function make(object $settings): SefazGateway
    {
        $credentials = $this->certificates->load($settings);
        try {
            $settings->csc_plain = $settings->csc ? Crypt::decryptString($settings->csc) : '';
        } catch (DecryptException) {
            throw new FiscalException('Não foi possível abrir o CSC guardado. Informe o CSC novamente.');
        }

        return new NfePhpGateway($settings, $credentials['content'], $credentials['password']);
    }
}
