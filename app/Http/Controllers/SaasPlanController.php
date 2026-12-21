<?php

namespace App\Http\Controllers;

use App\Services\SaasBilling;
use App\Services\SaasSubscriptions;
use App\Support\Audit;
use App\Support\MoneyInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SaasPlanController extends Controller
{
    public function index(SaasSubscriptions $subscriptions): View
    {
        $tenants = DB::table('tenants as t')->leftJoin('saas_subscriptions as s', 's.tenant_id', '=', 't.id')
            ->leftJoin('saas_plans as p', 'p.id', '=', 's.plan_id')
            ->whereNull('t.deleted_at')->select('t.id', 't.name', 't.status', 's.status as subscription_status',
                's.period_ends_at', 's.grace_ends_at', 's.price_cents', 'p.name as plan_name')->orderBy('t.name')->get();
        foreach ($tenants as $tenant) {
            $tenant->state = $subscriptions->state($tenant->subscription_status
                ? (object) ['status' => $tenant->subscription_status, 'period_ends_at' => $tenant->period_ends_at, 'grace_ends_at' => $tenant->grace_ends_at] : null);
        }

        $monthlyRevenue = $tenants->whereIn('state', ['active', 'grace'])->sum('price_cents');
        $monthStart = now('America/Sao_Paulo')->startOfMonth()->utc();
        $receipts = DB::table('saas_payments')->where('paid_at', '>=', $monthStart)->whereNull('refunded_at')->sum('amount_cents');

        return view('saas.plans', ['plans' => DB::table('saas_plans')->orderBy('name')->get(), 'tenants' => $tenants,
            'monthlyRevenue' => $monthlyRevenue, 'receipts' => $receipts]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        MoneyInput::normalize($request, ['price' => 'price_cents']);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'code' => ['required', 'alpha_dash', 'max:60', Rule::unique('saas_plans')->ignore($id)],
            'price_cents' => 'required|integer|min:0|max:999999999',
            'trial_days' => 'required|integer|min:0|max:365',
            'grace_days' => 'required|integer|min:0|max:90',
            'max_stores' => 'nullable|integer|min:1|max:100000',
            'max_users' => 'nullable|integer|min:1|max:100000',
            'enabled' => 'required|boolean',
            'features' => 'required|array:analytics,customers,whatsapp_inbox',
            'features.*' => 'required|boolean',
        ]);
        foreach (array_keys(SaasSubscriptions::FEATURES) as $feature) {
            if (! array_key_exists($feature, $data['features'])) {
                throw ValidationException::withMessages(['features' => 'Selecione a disponibilidade de cada funcionalidade.']);
            }
        }
        $data['features'] = json_encode(array_map(fn ($value) => (bool) $value, $data['features']), JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($data, $id): void {
            $planId = $id;
            if ($id !== null) {
                DB::table('saas_plans')->where('id', $id)->lockForUpdate()->firstOrFail();
                DB::table('saas_plans')->where('id', $id)->update($data + ['updated_at' => now()]);
            } else {
                $planId = DB::table('saas_plans')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            }
            Audit::record('saas.plan_saved', ['plan_id' => $planId, 'code' => $data['code']]);
        });

        return back()->with('success', 'Plano salvo. O preço de assinaturas existentes permanece o contratado.');
    }

    public function show(int $id, SaasSubscriptions $subscriptions): View
    {
        $tenant = DB::table('tenants')->where('id', $id)->whereNull('deleted_at')->firstOrFail();

        return view('saas.subscription', $subscriptions->summary($id) + [
            'tenant' => $tenant, 'admin' => true, 'plans' => DB::table('saas_plans')->where('enabled', true)->orderBy('name')->get(),
            'requestKey' => (string) Str::uuid(),
        ]);
    }

    public function mine(Request $request, SaasSubscriptions $subscriptions): View
    {
        $user = $request->user();
        abort_unless($user->role === 'owner' && $user->access_enabled && $user->tenant_id, 403);
        $tenant = DB::table('tenants')->where('id', $user->tenant_id)->whereNull('deleted_at')->where('status', 'active')->firstOrFail();

        return view('saas.subscription', $subscriptions->summary((int) $tenant->id) + ['tenant' => $tenant, 'admin' => false]);
    }

    public function assign(Request $request, int $id, SaasSubscriptions $subscriptions): RedirectResponse
    {
        $data = $request->validate(['plan_id' => 'required|integer', 'mode' => 'required|in:trial,active',
            'ends_on' => 'required_if:mode,active|nullable|date_format:Y-m-d', 'confirm' => 'accepted']);
        DB::transaction(function () use ($data, $id, $subscriptions): void {
            $subscriptions->lockTenant($id);
            abort_unless(DB::table('tenants')->where('id', $id)->whereNull('deleted_at')->exists(), 404);
            $plan = DB::table('saas_plans')->where('id', $data['plan_id'])->where('enabled', true)->lockForUpdate()->firstOrFail();
            $current = DB::table('saas_subscriptions')->where('tenant_id', $id)->lockForUpdate()->first();
            if ($current) {
                SaasBilling::requireManual($current->id);
            }
            $subscriptions->requirePlanFits($id, $plan);
            if ($data['mode'] === 'trial' && ($current || $plan->trial_days < 1)) {
                throw ValidationException::withMessages(['mode' => 'O período de teste só está disponível na primeira atribuição e exige um plano com teste.']);
            }
            $now = now();
            $end = $data['mode'] === 'trial' ? $now->copy()->addDays($plan->trial_days)
                : Carbon::parse($data['ends_on'], 'America/Sao_Paulo')->addDay()->startOfDay()->utc();
            if ($end->lte($now)) {
                throw ValidationException::withMessages(['ends_on' => 'Informe uma data de término futura.']);
            }
            $values = ['plan_id' => $plan->id, 'status' => $data['mode'], 'price_cents' => $plan->price_cents,
                'starts_at' => $now, 'period_ends_at' => $end,
                'grace_ends_at' => $data['mode'] === 'active' ? $end->copy()->addDays($plan->grace_days) : $end,
                'updated_at' => $now];
            if ($current) {
                DB::table('saas_subscriptions')->where('id', $current->id)->update($values);
            } else {
                DB::table('saas_subscriptions')->insert($values + ['tenant_id' => $id, 'created_at' => $now]);
            }
            Audit::record('saas.subscription_assigned', ['plan_id' => $plan->id, 'mode' => $data['mode']], $id);
        });

        return back()->with('success', 'Assinatura atribuída.');
    }

    public function suspend(Request $request, int $id, SaasSubscriptions $subscriptions): RedirectResponse
    {
        $request->validate(['confirm' => 'accepted']);
        DB::transaction(function () use ($id, $subscriptions): void {
            $subscriptions->lockTenant($id);
            abort_unless(DB::table('tenants')->where('id', $id)->whereNull('deleted_at')->exists(), 404);
            $subscription = DB::table('saas_subscriptions')->where('tenant_id', $id)->lockForUpdate()->firstOrFail();
            SaasBilling::requireManual($subscription->id);
            DB::table('saas_subscriptions')->where('id', $subscription->id)->update(['status' => 'suspended', 'updated_at' => now()]);
            Audit::record('saas.subscription_suspended', [], $id);
        });

        return back()->with('success', 'Assinatura suspensa. Uma renovação manual pode reativá-la.');
    }

    public function renew(Request $request, int $id, SaasSubscriptions $subscriptions): RedirectResponse
    {
        $data = $request->validate(['request_key' => 'required|uuid', 'method' => 'required|in:pix,bank_transfer,cash,other,courtesy',
            'reference' => 'nullable|string|max:160', 'confirm' => 'accepted']);
        DB::transaction(function () use ($data, $id, $subscriptions): void {
            $subscriptions->lockTenant($id);
            abort_unless(DB::table('tenants')->where('id', $id)->whereNull('deleted_at')->exists(), 404);
            $subscription = DB::table('saas_subscriptions')->where('tenant_id', $id)->lockForUpdate()->firstOrFail();
            SaasBilling::requireManual($subscription->id);
            $existing = DB::table('saas_payments')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless((int) $existing->tenant_id === $id, 409);

                return;
            }
            if (($data['method'] === 'courtesy') !== ((int) $subscription->price_cents === 0)) {
                throw ValidationException::withMessages(['method' => 'Use cortesia somente para planos com valor zero.']);
            }
            $plan = DB::table('saas_plans')->find($subscription->plan_id);
            $now = now();
            $previousEnd = Carbon::parse($subscription->period_ends_at);
            $start = $subscription->status === 'active' && $previousEnd->gt($now) ? $previousEnd : $now;
            $end = $start->copy()->addMonthNoOverflow();
            DB::table('saas_payments')->insert(['subscription_id' => $subscription->id, 'tenant_id' => $id,
                'request_key' => $data['request_key'], 'amount_cents' => $subscription->price_cents,
                'method' => $data['method'], 'reference' => $data['reference'] ?? null, 'period_starts_at' => $start,
                'period_ends_at' => $end, 'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('saas_subscriptions')->where('id', $subscription->id)->update(['status' => 'active',
                'period_ends_at' => $end, 'grace_ends_at' => $end->copy()->addDays($plan->grace_days), 'updated_at' => $now]);
            Audit::record('saas.subscription_renewed', ['method' => $data['method'], 'amount_cents' => $subscription->price_cents], $id);
        });

        return back()->with('success', 'Renovação registrada. Nenhuma cobrança foi realizada pelo sistema.');
    }
}
