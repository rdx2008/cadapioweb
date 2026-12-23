<?php

namespace App\Services\Fiscal;

/**
 * Closed lists of fiscal codes accepted by the NFC-e builder. The store accountant chooses the values.
 */
class FiscalCatalog
{
    public const ORIGINS = [0 => 'Nacional', 1 => 'Estrangeira, importação direta', 2 => 'Estrangeira, adquirida no mercado interno', 3 => 'Nacional, importação entre 40% e 70%', 4 => 'Nacional, processos produtivos básicos', 5 => 'Nacional, importação até 40%', 6 => 'Estrangeira, importação direta sem similar', 7 => 'Estrangeira, mercado interno sem similar', 8 => 'Nacional, importação acima de 70%'];

    public const SIMPLES_REGIMES = [1, 2, 4];

    public const CSOSN_CODES = ['102', '103', '300', '400', '500'];

    public const CST_ICMS_CODES = ['00', '40', '41', '50', '60'];

    public const PIS_COFINS_RATE_CSTS = ['01', '02'];

    public const PIS_COFINS_EXEMPT_CSTS = ['04', '05', '06', '07', '08', '09'];

    public const PIS_COFINS_OTHER_CSTS = ['49', '99'];

    public const ENVIRONMENTS = ['homologacao' => 2, 'producao' => 1];

    public const STATUSES = ['pending' => 'Aguardando envio', 'processing' => 'Aguardando a SEFAZ', 'authorized' => 'Autorizada', 'rejected' => 'Rejeitada', 'denied' => 'Denegada', 'cancelled' => 'Cancelada'];

    public const STATES = ['AC', 'AL', 'AM', 'AP', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MG', 'MS', 'MT', 'PA', 'PB', 'PE', 'PI', 'PR', 'RJ', 'RN', 'RO', 'RR', 'RS', 'SC', 'SE', 'SP', 'TO'];

    /**
     * @return array<int, string>
     */
    public static function pisCofinsCsts(): array
    {
        return array_merge(self::PIS_COFINS_RATE_CSTS, self::PIS_COFINS_EXEMPT_CSTS, self::PIS_COFINS_OTHER_CSTS);
    }

    /**
     * @return array<int, string>
     */
    public static function icmsCodesFor(int $taxRegime): array
    {
        return in_array($taxRegime, self::SIMPLES_REGIMES, true) ? self::CSOSN_CODES : self::CST_ICMS_CODES;
    }

    public static function isSimples(int $taxRegime): bool
    {
        return in_array($taxRegime, self::SIMPLES_REGIMES, true);
    }

    public static function digits(?string $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }

    public static function validCnpj(string $cnpj): bool
    {
        if (! preg_match('/^\d{14}$/', $cnpj) || preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }
        foreach ([12, 13] as $length) {
            $sum = 0;
            $weight = $length - 7;
            for ($position = 0; $position < $length; $position++) {
                $sum += (int) $cnpj[$position] * $weight;
                $weight = $weight === 2 ? 9 : $weight - 1;
            }
            $digit = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
            if ((int) $cnpj[$length] !== $digit) {
                return false;
            }
        }

        return true;
    }

    public static function validCpf(string $cpf): bool
    {
        if (! preg_match('/^\d{11}$/', $cpf) || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }
        foreach ([9, 10] as $length) {
            $sum = 0;
            for ($position = 0; $position < $length; $position++) {
                $sum += (int) $cpf[$position] * ($length + 1 - $position);
            }
            $digit = ($sum * 10) % 11 % 10;
            if ((int) $cpf[$length] !== $digit) {
                return false;
            }
        }

        return true;
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
