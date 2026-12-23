<?php

namespace Tests;

use App\Services\Fiscal\FiscalCertificates;
use App\Services\Fiscal\FiscalDocuments;
use App\Services\Fiscal\SefazGateway;
use App\Services\Fiscal\SefazGatewayFactory;
use DOMDocument;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait BuildsFiscal
{
    protected FakeSefazGateway $sefaz;

    /** @var array<string, string> */
    private static array $pfxCache = [];

    /**
     * Generating an RSA key is slow, so each certificate variant is created once per test run.
     */
    protected function fiscalPfx(string $cnpj = '11222333000181', string $password = 'senha123', int $days = 365): string
    {
        return self::$pfxCache[$cnpj.'|'.$password.'|'.$days] ??= $this->generatePfx($cnpj, $password, $days);
    }

    private function generatePfx(string $cnpj, string $password, int $days): string
    {
        $configFile = tempnam(sys_get_temp_dir(), 'ssl');
        file_put_contents($configFile, "[req]\ndistinguished_name = req_dn\n[req_dn]\n");
        $config = ['config' => $configFile, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $key = openssl_pkey_new($config);
        $csr = openssl_csr_new(['countryName' => 'BR', 'organizationName' => 'ICP-Brasil', 'commonName' => 'EMPRESA TESTE LTDA:'.$cnpj], $key, $config);
        $certificate = openssl_csr_sign($csr, null, $key, $days, $config);
        openssl_pkcs12_export($certificate, $pfx, $key, $password);
        @unlink($configFile);

        return $pfx;
    }

    /**
     * Store fiscal settings ready to issue in homologation, with a stored certificate and CSC.
     *
     * @param  array<string, mixed>  $override
     */
    protected function fiscalSettings(int $tenant, int $store, array $override = []): object
    {
        $id = DB::table('store_fiscal_settings')->insertGetId($override + [
            'tenant_id' => $tenant, 'store_id' => $store, 'enabled' => true, 'environment' => 'homologacao', 'legal_name' => 'Empresa Teste Ltda', 'trade_name' => 'Loja Teste', 'cnpj' => '11222333000181', 'state_registration' => '110042490114', 'tax_regime' => 1,
            'street' => 'Rua da Loja', 'street_number' => '100', 'district' => 'Centro', 'city' => 'Sao Paulo', 'city_ibge_code' => '3550308', 'state_code' => 'SP', 'postcode' => '01001000', 'phone' => '11999999999',
            'csc_id' => '1', 'csc' => Crypt::encryptString('0123456789ABCDEF0123456789ABCDEF'), 'series' => 1, 'next_number' => 1, 'emission_mode' => 'manual',
            'default_ncm' => '21069090', 'default_cfop' => '5102', 'default_origin' => 0, 'default_icms_code' => '102', 'default_icms_rate' => 0, 'default_pis_cst' => '49', 'default_pis_rate' => 0, 'default_cofins_cst' => '49', 'default_cofins_rate' => 0, 'default_unit' => 'UN',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $settings = DB::table('store_fiscal_settings')->find($id);
        if (! array_key_exists('certificate_path', $override)) {
            app(FiscalCertificates::class)->store($settings, $this->fiscalPfx(), 'senha123');
            $settings = DB::table('store_fiscal_settings')->find($id);
        }

        return $settings;
    }

    /**
     * Paid order with two product lines. Totals follow the order columns, so discount and fee can be changed by the caller.
     *
     * @param  array<string, mixed>  $override
     */
    protected function fiscalOrder(int $tenant, int $store, array $override = []): int
    {
        $first = DB::table('products')->insertGetId(['tenant_id' => $tenant, 'store_id' => $store, 'name' => 'Pizza Calabresa', 'category' => 'Pizzas', 'price_cents' => 4000]);
        $second = DB::table('products')->insertGetId(['tenant_id' => $tenant, 'store_id' => $store, 'name' => 'Refrigerante 2L', 'category' => 'Bebidas', 'price_cents' => 1000]);
        $order = DB::table('orders')->insertGetId($override + ['tenant_id' => $tenant, 'store_id' => $store, 'public_id' => Str::uuid(), 'idempotency_key' => Str::uuid(), 'customer_name' => 'Cliente', 'phone' => '11999999999', 'address' => 'Rua do Cliente, 200', 'mode' => 'delivery', 'status' => 'completed', 'payment_method' => 'pix', 'payment_status' => 'paid', 'subtotal_cents' => 6000, 'fee_cents' => 0, 'total_cents' => 6000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_items')->insert([['order_id' => $order, 'product_id' => $first, 'name' => 'Pizza Calabresa', 'quantity' => 1, 'unit_cents' => 4000], ['order_id' => $order, 'product_id' => $second, 'name' => 'Refrigerante 2L', 'quantity' => 2, 'unit_cents' => 1000]]);

        return $order;
    }

    protected function fakeSefaz(): FakeSefazGateway
    {
        $factory = new class(app(FiscalCertificates::class)) extends SefazGatewayFactory
        {
            public ?FakeSefazGateway $gateway = null;

            public function make(object $settings): SefazGateway
            {
                $credentials = app(FiscalCertificates::class)->load($settings);
                $settings->csc_plain = $settings->csc ? Crypt::decryptString($settings->csc) : '';

                return $this->gateway ??= new FakeSefazGateway($settings, $credentials['content'], $credentials['password']);
            }
        };
        $this->app->instance(SefazGatewayFactory::class, $factory);
        $this->app->forgetInstance(FiscalDocuments::class);
        $settings = DB::table('store_fiscal_settings')->first();
        $this->sefaz = $factory->make($settings);

        return $this->sefaz;
    }

    /**
     * @return array{key: string, digest: string}
     */
    protected function signedIdentity(string $signedXml): array
    {
        $dom = new DOMDocument;
        $dom->loadXML($signedXml);

        return ['key' => substr($dom->getElementsByTagName('infNFe')->item(0)->getAttribute('Id'), 3), 'digest' => $dom->getElementsByTagName('DigestValue')->item(0)->nodeValue];
    }

    protected function protocolAnswer(string $signedXml, string $code = '100', string $message = 'Autorizado o uso da NF-e', string $root = 'retEnviNFe', string $protocol = '135260000000001'): string
    {
        ['key' => $key, 'digest' => $digest] = $this->signedIdentity($signedXml);
        $envelope = $root === 'retEnviNFe' ? '<cStat>104</cStat><xMotivo>Lote processado</xMotivo>' : '<cStat>'.$code.'</cStat><xMotivo>'.$message.'</xMotivo>';

        return '<?xml version="1.0" encoding="UTF-8"?><'.$root.' xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>2</tpAmb><verAplic>SVRS</verAplic>'.$envelope.'<cUF>35</cUF><dhRecbto>2026-12-01T10:00:00-03:00</dhRecbto><protNFe versao="4.00"><infProt><tpAmb>2</tpAmb><verAplic>SVRS</verAplic><chNFe>'.$key.'</chNFe><dhRecbto>2026-12-01T10:00:00-03:00</dhRecbto><nProt>'.$protocol.'</nProt><digVal>'.$digest.'</digVal><cStat>'.$code.'</cStat><xMotivo>'.$message.'</xMotivo></infProt></protNFe></'.$root.'>';
    }

    protected function notFoundAnswer(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><retConsSitNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>2</tpAmb><verAplic>SVRS</verAplic><cStat>217</cStat><xMotivo>Rejeicao: NF-e nao consta na base de dados da SEFAZ</xMotivo><cUF>35</cUF></retConsSitNFe>';
    }

    protected function statusAnswer(string $code = '107', string $message = 'Servico em Operacao'): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><retConsStatServ xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>2</tpAmb><verAplic>SVRS</verAplic><cStat>'.$code.'</cStat><xMotivo>'.$message.'</xMotivo><cUF>35</cUF></retConsStatServ>';
    }

    protected function eventAnswer(string $code = '135', string $message = 'Evento registrado e vinculado a NF-e', string $protocol = '135260000000099'): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><retEnvEvento xmlns="http://www.portalfiscal.inf.br/nfe" versao="1.00"><idLote>1</idLote><tpAmb>2</tpAmb><verAplic>SVRS</verAplic><cStat>128</cStat><xMotivo>Lote de Evento Processado</xMotivo><retEvento versao="1.00"><infEvento><tpAmb>2</tpAmb><cStat>'.$code.'</cStat><xMotivo>'.$message.'</xMotivo><nProt>'.$protocol.'</nProt></infEvento></retEvento></retEnvEvento>';
    }
}
