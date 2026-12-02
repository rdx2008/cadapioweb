<?php

namespace App\Services\Fiscal;

use App\Support\Audit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Life cycle of an NFC-e: queue, sign and send, query, retry and cancel.
 * Documents are never sent twice: a document that may have reached the SEFAZ is queried by access key before any resend.
 */
class FiscalDocuments
{
    private const AUTHORIZED_CODES = ['100', '150'];

    private const DENIED_CODES = ['110', '301', '302', '303'];

    public function __construct(private NfceBuilder $builder, private SefazGatewayFactory $gateways) {}

    /**
     * Problems that stop an NFC-e from being issued, in plain language. Empty when the store is ready.
     *
     * @return array<int, string>
     */
    public function readiness(?object $settings): array
    {
        if (! $settings || ! $settings->enabled) {
            return ['A emissão fiscal está desligada para esta loja.'];
        }
        $problems = [];
        $required = ['legal_name' => 'razão social', 'state_registration' => 'inscrição estadual', 'street' => 'rua', 'street_number' => 'número do endereço', 'district' => 'bairro', 'city' => 'cidade', 'csc_id' => 'ID do CSC', 'csc' => 'CSC'];
        foreach ($required as $field => $label) {
            if (trim((string) $settings->{$field}) === '') {
                $problems[] = 'Informe '.$label.' nos dados fiscais da loja.';
            }
        }
        if (! FiscalCatalog::validCnpj((string) $settings->cnpj)) {
            $problems[] = 'Informe um CNPJ válido nos dados fiscais da loja.';
        }
        if (! in_array($settings->state_code, FiscalCatalog::STATES, true)) {
            $problems[] = 'Informe a UF da loja.';
        }
        if (! preg_match('/^\d{7}$/', (string) $settings->city_ibge_code)) {
            $problems[] = 'Informe o código IBGE do município com 7 dígitos.';
        }
        if (! preg_match('/^\d{8}$/', (string) $settings->postcode)) {
            $problems[] = 'Informe o CEP com 8 dígitos.';
        }
        if (! $settings->certificate_path) {
            $problems[] = 'Envie o certificado digital A1 da loja.';
        } elseif (! $settings->certificate_valid_until || now()->gte($settings->certificate_valid_until)) {
            $problems[] = 'O certificado digital da loja está vencido. Envie um novo certificado.';
        }

        return $problems;
    }

    public function settingsFor(int $storeId): ?object
    {
        return DB::table('store_fiscal_settings')->where('store_id', $storeId)->first();
    }

    /**
     * Creates the document for an order and reserves its number. Repeating the call returns the existing document.
     */
    public function enqueue(int $tenantId, int $orderId, ?int $userId, ?string $consumerDocument = null, ?string $consumerName = null): object
    {
        $consumerDocument = $consumerDocument !== null && $consumerDocument !== '' ? FiscalCatalog::digits($consumerDocument) : null;
        if ($consumerDocument !== null && ! (strlen($consumerDocument) === 11 ? FiscalCatalog::validCpf($consumerDocument) : FiscalCatalog::validCnpj($consumerDocument))) {
            throw new FiscalException('O CPF ou CNPJ informado para a nota é inválido.');
        }

        return DB::transaction(function () use ($tenantId, $orderId, $userId, $consumerDocument, $consumerName): object {
            $order = DB::table('orders')->where('tenant_id', $tenantId)->where('id', $orderId)->lockForUpdate()->firstOrFail();
            $settings = DB::table('store_fiscal_settings')->where('store_id', $order->store_id)->lockForUpdate()->first();
            $existing = DB::table('fiscal_documents')->where('order_id', $order->id)->whereNotIn('status', ['cancelled', 'denied'])->first();
            if ($existing) {
                return $existing;
            }
            $problems = $this->readiness($settings);
            if ($problems !== []) {
                throw new FiscalException($problems[0]);
            }
            if ($order->status === 'cancelled') {
                throw new FiscalException('Pedido cancelado não recebe nota fiscal.');
            }
            if ($order->payment_status !== 'paid' && $order->status !== 'completed') {
                throw new FiscalException('Confirme o pagamento do pedido antes de emitir a nota.');
            }
            if ((int) $order->total_cents <= 0) {
                throw new FiscalException('Pedido sem valor não recebe nota fiscal.');
            }
            $number = (int) $settings->next_number;
            DB::table('store_fiscal_settings')->where('id', $settings->id)->update(['next_number' => $number + 1, 'updated_at' => now()]);
            $id = DB::table('fiscal_documents')->insertGetId(['tenant_id' => $tenantId, 'store_id' => $order->store_id, 'order_id' => $order->id, 'request_key' => (string) Str::uuid(), 'model' => '65', 'environment' => $settings->environment, 'series' => $settings->series, 'number' => $number, 'status' => 'pending', 'consumer_document' => $consumerDocument, 'consumer_name' => $consumerName !== null && trim($consumerName) !== '' ? mb_substr(trim($consumerName), 0, 120) : null, 'total_cents' => $order->total_cents, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            $this->event($id, 'queued', null, 'Nota na fila para envio à SEFAZ.');
            Audit::record('fiscal.queued', ['document_id' => $id, 'order_id' => $order->id, 'number' => $number], $tenantId);

            return DB::table('fiscal_documents')->find($id);
        });
    }

    /**
     * Sends or queries one document. Safe to call repeatedly and from several workers.
     */
    public function process(int $documentId): void
    {
        Cache::lock('fiscal:document:'.$documentId, 120)->get(function () use ($documentId): void {
            $document = DB::table('fiscal_documents')->find($documentId);
            if (! $document || ! in_array($document->status, ['pending', 'processing'], true)) {
                return;
            }
            try {
                $settings = $this->settingsFor($document->store_id);
                abort_unless($settings, 404);
                $gateway = $this->gateways->make($settings);
                $document->status === 'pending' ? $this->submit($document, $settings, $gateway) : $this->resolve($document, $gateway);
            } catch (FiscalException $e) {
                $current = DB::table('fiscal_documents')->find($documentId);
                $current->status === 'pending' ? $this->reject($current, null, $e->getMessage()) : $this->wait($current, $e->getMessage());
            } catch (Throwable $e) {
                report($e);
                $this->wait(DB::table('fiscal_documents')->find($documentId), 'Sem resposta da SEFAZ no momento. O sistema tentará novamente.');
            }
        });
    }

    /**
     * Runs one cycle: queues paid orders of stores set to automatic emission, then works the due documents.
     */
    public function run(): int
    {
        $this->queueAutomatic();
        $due = DB::table('fiscal_documents')->where(fn ($query) => $query->where('status', 'pending')->orWhere(fn ($waiting) => $waiting->where('status', 'processing')->whereNotNull('next_attempt_at')->where('next_attempt_at', '<=', now())))->orderBy('id')->limit(20)->pluck('id');
        foreach ($due as $id) {
            $this->process($id);
        }

        return $due->count();
    }

    private function queueAutomatic(): void
    {
        $stores = DB::table('store_fiscal_settings')->where('enabled', true)->where('emission_mode', 'automatic')->whereNotNull('automatic_since')->get();
        foreach ($stores as $settings) {
            $orders = DB::table('orders')->where('store_id', $settings->store_id)->where('created_at', '>=', $settings->automatic_since)->where('payment_status', 'paid')->where('status', '!=', 'cancelled')->where('total_cents', '>', 0)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('fiscal_documents')->whereColumn('fiscal_documents.order_id', 'orders.id'))->orderBy('id')->limit(30)->get(['id', 'tenant_id']);
            foreach ($orders as $order) {
                try {
                    $this->enqueue($order->tenant_id, $order->id, null);
                } catch (FiscalException) {
                    break;
                }
            }
        }
    }

    /**
     * Rejected documents keep their number: after fixing the data the same document is sent again.
     */
    public function retry(int $tenantId, int $documentId, ?int $userId): void
    {
        DB::transaction(function () use ($tenantId, $documentId): void {
            $document = DB::table('fiscal_documents')->where('tenant_id', $tenantId)->where('id', $documentId)->lockForUpdate()->firstOrFail();
            if ($document->status !== 'rejected') {
                throw new FiscalException('Somente notas rejeitadas podem ser reenviadas.');
            }
            DB::table('fiscal_documents')->where('id', $documentId)->update(['status' => 'pending', 'attempts' => 0, 'status_code' => null, 'status_message' => null, 'next_attempt_at' => null, 'updated_at' => now()]);
            $this->event($documentId, 'retry', null, 'Nova tentativa solicitada.');
            Audit::record('fiscal.retry', ['document_id' => $documentId], $tenantId);
        });
        $this->process($documentId);
    }

    /**
     * Asks the SEFAZ for the current situation of the document and updates it.
     */
    public function consult(int $tenantId, int $documentId): void
    {
        $document = DB::table('fiscal_documents')->where('tenant_id', $tenantId)->where('id', $documentId)->firstOrFail();
        if ($document->status === 'pending') {
            $this->process($documentId);

            return;
        }
        if (! $document->access_key) {
            throw new FiscalException('Esta nota ainda não foi enviada à SEFAZ.');
        }
        $lock = Cache::lock('fiscal:document:'.$documentId, 120);
        if (! $lock->get()) {
            throw new FiscalException('Esta nota está sendo processada. Aguarde alguns segundos.');
        }
        try {
            $settings = $this->settingsFor($document->store_id);
            abort_unless($settings, 404);
            $this->resolve($document, $this->gateways->make($settings));
        } catch (FiscalException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw new FiscalException('A SEFAZ não respondeu. Tente consultar novamente em instantes.');
        } finally {
            $lock->release();
        }
    }

    public function cancel(int $tenantId, int $documentId, string $reason, ?int $userId): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 15 || mb_strlen($reason) > 255) {
            throw new FiscalException('Informe o motivo do cancelamento com 15 a 255 caracteres.');
        }
        $lock = Cache::lock('fiscal:document:'.$documentId, 120);
        if (! $lock->get()) {
            throw new FiscalException('Esta nota está sendo processada. Aguarde alguns segundos.');
        }
        try {
            $document = DB::table('fiscal_documents')->where('tenant_id', $tenantId)->where('id', $documentId)->firstOrFail();
            if ($document->status !== 'authorized' || ! $document->protocol || ! $document->access_key) {
                throw new FiscalException('Somente notas autorizadas podem ser canceladas.');
            }
            $settings = $this->settingsFor($document->store_id);
            abort_unless($settings, 404);
            try {
                $answer = $this->gateways->make($settings)->cancel($document->access_key, $reason, $document->protocol);
            } catch (FiscalException $e) {
                throw $e;
            } catch (Throwable $e) {
                report($e);
                throw new FiscalException('A SEFAZ não respondeu ao cancelamento. A nota continua autorizada; tente novamente.');
            }
            $event = SefazAnswer::event($answer);
            if (! $event || ! in_array($event['code'], ['135', '155'], true)) {
                $detail = $event ? $event['code'].' - '.$event['message'] : SefazAnswer::parse($answer)->envelope['message'];
                $this->event($documentId, 'cancel_refused', $event['code'] ?? null, $detail);
                throw new FiscalException('A SEFAZ não aceitou o cancelamento: '.$detail);
            }
            $path = $this->store($document, 'cancelamento', $answer);
            DB::table('fiscal_documents')->where('id', $documentId)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason, 'cancel_protocol' => $event['protocol'], 'cancel_xml_path' => $path, 'status_code' => $event['code'], 'status_message' => $event['message'], 'updated_at' => now()]);
            $this->event($documentId, 'cancelled', $event['code'], $event['message']);
            Audit::record('fiscal.cancelled', ['document_id' => $documentId, 'order_id' => $document->order_id], $tenantId);
        } finally {
            $lock->release();
        }
    }

    /**
     * Checks that the authorizer answers and accepts the certificate, and records the result on the store settings.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(object $settings): array
    {
        try {
            $answer = SefazAnswer::parse($this->gateways->make($settings)->status());
            $ok = $answer->envelope['code'] === '107';
            $message = $answer->envelope['code'].' - '.$answer->envelope['message'];
        } catch (FiscalException $e) {
            [$ok, $message] = [false, $e->getMessage()];
        } catch (Throwable $e) {
            report($e);
            [$ok, $message] = [false, 'Não foi possível falar com a SEFAZ. Confira a UF, o certificado e a conexão do servidor.'];
        }
        DB::table('store_fiscal_settings')->where('id', $settings->id)->update(['last_status_check_at' => now(), 'last_status_ok' => $ok, 'last_status_message' => mb_substr($message, 0, 300), 'updated_at' => now()]);

        return ['ok' => $ok, 'message' => $message];
    }

    private function submit(object $document, object $settings, SefazGateway $gateway): void
    {
        $order = DB::table('orders')->where('id', $document->order_id)->first();
        $items = DB::table('order_items')->where('order_id', $document->order_id)->orderBy('id')->get();
        $profiles = DB::table('product_fiscal_profiles')->whereIn('product_id', $items->pluck('product_id')->filter()->unique()->all() ?: [0])->get()->keyBy('product_id');
        $built = $this->builder->build($settings, $order, $items, $profiles, $document);
        try {
            $signed = $gateway->sign($built['xml']);
        } catch (Throwable $e) {
            report($e);
            throw new FiscalException('O documento não passou na validação do layout da NFC-e: '.Str::limit($e->getMessage(), 300));
        }
        $path = $this->store($document, $built['access_key'], $signed);
        DB::table('fiscal_documents')->where('id', $document->id)->update(['status' => 'processing', 'access_key' => $built['access_key'], 'xml_path' => $path, 'issued_at' => now(), 'status_code' => null, 'status_message' => 'Enviada à SEFAZ.', 'next_attempt_at' => now()->addSeconds(config('fiscal.retry_seconds')), 'updated_at' => now()]);
        $this->event($document->id, 'sent', null, 'Documento assinado e enviado à SEFAZ.');
        $document = DB::table('fiscal_documents')->find($document->id);
        $this->transmit($document, $gateway, $signed);
    }

    private function resolve(object $document, SefazGateway $gateway): void
    {
        $raw = $gateway->consult($document->access_key);
        $answer = SefazAnswer::parse($raw);
        if ($answer->protocol === null && $answer->envelope['code'] === '217') {
            $signed = $document->xml_path && Storage::disk('local')->exists($document->xml_path) ? Storage::disk('local')->get($document->xml_path) : null;
            if (! $signed) {
                throw new FiscalException('O XML assinado desta nota não está mais disponível. Cancele esta tentativa com o contador antes de reemitir.');
            }
            $this->transmit(DB::table('fiscal_documents')->find($document->id), $gateway, $signed);

            return;
        }
        if ($answer->envelope['code'] === '101' || ($answer->protocol && $answer->protocol['code'] === '101')) {
            DB::table('fiscal_documents')->where('id', $document->id)->update(['status' => 'cancelled', 'cancelled_at' => $document->cancelled_at ?? now(), 'status_code' => '101', 'status_message' => $answer->envelope['message'], 'updated_at' => now()]);
            $this->event($document->id, 'cancelled', '101', $answer->envelope['message']);

            return;
        }
        $signed = $document->xml_path && Storage::disk('local')->exists($document->xml_path) ? Storage::disk('local')->get($document->xml_path) : '';
        $this->apply($document, $gateway, $signed, $answer, $raw);
    }

    private function transmit(object $document, SefazGateway $gateway, string $signed): void
    {
        $raw = $gateway->send($signed, (string) $document->id);
        $this->apply($document, $gateway, $signed, SefazAnswer::parse($raw), $raw);
    }

    private function apply(object $document, SefazGateway $gateway, string $signed, SefazAnswer $answer, string $raw): void
    {
        $protocol = $answer->protocol;
        $code = $protocol['code'] ?? $answer->envelope['code'];
        if ($protocol && in_array($code, self::AUTHORIZED_CODES, true)) {
            $this->authorize($document, $gateway, $signed, $protocol, $raw);
        } elseif ($protocol && in_array($code, self::DENIED_CODES, true)) {
            DB::table('fiscal_documents')->where('id', $document->id)->update(['status' => 'denied', 'status_code' => $code, 'status_message' => mb_substr($protocol['message'], 0, 500), 'protocol' => $protocol['protocol'], 'next_attempt_at' => null, 'updated_at' => now()]);
            $this->event($document->id, 'denied', $code, $protocol['message']);
        } elseif ($code === '204' && ! $protocol) {
            $this->event($document->id, 'duplicate', $code, $answer->envelope['message']);
            $this->wait($document, 'A SEFAZ informou que esta nota já existe. Consulte a situação para confirmar a autorização.', false);
        } elseif (in_array($code, ['103', '105'], true)) {
            $this->wait($document, 'A SEFAZ ainda está processando a nota.', false);
        } else {
            $message = $protocol['message'] ?? $answer->envelope['message'];
            $this->reject($document, $code, $message);
        }
    }

    /**
     * @param  array{code: string, message: string, protocol: string|null, key: string|null, received_at: string|null}  $protocol
     */
    private function authorize(object $document, SefazGateway $gateway, string $signed, array $protocol, string $raw): void
    {
        $distributable = null;
        try {
            $distributable = $signed !== '' ? $gateway->authorize($signed, $raw) : null;
        } catch (Throwable $e) {
            report($e);
        }
        $path = $distributable ? $this->store($document, $document->access_key.'-autorizada', $distributable) : null;
        DB::table('fiscal_documents')->where('id', $document->id)->update(['status' => 'authorized', 'protocol' => $protocol['protocol'], 'status_code' => $protocol['code'], 'status_message' => mb_substr($protocol['message'], 0, 500), 'authorized_xml_path' => $path ?? $document->authorized_xml_path, 'authorized_at' => $document->authorized_at ?? now(), 'next_attempt_at' => null, 'updated_at' => now()]);
        $this->event($document->id, 'authorized', $protocol['code'], $protocol['message']);
        if ($document->status !== 'authorized') {
            Audit::record('fiscal.authorized', ['document_id' => $document->id, 'order_id' => $document->order_id, 'number' => $document->number], $document->tenant_id);
        }
    }

    private function reject(object $document, ?string $code, string $message): void
    {
        DB::table('fiscal_documents')->where('id', $document->id)->update(['status' => 'rejected', 'status_code' => $code, 'status_message' => mb_substr($message, 0, 500), 'next_attempt_at' => null, 'updated_at' => now()]);
        $this->event($document->id, 'rejected', $code, $message);
    }

    /**
     * Keeps the document in the queue and schedules the next query, giving up on automatic tries after the limit.
     */
    private function wait(object $document, string $message, bool $countAttempt = true): void
    {
        $attempts = $document->attempts + ($countAttempt ? 1 : 0);
        $giveUp = $attempts >= config('fiscal.max_attempts');
        DB::table('fiscal_documents')->where('id', $document->id)->update(['status' => 'processing', 'attempts' => $attempts, 'status_message' => $giveUp ? 'Sem resposta da SEFAZ após várias tentativas. Use Consultar situação.' : $message, 'next_attempt_at' => $giveUp ? null : now()->addSeconds(config('fiscal.retry_seconds') * min($attempts + 1, 10)), 'updated_at' => now()]);
        $this->event($document->id, 'waiting', null, $message);
    }

    private function store(object $document, string $name, string $xml): string
    {
        $path = 'tenants/'.$document->tenant_id.'/fiscal/'.$document->store_id.'/'.now()->format('Y-m').'/'.$name.'.xml';
        Storage::disk('local')->put($path, $xml);

        return $path;
    }

    private function event(int $documentId, string $kind, ?string $code, ?string $message): void
    {
        DB::table('fiscal_document_events')->insert(['fiscal_document_id' => $documentId, 'kind' => $kind, 'code' => $code, 'message' => $message !== null ? mb_substr($message, 0, 500) : null, 'created_at' => now()]);
    }
}
