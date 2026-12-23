<?php

namespace Tests\Feature;

use App\Services\Fiscal\FiscalDocuments;
use App\Services\Fiscal\FiscalException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\BuildsFiscal;
use Tests\BuildsPlatform;
use Tests\TestCase;

class FiscalEmissionTest extends TestCase
{
    use BuildsFiscal, BuildsPlatform, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
     * @return array{tenant: int, store: int, order: int}
     */
    private function fixture(array $settings = [], array $order = []): array
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->fiscalSettings($tenant, $store, $settings);
        $this->fakeSefaz();

        return ['tenant' => $tenant, 'store' => $store, 'order' => $this->fiscalOrder($tenant, $store, $order)];
    }

    private function authorize(): callable
    {
        return fn (string $signed) => $this->protocolAnswer($signed);
    }

    public function test_paid_order_is_built_signed_validated_and_authorized_with_a_distributable_xml(): void
    {
        $f = $this->fixture();
        $this->sefaz->respond('send', $this->authorize());
        $service = app(FiscalDocuments::class);
        $document = $service->enqueue($f['tenant'], $f['order'], null);
        $this->assertSame('pending', $document->status);
        $this->assertSame(1, $document->number);
        $service->process($document->id);
        $document = DB::table('fiscal_documents')->find($document->id);
        $this->assertSame('authorized', $document->status);
        $this->assertSame('135260000000001', $document->protocol);
        $this->assertSame(44, strlen($document->access_key));
        $this->assertSame('homologacao', $document->environment);
        $this->assertSame(6000, (int) $document->total_cents);
        Storage::disk('local')->assertExists($document->xml_path);
        Storage::disk('local')->assertExists($document->authorized_xml_path);
        $signed = Storage::disk('local')->get($document->xml_path);
        $this->assertStringContainsString('<qrCode>', $signed);
        $this->assertStringContainsString('<vNF>60.00</vNF>', $signed);
        $this->assertStringContainsString('<CSOSN>102</CSOSN>', $signed);
        $this->assertStringContainsString('<tPag>17</tPag>', $signed);
        $this->assertStringContainsString('<mod>65</mod>', $signed);
        $this->assertStringContainsString('<NCM>21069090</NCM>', Storage::disk('local')->get($document->xml_path));
        $this->assertStringContainsString('<nfeProc', Storage::disk('local')->get($document->authorized_xml_path));
        $this->assertSame(2, (int) DB::table('store_fiscal_settings')->value('next_number'));
        $this->assertSame(['queued', 'sent', 'authorized'], DB::table('fiscal_document_events')->orderBy('id')->pluck('kind')->all());
        $this->assertDatabaseHas('audit_events', ['action' => 'fiscal.authorized']);
        $this->assertSame(1, $this->sefaz->count('send'));
    }

    public function test_discount_and_delivery_fee_are_distributed_so_lines_add_up_to_the_order_total(): void
    {
        $f = $this->fixture([], ['discount_cents' => 700, 'fee_cents' => 500, 'subtotal_cents' => 6000, 'total_cents' => 5800]);
        $this->sefaz->respond('send', $this->authorize());
        $service = app(FiscalDocuments::class);
        $service->process($service->enqueue($f['tenant'], $f['order'], null)->id);
        $document = DB::table('fiscal_documents')->first();
        $this->assertSame('authorized', $document->status);
        $xml = Storage::disk('local')->get($document->xml_path);
        $this->assertStringContainsString('<vNF>58.00</vNF>', $xml);
        $this->assertStringContainsString('<vDesc>7.00</vDesc>', $xml);
    }

    public function test_cash_change_normal_regime_rates_consumer_and_product_override_are_written_to_the_xml(): void
    {
        $f = $this->fixture(['tax_regime' => 3, 'default_icms_code' => '00', 'default_icms_rate' => 18, 'default_pis_cst' => '01', 'default_pis_rate' => 0.65, 'default_cofins_cst' => '01', 'default_cofins_rate' => 3], ['payment_method' => 'cash', 'change_for_cents' => 10000]);
        $drink = (int) DB::table('order_items')->where('name', 'Refrigerante 2L')->value('product_id');
        DB::table('product_fiscal_profiles')->insert(['tenant_id' => $f['tenant'], 'product_id' => $drink, 'ncm' => '22021000', 'cfop' => '5405', 'icms_code' => '60', 'created_at' => now(), 'updated_at' => now()]);
        $this->sefaz->respond('send', $this->authorize());
        $service = app(FiscalDocuments::class);
        $document = $service->enqueue($f['tenant'], $f['order'], null, '529.982.247-25', 'Maria Cliente');
        $service->process($document->id);
        $document = DB::table('fiscal_documents')->first();
        $this->assertSame('authorized', $document->status);
        $xml = Storage::disk('local')->get($document->xml_path);
        $this->assertStringContainsString('<CPF>52998224725</CPF>', $xml);
        $this->assertStringContainsString('<vTroco>40.00</vTroco>', $xml);
        $this->assertStringContainsString('<tPag>01</tPag>', $xml);
        $this->assertStringContainsString('<vPag>100.00</vPag>', $xml);
        $this->assertStringContainsString('<NCM>22021000</NCM>', $xml);
        $this->assertStringContainsString('<CFOP>5405</CFOP>', $xml);
        $this->assertStringContainsString('<CST>60</CST>', $xml);
        $this->assertStringContainsString('<pICMS>18.0000</pICMS>', $xml);
        $this->assertStringContainsString('<vICMS>7.20</vICMS>', $xml);
        $this->assertStringContainsString('<pPIS>0.6500</pPIS>', $xml);
        $this->assertStringContainsString('<pCOFINS>3.0000</pCOFINS>', $xml);
    }

    public function test_rejection_keeps_the_number_and_a_corrected_retry_sends_the_same_document_again(): void
    {
        $f = $this->fixture();
        $this->sefaz->respond('send', fn (string $signed) => $this->protocolAnswer($signed, '539', 'Rejeicao: Duplicidade de NF-e com diferenca na Chave de Acesso'));
        $service = app(FiscalDocuments::class);
        $document = $service->enqueue($f['tenant'], $f['order'], null);
        $service->process($document->id);
        $rejected = DB::table('fiscal_documents')->find($document->id);
        $this->assertSame('rejected', $rejected->status);
        $this->assertSame('539', $rejected->status_code);
        $this->assertStringContainsString('Duplicidade', $rejected->status_message);
        $service->process($document->id);
        $this->assertSame(1, $this->sefaz->count('send'));
        $this->sefaz->respond('send', $this->authorize());
        $service->retry($f['tenant'], $document->id, null);
        $retried = DB::table('fiscal_documents')->find($document->id);
        $this->assertSame('authorized', $retried->status);
        $this->assertSame($rejected->number, $retried->number);
        $this->assertSame(2, (int) DB::table('store_fiscal_settings')->value('next_number'));
        $this->assertSame(1, DB::table('fiscal_documents')->count());
        $this->expectException(FiscalException::class);
        $service->retry($f['tenant'], $document->id, null);
    }

    public function test_incomplete_product_data_rejects_locally_without_contacting_the_sefaz(): void
    {
        $f = $this->fixture(['default_ncm' => null]);
        $service = app(FiscalDocuments::class);
        $document = $service->enqueue($f['tenant'], $f['order'], null);
        $service->process($document->id);
        $document = DB::table('fiscal_documents')->find($document->id);
        $this->assertSame('rejected', $document->status);
        $this->assertStringContainsString('NCM', $document->status_message);
        $this->assertSame(0, $this->sefaz->count('send'));
        $this->assertNull($document->access_key);
    }

    public function test_network_failure_is_recovered_by_querying_the_access_key_before_any_resend(): void
    {
        $f = $this->fixture();
        $this->sefaz->respond('send', new RuntimeException('timeout'));
        $service = app(FiscalDocuments::class);
        $document = $service->enqueue($f['tenant'], $f['order'], null);
        $service->process($document->id);
        $waiting = DB::table('fiscal_documents')->find($document->id);
        $this->assertSame('processing', $waiting->status);
        $this->assertSame(1, (int) $waiting->attempts);
        $this->assertNotNull($waiting->access_key);
        $this->assertNotNull($waiting->next_attempt_at);
        $this->assertSame(0, $service->run());
        $this->travel(2)->minutes();
        $signed = Storage::disk('local')->get($waiting->xml_path);
        $this->sefaz->respond('consult', $this->protocolAnswer($signed, '100', 'Autorizado o uso da NF-e', 'retConsSitNFe'));
        $this->assertSame(1, $service->run());
        $this->assertSame('authorized', DB::table('fiscal_documents')->find($document->id)->status);
        $this->assertSame(1, $this->sefaz->count('send'));
        $this->assertSame(1, $this->sefaz->count('consult'));
    }

    public function test_document_missing_at_the_sefaz_after_a_failure_is_resent_with_the_same_signed_xml(): void
    {
        $f = $this->fixture();
        $this->sefaz->respond('send', new RuntimeException('timeout'));
        $service = app(FiscalDocuments::class);
        $document = $service->enqueue($f['tenant'], $f['order'], null);
        $service->process($document->id);
        $signed = Storage::disk('local')->get(DB::table('fiscal_documents')->find($document->id)->xml_path);
        $this->travel(2)->minutes();
        $this->sefaz->respond('consult', $this->notFoundAnswer())->respond('send', $this->authorize());
        $service->run();
        $this->assertSame('authorized', DB::table('fiscal_documents')->find($document->id)->status);
        $this->assertSame($signed, $this->sefaz->calls[array_key_last($this->sefaz->calls)][1]);
        $this->assertSame(2, $this->sefaz->count('send'));
    }

    public function test_repeated_failures_stop_automatic_tries_and_manual_consult_still_works(): void
    {
        $f = $this->fixture();
        config(['fiscal.max_attempts' => 2]);
        $service = app(FiscalDocuments::class);
        $document = $service->enqueue($f['tenant'], $f['order'], null);
        $this->sefaz->respond('send', new RuntimeException('timeout'))->respond('consult', new RuntimeException('timeout'));
        $service->process($document->id);
        $this->travel(2)->minutes();
        $service->run();
        $stopped = DB::table('fiscal_documents')->find($document->id);
        $this->assertSame('processing', $stopped->status);
        $this->assertNull($stopped->next_attempt_at);
        $this->assertStringContainsString('Consultar situação', $stopped->status_message);
        $this->assertSame(0, $service->run());
        $signed = Storage::disk('local')->get($stopped->xml_path);
        $this->sefaz->respond('consult', $this->protocolAnswer($signed, '100', 'Autorizado o uso da NF-e', 'retConsSitNFe'));
        $service->consult($f['tenant'], $document->id);
        $this->assertSame('authorized', DB::table('fiscal_documents')->find($document->id)->status);
    }

    public function test_denied_use_is_final_and_allows_a_new_document_for_the_order(): void
    {
        $f = $this->fixture();
        $this->sefaz->respond('send', fn (string $signed) => $this->protocolAnswer($signed, '110', 'Uso Denegado'));
        $service = app(FiscalDocuments::class);
        $first = $service->enqueue($f['tenant'], $f['order'], null);
        $service->process($first->id);
        $this->assertSame('denied', DB::table('fiscal_documents')->find($first->id)->status);
        $this->sefaz->respond('send', $this->authorize());
        $second = $service->enqueue($f['tenant'], $f['order'], null);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2, $second->number);
        $service->process($second->id);
        $this->assertSame('authorized', DB::table('fiscal_documents')->find($second->id)->status);
    }

    public function test_cancellation_needs_a_reason_and_the_sefaz_acceptance(): void
    {
        $f = $this->fixture();
        $this->sefaz->respond('send', $this->authorize());
        $service = app(FiscalDocuments::class);
        $document = $service->enqueue($f['tenant'], $f['order'], null);
        $service->process($document->id);
        try {
            $service->cancel($f['tenant'], $document->id, 'curto', null);
            $this->fail('Motivo curto deveria ser recusado.');
        } catch (FiscalException $e) {
            $this->assertStringContainsString('15 a 255', $e->getMessage());
        }
        $this->sefaz->respond('cancel', $this->eventAnswer('501', 'Rejeicao: Prazo de Cancelamento superior ao previsto na Legislacao'));
        try {
            $service->cancel($f['tenant'], $document->id, 'Cliente desistiu da compra', null);
            $this->fail('Recusa da SEFAZ deveria ser exibida.');
        } catch (FiscalException $e) {
            $this->assertStringContainsString('501', $e->getMessage());
        }
        $this->assertSame('authorized', DB::table('fiscal_documents')->find($document->id)->status);
        $this->sefaz->respond('cancel', $this->eventAnswer());
        $service->cancel($f['tenant'], $document->id, 'Cliente desistiu da compra', null);
        $cancelled = DB::table('fiscal_documents')->find($document->id);
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('135260000000099', $cancelled->cancel_protocol);
        $this->assertSame('Cliente desistiu da compra', $cancelled->cancel_reason);
        $this->assertNotNull($cancelled->cancel_xml_path);
        $this->expectException(FiscalException::class);
        $service->cancel($f['tenant'], $document->id, 'Cliente desistiu da compra', null);
    }

    public function test_one_active_document_per_order_and_guards_for_unpaid_cancelled_and_disabled_stores(): void
    {
        $f = $this->fixture();
        $service = app(FiscalDocuments::class);
        $first = $service->enqueue($f['tenant'], $f['order'], null);
        $this->assertSame($first->id, $service->enqueue($f['tenant'], $f['order'], null)->id);
        $this->assertSame(1, DB::table('fiscal_documents')->count());
        $this->assertSame(2, (int) DB::table('store_fiscal_settings')->value('next_number'));
        $unpaid = $this->fiscalOrder($f['tenant'], $f['store'], ['payment_status' => 'pending', 'status' => 'accepted']);
        $cancelled = $this->fiscalOrder($f['tenant'], $f['store'], ['status' => 'cancelled']);
        foreach ([[$unpaid, 'pagamento'], [$cancelled, 'cancelado']] as [$order, $text]) {
            try {
                $service->enqueue($f['tenant'], $order, null);
                $this->fail('Pedido deveria ser recusado.');
            } catch (FiscalException $e) {
                $this->assertStringContainsString($text, $e->getMessage());
            }
        }
        $this->assertSame(1, DB::table('fiscal_documents')->count());
        DB::table('store_fiscal_settings')->update(['enabled' => false]);
        $other = $this->fiscalOrder($f['tenant'], $f['store']);
        $this->expectException(FiscalException::class);
        $service->enqueue($f['tenant'], $other, null);
    }

    public function test_readiness_lists_what_is_missing_and_blocks_enqueue(): void
    {
        $f = $this->fixture();
        $service = app(FiscalDocuments::class);
        DB::table('store_fiscal_settings')->update(['cnpj' => '11222333000180', 'csc' => null, 'certificate_valid_until' => now()->subDay()]);
        $problems = $service->readiness(DB::table('store_fiscal_settings')->first());
        $this->assertContains('Informe um CNPJ válido nos dados fiscais da loja.', $problems);
        $this->assertContains('Informe CSC nos dados fiscais da loja.', $problems);
        $this->assertContains('O certificado digital da loja está vencido. Envie um novo certificado.', $problems);
        $this->expectException(FiscalException::class);
        $service->enqueue($f['tenant'], $f['order'], null, 'abc');
    }

    public function test_invalid_consumer_document_is_refused_before_a_number_is_reserved(): void
    {
        $f = $this->fixture();
        try {
            app(FiscalDocuments::class)->enqueue($f['tenant'], $f['order'], null, '111.111.111-11');
            $this->fail('CPF inválido deveria ser recusado.');
        } catch (FiscalException $e) {
            $this->assertStringContainsString('CPF ou CNPJ', $e->getMessage());
        }
        $this->assertSame(1, (int) DB::table('store_fiscal_settings')->value('next_number'));
    }

    public function test_automatic_stores_queue_only_paid_orders_created_after_activation_and_work_them(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->fiscalOrder($tenant, $store, ['created_at' => now()->subDay()]);
        $this->fiscalSettings($tenant, $store, ['emission_mode' => 'automatic', 'automatic_since' => now()->subHour()]);
        $this->fakeSefaz();
        $eligible = $this->fiscalOrder($tenant, $store);
        $this->fiscalOrder($tenant, $store, ['payment_status' => 'pending', 'status' => 'accepted']);
        $this->fiscalOrder($tenant, $store, ['status' => 'cancelled']);
        $manualTenant = $this->tenant('manual');
        $manualStore = $this->store($manualTenant, 'manual');
        $this->fiscalSettings($manualTenant, $manualStore);
        $this->fiscalOrder($manualTenant, $manualStore);
        $this->sefaz->respond('send', $this->authorize());
        $this->assertSame(1, app(FiscalDocuments::class)->run());
        $this->assertSame(1, DB::table('fiscal_documents')->count());
        $document = DB::table('fiscal_documents')->first();
        $this->assertSame($eligible, $document->order_id);
        $this->assertSame('authorized', $document->status);
        $this->assertNull($document->created_by);
        $this->assertSame(0, app(FiscalDocuments::class)->run());
        $this->assertSame(1, DB::table('fiscal_documents')->count());
    }

    public function test_connection_test_records_the_result_on_the_store_settings(): void
    {
        $this->fixture();
        $this->sefaz->respond('status', $this->statusAnswer())->respond('status', $this->statusAnswer('108', 'Servico Paralisado Momentaneamente'));
        $service = app(FiscalDocuments::class);
        $this->assertTrue($service->testConnection(DB::table('store_fiscal_settings')->first())['ok']);
        $this->assertSame(1, (int) DB::table('store_fiscal_settings')->value('last_status_ok'));
        $this->assertFalse($service->testConnection(DB::table('store_fiscal_settings')->first())['ok']);
        $this->assertStringContainsString('108', DB::table('store_fiscal_settings')->value('last_status_message'));
    }
}
