<?php

namespace App\Http\Controllers;

use App\Services\DeliveryCoverage;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class TenantSetupController extends Controller
{
    public function index(Request $request, DeliveryCoverage $coverage): Response
    {
        $filters = $request->validate(['store_id' => 'nullable|integer|min:1']);
        $tenantId = (int) $request->user()->tenant_id;
        $stores = DB::table('stores')->where('tenant_id', $tenantId)
            ->select('id', 'name', 'slug')->orderBy('name')->orderBy('id')->get();
        $store = null;
        $steps = [];
        $optional = [];

        if (! empty($filters['store_id'])) {
            $store = DB::table('stores')->where('tenant_id', $tenantId)->where('id', $filters['store_id'])->firstOrFail();
        } elseif ($stores->isNotEmpty()) {
            $store = DB::table('stores')->where('tenant_id', $tenantId)->where('id', $stores->first()->id)->firstOrFail();
        }

        if ($store) {
            $hasProducts = DB::table('products')->where('tenant_id', $tenantId)->where('store_id', $store->id)->where('available', true)->exists();
            $hasOnlinePayment = DB::table('store_payment_accounts')->where('store_id', $store->id)
                ->where('enabled', true)->where('environment', 'production')->exists();
            $hasPayment = $store->accepts_cash || $store->accepts_card || $store->accepts_pix || $hasOnlinePayment;
            $hasOrder = DB::table('orders')->where('tenant_id', $tenantId)->where('store_id', $store->id)->exists();
            $mode = $coverage->mode($store);
            $hasDelivery = match ($mode) {
                'polygon' => DB::table('delivery_areas')->where('store_id', $store->id)->where('enabled', true)->whereNull('deleted_at')->exists(),
                'radius' => ($store->delivery_pricing ?? 'bands') === 'bands'
                    ? DB::table('delivery_zones')->where('store_id', $store->id)->where('enabled', true)->where('radius_meters', '>', 0)->exists()
                    : (int) $store->delivery_max_meters > 0,
                default => DB::table('delivery_zones')->where('store_id', $store->id)->where('enabled', true)
                    ->whereNull('radius_meters')->whereNotNull('city')->whereNotNull('state_code')->exists(),
            };
            $settings = route('stores.edit', $store->id);
            $menu = url('/cardapio/'.$store->slug);
            $steps = [
                ['title' => 'Dados e endereço', 'description' => 'Confira o nome e a localização da loja.', 'done' => filled($store->address) && is_numeric($store->latitude) && is_numeric($store->longitude), 'href' => $settings.'#endereco', 'action' => 'Conferir endereço'],
                ['title' => 'Cardápio', 'description' => 'Cadastre ou importe pelo menos um produto disponível.', 'done' => $hasProducts, 'href' => route('catalog.index', ['store_id' => $store->id]), 'action' => 'Abrir cardápio'],
                ['title' => 'Pagamentos', 'description' => 'Habilite uma forma de pagamento para o cliente.', 'done' => (bool) $hasPayment, 'href' => $settings.'#pagamentos', 'action' => 'Configurar pagamentos'],
                ['title' => 'Primeiro pedido', 'description' => 'Abra o cardápio público e confira a jornada do cliente. Um pedido feito ali é registrado na loja.', 'done' => $hasOrder, 'href' => $menu, 'action' => 'Abrir cardápio público', 'external' => true],
            ];
            $optional = [
                ['title' => 'Horários', 'description' => 'Defina horários semanais ou mantenha a abertura manual.', 'done' => filled($store->weekly_hours), 'href' => $settings.'#horarios', 'action' => 'Configurar horários'],
                ['title' => 'Entrega', 'description' => 'Configure bairros, raio ou áreas no mapa se a loja fizer entregas.', 'done' => $hasDelivery, 'href' => $settings.'#entregas', 'action' => 'Configurar entrega'],
                ['title' => 'Impressão da cozinha', 'description' => 'Configure o agente local se quiser imprimir automaticamente.', 'done' => filled($store->kitchen_printer_token_hash), 'href' => route('kitchen.printer', $store->id), 'action' => 'Configurar impressão'],
            ];
        }

        return response()->view('tenant-setup', compact('stores', 'store', 'steps', 'optional'))
            ->header('Cache-Control', 'private, no-store');
    }
}
