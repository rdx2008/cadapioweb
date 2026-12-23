<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\BuildsFiscal;
use Tests\BuildsPlatform;
use Tests\TestCase;

class FiscalScreensTest extends TestCase
{
    use BuildsFiscal, BuildsPlatform, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
     * @return array<string, mixed>
     */
    private function form(array $override = []): array
    {
        return $override + ['settings_section' => 'fiscal', 'enabled' => 1, 'environment' => 'homologacao', 'emission_mode' => 'manual', 'legal_name' => 'Empresa Teste Ltda', 'trade_name' => 'Loja Teste', 'cnpj' => '11.222.333/0001-81', 'state_registration' => '110.042.490.114', 'tax_regime' => 1,
            'postcode' => '01001-000', 'street' => 'Rua da Loja', 'street_number' => '100', 'district' => 'Centro', 'city' => 'Sao Paulo', 'city_ibge_code' => '3550308', 'state_code' => 'sp', 'phone' => '(11) 99999-9999', 'csc_id' => '1', 'csc' => 'ABCDEF0123456789', 'series' => 1, 'next_number' => 1, 'next_number_original' => 1,
            'default_ncm' => '2106.90.90', 'default_cfop' => '5102', 'default_origin' => 0, 'default_icms_code' => '102', 'default_icms_rate' => '0,00', 'default_pis_cst' => '49', 'default_pis_rate' => '0,0000', 'default_cofins_cst' => '49', 'default_cofins_rate' => '0,0000', 'default_unit' => 'UN'];
    }

    public function test_owner_saves_normalized_fiscal_settings_and_the_csc_is_encrypted_and_never_shown(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->actingAs($this->owner($tenant));
        $this->get('/stores/'.$store.'/edit')->assertOk()->assertSee('Nota fiscal (NFC-e)')->assertSee('Nenhum certificado enviado');
        $this->post('/stores/'.$store.'/fiscal', $this->form())->assertRedirect(route('stores.edit', $store).'#fiscal')->assertSessionHasNoErrors();
        $settings = DB::table('store_fiscal_settings')->first();
        $this->assertSame('11222333000181', $settings->cnpj);
        $this->assertSame('110042490114', $settings->state_registration);
        $this->assertSame('01001000', $settings->postcode);
        $this->assertSame('SP', $settings->state_code);
        $this->assertSame('21069090', $settings->default_ncm);
        $this->assertSame('11999999999', $settings->phone);
        $this->assertNotSame('ABCDEF0123456789', $settings->csc);
        $this->assertSame('ABCDEF0123456789', Crypt::decryptString($settings->csc));
        $this->get('/stores/'.$store.'/edit')->assertOk()->assertDontSee('ABCDEF0123456789')->assertDontSee($settings->csc)->assertSee('CSC cadastrado');
        $this->post('/stores/'.$store.'/fiscal', $this->form(['csc' => '', 'trade_name' => 'Nova Loja']))->assertSessionHasNoErrors();
        $this->assertSame('ABCDEF0123456789', Crypt::decryptString(DB::table('store_fiscal_settings')->value('csc')));
        $this->assertSame('Nova Loja', DB::table('store_fiscal_settings')->value('trade_name'));
        $this->assertSame(1, DB::table('store_fiscal_settings')->count());
        $audit = DB::table('audit_events')->where('action', 'fiscal.settings')->latest('id')->value('details');
        $this->assertStringNotContainsString('ABCDEF', $audit);
    }

    public function test_invalid_codes_cnpj_and_regime_combinations_are_refused_with_clear_messages(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->actingAs($this->owner($tenant));
        $this->post('/stores/'.$store.'/fiscal', $this->form(['cnpj' => '11.222.333/0001-80']))->assertSessionHasErrors('cnpj');
        $this->post('/stores/'.$store.'/fiscal', $this->form(['default_icms_code' => '00']))->assertSessionHasErrors(['default_icms_code' => 'Para este regime tributário, o código de ICMS deve ser um destes: 102, 103, 300, 400, 500.']);
        $this->post('/stores/'.$store.'/fiscal', $this->form(['tax_regime' => 3, 'default_icms_code' => '102']))->assertSessionHasErrors('default_icms_code');
        $this->post('/stores/'.$store.'/fiscal', $this->form(['default_ncm' => '123']))->assertSessionHasErrors('default_ncm');
        $this->post('/stores/'.$store.'/fiscal', $this->form(['state_code' => 'XX']))->assertSessionHasErrors('state_code');
        $this->post('/stores/'.$store.'/fiscal', $this->form(['default_pis_cst' => '77']))->assertSessionHasErrors('default_pis_cst');
        $this->post('/stores/'.$store.'/fiscal', $this->form(['environment' => 'producao']))->assertSessionHasErrors('confirm_production');
        $this->assertSame(0, DB::table('store_fiscal_settings')->count());
        $this->post('/stores/'.$store.'/fiscal', $this->form(['environment' => 'producao', 'confirm_production' => 1]))->assertSessionHasNoErrors();
        $this->assertSame('producao', DB::table('store_fiscal_settings')->value('environment'));
        $this->post('/stores/'.$store.'/fiscal', $this->form(['environment' => 'homologacao', 'fiscal_environment' => 'homologacao', 'next_number' => 1]))->assertSessionHasNoErrors();
        $this->assertSame('homologacao', DB::table('store_fiscal_settings')->value('environment'));
        $this->get('/stores/'.$store.'/edit')->assertSee('name="fiscal_environment"', false)->assertSee('Teste (sem valor fiscal)');
    }

    public function test_numbering_cannot_reuse_numbers_and_follows_the_environment_and_series(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->actingAs($this->owner($tenant));
        $this->post('/stores/'.$store.'/fiscal', $this->form())->assertSessionHasNoErrors();
        $this->fiscalSettingsForNumbers($tenant, $store, 5);
        $this->post('/stores/'.$store.'/fiscal', $this->form(['next_number' => 3, 'next_number_original' => 6]))->assertSessionHasErrors('next_number');
        $this->post('/stores/'.$store.'/fiscal', $this->form(['environment' => 'producao', 'confirm_production' => 1, 'next_number' => 6, 'next_number_original' => 6]))->assertSessionHasNoErrors();
        $this->assertSame(1, (int) DB::table('store_fiscal_settings')->value('next_number'));
        $this->post('/stores/'.$store.'/fiscal', $this->form(['environment' => 'homologacao', 'next_number' => 6, 'next_number_original' => 1]))->assertSessionHasNoErrors();
        $this->assertSame(6, (int) DB::table('store_fiscal_settings')->value('next_number'));
    }

    private function fiscalSettingsForNumbers(int $tenant, int $store, int $last): void
    {
        $order = $this->fiscalOrder($tenant, $store);
        DB::table('store_fiscal_settings')->update(['next_number' => $last + 1]);
        DB::table('fiscal_documents')->insert(['tenant_id' => $tenant, 'store_id' => $store, 'order_id' => $order, 'request_key' => (string) Str::uuid(), 'environment' => 'homologacao', 'series' => 1, 'number' => $last, 'status' => 'authorized', 'total_cents' => 6000, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_certificate_upload_validates_password_expiry_and_company_and_replaces_the_old_file(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->actingAs($this->owner($tenant));
        $this->post('/stores/'.$store.'/fiscal', $this->form())->assertSessionHasNoErrors();
        $upload = fn (string $content, string $password) => $this->post('/stores/'.$store.'/fiscal/certificate', ['settings_section' => 'fiscal', 'certificate' => UploadedFile::fake()->createWithContent('certificado.pfx', $content), 'certificate_password' => $password]);
        $upload($this->fiscalPfx(), 'errada')->assertSessionHasErrors('certificate');
        $upload('nao e um certificado', 'senha123')->assertSessionHasErrors('certificate');
        $upload($this->fiscalPfx('99888777000166'), 'senha123')->assertSessionHasErrors(['certificate' => 'O CNPJ do certificado não pertence à mesma empresa do CNPJ cadastrado para a loja.']);
        $upload($this->fiscalPfx('11222333000181', 'senha123', 0), 'senha123')->assertSessionHasErrors('certificate');
        $this->assertNull(DB::table('store_fiscal_settings')->value('certificate_path'));
        $upload($this->fiscalPfx('11222333000999'), 'senha123')->assertSessionHasNoErrors();
        $first = DB::table('store_fiscal_settings')->value('certificate_path');
        Storage::disk('local')->assertExists($first);
        $this->assertStringNotContainsString('PRIVATE KEY', Storage::disk('local')->get($first));
        $this->assertSame($this->fiscalPfx('11222333000999'), Crypt::decrypt(Storage::disk('local')->get($first)));
        $upload($this->fiscalPfx(), 'senha123')->assertSessionHasNoErrors();
        $settings = DB::table('store_fiscal_settings')->first();
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($settings->certificate_path);
        $this->assertSame('11222333000181', $settings->certificate_cnpj);
        $this->assertNotSame('senha123', $settings->certificate_password);
        $this->get('/stores/'.$store.'/edit')->assertOk()->assertSee('Certificado cadastrado')->assertDontSee('senha123');
        $this->post('/stores/'.$store.'/fiscal', $this->form(['cnpj' => '99.888.777/0001-66']))->assertSessionHasErrors('cnpj');
    }

    public function test_connection_test_reports_success_and_failure_on_the_page(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->actingAs($this->owner($tenant));
        $this->post('/stores/'.$store.'/fiscal/status', [])->assertSessionHasErrors('status');
        $this->fiscalSettings($tenant, $store);
        $this->fakeSefaz()->respond('status', $this->statusAnswer())->respond('status', $this->statusAnswer('108', 'Servico Paralisado Momentaneamente'));
        $this->post('/stores/'.$store.'/fiscal/status')->assertRedirect()->assertSessionHas('success');
        $this->get('/stores/'.$store.'/edit')->assertSee('serviço em operação');
        $this->post('/stores/'.$store.'/fiscal/status')->assertSessionHasErrors('status');
    }

    public function test_product_profile_is_saved_validated_by_regime_and_removed_when_emptied(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->fiscalSettings($tenant, $store);
        $product = DB::table('products')->insertGetId(['tenant_id' => $tenant, 'store_id' => $store, 'name' => 'Suco', 'category' => 'Bebidas', 'price_cents' => 800]);
        $this->actingAs($this->owner($tenant));
        $this->get('/products/'.$product.'/fiscal')->assertOk()->assertSee('Dados fiscais')->assertSee('21069090');
        $this->get('/products/'.$product.'/edit')->assertSee('Dados fiscais');
        $this->post('/products/'.$product.'/fiscal', ['ncm' => '2202.10.00', 'icms_code' => '00'])->assertSessionHasErrors('icms_code');
        $this->post('/products/'.$product.'/fiscal', ['ncm' => '2202.10.00', 'cfop' => '5405', 'icms_code' => '500', 'pis_rate' => '0,65', 'pis_cst' => '01'])->assertRedirect()->assertSessionHasNoErrors();
        $profile = DB::table('product_fiscal_profiles')->first();
        $this->assertSame('22021000', $profile->ncm);
        $this->assertSame('5405', $profile->cfop);
        $this->assertEquals(0.65, $profile->pis_rate);
        $this->assertNull($profile->cofins_cst);
        $this->post('/products/'.$product.'/fiscal', ['ncm' => '', 'cfop' => ''])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('product_fiscal_profiles')->count());
    }

    public function test_order_page_emits_retries_consults_downloads_and_prints_the_authorized_note(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->fiscalSettings($tenant, $store);
        $order = $this->fiscalOrder($tenant, $store);
        $this->actingAs($this->owner($tenant));
        $this->fakeSefaz();
        $this->get('/orders/'.$order)->assertOk()->assertSee('Nota fiscal (NFC-e)')->assertSee('Emitir nota fiscal');
        $this->sefaz->respond('send', fn (string $signed) => $this->protocolAnswer($signed, '539', 'Rejeicao: CNPJ do emitente invalido'));
        $this->post('/orders/'.$order.'/fiscal', ['consumer_document' => '123', 'consumer_name' => 'Ana'])->assertSessionHasErrors('fiscal');
        $this->assertSame(0, DB::table('fiscal_documents')->count());
        $this->post('/orders/'.$order.'/fiscal', ['consumer_document' => '529.982.247-25'])->assertRedirect();
        $document = DB::table('fiscal_documents')->first();
        $this->assertSame('rejected', $document->status);
        $this->get('/fiscal/documents/'.$document->id)->assertOk()->assertSee('Rejeitada')->assertSee('539')->assertSee('Corrigir e reenviar')->assertDontSee('Cancelar nota');
        $this->get('/orders/'.$order)->assertSee('Rejeitada')->assertSee('Ver nota e histórico');
        $this->sefaz->respond('send', fn (string $signed) => $this->protocolAnswer($signed));
        $this->post('/fiscal/documents/'.$document->id.'/retry')->assertRedirect()->assertSessionHas('success');
        $this->assertSame('authorized', DB::table('fiscal_documents')->first()->status);
        $this->get('/fiscal/documents/'.$document->id)->assertOk()->assertSee('Autorizada')->assertSee('Imprimir DANFCE')->assertSee('Baixar XML')->assertSee('Cancelar nota')->assertSee('Ambiente de homologação');
        $xml = $this->get('/fiscal/documents/'.$document->id.'/xml')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('<nfeProc', $xml->streamedContent());
        $pdf = $this->get('/fiscal/documents/'.$document->id.'/danfce')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $signed = Storage::disk('local')->get($document->xml_path);
        $this->sefaz->respond('consult', $this->protocolAnswer($signed, '100', 'Autorizado o uso da NF-e', 'retConsSitNFe'));
        $this->post('/fiscal/documents/'.$document->id.'/consult')->assertRedirect()->assertSessionHas('success');
        $this->post('/fiscal/documents/'.$document->id.'/cancel', ['reason' => 'curto', 'confirmation' => 1])->assertSessionHasErrors('reason');
        $this->post('/fiscal/documents/'.$document->id.'/cancel', ['reason' => 'Cliente desistiu da compra'])->assertSessionHasErrors('confirmation');
        $this->sefaz->respond('cancel', $this->eventAnswer());
        $this->post('/fiscal/documents/'.$document->id.'/cancel', ['reason' => 'Cliente desistiu da compra', 'confirmation' => 1])->assertRedirect()->assertSessionHas('success');
        $this->assertSame('cancelled', DB::table('fiscal_documents')->first()->status);
        $this->get('/fiscal/documents')->assertOk()->assertSee('Cancelada')->assertSee('Nota 1');
        $this->get('/orders/'.$order)->assertSee('Emitir nota fiscal');
    }

    public function test_notes_list_filters_by_store_and_status(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $second = $this->store($tenant, 'segunda');
        $this->fiscalSettings($tenant, $store);
        $this->fiscalSettings($tenant, $second, ['certificate_path' => null]);
        $this->fakeSefaz();
        $this->actingAs($this->owner($tenant));
        $this->sefaz->respond('send', fn (string $signed) => $this->protocolAnswer($signed));
        $order = $this->fiscalOrder($tenant, $store);
        $this->post('/orders/'.$order.'/fiscal')->assertRedirect();
        $this->get('/fiscal/documents?status=authorized')->assertOk()->assertSee('Nota 1');
        $this->get('/fiscal/documents?status=rejected')->assertOk()->assertDontSee('Nota 1')->assertSee('Nenhuma nota encontrada');
        $this->get('/fiscal/documents?store_id='.$second)->assertOk()->assertDontSee('Nota 1');
        $this->get('/fiscal/documents?status=invalido')->assertSessionHasErrors('status');
    }

    public function test_other_tenants_and_non_owners_cannot_reach_fiscal_data_or_actions(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->fiscalSettings($tenant, $store);
        $this->fakeSefaz()->respond('send', fn (string $signed) => $this->protocolAnswer($signed));
        $order = $this->fiscalOrder($tenant, $store);
        $this->actingAs($this->owner($tenant))->post('/orders/'.$order.'/fiscal')->assertRedirect();
        $document = DB::table('fiscal_documents')->first();
        $otherTenant = $this->tenant('other');
        $this->store($otherTenant, 'other');
        $this->actingAs($this->owner($otherTenant));
        foreach (['get' => ['/fiscal/documents/'.$document->id, '/fiscal/documents/'.$document->id.'/xml', '/fiscal/documents/'.$document->id.'/danfce'], 'post' => ['/orders/'.$order.'/fiscal', '/fiscal/documents/'.$document->id.'/consult', '/fiscal/documents/'.$document->id.'/retry', '/fiscal/documents/'.$document->id.'/cancel', '/stores/'.$store.'/fiscal', '/stores/'.$store.'/fiscal/status', '/products/1/fiscal']] as $method => $urls) {
            foreach ($urls as $url) {
                $this->{$method}($url, $method === 'post' ? ['reason' => 'Motivo qualquer de teste', 'confirmation' => 1] : [])->assertNotFound();
            }
        }
        $this->get('/fiscal/documents')->assertOk()->assertDontSee('Nota 1');
        $this->actingAs(User::factory()->create(['tenant_id' => $tenant, 'role' => 'staff']))->get('/fiscal/documents')->assertForbidden();
        $this->post('/stores/'.$store.'/fiscal', $this->form())->assertForbidden();
        $this->post('/stores/'.$store.'/fiscal/certificate')->assertForbidden();
        $this->assertSame('authorized', DB::table('fiscal_documents')->first()->status);
    }

    public function test_cancelled_order_with_authorized_note_warns_the_operator(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->fiscalSettings($tenant, $store);
        $this->fakeSefaz()->respond('send', fn (string $signed) => $this->protocolAnswer($signed));
        $order = $this->fiscalOrder($tenant, $store);
        $this->actingAs($this->owner($tenant))->post('/orders/'.$order.'/fiscal')->assertRedirect();
        DB::table('orders')->where('id', $order)->update(['status' => 'cancelled']);
        $this->get('/orders/'.$order)->assertOk()->assertSee('a nota fiscal continua autorizada');
    }

    public function test_fiscal_section_is_hidden_from_orders_of_stores_without_fiscal_enabled(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $order = $this->fiscalOrder($tenant, $store);
        $this->actingAs($this->owner($tenant))->get('/orders/'.$order)->assertOk()->assertDontSee('Nota fiscal (NFC-e)');
    }
}
