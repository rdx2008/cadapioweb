<?php

namespace App\Http\Controllers;

use App\Services\Inventory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventoryLossReportController extends Controller
{
    private function data(Request $request, Inventory $inventory): array
    {
        $user = $inventory->member($request->user());
        $filters = $request->validate(['store_id' => 'nullable|integer|min:1',
            'start' => 'nullable|date_format:Y-m-d|after_or_equal:1970-01-01|before_or_equal:2100-12-31',
            'end' => 'nullable|date_format:Y-m-d|after_or_equal:1970-01-01|before_or_equal:2100-12-31']);
        $stores = DB::table('stores')->where('tenant_id', $user->tenant_id)->orderBy('name')->get();
        $store = isset($filters['store_id']) ? $stores->firstWhere('id', (int) $filters['store_id']) : $stores->first();
        abort_if(isset($filters['store_id']) && ! $store, 404);
        $timezone = $store?->timezone ?? 'America/Sao_Paulo';
        $today = Carbon::today($timezone);
        $start = isset($filters['start']) ? Carbon::parse($filters['start'], $timezone)->startOfDay() : $today->copy()->subDays(29);
        $end = isset($filters['end']) ? Carbon::parse($filters['end'], $timezone)->startOfDay() : $today->copy();
        if ($start->gt($end) || $end->gt($today) || $start->diffInDays($end) > 365) {
            throw ValidationException::withMessages(['start' => 'Selecione até 366 dias, encerrados até hoje.']);
        }

        $rows = DB::table('inventory_movements as movement')->where('movement.tenant_id', $user->tenant_id)
            ->where('movement.store_id', $store?->id ?? 0)->where('movement.kind', 'out')
            ->where(fn ($query) => $query->whereNotNull('movement.order_id')->orWhereNotNull('movement.loss_type'))
            ->where('movement.created_at', '>=', $start->copy()->utc())
            ->where('movement.created_at', '<', $end->copy()->addDay()->utc());
        $summary = (clone $rows)->groupBy('movement.loss_type')
            ->selectRaw('movement.loss_type, COUNT(*) AS movements, COUNT(*) - COUNT(movement.value_cents) AS unvalued, COALESCE(SUM(movement.value_cents), 0) AS cost_cents')
            ->get();
        $production = $summary->firstWhere('loss_type', null);
        $losses = $summary->whereNotNull('loss_type');
        $rows->join('users', 'users.id', '=', 'movement.user_id')
            ->select('movement.*', 'users.name as operator');

        return compact('stores', 'store', 'timezone', 'start', 'end', 'filters', 'rows', 'production', 'losses');
    }

    public function index(Request $request, Inventory $inventory): Response
    {
        $data = $this->data($request, $inventory);
        $data['movements'] = $data['rows']->orderByDesc('movement.created_at')->orderByDesc('movement.id')->paginate(30)->appends($data['filters']);

        return response()->view('inventory.consumption', $data)->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, Inventory $inventory): StreamedResponse
    {
        $data = $this->data($request, $inventory);

        return response()->streamDownload(function () use ($data): void {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, ['Data '.$data['timezone'], 'Insumo', 'Tipo', 'Quantidade', 'Unidade', 'Custo apurado R$', 'Pedido', 'Motivo', 'Responsável'], ';', '"', '');
            foreach ($data['rows']->orderBy('movement.id')->lazy(250) as $movement) {
                fputcsv($file, [
                    Carbon::parse($movement->created_at, 'UTC')->timezone($data['timezone'])->format('d/m/Y H:i'),
                    $this->spreadsheetText($movement->item_name), $movement->loss_type ? Inventory::LOSS_TYPES[$movement->loss_type] : 'Produção',
                    number_format($movement->quantity / 1000, 3, ',', ''), $movement->unit,
                    $movement->value_cents === null ? '' : number_format($movement->value_cents / 100, 2, ',', ''),
                    $movement->order_id, $this->spreadsheetText($movement->reason), $this->spreadsheetText($movement->operator),
                ], ';', '"', '');
            }
            fclose($file);
        }, 'consumo-e-perdas-'.$data['start']->format('Ymd').'-'.$data['end']->format('Ymd').'.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function spreadsheetText(string $value): string
    {
        return preg_match('/^(?:[\s\p{Cf}]*[=+\-@]|[\t\r\n])/u', $value) === 1 ? "'".$value : $value;
    }
}
