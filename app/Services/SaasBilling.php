<?php

namespace App\Services;

use App\Support\Audit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class SaasBilling
{
    public function configured(): bool
    {
        return in_array($this->environment(), ['sandbox', 'production'], true)
            && filled(config('services.saas_asaas.key'))
            && strlen((string) config('services.saas_asaas.webhook_token')) >= 32;
    }

    public function environment(): string
    {
        return (string) config('services.saas_asaas.environment');
    }

    public static function agreement(int $subscriptionId): ?object
    {
        return DB::table('saas_billing_agreements')->where('subscription_id', $subscriptionId)
            ->whereIn('status', ['pending', 'active'])->latest('id')->first();
    }

    public static function requireManual(int $subscriptionId): void
    {
        abort_if(self::agreement($subscriptionId), 409, 'Encerre a cobrança automática antes de alterar esta assinatura.');
    }

    public function checkout(int $tenantId): string
    {
        abort_unless($this->configured(), 503, 'Cobrança automática indisponível.');

        return DB::transaction(function () use ($tenantId): string {
            $subscription = $this->lockSubscription($tenantId);
            abort_if($subscription->status === 'suspended' || (int) $subscription->price_cents <= 0, 409);
            $agreement = self::agreement($subscription->id);
            if ($agreement) {
                abort_unless($agreement->status === 'pending' && $agreement->environment === $this->environment()
                    && now()->lt(Carbon::parse($agreement->expires_at)), 409, 'Confira a situação da cobrança automática.');
                $checkoutId = $agreement->checkout_id;
            } else {
                abort_if(now()->lt(Carbon::parse($subscription->period_ends_at)), 409, 'A adesão fica disponível ao final do período atual.');
                $return = rtrim((string) config('app.url'), '/').route('saas.mine', absolute: false);
                abort_if($this->environment() === 'production' && ! str_starts_with($return, 'https://'), 503,
                    'Configure a URL pública HTTPS do CadapioWeb antes de habilitar a cobrança em produção.');
                $result = $this->request('POST', 'checkouts', [
                    'billingTypes' => ['CREDIT_CARD'],
                    'chargeTypes' => ['RECURRENT'],
                    'minutesToExpire' => 30,
                    'callback' => ['successUrl' => $return, 'cancelUrl' => $return, 'expiredUrl' => $return],
                    'items' => [['name' => 'Mensalidade CadapioWeb', 'description' => 'Assinatura mensal da plataforma',
                        'quantity' => 1, 'value' => $subscription->price_cents / 100]],
                    'subscription' => ['cycle' => 'MONTHLY', 'nextDueDate' => now('America/Sao_Paulo')->toDateString()],
                ]);
                $checkoutId = $result['id'] ?? null;
                abort_unless($this->validId($checkoutId), 502, 'O Asaas não retornou o identificador do checkout.');
                DB::table('saas_billing_agreements')->insert(['subscription_id' => $subscription->id,
                    'environment' => $this->environment(), 'checkout_id' => $checkoutId, 'status' => 'pending',
                    'expires_at' => now()->addMinutes(30), 'created_at' => now(), 'updated_at' => now()]);
                Audit::record('saas.billing_checkout_created', ['checkout_id' => $checkoutId], $tenantId);
            }
            $host = $this->environment() === 'sandbox' ? 'sandbox.asaas.com' : 'asaas.com';

            return 'https://'.$host.'/checkoutSession/show?id='.rawurlencode($checkoutId);
        });
    }

    public function cancel(int $tenantId): void
    {
        DB::transaction(function () use ($tenantId): void {
            $subscription = $this->lockSubscription($tenantId, false);
            $agreement = self::agreement($subscription->id);
            abort_unless($agreement && $this->configured() && $agreement->environment === $this->environment(), 409,
                'A cobrança deve ser encerrada no ambiente em que foi criada.');
            if ($agreement->remote_subscription_id) {
                $this->request('DELETE', 'subscriptions/'.$agreement->remote_subscription_id);
            } else {
                $this->request('POST', 'checkouts/'.$agreement->checkout_id.'/cancel');
            }
            $this->updateAgreement($agreement->id, ['status' => 'closed']);
            Audit::record('saas.billing_cancelled', [], $tenantId);
        });
    }

    public function webhook(string $event, array $payload): void
    {
        $lookup = DB::table('saas_billing_agreements')->where('environment', $this->environment());
        if (in_array($event, ['CHECKOUT_PAID', 'CHECKOUT_EXPIRED', 'CHECKOUT_CANCELED'], true)) {
            $id = data_get($payload, 'checkout.id');
            if (! $this->validId($id) || ! ($agreement = $lookup->where('checkout_id', $id)->first())) {
                return;
            }
            if ($event === 'CHECKOUT_PAID') {
                if ($agreement->status !== 'pending') {
                    return;
                }
                $payments = $this->request('GET', 'payments', ['checkoutSession' => $id, 'limit' => 10]);
                abort_if(empty($payments['data']), 503, 'O pagamento ainda não está disponível para conciliação.');
                foreach ($payments['data'] as $payment) {
                    $this->applyPayment($agreement, $payment + ['checkoutSession' => $id]);
                }
            } else {
                DB::table('saas_billing_agreements')->where('id', $agreement->id)->where('status', 'pending')
                    ->update(['status' => 'closed', 'updated_at' => now()]);
            }

            return;
        }
        if ($event === 'SUBSCRIPTION_CREATED') {
            $remoteId = data_get($payload, 'subscription.id');
            $checkout = data_get($payload, 'subscription.checkoutSession');
            if ($this->validId($remoteId) && $this->validId($checkout)) {
                $agreement = $lookup->where('checkout_id', $checkout)->where('status', 'pending')->first();
                if ($agreement) {
                    $remote = $this->request('GET', 'subscriptions/'.$remoteId);
                    if (($remote['checkoutSession'] ?? null) === $checkout) {
                        DB::table('saas_billing_agreements')->where('id', $agreement->id)->where('status', 'pending')
                            ->whereNull('remote_subscription_id')->update(['remote_subscription_id' => $remoteId, 'updated_at' => now()]);
                    }
                }
            }

            return;
        }
        if ($event === 'SUBSCRIPTION_DELETED') {
            $remoteId = data_get($payload, 'subscription.id');
            if ($this->validId($remoteId)) {
                $lookup->where('remote_subscription_id', $remoteId)->update(['status' => 'closed', 'updated_at' => now()]);
            }

            return;
        }
        if (! in_array($event, ['PAYMENT_CONFIRMED', 'PAYMENT_RECEIVED', 'PAYMENT_REFUNDED', 'PAYMENT_CHARGEBACK_REQUESTED'], true)) {
            return;
        }
        $paymentId = data_get($payload, 'payment.id');
        if (! $this->validId($paymentId)) {
            return;
        }
        $hint = data_get($payload, 'payment.subscription');
        $checkout = data_get($payload, 'payment.checkoutSession');
        $agreement = $this->validId($hint) ? (clone $lookup)->where('remote_subscription_id', $hint)->first() : null;
        if (! $agreement && $this->validId($checkout)) {
            $agreement = $lookup->where('checkout_id', $checkout)->first();
        }
        if ($agreement) {
            $this->applyPayment($agreement, $this->request('GET', 'payments/'.$paymentId));
        }
    }

    private function applyPayment(object $agreement, array $payment): void
    {
        $paymentId = $payment['id'] ?? null;
        $remoteId = $payment['subscription'] ?? null;
        if (! $this->validId($paymentId) || ! $this->validId($remoteId)) {
            return;
        }
        $tenantId = (int) DB::table('saas_subscriptions')->where('id', $agreement->subscription_id)->value('tenant_id');
        DB::transaction(function () use ($agreement, $payment, $paymentId, $remoteId, $tenantId): void {
            $subscription = $this->lockSubscription($tenantId, false);
            $agreement = DB::table('saas_billing_agreements')->where('id', $agreement->id)->lockForUpdate()->firstOrFail();
            if ($agreement->remote_subscription_id
                ? $agreement->remote_subscription_id !== $remoteId
                : ($payment['checkoutSession'] ?? null) !== $agreement->checkout_id) {
                return;
            }
            $key = $agreement->environment.':'.$paymentId;
            $status = $payment['status'] ?? null;
            if (in_array($status, ['REFUNDED', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL'], true)) {
                $changed = DB::table('saas_payments')->where('provider_payment_key', $key)->whereNull('refunded_at')->update(['refunded_at' => now(), 'updated_at' => now()]);
                if ($changed) {
                    Audit::record('saas.billing_payment_reversed', ['payment_id' => $paymentId], $tenantId);
                }

                return;
            }
            if ($agreement->status === 'closed' || ! in_array($status, ['CONFIRMED', 'RECEIVED'], true) || ($payment['billingType'] ?? null) !== 'CREDIT_CARD'
                || ! is_numeric($payment['value'] ?? null) || (int) round($payment['value'] * 100) !== (int) $subscription->price_cents
                || DB::table('saas_payments')->where('provider_payment_key', $key)->exists()) {
                return;
            }
            $dueDate = $payment['originalDueDate'] ?? $payment['dueDate'] ?? null;
            if (! is_string($dueDate) || ! Carbon::canBeCreatedFromFormat($dueDate, 'Y-m-d')) {
                return;
            }
            $start = Carbon::parse($dueDate, 'America/Sao_Paulo')->startOfDay()->utc();
            $end = $start->copy()->timezone('America/Sao_Paulo')->addMonthNoOverflow()->utc();
            $paidDate = $payment['paymentDate'] ?? $payment['clientPaymentDate'] ?? null;
            $paidAt = is_string($paidDate) && Carbon::canBeCreatedFromFormat($paidDate, 'Y-m-d')
                ? Carbon::parse($paidDate, 'America/Sao_Paulo')->utc() : now();
            DB::table('saas_payments')->insert(['subscription_id' => $subscription->id, 'tenant_id' => $tenantId,
                'request_key' => (string) Str::uuid(), 'provider_payment_key' => $key,
                'amount_cents' => $subscription->price_cents, 'method' => 'asaas_card', 'reference' => $paymentId,
                'period_starts_at' => $start, 'period_ends_at' => $end, 'paid_at' => $paidAt, 'created_at' => now(), 'updated_at' => now()]);
            $this->updateAgreement($agreement->id, ['remote_subscription_id' => $remoteId, 'status' => 'active']);
            if ($subscription->status !== 'suspended' && $end->gt(Carbon::parse($subscription->period_ends_at))) {
                $graceDays = (int) DB::table('saas_plans')->where('id', $subscription->plan_id)->value('grace_days');
                DB::table('saas_subscriptions')->where('id', $subscription->id)->update(['status' => 'active',
                    'period_ends_at' => $end, 'grace_ends_at' => $end->copy()->addDays($graceDays), 'updated_at' => now()]);
            }
            Audit::record('saas.billing_payment_confirmed', ['payment_id' => $paymentId], $tenantId);
        });
    }

    private function lockSubscription(int $tenantId, bool $requireActiveTenant = true): object
    {
        $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
        abort_if($requireActiveTenant && ($tenant->deleted_at || $tenant->status !== 'active'), 403);

        return DB::table('saas_subscriptions')->where('tenant_id', $tenantId)->lockForUpdate()->firstOrFail();
    }

    private function updateAgreement(int $id, array $values): void
    {
        DB::table('saas_billing_agreements')->where('id', $id)->update($values + ['updated_at' => now()]);
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $id) === 1;
    }

    private function request(string $method, string $path, array $data = []): array
    {
        $host = $this->environment() === 'sandbox' ? 'api-sandbox.asaas.com' : 'api.asaas.com';
        try {
            $response = Http::acceptJson()->withHeaders(['access_token' => config('services.saas_asaas.key'), 'User-Agent' => 'CadapioWeb/1.0'])
                ->withoutRedirecting()->connectTimeout(4)->timeout(10)
                ->send($method, 'https://'.$host.'/v3/'.$path, $method === 'GET' ? ['query' => $data] : ['json' => (object) $data]);
        } catch (ConnectionException) {
            abort(503, 'O Asaas está indisponível. Consulte a situação antes de tentar novamente.');
        }
        abort_unless($response->successful() && is_array($response->json()), 502, 'O Asaas não confirmou a operação.');

        return $response->json();
    }
}
