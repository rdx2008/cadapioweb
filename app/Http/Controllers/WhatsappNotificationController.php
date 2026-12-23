<?php

namespace App\Http\Controllers;

use App\Services\EvolutionService;
use App\Services\WhatsappNotifications;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WhatsappNotificationController extends Controller
{
    public function __construct(private WhatsappNotifications $notifications) {}

    private function connection(Request $request, int $id): object
    {
        return DB::table('whatsapp_connections')->where('tenant_id', $request->user()->tenant_id)->where('id', $id)->where('mode', 'qr')->firstOrFail();
    }

    public function edit(Request $request, int $id): Response
    {
        $connection = $this->connection($request, $id);
        $store = DB::table('stores')->where('id', $connection->store_id)->firstOrFail();

        return response()->view('whatsapp-notifications', ['connection' => $connection, 'store' => $store, 'templates' => $this->notifications->templates($store->id)])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, int $id, EvolutionService $evolution): RedirectResponse
    {
        $connection = $this->connection($request, $id);
        $data = $request->validate(['notifications_enabled' => 'required|boolean', 'templates' => 'required|array', 'templates.*.body' => 'nullable|string|max:600']);
        $allowed = array_map(fn (string $name) => '{'.$name.'}', array_keys(WhatsappNotifications::VARIABLES));
        $rows = [];
        foreach (array_keys(WhatsappNotifications::EVENTS) as $event) {
            $enabled = (bool) ($request->input('templates.'.$event.'.enabled'));
            $body = trim((string) ($data['templates'][$event]['body'] ?? ''));
            if ($enabled && $body === '') {
                throw ValidationException::withMessages(['templates.'.$event.'.body' => 'Escreva o texto da mensagem "'.WhatsappNotifications::EVENTS[$event].'" ou desligue-a.']);
            }
            preg_match_all('/\{[^{}\s]*\}/', $body, $found);
            $unknown = array_values(array_diff($found[0], $allowed));
            if ($unknown !== []) {
                throw ValidationException::withMessages(['templates.'.$event.'.body' => 'Variável desconhecida em "'.WhatsappNotifications::EVENTS[$event].'": '.implode(', ', $unknown).'. Use somente: '.implode(', ', $allowed).'.']);
            }
            $rows[$event] = ['enabled' => $enabled, 'body' => $body !== '' ? $body : WhatsappNotifications::DEFAULTS[$event]];
        }
        $turnedOn = (bool) $data['notifications_enabled'] && ! $connection->notifications_enabled;
        DB::transaction(function () use ($connection, $data, $rows): void {
            DB::table('whatsapp_connections')->where('id', $connection->id)->lockForUpdate()->firstOrFail();
            DB::table('whatsapp_connections')->where('id', $connection->id)->update(['notifications_enabled' => (bool) $data['notifications_enabled'], 'updated_at' => now()]);
            foreach ($rows as $event => $row) {
                DB::table('whatsapp_notification_templates')->updateOrInsert(['store_id' => $connection->store_id, 'event' => $event], $row + ['tenant_id' => $connection->tenant_id, 'updated_at' => now(), 'created_at' => now()]);
            }
            Audit::record('whatsapp.notifications', ['connection_id' => $connection->id, 'enabled' => (bool) $data['notifications_enabled']], $connection->tenant_id);
        });
        $message = 'Avisos salvos.';
        if ($turnedOn && ! $evolution->setWebhook($connection)) {
            $message .= ' Não foi possível registrar o recebimento de confirmações de entrega no servidor agora; os avisos serão enviados, mas o estado "Entregue" e "Lida" pode não aparecer.';
        }

        return redirect()->route('whatsapp.notifications.edit', $connection->id)->with('success', $message);
    }

    public function messages(Request $request): Response
    {
        $filters = $request->validate(['store_id' => 'nullable|integer|min:1', 'status' => ['nullable', Rule::in(array_keys(WhatsappNotifications::STATUS_LABELS))]]);
        $tenantId = $request->user()->tenant_id;
        $stores = DB::table('stores')->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']);
        $messages = DB::table('whatsapp_messages')->join('stores', 'stores.id', '=', 'whatsapp_messages.store_id')->where('whatsapp_messages.tenant_id', $tenantId)
            ->when(! empty($filters['store_id']), fn ($query) => $query->where('whatsapp_messages.store_id', $filters['store_id']))->when(! empty($filters['status']), fn ($query) => $query->where('whatsapp_messages.status', $filters['status']))
            ->select('whatsapp_messages.*', 'stores.name as store_name')->orderByDesc('whatsapp_messages.id')->paginate(25)->withQueryString();
        $counts = DB::table('whatsapp_messages')->where('tenant_id', $tenantId)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->view('whatsapp-messages', compact('messages', 'stores', 'filters', 'counts'))->header('Cache-Control', 'private, no-store');
    }

    public function retry(Request $request, int $id): RedirectResponse
    {
        $this->notifications->retry($request->user()->tenant_id, $id, $request->user()->id);

        return back()->with('success', 'Mensagem colocada na fila para novo envio.');
    }
}
