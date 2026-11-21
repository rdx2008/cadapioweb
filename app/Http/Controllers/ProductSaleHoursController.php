<?php

namespace App\Http\Controllers;

use App\Services\Inventory;
use App\Services\ProductSaleHours;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductSaleHoursController extends Controller
{
    public function edit(Request $request, int $id, Inventory $access, ProductSaleHours $availability): Response
    {
        $user = $access->member($request->user());
        $product = DB::table('products')->where('tenant_id', $user->tenant_id)->where('id', $id)->firstOrFail();
        $store = DB::table('stores')->where('tenant_id', $user->tenant_id)->where('id', $product->store_id)->firstOrFail();
        $hours = json_decode($product->sale_hours ?? 'null', true);
        $availableNow = $availability->isAvailable($product, $store);

        return response()->view('catalog.sale-hours', compact('product', 'store', 'hours', 'availableNow'))->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, int $id, Inventory $access): RedirectResponse
    {
        $rules = ['limited' => 'required|boolean', 'revision' => 'required|integer|min:0|max:1000000000', 'confirmed' => 'accepted', 'hours' => 'required|array:0,1,2,3,4,5,6|size:7', 'hours.*' => 'required|array:enabled,opens_at,closes_at,second_opens_at,second_closes_at',
            'hours.*.enabled' => 'required|boolean', 'hours.*.opens_at' => 'required|date_format:H:i', 'hours.*.closes_at' => 'required|date_format:H:i'];
        foreach (range(0, 6) as $day) {
            $rules['hours.'.$day.'.second_opens_at'] = 'nullable|required_with:hours.'.$day.'.second_closes_at|date_format:H:i';
            $rules['hours.'.$day.'.second_closes_at'] = 'nullable|required_with:hours.'.$day.'.second_opens_at|date_format:H:i';
        }
        $data = $request->validate($rules);
        if ($data['limited'] && ! collect($data['hours'])->contains(fn (array $window): bool => (bool) $window['enabled'])) {
            throw ValidationException::withMessages(['hours' => 'Marque pelo menos um dia para vender por horário. Para uma pausa completa, use a disponibilidade do produto.']);
        }
        DB::transaction(function () use ($request, $id, $access, $data): void {
            $user = $access->member($request->user(), true);
            $identity = DB::table('products')->where('tenant_id', $user->tenant_id)->where('id', $id)->firstOrFail();
            DB::table('stores')->where('tenant_id', $user->tenant_id)->where('id', $identity->store_id)->lockForUpdate()->firstOrFail();
            $product = DB::table('products')->where('tenant_id', $user->tenant_id)->where('store_id', $identity->store_id)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($product->sale_hours_revision === (int) $data['revision'], 409, 'Os horários mudaram. Atualize a página e confira antes de salvar.');
            $windows = [];
            foreach (range(0, 6) as $day) {
                $window = $data['hours'][$day];
                $windows[] = ['enabled' => (bool) $window['enabled'], 'opens_at' => $window['opens_at'], 'closes_at' => $window['closes_at'], 'second_opens_at' => $window['second_opens_at'] ?? null, 'second_closes_at' => $window['second_closes_at'] ?? null];
            }
            DB::table('products')->where('id', $id)->update(['sale_hours' => $data['limited'] ? json_encode($windows, JSON_THROW_ON_ERROR) : null, 'sale_hours_revision' => $product->sale_hours_revision + 1, 'updated_at' => now()]);
            Audit::record('catalog.sale_hours', ['product_id' => $id, 'store_id' => $product->store_id, 'limited' => (bool) $data['limited'], 'hours' => $data['limited'] ? $windows : null, 'revision' => $product->sale_hours_revision + 1], $user->tenant_id);
        }, 3);

        return redirect()->route('sale-hours.edit', $id)->with('success', 'Horários de venda salvos. Pedidos já confirmados permanecem iguais.');
    }
}
