<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaasSubscriptions
{
    public const FEATURES = [
        'analytics' => 'BI e relatórios de vendas',
        'customers' => 'Gestão de clientes e avaliações',
        'whatsapp_inbox' => 'Atendimento pelo WhatsApp',
    ];

    public static function featureForPath(string $path): ?string
    {
        $section = explode('/', ltrim($path, '/'), 2)[0];

        return match ($section) {
            'bi' => 'analytics',
            'customers', 'feedback' => 'customers',
            'whatsapp-inbox' => 'whatsapp_inbox',
            default => null,
        };
    }

    public function features(int $tenantId): array
    {
        $features = DB::table('saas_subscriptions as s')->join('saas_plans as p', 'p.id', '=', 's.plan_id')
            ->where('s.tenant_id', $tenantId)->value('p.features');

        return $this->planFeatures($features);
    }

    public function planFeatures(?string $features): array
    {
        $defaults = array_fill_keys(array_keys(self::FEATURES), true);

        return $features === null ? $defaults : array_replace($defaults, json_decode($features, true, 512, JSON_THROW_ON_ERROR));
    }

    public function state(?object $subscription): string
    {
        if (! $subscription) {
            return 'unassigned';
        }
        if ($subscription->status === 'suspended') {
            return 'suspended';
        }
        $now = now();
        if ($now->lt(Carbon::parse($subscription->period_ends_at))) {
            return $subscription->status;
        }
        if ($subscription->status === 'active' && $now->lt(Carbon::parse($subscription->grace_ends_at))) {
            return 'grace';
        }

        return 'expired';
    }

    public function allowsAccess(int $tenantId): bool
    {
        $subscription = DB::table('saas_subscriptions')->where('tenant_id', $tenantId)->first();

        return in_array($this->state($subscription), ['unassigned', 'trial', 'active', 'grace'], true);
    }

    public function summary(int $tenantId): array
    {
        $subscription = DB::table('saas_subscriptions')->where('tenant_id', $tenantId)->first();
        $plan = $subscription ? DB::table('saas_plans')->find($subscription->plan_id) : null;

        return [
            'subscription' => $subscription,
            'plan' => $plan,
            'features' => $this->planFeatures($plan->features ?? null),
            'agreement' => $subscription ? SaasBilling::agreement($subscription->id) : null,
            'state' => $this->state($subscription),
            'stores' => DB::table('stores')->where('tenant_id', $tenantId)->count(),
            'users' => DB::table('users')->where('tenant_id', $tenantId)->where('access_enabled', true)->count(),
            'payments' => DB::table('saas_payments')->where('tenant_id', $tenantId)->orderByDesc('paid_at')->orderByDesc('id')->limit(100)->get(),
        ];
    }

    public function lockTenant(int $tenantId): void
    {
        DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
    }

    public function requireCapacity(int $tenantId, string $resource): void
    {
        $plan = DB::table('saas_subscriptions as s')->join('saas_plans as p', 'p.id', '=', 's.plan_id')
            ->where('s.tenant_id', $tenantId)->select('p.*')->first();
        if (! $plan) {
            return;
        }
        $limit = $resource === 'stores' ? $plan->max_stores : $plan->max_users;
        $count = $resource === 'stores'
            ? DB::table('stores')->where('tenant_id', $tenantId)->count()
            : DB::table('users')->where('tenant_id', $tenantId)->where('access_enabled', true)->count();
        if ($limit !== null && $count >= $limit) {
            $label = $resource === 'stores' ? 'lojas' : 'usuários ativos';
            throw ValidationException::withMessages(['plan' => "O plano atingiu o limite de $label. Solicite a alteração do plano à administração."]);
        }
    }

    public function requirePlanFits(int $tenantId, object $plan): void
    {
        $stores = DB::table('stores')->where('tenant_id', $tenantId)->count();
        $users = DB::table('users')->where('tenant_id', $tenantId)->where('access_enabled', true)->count();
        if (($plan->max_stores !== null && $stores > $plan->max_stores) || ($plan->max_users !== null && $users > $plan->max_users)) {
            throw ValidationException::withMessages(['plan_id' => 'O uso atual da empresa excede os limites deste plano.']);
        }
    }
}
