<?php

namespace App\Http\Controllers;

use App\Services\BusinessIntelligence;
use App\Services\CustomerLoyalty;
use App\Services\Inventory;
use App\Services\LoyaltyRedemptions;
use App\Services\Referrals;
use App\Services\WhatsappInbox;
use App\Services\WhatsappNotifications;
use App\Support\Audit;
use App\Support\MoneyInput;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    private function orders(int $tenant, int $store): Builder
    {
        return DB::table('orders')->where('tenant_id', $tenant)->where('store_id', $store)
            ->whereIn('source', ['menu', 'pos'])->where('status', 'completed')->where('payment_status', 'paid');
    }

    public function index(Request $request, Inventory $access, BusinessIntelligence $bi): Response
    {
        $user = $access->member($request->user());
        MoneyInput::normalize($request, ['min_spend' => 'min_spend_cents']);
        $filters = $request->validate([
            'store_id' => 'nullable|integer|min:1',
            'segment' => 'nullable|in:new,returning,inactive',
            'sort' => 'nullable|in:recent,frequency,value',
            'last_days' => 'nullable|integer|min:1|max:3650',
            'min_visits' => 'nullable|integer|min:1|max:10000',
            'min_spend' => 'nullable|string|max:12',
            'min_spend_cents' => 'nullable|integer|min:0|max:999999999',
            'category' => 'nullable|string|max:100',
        ]);
        $stores = DB::table('stores')->where('tenant_id', $user->tenant_id)->orderBy('name')->get();
        $store = isset($filters['store_id']) ? $stores->firstWhere('id', (int) $filters['store_id']) : $stores->first();
        abort_if(isset($filters['store_id']) && ! $store, 404);
        $cutoff = Carbon::today($store?->timezone ?? 'America/Sao_Paulo')->subDays(60)->utc();
        $identity = $bi->customerExpression();
        $orders = $this->orders($user->tenant_id, $store?->id ?? 0);
        $buyers = (clone $orders)->whereRaw("($identity) IS NOT NULL")
            ->selectRaw("$identity AS customer_key, COUNT(*) AS visits, SUM(total_cents) AS total_cents, MAX(created_at) AS last_purchase")
            ->groupByRaw($identity);
        $customers = DB::query()->fromSub($buyers, 'customers');
        $categories = DB::table('products')->where('tenant_id', $user->tenant_id)->where('store_id', $store?->id ?? 0)
            ->whereNotNull('category')->distinct()->orderBy('category')->pluck('category');
        $metrics = [
            'identified' => (clone $customers)->count(),
            'returning' => (clone $customers)->where('visits', '>', 1)->where('last_purchase', '>', $cutoff)->count(),
            'inactive' => (clone $customers)->where('last_purchase', '<=', $cutoff)->count(),
            'unidentified' => $orders->whereRaw("($identity) IS NULL")->count(),
        ];
        match ($filters['segment'] ?? null) {
            'new' => $customers->where('visits', 1)->where('last_purchase', '>', $cutoff),
            'returning' => $customers->where('visits', '>', 1)->where('last_purchase', '>', $cutoff),
            'inactive' => $customers->where('last_purchase', '<=', $cutoff),
            default => null,
        };
        if (isset($filters['last_days'])) {
            $customers->where('last_purchase', '>=', now()->subDays((int) $filters['last_days']));
        }
        if (isset($filters['min_visits'])) {
            $customers->where('visits', '>=', (int) $filters['min_visits']);
        }
        if (isset($filters['min_spend_cents'])) {
            $customers->where('total_cents', '>=', (int) $filters['min_spend_cents']);
        }
        if (isset($filters['category'])) {
            $matching = $this->orders($user->tenant_id, $store?->id ?? 0)->selectRaw($identity)
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('order_items')
                    ->join('products', 'products.id', '=', 'order_items.product_id')
                    ->whereColumn('order_items.order_id', 'orders.id')
                    ->where('products.tenant_id', $user->tenant_id)->where('products.store_id', $store?->id ?? 0)
                    ->where('products.category', $filters['category']));
            $customers->whereIn('customer_key', $matching);
        }
        $sort = ['recent' => 'last_purchase', 'frequency' => 'visits', 'value' => 'total_cents'][$filters['sort'] ?? 'recent'];
        $customers = $customers->orderByDesc($sort)->orderBy('customer_key')->paginate(25)->appends(array_diff_key($filters, ['min_spend_cents' => true]));

        return response()->view('customers.index', compact('store', 'stores', 'customers', 'metrics', 'cutoff', 'categories'))->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $storeId, Inventory $access, BusinessIntelligence $bi, CustomerLoyalty $loyalty, LoyaltyRedemptions $redemptions): Response
    {
        $user = $access->member($request->user());
        $store = DB::table('stores')->where('tenant_id', $user->tenant_id)->where('id', $storeId)->firstOrFail();
        $token = $request->query('customer');
        $identity = $this->identity($token, (int) $user->tenant_id);
        $orders = $this->orders($user->tenant_id, $store->id)
            ->whereRaw('('.$bi->customerExpression().') = ?', [$identity]);
        $credits = $loyalty->credits($store->id, $identity);
        $latest = (clone $orders)->orderByDesc('created_at')->orderByDesc('id')->first()
            ?? DB::table('orders')->where('tenant_id', $user->tenant_id)->where('store_id', $store->id)
                ->whereIn('id', (clone $credits)->select('credit.order_id'))->latest('id')->firstOrFail();
        $balance = $redemptions->available($store->id, $identity)->sum('remaining');
        $redemptionValue = DB::table('customer_loyalty_rules')->where('store_id', $store->id)->whereNull('ends_at')->value('redeem_cents_per_point');
        $usedCodes = DB::table('customer_loyalty_redemptions as redemption')->join('orders', 'orders.id', '=', 'redemption.order_id')
            ->where('redemption.store_id', $store->id)->where('redemption.customer_key', $identity)
            ->select('redemption.order_id', 'redemption.points', 'redemption.discount_cents', 'orders.status')
            ->orderByDesc('redemption.id')->paginate(15, pageName: 'redemptions_page')->appends(['customer' => $token]);
        $ledger = $credits->orderByDesc('credit.id')->paginate(15, pageName: 'loyalty_page')->appends(['customer' => $token]);
        $preferences = DB::table('customer_contact_preferences')->where('store_id', $store->id)->where('customer_key', $identity)->first();
        $phone = WhatsappNotifications::normalizePhone($latest->phone);
        $whatsappBlocked = $phone !== null && WhatsappInbox::isBlocked((int) $user->tenant_id, $phone);
        $totals = (clone $orders)->selectRaw('COUNT(*) AS visits, SUM(total_cents) AS total_cents, MIN(created_at) AS first_purchase')->first();
        $history = $orders->select('id', 'source', 'pos_channel', 'total_cents', 'created_at')
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(20)->appends(['customer' => $token]);

        $referralsEnabled = DB::table('store_referrals')->where('store_id', $store->id)->where('enabled', true)->exists();

        return response()->view('customers.show', compact('store', 'latest', 'totals', 'history', 'referralsEnabled', 'balance', 'ledger', 'preferences', 'whatsappBlocked', 'redemptionValue', 'usedCodes'))->header('Cache-Control', 'private, no-store');
    }

    public function preferences(Request $request, int $storeId, Inventory $access, BusinessIntelligence $bi, CustomerLoyalty $loyalty): RedirectResponse
    {
        $user = $access->member($request->user());
        $store = DB::table('stores')->where('tenant_id', $user->tenant_id)->where('id', $storeId)->firstOrFail();
        $data = $request->validate(['customer' => 'required|string|max:512',
            'whatsapp' => 'required|in:unknown,allowed,blocked', 'phone' => 'required|in:unknown,allowed,blocked',
            'confirm' => 'accepted']);
        $identity = $this->identity($data['customer'], (int) $user->tenant_id);
        $orders = $this->orders($user->tenant_id, $store->id)->whereRaw('('.$bi->customerExpression().') = ?', [$identity]);
        abort_unless($orders->exists() || $loyalty->credits($store->id, $identity)->exists(), 404);
        DB::transaction(function () use ($data, $identity, $store, $user): void {
            DB::table('stores')->where('id', $store->id)->lockForUpdate()->firstOrFail();
            DB::table('customer_contact_preferences')->upsert([['store_id' => $store->id, 'customer_key' => $identity,
                'whatsapp' => $data['whatsapp'], 'phone' => $data['phone'], 'created_at' => now(), 'updated_at' => now()]],
                ['store_id', 'customer_key'], ['whatsapp', 'phone', 'updated_at']);
            Audit::record('crm.contact_preferences_saved', ['store_id' => $store->id,
                'customer' => app(Referrals::class)->hash($identity), 'whatsapp' => $data['whatsapp'], 'phone' => $data['phone']], $user->tenant_id);
        });

        return redirect()->route('customers.show', ['storeId' => $store->id, 'customer' => $data['customer']])
            ->with('success', 'Preferências de contato registradas.');
    }

    public function issueRedemption(Request $request, int $storeId, Inventory $access, LoyaltyRedemptions $redemptions): RedirectResponse
    {
        $user = $access->member($request->user());
        $store = DB::table('stores')->where('tenant_id', $user->tenant_id)->where('id', $storeId)->firstOrFail();
        $data = $request->validate(['customer' => 'required|string|max:512', 'points' => 'required|integer|min:1|max:100000']);
        $identity = $this->identity($data['customer'], (int) $user->tenant_id);
        $code = $redemptions->issue($store, $identity, (int) $data['points']);

        return redirect()->route('customers.show', ['storeId' => $store->id, 'customer' => $data['customer']])
            ->with('loyalty_issued', ['customer' => $data['customer'], 'store_id' => $store->id, 'code' => $code]);
    }

    public function loyalty(Request $request, int $storeId, Inventory $access): Response
    {
        $user = $access->member($request->user());
        $store = DB::table('stores')->where('tenant_id', $user->tenant_id)->where('id', $storeId)->firstOrFail();
        $rule = DB::table('customer_loyalty_rules')->where('store_id', $store->id)->whereNull('ends_at')->first();
        $recent = DB::table('customer_loyalty_credits')->where('store_id', $store->id)->latest('id')->limit(20)->get();

        return response()->view('customers.loyalty', compact('store', 'rule', 'recent'))->header('Cache-Control', 'private, no-store');
    }

    public function saveLoyalty(Request $request, int $storeId, Inventory $access): RedirectResponse
    {
        $user = $access->member($request->user());
        MoneyInput::normalize($request, ['spend' => 'cents_per_point', 'redeem_value' => 'redeem_cents_per_point']);
        $data = $request->validate(['enabled' => 'required|boolean', 'cents_per_point' => 'required_if:enabled,1|nullable|integer|min:100|max:100000',
            'valid_days' => 'required_if:enabled,1|nullable|integer|min:1|max:730',
            'redeem_cents_per_point' => 'nullable|integer|min:0|max:100000']);
        DB::transaction(function () use ($user, $storeId, $data): void {
            DB::table('stores')->where('tenant_id', $user->tenant_id)->where('id', $storeId)->lockForUpdate()->firstOrFail();
            $now = now();
            DB::table('customer_loyalty_rules')->where('store_id', $storeId)->whereNull('ends_at')->update(['ends_at' => $now]);
            if ($data['enabled']) {
                DB::table('customer_loyalty_rules')->insert(['store_id' => $storeId, 'starts_at' => $now,
                    'cents_per_point' => $data['cents_per_point'], 'valid_days' => $data['valid_days'],
                    'redeem_cents_per_point' => $data['redeem_cents_per_point'] ?? 0]);
            }
            Audit::record('crm.loyalty_rule_saved', ['store_id' => $storeId] + $data, $user->tenant_id);
        });

        return back()->with('success', 'Regra de fidelidade atualizada.');
    }

    private function identity(mixed $token, int $tenantId): string
    {
        abort_unless(is_string($token) && strlen($token) <= 512, 404);
        try {
            $identity = Crypt::decryptString($token);
        } catch (DecryptException) {
            abort(404);
        }
        abort_unless(preg_match('/\A'.preg_quote((string) $tenantId, '/').':\d{8,15}\z/', $identity) === 1, 404);

        return $identity;
    }
}
