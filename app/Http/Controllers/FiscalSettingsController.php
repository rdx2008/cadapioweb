<?php

namespace App\Http\Controllers;

use App\Services\Fiscal\FiscalCatalog;
use App\Services\Fiscal\FiscalCertificates;
use App\Services\Fiscal\FiscalDocuments;
use App\Services\Fiscal\FiscalException;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FiscalSettingsController extends Controller
{
    private function store(Request $request, int $id): object
    {
        return DB::table('stores')->where('tenant_id', $request->user()->tenant_id)->where('id', $id)->firstOrFail();
    }

    private function back(int $storeId, string $message): RedirectResponse
    {
        return redirect(route('stores.edit', $storeId).'#fiscal')->with('success', $message);
    }

    public function save(Request $request, int $id): RedirectResponse
    {
        $store = $this->store($request, $id);
        $request->merge($this->normalized($request));
        $regime = (int) $request->input('tax_regime');
        $data = $request->validate([
            'settings_section' => 'nullable|in:fiscal',
            'enabled' => 'required|boolean',
            'environment' => ['required', Rule::in(array_keys(FiscalCatalog::ENVIRONMENTS))],
            'emission_mode' => 'required|in:manual,automatic',
            'confirm_production' => 'nullable|boolean',
            'legal_name' => 'nullable|string|max:120', 'trade_name' => 'nullable|string|max:120',
            'cnpj' => ['nullable', 'digits:14', fn ($attribute, $value, $fail) => FiscalCatalog::validCnpj($value) ? null : $fail('Informe um CNPJ válido.')],
            'state_registration' => ['nullable', 'string', 'max:20', 'regex:/^(ISENTO|\d{2,20})$/D'],
            'tax_regime' => 'required|integer|in:1,2,3,4',
            'street' => 'nullable|string|max:120', 'street_number' => 'nullable|string|max:20', 'complement' => 'nullable|string|max:60', 'district' => 'nullable|string|max:80', 'city' => 'nullable|string|max:80',
            'city_ibge_code' => 'nullable|digits:7', 'state_code' => ['nullable', Rule::in(FiscalCatalog::STATES)], 'postcode' => 'nullable|digits:8', 'phone' => 'nullable|digits_between:8,14',
            'csc_id' => 'nullable|digits_between:1,6', 'csc' => 'nullable|string|max:64',
            'series' => 'required|integer|min:1|max:999', 'next_number' => 'required|integer|min:1|max:999999999',
            'additional_info' => 'nullable|string|max:500',
            'default_ncm' => 'nullable|digits:8', 'default_cfop' => 'required|digits:4',
            'default_origin' => ['required', Rule::in(array_keys(FiscalCatalog::ORIGINS))],
            'default_icms_code' => ['required', Rule::in(FiscalCatalog::icmsCodesFor($regime))],
            'default_icms_rate' => 'required|numeric|between:0,100',
            'default_pis_cst' => ['required', Rule::in(FiscalCatalog::pisCofinsCsts())], 'default_pis_rate' => 'required|numeric|between:0,100',
            'default_cofins_cst' => ['required', Rule::in(FiscalCatalog::pisCofinsCsts())], 'default_cofins_rate' => 'required|numeric|between:0,100',
            'default_unit' => 'required|string|min:1|max:6',
        ], ['default_icms_code.in' => 'Para este regime tributário, o código de ICMS deve ser um destes: '.implode(', ', FiscalCatalog::icmsCodesFor($regime)).'.']);
        DB::transaction(function () use ($request, $store, $data): void {
            DB::table('stores')->where('id', $store->id)->lockForUpdate()->firstOrFail();
            $current = DB::table('store_fiscal_settings')->where('store_id', $store->id)->lockForUpdate()->first();
            if ($data['environment'] === 'producao' && (! $current || $current->environment !== 'producao') && empty($data['confirm_production'])) {
                throw ValidationException::withMessages(['confirm_production' => 'Confirme que a loja está pronta para emitir notas com valor fiscal.']);
            }
            if ($current && $current->certificate_cnpj && ! empty($data['cnpj']) && substr($current->certificate_cnpj, 0, 8) !== substr($data['cnpj'], 0, 8)) {
                throw ValidationException::withMessages(['cnpj' => 'O CNPJ não confere com o do certificado já enviado. Envie o certificado da empresa correta.']);
            }
            $changedNumbering = ! $current || $current->environment !== $data['environment'] || (int) $current->series !== (int) $data['series'];
            $used = (int) DB::table('fiscal_documents')->where('store_id', $store->id)->where('environment', $data['environment'])->where('series', $data['series'])->max('number');
            $number = (int) $data['next_number'];
            if ($changedNumbering && (! $request->boolean('next_number_touched') || $number <= $used)) {
                $number = $used + 1;
            }
            if ($number <= $used) {
                throw ValidationException::withMessages(['next_number' => 'O número '.$number.' já foi usado nesta série e ambiente. O próximo disponível é '.($used + 1).'.']);
            }
            $values = collect($data)->only(['enabled', 'environment', 'emission_mode', 'legal_name', 'trade_name', 'cnpj', 'state_registration', 'tax_regime', 'street', 'street_number', 'complement', 'district', 'city', 'city_ibge_code', 'state_code', 'postcode', 'phone', 'csc_id', 'series', 'additional_info', 'default_ncm', 'default_cfop', 'default_origin', 'default_icms_code', 'default_icms_rate', 'default_pis_cst', 'default_pis_rate', 'default_cofins_cst', 'default_cofins_rate', 'default_unit'])->all();
            $values['enabled'] = (bool) $values['enabled'];
            $values['next_number'] = $number;
            $values['automatic_since'] = $data['emission_mode'] === 'automatic' ? ($current && $current->emission_mode === 'automatic' && $current->automatic_since ? $current->automatic_since : now()) : null;
            if (! empty($data['csc'])) {
                $values['csc'] = Crypt::encryptString($data['csc']);
            }
            if ($current) {
                DB::table('store_fiscal_settings')->where('id', $current->id)->update($values + ['updated_at' => now()]);
            } else {
                DB::table('store_fiscal_settings')->insert($values + ['tenant_id' => $store->tenant_id, 'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            Audit::record('fiscal.settings', ['store_id' => $store->id, 'enabled' => $values['enabled'], 'environment' => $values['environment'], 'emission_mode' => $values['emission_mode'], 'csc_changed' => ! empty($data['csc'])], $store->tenant_id);
        });

        return $this->back($store->id, 'Dados fiscais salvos.');
    }

    public function certificate(Request $request, int $id, FiscalCertificates $certificates): RedirectResponse
    {
        $store = $this->store($request, $id);
        $request->validate(['certificate' => 'required|file|max:200', 'certificate_password' => 'required|string|max:200']);
        DB::transaction(function () use ($request, $store, $certificates): void {
            DB::table('stores')->where('id', $store->id)->lockForUpdate()->firstOrFail();
            $settings = DB::table('store_fiscal_settings')->where('store_id', $store->id)->lockForUpdate()->first();
            if (! $settings) {
                DB::table('store_fiscal_settings')->insert(['tenant_id' => $store->tenant_id, 'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()]);
                $settings = DB::table('store_fiscal_settings')->where('store_id', $store->id)->first();
            }
            try {
                $info = $certificates->store($settings, (string) file_get_contents($request->file('certificate')->getRealPath()), (string) $request->input('certificate_password'));
            } catch (FiscalException $e) {
                throw ValidationException::withMessages(['certificate' => $e->getMessage()]);
            }
            Audit::record('fiscal.certificate', ['store_id' => $store->id, 'cnpj' => $info['cnpj'], 'valid_until' => $info['valid_until']], $store->tenant_id);
        });

        return $this->back($store->id, 'Certificado digital guardado com segurança.');
    }

    public function status(Request $request, int $id, FiscalDocuments $documents): RedirectResponse
    {
        $store = $this->store($request, $id);
        $settings = $documents->settingsFor($store->id);
        if (! $settings) {
            throw ValidationException::withMessages(['status' => 'Salve os dados fiscais da loja antes de testar a conexão.']);
        }
        $result = $documents->testConnection($settings);
        if (! $result['ok']) {
            return redirect(route('stores.edit', $store->id).'#fiscal')->withErrors(['status' => 'Teste com a SEFAZ falhou: '.$result['message']]);
        }

        return $this->back($store->id, 'A SEFAZ respondeu: '.$result['message'].'.');
    }

    /**
     * Accepts Brazilian number formats typed by people: comma decimals, dotted NCM, masked CNPJ and CEP.
     *
     * @return array<string, mixed>
     */
    private function normalized(Request $request): array
    {
        $merge = [];
        foreach (['cnpj', 'postcode', 'phone', 'default_ncm'] as $field) {
            if ($request->has($field)) {
                $merge[$field] = FiscalCatalog::digits($request->input($field)) ?: null;
            }
        }
        foreach (['default_icms_rate', 'default_pis_rate', 'default_cofins_rate'] as $field) {
            if ($request->has($field)) {
                $merge[$field] = str_replace(',', '.', trim((string) $request->input($field)));
            }
        }
        if ($request->has('state_code')) {
            $merge['state_code'] = strtoupper(trim((string) $request->input('state_code'))) ?: null;
        }
        if ($request->has('state_registration')) {
            $merge['state_registration'] = strtoupper(preg_replace('/[\s.\-\/]/', '', (string) $request->input('state_registration'))) ?: null;
        }
        if ($request->has('fiscal_environment')) {
            $merge['environment'] = $request->input('fiscal_environment');
        }
        $merge['next_number_touched'] = $request->has('next_number') && (string) $request->input('next_number') !== (string) $request->input('next_number_original') ? 1 : 0;

        return $merge;
    }
}
