<?php

namespace App\Services\Fiscal;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Collection;
use NFePHP\Common\TimeZoneByUF;
use NFePHP\Common\UFList;
use NFePHP\NFe\Make;
use stdClass;

/**
 * Builds the unsigned NFC-e XML (model 65, layout 4.00) from an order and the store fiscal settings.
 * Amounts are integer cents until the moment they are written to the XML.
 */
class NfceBuilder
{
    /**
     * @param  Collection<int, object>  $items
     * @param  Collection<int|string, object>  $profiles  product fiscal profiles keyed by product id
     * @return array{xml: string, access_key: string, issued_at: string}
     */
    public function build(object $settings, object $order, Collection $items, Collection $profiles, object $document): array
    {
        $lines = $this->lines($order, $items);
        $make = new Make(config('fiscal.schema'));
        $make->setOnlyAscii(true);
        $environment = FiscalCatalog::ENVIRONMENTS[$settings->environment] ?? 2;
        $stateCode = (int) UFList::getCodeByUF($settings->state_code);
        $issuedAt = (new DateTimeImmutable('now', new DateTimeZone(TimeZoneByUF::get($stateCode))))->format('Y-m-d\TH:i:sP');

        $make->taginfNFe($this->std(['versao' => '4.00']));
        $make->tagide($this->std(['cUF' => $stateCode, 'natOp' => 'VENDA AO CONSUMIDOR', 'mod' => 65, 'serie' => $document->series, 'nNF' => $document->number, 'dhEmi' => $issuedAt, 'tpNF' => 1, 'idDest' => 1, 'cMunFG' => $settings->city_ibge_code, 'tpImp' => 4, 'tpEmis' => 1, 'tpAmb' => $environment, 'finNFe' => 1, 'indFinal' => 1, 'indPres' => 1, 'procEmi' => 0, 'verProc' => config('fiscal.software_version')]));
        $make->tagEmit($this->std(['CNPJ' => $settings->cnpj, 'xNome' => $settings->legal_name, 'xFant' => $settings->trade_name ?: null, 'IE' => $settings->state_registration, 'CRT' => (int) $settings->tax_regime]));
        $make->tagenderEmit($this->std(['xLgr' => $settings->street, 'nro' => $settings->street_number, 'xCpl' => $settings->complement ?: null, 'xBairro' => $settings->district, 'cMun' => $settings->city_ibge_code, 'xMun' => $settings->city, 'UF' => $settings->state_code, 'CEP' => $settings->postcode, 'cPais' => '1058', 'xPais' => 'BRASIL', 'fone' => $settings->phone ?: null]));
        if ($document->consumer_document) {
            $consumer = ['xNome' => $document->consumer_name ?: null, 'indIEDest' => 9];
            $consumer[strlen($document->consumer_document) === 14 ? 'CNPJ' : 'CPF'] = $document->consumer_document;
            $make->tagdest($this->std($consumer));
        }

        $itemNumber = 0;
        foreach ($lines as $line) {
            $itemNumber++;
            $fiscal = $this->effective($settings, $profiles->get($line['product_id']));
            $this->require($fiscal['ncm'] !== null && preg_match('/^\d{8}$/', $fiscal['ncm']) === 1, 'Informe o NCM do produto "'.$line['name'].'" ou o NCM padrão da loja.');
            $gross = $line['gross_cents'];
            $make->tagprod($this->std(['item' => $itemNumber, 'cProd' => $line['product_id'] ? (string) $line['product_id'] : 'ITEM'.$itemNumber, 'cEAN' => 'SEM GTIN', 'xProd' => $line['name'], 'NCM' => $fiscal['ncm'], 'CEST' => $fiscal['cest'], 'CFOP' => $fiscal['cfop'], 'uCom' => $fiscal['unit'], 'qCom' => number_format($line['quantity'], 4, '.', ''), 'vUnCom' => FiscalCatalog::money($line['unit_cents']), 'vProd' => FiscalCatalog::money($gross), 'cEANTrib' => 'SEM GTIN', 'uTrib' => $fiscal['unit'], 'qTrib' => number_format($line['quantity'], 4, '.', ''), 'vUnTrib' => FiscalCatalog::money($line['unit_cents']), 'vDesc' => $line['discount_cents'] > 0 ? FiscalCatalog::money($line['discount_cents']) : null, 'vOutro' => $line['other_cents'] > 0 ? FiscalCatalog::money($line['other_cents']) : null, 'indTot' => 1]));
            $make->tagimposto($this->std(['item' => $itemNumber]));
            $this->icms($make, $itemNumber, (int) $settings->tax_regime, $fiscal, $gross - $line['discount_cents'] + $line['other_cents']);
            $this->contribution($make, 'PIS', $itemNumber, $fiscal['pis_cst'], $fiscal['pis_rate'], $gross - $line['discount_cents']);
            $this->contribution($make, 'COFINS', $itemNumber, $fiscal['cofins_cst'], $fiscal['cofins_rate'], $gross - $line['discount_cents']);
        }

        $make->tagtransp($this->std(['modFrete' => 9]));
        $this->payment($make, $order);
        $info = trim(($settings->additional_info ? $settings->additional_info.' ' : '').'Pedido '.$order->id);
        $make->taginfAdic($this->std(['infCpl' => $info]));

        $xml = $make->getXML() ?: $make->montaNFe();
        if ($make->getErrors() !== [] || $xml === '') {
            throw new FiscalException('Dados fiscais incompletos ou inválidos: '.implode(' | ', array_slice($make->getErrors(), 0, 5)));
        }

        return ['xml' => $xml, 'access_key' => $make->getChave(), 'issued_at' => $issuedAt];
    }

    /**
     * Splits discounts and delivery fee proportionally over the items, in cents, so the lines add up to the order total.
     *
     * @param  Collection<int, object>  $items
     * @return array<int, array{product_id: int|null, name: string, quantity: int, unit_cents: int, gross_cents: int, discount_cents: int, other_cents: int}>
     */
    public function lines(object $order, Collection $items): array
    {
        $this->require($items->isNotEmpty(), 'O pedido não tem itens para emitir.');
        $lines = [];
        foreach ($items as $item) {
            $productId = $item->product_id ?? null;
            if (! $productId && ! empty($item->reorder_entry)) {
                $entry = json_decode($item->reorder_entry, true);
                $productId = is_array($entry) ? ($entry['entry']['product_id'] ?? null) : null;
            }
            $lines[] = ['product_id' => $productId ? (int) $productId : null, 'name' => mb_substr(trim((string) $item->name), 0, 120), 'quantity' => (int) $item->quantity, 'unit_cents' => (int) $item->unit_cents, 'gross_cents' => (int) $item->unit_cents * (int) $item->quantity, 'discount_cents' => 0, 'other_cents' => 0];
        }
        $gross = array_sum(array_column($lines, 'gross_cents'));
        $total = (int) $order->total_cents;
        $discount = max(0, (int) ($order->discount_cents ?? 0));
        $fee = max(0, (int) ($order->fee_cents ?? 0));
        if ($gross - $discount + $fee !== $total) {
            $difference = $total - $gross;
            [$discount, $fee] = $difference >= 0 ? [0, $difference] : [-$difference, 0];
        }
        $this->require($discount < $gross || $gross === 0, 'O desconto do pedido é maior que o valor dos itens.');
        $lines = $this->share($lines, 'discount_cents', $discount, $gross);
        $lines = $this->share($lines, 'other_cents', $fee, $gross);
        foreach ($lines as $line) {
            $this->require($line['gross_cents'] - $line['discount_cents'] >= 0, 'O desconto do pedido excede o valor de um item.');
        }

        return $lines;
    }

    /**
     * Spreads an amount over the lines in proportion to their value, giving the rounding remainder to the last line.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function share(array $lines, string $key, int $amount, int $gross): array
    {
        if ($amount === 0) {
            return $lines;
        }
        $remaining = $amount;
        $last = array_key_last($lines);
        foreach ($lines as $index => $line) {
            $share = $index === $last ? $remaining : (int) floor($amount * $line['gross_cents'] / $gross);
            $lines[$index][$key] = $share;
            $remaining -= $share;
        }

        return $lines;
    }

    /**
     * Product values override the store defaults field by field.
     *
     * @return array{ncm: string|null, cest: string|null, cfop: string, origin: int, icms_code: string, icms_rate: float, pis_cst: string, pis_rate: float, cofins_cst: string, cofins_rate: float, unit: string}
     */
    public function effective(object $settings, ?object $profile): array
    {
        $pick = fn (string $field, mixed $default): mixed => $profile && $profile->{$field} !== null && $profile->{$field} !== '' ? $profile->{$field} : $default;

        return [
            'ncm' => $pick('ncm', $settings->default_ncm ?: null),
            'cest' => $profile?->cest ?: null,
            'cfop' => (string) $pick('cfop', $settings->default_cfop),
            'origin' => (int) $pick('origin', $settings->default_origin),
            'icms_code' => (string) $pick('icms_code', $settings->default_icms_code),
            'icms_rate' => (float) $pick('icms_rate', $settings->default_icms_rate),
            'pis_cst' => (string) $pick('pis_cst', $settings->default_pis_cst),
            'pis_rate' => (float) $pick('pis_rate', $settings->default_pis_rate),
            'cofins_cst' => (string) $pick('cofins_cst', $settings->default_cofins_cst),
            'cofins_rate' => (float) $pick('cofins_rate', $settings->default_cofins_rate),
            'unit' => (string) $pick('unit', $settings->default_unit),
        ];
    }

    /**
     * @param  array<string, mixed>  $fiscal
     */
    private function icms(Make $make, int $item, int $regime, array $fiscal, int $baseCents): void
    {
        $allowed = FiscalCatalog::icmsCodesFor($regime);
        $this->require(in_array($fiscal['icms_code'], $allowed, true), 'O código de ICMS '.$fiscal['icms_code'].' não é aceito para o regime tributário da loja. Use um destes: '.implode(', ', $allowed).'.');
        if (FiscalCatalog::isSimples($regime)) {
            $make->tagICMSSN($this->std(['item' => $item, 'orig' => $fiscal['origin'], 'CSOSN' => $fiscal['icms_code']]));

            return;
        }
        if ($fiscal['icms_code'] === '00') {
            $value = (int) round($baseCents * $fiscal['icms_rate'] / 100);
            $make->tagICMS($this->std(['item' => $item, 'orig' => $fiscal['origin'], 'CST' => '00', 'modBC' => 3, 'vBC' => FiscalCatalog::money($baseCents), 'pICMS' => number_format($fiscal['icms_rate'], 4, '.', ''), 'vICMS' => FiscalCatalog::money($value)]));

            return;
        }
        $make->tagICMS($this->std(['item' => $item, 'orig' => $fiscal['origin'], 'CST' => $fiscal['icms_code']]));
    }

    private function contribution(Make $make, string $kind, int $item, string $cst, float $rate, int $baseCents): void
    {
        $this->require(in_array($cst, FiscalCatalog::pisCofinsCsts(), true), 'O CST de '.$kind.' '.$cst.' não é aceito.');
        $fields = ['item' => $item, 'CST' => $cst];
        if (in_array($cst, FiscalCatalog::PIS_COFINS_RATE_CSTS, true)) {
            $fields += ['vBC' => FiscalCatalog::money($baseCents), 'p'.$kind => number_format($rate, 4, '.', ''), 'v'.$kind => FiscalCatalog::money((int) round($baseCents * $rate / 100))];
        } elseif (in_array($cst, FiscalCatalog::PIS_COFINS_OTHER_CSTS, true)) {
            $fields += ['vBC' => '0.00', 'p'.$kind => '0.0000', 'v'.$kind => '0.00'];
        }
        $kind === 'PIS' ? $make->tagPIS($this->std($fields)) : $make->tagCOFINS($this->std($fields));
    }

    private function payment(Make $make, object $order): void
    {
        $total = (int) $order->total_cents;
        $method = (string) $order->payment_method;
        $change = $method === 'cash' && (int) ($order->change_for_cents ?? 0) > $total ? (int) $order->change_for_cents - $total : 0;
        $make->tagpag($this->std(['vTroco' => $change > 0 ? FiscalCatalog::money($change) : null]));
        $detail = match (true) {
            $method === 'cash' => ['tPag' => '01'],
            $method === 'pix' => ['tPag' => '17', 'tpIntegra' => 2],
            $method === 'card' => ['tPag' => '99', 'xPag' => 'Cartao'],
            default => ['tPag' => '99', 'xPag' => 'Pagamento online'],
        };
        $make->tagdetPag($this->std($detail + ['vPag' => FiscalCatalog::money($total + $change)]));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function std(array $values): stdClass
    {
        return (object) array_filter($values, fn ($value) => $value !== null);
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new FiscalException($message);
        }
    }
}
