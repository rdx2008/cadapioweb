<?php

namespace App\Http\Controllers;

use App\Services\Fiscal\FiscalCatalog;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductFiscalController extends Controller
{
    private function product(Request $request, int $id): object
    {
        return DB::table('products')->where('tenant_id', $request->user()->tenant_id)->where('id', $id)->firstOrFail();
    }

    public function edit(Request $request, int $id): Response
    {
        $product = $this->product($request, $id);
        $store = DB::table('stores')->where('tenant_id', $product->tenant_id)->where('id', $product->store_id)->firstOrFail();

        return response()->view('catalog.product-fiscal', ['product' => $product, 'store' => $store, 'settings' => DB::table('store_fiscal_settings')->where('store_id', $store->id)->first(), 'profile' => DB::table('product_fiscal_profiles')->where('product_id', $product->id)->first()])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, int $id): RedirectResponse
    {
        $product = $this->product($request, $id);
        $settings = DB::table('store_fiscal_settings')->where('store_id', $product->store_id)->first();
        $regime = (int) ($settings->tax_regime ?? 1);
        $merge = [];
        foreach (['ncm', 'cest'] as $field) {
            $merge[$field] = FiscalCatalog::digits($request->input($field)) ?: null;
        }
        foreach (['icms_rate', 'pis_rate', 'cofins_rate'] as $field) {
            $merge[$field] = str_replace(',', '.', trim((string) $request->input($field)));
        }
        $request->merge($merge);
        $data = $request->validate([
            'ncm' => 'nullable|digits:8', 'cest' => 'nullable|digits:7', 'cfop' => 'nullable|digits:4',
            'origin' => ['nullable', Rule::in(array_keys(FiscalCatalog::ORIGINS))],
            'icms_code' => ['nullable', Rule::in(FiscalCatalog::icmsCodesFor($regime))], 'icms_rate' => 'nullable|numeric|between:0,100',
            'pis_cst' => ['nullable', Rule::in(FiscalCatalog::pisCofinsCsts())], 'pis_rate' => 'nullable|numeric|between:0,100',
            'cofins_cst' => ['nullable', Rule::in(FiscalCatalog::pisCofinsCsts())], 'cofins_rate' => 'nullable|numeric|between:0,100',
            'unit' => 'nullable|string|max:6',
        ], ['icms_code.in' => 'Para o regime tributário da loja, o código de ICMS deve ser um destes: '.implode(', ', FiscalCatalog::icmsCodesFor($regime)).'.']);
        $values = array_map(fn ($value) => $value === '' ? null : $value, $data);
        DB::transaction(function () use ($product, $values): void {
            DB::table('products')->where('id', $product->id)->lockForUpdate()->firstOrFail();
            $exists = DB::table('product_fiscal_profiles')->where('product_id', $product->id)->exists();
            if (collect($values)->filter(fn ($value) => $value !== null)->isEmpty()) {
                DB::table('product_fiscal_profiles')->where('product_id', $product->id)->delete();
            } elseif ($exists) {
                DB::table('product_fiscal_profiles')->where('product_id', $product->id)->update($values + ['updated_at' => now()]);
            } else {
                DB::table('product_fiscal_profiles')->insert($values + ['tenant_id' => $product->tenant_id, 'product_id' => $product->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            Audit::record('fiscal.product_profile', ['product_id' => $product->id], $product->tenant_id);
        });

        return redirect()->route('product-fiscal.edit', $id)->with('success', 'Dados fiscais do produto salvos.');
    }
}
