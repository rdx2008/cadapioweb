<?php

namespace App\Http\Controllers;

use App\Services\CampaignDelivery;
use App\Services\CustomerCampaigns;
use App\Services\Inventory;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerCampaignController extends Controller
{
    public function index(Request $request, int $storeId): Response
    {
        $store = $this->store($request, $storeId);
        $campaigns = DB::table('customer_campaigns')->where('store_id', $store->id)->latest('id')->paginate(20);

        return response()->view('customers.campaigns', compact('store', 'campaigns'))->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, int $storeId, ?int $id = null): RedirectResponse
    {
        $store = $this->store($request, $storeId);
        $data = $request->validate(['name' => 'required|string|max:100', 'message' => 'required|string|max:500',
            'segment' => ['required', Rule::in(array_keys(CustomerCampaigns::SEGMENTS))]]);
        $campaignId = DB::transaction(function () use ($store, $data, $id): int {
            if ($id !== null) {
                $campaign = $this->campaign($store->id, $id, true);
                abort_unless($campaign->status === 'draft', 409);
                DB::table('customer_campaigns')->where('id', $id)->update($data + ['updated_at' => now()]);

                return $id;
            }

            return DB::table('customer_campaigns')->insertGetId($data + ['store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()]);
        });

        return redirect()->route('customers.campaigns.show', [$store->id, $campaignId])->with('success', 'Rascunho salvo.');
    }

    public function show(Request $request, int $storeId, int $id, CustomerCampaigns $service, CampaignDelivery $delivery): Response
    {
        $store = $this->store($request, $storeId);
        $campaign = $this->campaign($store->id, $id);
        $audience = $service->audience($store, $campaign->segment);
        $contacts = DB::table('customer_campaign_recipients')->where('campaign_id', $campaign->id);
        $metrics = DB::table('orders')->join('customer_campaign_recipients as recipient', 'recipient.id', '=', 'orders.campaign_recipient_id')
            ->where('orders.store_id', $store->id)->where('recipient.campaign_id', $campaign->id)
            ->where('orders.status', 'completed')->where('orders.payment_status', 'paid')
            ->selectRaw('COUNT(*) AS purchases, COUNT(DISTINCT recipient.id) AS buyers, COALESCE(SUM(orders.total_cents),0) AS total_cents')->first();
        $opened = (clone $contacts)->whereNotNull('opened_at')->count();
        $previewCount = $campaign->status === 'draft' ? $audience->count() : $contacts->count();
        $toSchedule = (clone $contacts)->whereNull('delivery_status')->whereNull('opened_at')->count();
        $deliveryCounts = (clone $contacts)->whereNotNull('delivery_status')->groupBy('delivery_status')
            ->selectRaw('delivery_status, COUNT(*) AS quantity')->pluck('quantity', 'delivery_status');
        $acceptedCount = (clone $contacts)->whereNotNull('sent_at')->count();
        $nextSend = (clone $contacts)->where('delivery_status', 'queued')->min('scheduled_at');
        $connection = $delivery->connection($store);
        $recipients = $contacts->orderBy('id')->paginate(20);

        return response()->view('customers.campaign', compact('store', 'campaign', 'previewCount', 'opened', 'recipients', 'metrics', 'toSchedule', 'deliveryCounts', 'acceptedCount', 'nextSend', 'connection'))->header('Cache-Control', 'private, no-store');
    }

    public function activate(Request $request, int $storeId, int $id, CustomerCampaigns $service): RedirectResponse
    {
        $store = $this->store($request, $storeId);
        $request->validate(['confirm' => 'accepted']);
        DB::transaction(function () use ($store, $id, $service): void {
            $campaign = $this->campaign($store->id, $id, true);
            if ($campaign->status === 'active') {
                return;
            }
            abort_unless($campaign->status === 'draft', 409);
            $count = 0;
            $service->audience($store, $campaign->segment)->chunkById(200, function ($rows) use ($campaign, &$count): void {
                $count += DB::table('customer_campaign_recipients')->insertOrIgnore($rows->map(fn ($row) => [
                    'campaign_id' => $campaign->id, 'customer_key' => $row->customer_key, 'phone' => $row->phone,
                    'token' => (string) Str::uuid(),
                ])->all());
            }, 'buyers.customer_key', 'customer_key');
            if ($count === 0) {
                throw ValidationException::withMessages(['segment' => 'Nenhum cliente autorizado neste público.']);
            }
            DB::table('customer_campaigns')->where('id', $id)->update(['status' => 'active', 'updated_at' => now()]);
            Audit::record('crm.campaign_activated', ['campaign_id' => $id, 'contacts' => $count], $store->tenant_id);
        });

        return back()->with('success', 'Campanha aberta para atendimento no WhatsApp.');
    }

    public function schedule(Request $request, int $storeId, int $id, CampaignDelivery $delivery): RedirectResponse
    {
        $store = $this->store($request, $storeId);
        $data = $request->validate(['scheduled_for' => 'nullable|date_format:Y-m-d\TH:i', 'confirm' => 'accepted']);
        $scheduledAt = isset($data['scheduled_for'])
            ? Carbon::createFromFormat('!Y-m-d\TH:i', $data['scheduled_for'], $store->timezone ?? 'America/Sao_Paulo')->utc()
            : now();
        if ($scheduledAt->lt(now()->startOfMinute())) {
            throw ValidationException::withMessages(['scheduled_for' => 'Escolha um horário a partir de agora.']);
        }

        $count = $delivery->enqueue($store, $id, $scheduledAt);

        return back()->with('success', $count ? $count.' mensagem(ns) adicionada(s) à fila.' : 'Nenhum contato novo para colocar na fila.');
    }

    public function cancelSchedule(Request $request, int $storeId, int $id): RedirectResponse
    {
        $store = $this->store($request, $storeId);
        $count = DB::transaction(function () use ($store, $id): int {
            $campaign = $this->campaign($store->id, $id, true);
            abort_unless($campaign->status === 'active', 409);

            return DB::table('customer_campaign_recipients')->where('campaign_id', $id)->where('delivery_status', 'queued')
                ->update(['delivery_status' => null, 'connection_id' => null, 'scheduled_at' => null, 'delivery_issue' => null]);
        });

        return back()->with('success', $count.' mensagem(ns) retirada(s) da fila.');
    }

    public function close(Request $request, int $storeId, int $id): RedirectResponse
    {
        $store = $this->store($request, $storeId);
        $request->validate(['confirm' => 'accepted']);
        DB::transaction(function () use ($store, $id): void {
            $campaign = $this->campaign($store->id, $id, true);
            abort_unless($campaign->status === 'active' || $campaign->status === 'closed', 409);
            DB::table('customer_campaigns')->where('id', $id)->update(['status' => 'closed', 'updated_at' => now()]);
            DB::table('customer_campaign_recipients')->where('campaign_id', $id)->where('delivery_status', 'queued')
                ->update(['delivery_status' => 'skipped', 'delivery_issue' => 'Campanha encerrada.']);
        });

        return back()->with('success', 'Campanha encerrada.');
    }

    public function open(Request $request, int $storeId, int $id, int $recipientId, CustomerCampaigns $service): RedirectResponse
    {
        $store = $this->store($request, $storeId);
        $url = DB::transaction(function () use ($store, $id, $recipientId, $service): string {
            DB::table('stores')->where('id', $store->id)->lockForUpdate()->firstOrFail();
            $campaign = $this->campaign($store->id, $id, true);
            abort_unless($campaign->status === 'active', 409, 'A campanha está encerrada.');
            $recipient = DB::table('customer_campaign_recipients')->where('id', $recipientId)->where('campaign_id', $id)->firstOrFail();
            if ($recipient->delivery_status !== null) {
                throw ValidationException::withMessages(['recipient' => 'Este contato tem um registro de envio pela fila. Confira a situação antes de abrir outra conversa.']);
            }
            if (! $service->mayContact($store, $recipient)) {
                throw ValidationException::withMessages(['recipient' => 'Este cliente está sem autorização para receber ofertas.']);
            }
            if (! $recipient->opened_at) {
                DB::table('customer_campaign_recipients')->where('id', $recipient->id)->update(['opened_at' => now()]);
            }
            $message = $service->message($store, $campaign, $recipient);

            return 'https://wa.me/'.$recipient->phone.'?text='.rawurlencode($message);
        });

        return redirect()->away($url, 303);
    }

    public function unsubscribe(string $token, CustomerCampaigns $service): Response
    {
        $recipient = $service->contacted($service->recipient($token))->join('stores', 'stores.id', '=', 'campaign.store_id')
            ->select('stores.name')->firstOrFail();

        return response()->view('customers.campaign-unsubscribe', ['storeName' => $recipient->name, 'token' => $token])->header('Cache-Control', 'private, no-store');
    }

    public function block(string $token, CustomerCampaigns $service): RedirectResponse
    {
        $recipient = $service->contacted($service->recipient($token))
            ->select('campaign.store_id', 'recipient.customer_key')->firstOrFail();
        DB::transaction(function () use ($recipient): void {
            DB::table('stores')->where('id', $recipient->store_id)->lockForUpdate()->firstOrFail();
            DB::table('customer_contact_preferences')->where('store_id', $recipient->store_id)->where('customer_key', $recipient->customer_key)
                ->update(['whatsapp' => 'blocked', 'updated_at' => now()]);
        });

        return redirect()->route('campaigns.unsubscribe', $token)->with('success', 'Você deixou de receber ofertas desta loja pelo WhatsApp.');
    }

    private function store(Request $request, int $id): object
    {
        $owner = app(Inventory::class)->member($request->user());

        return DB::table('stores')->where('tenant_id', $owner->tenant_id)->where('id', $id)->firstOrFail();
    }

    private function campaign(int $storeId, int $id, bool $lock = false): object
    {
        return DB::table('customer_campaigns')->where('store_id', $storeId)->where('id', $id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
    }
}
