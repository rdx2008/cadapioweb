<?php

namespace App\Http\Controllers;

use App\Services\CheckoutQuote;
use App\Services\CustomerCampaigns;
use App\Services\DeliveryConfirmation;
use App\Services\DeliveryCoverage;
use App\Services\LoyaltyRedemptions;
use App\Services\MenuCatalog;
use App\Services\OnlinePayment;
use App\Services\OrderFeedback;
use App\Services\OrderInventory;
use App\Services\PostcodeLookup;
use App\Services\Referrals;
use App\Services\StoreAvailability;
use App\Services\TenantState;
use App\Services\WhatsappNotifications;
use App\Support\MoneyInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MenuController extends Controller
{
    private function store(string $slug): object
    {
        $store = DB::table('stores')->where('slug', $slug)->firstOrFail();
        abort_unless(app(TenantState::class)->active($store->tenant_id), 404, 'Este cardápio está indisponível.');

        return $store;
    }

    public function menu(Request $request, string $slug, StoreAvailability $availability): View
    {
        $store = $this->store($slug);
        if ($request->filled('edit')) {
            $draft = $this->draft($request, $store, $request->string('edit')->toString());
            $request->session()->flashInput($draft['data']);
        }
        $catalog = app(MenuCatalog::class)->data($store);
        $zones = DB::table('delivery_zones')->where('store_id', $store->id)->where('enabled', true)->orderBy('name')->get();

        $deliveryMode = app(DeliveryCoverage::class)->mode($store);
        $hasDelivery = $deliveryMode === 'polygon' ? DB::table('delivery_areas')->where('store_id', $store->id)->where('enabled', true)->whereNull('deleted_at')->exists() : ($deliveryMode === 'radius'
            ? ($store->delivery_pricing !== 'bands' || $zones->contains(fn ($zone) => $zone->radius_meters !== null))
            : $zones->contains(fn ($zone) => $zone->radius_meters === null && $zone->city && $zone->state_code));

        $referralsEnabled = DB::table('store_referrals')->where('store_id', $store->id)->where('enabled', true)->exists();
        $referralCode = $request->query('indicacao');
        if (! is_string($referralCode) || ! preg_match('/^[a-z0-9]{24}$/D', $referralCode)) {
            $referralCode = '';
        }

        $campaignToken = $request->query('campanha', $request->session()->getOldInput('campaign_token'));
        $campaignToken = is_string($campaignToken) && Str::isUuid($campaignToken) ? $campaignToken : null;

        return view('menu', $catalog + ['store' => $store, 'zones' => $zones, 'hasDelivery' => $hasDelivery, 'isOpen' => $availability->isOpen($store), 'referralsEnabled' => $referralsEnabled, 'referralCode' => $referralCode, 'campaignToken' => $campaignToken]);
    }

    public function review(Request $request, string $slug, CheckoutQuote $calculator): RedirectResponse
    {
        MoneyInput::normalize($request, ['change_for' => 'change_for_cents']);
        $store = $this->store($slug);
        if ($request->has('cart_lines') && ($request->has('items') || $request->has('choices') || $request->has('variants'))) {
            throw ValidationException::withMessages(['cart' => 'Formato de sacola inválido. Recarregue o cardápio e revise os itens.']);
        }
        if ($request->input('mode') === 'delivery' && $request->has('address_fields')) {
            $fields = $this->addressFields($request);
            $request->merge(['address' => $this->formatAddress($fields)]);
        }
        $data = $request->validate([
            'customer_name' => 'required|string|max:120', 'phone' => 'required|string|min:8|max:25',
            'scheduled_for' => 'nullable|string|date_format:Y-m-d\TH:i',
            'payment_method' => 'sometimes|required|in:cash,card,pix,online_infinitepay,online_pagbank',
            'change_for_cents' => 'nullable|integer|min:1|max:100000000',
            'mode' => 'required|in:pickup,delivery', 'address' => 'required_if:mode,delivery|nullable|string|max:500',
            'delivery_zone_id' => 'nullable|integer',
            'delivery_token' => 'nullable|string|max:5000',
            'address_complement' => 'nullable|string|max:120',
            'whatsapp_opt_in' => 'nullable|boolean',
            'address_fields' => 'sometimes|array:street,number,neighborhood,city,state,postcode',
            'items' => 'nullable|required_without:cart_lines|array|min:1|max:500', 'items.*' => 'required|integer|min:0|max:50',
            'cart_lines' => 'nullable|required_without:items|array|min:1|max:50',
            'cart_lines.*' => 'array:product_id,quantity,variant_id,choices,flavors,combo_choices',
            'cart_lines.*.product_id' => 'required|integer|min:1',
            'cart_lines.*.quantity' => 'required|integer|min:1|max:50',
            'cart_lines.*.variant_id' => 'nullable|integer|min:1',
            'cart_lines.*.flavors' => 'sometimes|array|max:4',
            'cart_lines.*.flavors.*' => 'integer|min:1',
            'cart_lines.*.combo_choices' => 'sometimes|array|max:10',
            'cart_lines.*.combo_choices.*' => 'array|max:10',
            'cart_lines.*.combo_choices.*.*' => 'integer|min:1',
            'cart_lines.*.choices' => 'sometimes|array|max:20',
            'cart_lines.*.choices.*' => 'array|max:99',
            'cart_lines.*.choices.*.*' => 'integer|min:1',
            'choices' => 'nullable|array|max:50', 'choices.*' => 'array|max:20', 'choices.*.*' => 'array|max:99', 'choices.*.*.*' => 'integer|min:1',
            'variants' => 'nullable|array|max:500', 'variants.*' => 'nullable|integer|min:1',
            'idempotency_key' => 'required|uuid',
            'referral_code' => 'nullable|string|alpha_num:ascii|size:24',
            'campaign_token' => 'nullable|uuid',
            'coupon_code' => 'nullable|string|max:24|alpha_dash:ascii',
            'loyalty_code' => LoyaltyRedemptions::CODE_RULE,
        ]);
        $existing = DB::table('orders')->where('store_id', $store->id)->where('idempotency_key', $data['idempotency_key'])->first();
        if ($existing) {
            return redirect('/pedido/'.$existing->public_id);
        }
        $quote = $calculator->calculate($store, $data);
        $request->session()->put('checkout.'.$data['idempotency_key'], ['store_id' => $store->id, 'data' => $data, 'quote' => $quote, 'created_at' => now()->timestamp]);

        return redirect('/cardapio/'.$slug.'/review/'.$data['idempotency_key']);
    }

    public function reviewPage(Request $request, string $slug, string $draftId): View
    {
        $store = $this->store($slug);
        $draft = $this->draft($request, $store, $draftId);

        return view('checkout-review', ['store' => $store, 'draft' => $draft, 'draftId' => $draftId]);
    }

    public function delivery(Request $request, string $slug, DeliveryCoverage $coverage): JsonResponse
    {
        $store = $this->store($slug);
        $fields = $request->has('address_fields') ? $this->addressFields($request) : null;
        $address = $fields ? $this->formatAddress($fields) : $request->validate(['address' => 'required|string|min:12|max:300'])['address'];

        return response()->json(['choices' => $coverage->choices($store, $address, $fields)])->header('Cache-Control', 'no-store');
    }

    private function addressFields(Request $request): array
    {
        $data = $request->validate([
            'address_fields' => 'required|array:street,number,neighborhood,city,state,postcode',
            'address_fields.street' => 'required|string|max:120',
            'address_fields.number' => 'required|string|max:15|regex:/^[0-9]+[A-Za-z0-9 \/-]*$/',
            'address_fields.neighborhood' => 'required|string|max:100',
            'address_fields.city' => 'required|string|max:100',
            'address_fields.state' => 'required|string|size:2|regex:/^[A-Za-z]{2}$/',
            'address_fields.postcode' => 'required|string|regex:/^[0-9]{5}-?[0-9]{3}$/',
        ]);

        return $data['address_fields'];
    }

    public function postcode(Request $request, string $slug): JsonResponse
    {
        $this->store($slug);
        $data = $request->validate(['postcode' => 'required|string|regex:/^[0-9]{5}-?[0-9]{3}$/']);
        $address = app(PostcodeLookup::class)->find($data['postcode']);

        return response()->json(['address' => $address])->header('Cache-Control', 'no-store');
    }

    private function formatAddress(array $fields): string
    {
        return $fields['street'].', '.$fields['number'].' - '.$fields['neighborhood'].', '.$fields['city'].' - '.strtoupper($fields['state'])
            .(! empty($fields['postcode']) ? ', '.preg_replace('/\D/', '', $fields['postcode']) : '');
    }

    private function draft(Request $request, object $store, string $id): array
    {
        abort_unless(Str::isUuid($id), 404);
        $draft = $request->session()->get('checkout.'.$id);
        abort_unless(is_array($draft) && $draft['store_id'] === $store->id, 404);
        if ($draft['created_at'] < now()->subMinutes(15)->timestamp) {
            throw ValidationException::withMessages(['cart' => 'A revisão expirou. Revise seu pedido novamente.'])->redirectTo('/cardapio/'.$store->slug);
        }

        return $draft;
    }

    public function checkout(Request $request, string $slug, CheckoutQuote $calculator): RedirectResponse
    {
        $store = $this->store($slug);
        $data = $request->validate(['draft_id' => 'required|uuid']);
        $draft = $this->draft($request, $store, $data['draft_id']);
        try {
            $public = DB::transaction(function () use ($store, $data, $draft, $calculator) {
                DB::table('tenants')->where('id', $store->tenant_id)->lockForUpdate()->firstOrFail();
                $current = DB::table('stores')->where('id', $store->id)->lockForUpdate()->first();
                $existing = DB::table('orders')->where('store_id', $store->id)->where('idempotency_key', $data['draft_id'])->first();
                if ($existing) {
                    return $existing->public_id;
                }
                $quote = $calculator->calculate($current, $draft['data'], lockStock: true);
                if (! hash_equals($calculator->fingerprint($draft['quote']), $calculator->fingerprint($quote))) {
                    throw ValidationException::withMessages(['cart' => 'O cardápio ou frete mudou. Revise os novos valores antes de confirmar.']);
                }
                $public = (string) Str::uuid();
                $id = DB::table('orders')->insertGetId([
                    'public_id' => $public, 'tenant_id' => $store->tenant_id, 'store_id' => $store->id, 'idempotency_key' => $data['draft_id'],
                    'inventory_plan' => isset($quote['inventory_plan']) ? json_encode($quote['inventory_plan'], JSON_THROW_ON_ERROR) : null,
                    'scheduled_at' => $quote['scheduled_at'], 'prepare_at' => $quote['prepare_at'], 'scheduled_timezone' => $quote['scheduled_timezone'],
                    'payment_method' => $quote['payment_method'], 'change_for_cents' => $quote['change_for_cents'],
                    'customer_name' => $draft['data']['customer_name'], 'phone' => $draft['data']['phone'], 'mode' => $draft['data']['mode'],
                    'address' => $quote['delivery_address'],
                    'delivery_zone_name' => $quote['delivery_zone_name'], 'subtotal_cents' => $quote['subtotal_cents'],
                    'fee_cents' => $quote['fee_cents'], 'total_cents' => $quote['total_cents'], 'created_at' => now(), 'updated_at' => now(),
                    'coupon_id' => $quote['coupon_id'], 'coupon_code' => $quote['coupon_code'],
                    'coupon_customer_hash' => $quote['coupon_customer_hash'], 'discount_cents' => $quote['discount_cents'],
                    'whatsapp_opt_in' => ! empty($draft['data']['whatsapp_opt_in']), 'whatsapp_opt_in_at' => ! empty($draft['data']['whatsapp_opt_in']) ? now() : null,
                ]);
                app(OrderInventory::class)->reserve($current, $id, $quote['inventory_plan']);
                app(LoyaltyRedemptions::class)->redeem($quote, $id);
                foreach ($quote['items'] as $item) {
                    $item['options'] = json_encode($item['options'], JSON_THROW_ON_ERROR);
                    DB::table('order_items')->insert($item + ['order_id' => $id]);
                }
                app(OnlinePayment::class)->reserve(DB::table('orders')->where('id', $id)->firstOrFail());
                app(Referrals::class)->record($current, $id, isset($draft['data']['referral_code']) ? strtolower($draft['data']['referral_code']) : null);
                app(CustomerCampaigns::class)->attribute($current, $id, $draft['data']['campaign_token'] ?? null);

                return $public;
            }, 3);
        } catch (ValidationException $exception) {
            $request->session()->flashInput($draft['data']);
            throw $exception->redirectTo('/cardapio/'.$slug);
        }

        $order = DB::table('orders')->where('public_id', $public)->firstOrFail();
        app(WhatsappNotifications::class)->notify($order->id, 'received');
        if (app(OnlinePayment::class)->isOnline($order)) {
            $url = app(OnlinePayment::class)->start($order);
            if ($url) {
                return redirect()->away($url);
            }
        }

        return redirect('/pedido/'.$public);
    }

    public function tracking(string $id): Response
    {
        $order = DB::table('orders')->where('public_id', $id)->firstOrFail();
        $feedback = DB::table('order_feedback')->where('order_id', $order->id)->select('rating', 'comment')->first();
        $canEvaluate = ! $feedback && app(OrderFeedback::class)->eligible($order);

        return response()->view('tracking', ['store' => DB::table('stores')->find($order->store_id), 'order' => $order, 'items' => DB::table('order_items')->where('order_id', $order->id)->get(), 'ride' => DB::table('rides')->where('order_id', $order->id)->first(), 'feedback' => $feedback, 'canEvaluate' => $canEvaluate])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function status(string $id): JsonResponse
    {
        $order = DB::table('orders')->where('public_id', $id)->firstOrFail();
        $ride = DB::table('rides')->where('order_id', $order->id)->first();
        $submitted = DB::table('order_feedback')->where('order_id', $order->id)->exists();

        return response()->json(['status' => $order->status, 'payment_status' => $order->payment_status, 'payment_online' => app(OnlinePayment::class)->isOnline($order), 'ride_status' => $ride->status ?? null, 'delivery_code' => app(DeliveryConfirmation::class)->forCustomer($order->status === 'ready' ? $ride : null), 'cancellation_reason' => $order->cancellation_reason, 'feedback_submitted' => $submitted, 'can_evaluate' => ! $submitted && app(OrderFeedback::class)->eligible($order)])->header('Cache-Control', 'no-store');
    }
}
