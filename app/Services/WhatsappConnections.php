<?php

namespace App\Services;

use App\Support\Audit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Connection life cycle of a store WhatsApp number: state, number check, disconnect and periodic reconciliation.
 * Statuses: pending, connecting, connected, disconnected and number_mismatch.
 */
class WhatsappConnections
{
    public const LABELS = ['pending' => 'Aguardando conexão', 'connecting' => 'Aguardando a leitura do QR Code', 'connected' => 'Conectado', 'disconnected' => 'Desconectado', 'number_mismatch' => 'Número diferente do informado'];

    public function __construct(private EvolutionService $evolution) {}

    public static function label(string $status): string
    {
        return self::LABELS[$status] ?? self::LABELS['pending'];
    }

    /**
     * True when both numbers are the same line. Brazilian mobile numbers may appear with or without the ninth digit.
     */
    public static function samePhone(string $a, string $b): bool
    {
        $a = preg_replace('/\D+/', '', $a);
        $b = preg_replace('/\D+/', '', $b);
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        $strip = function (string $number): string {
            if (str_starts_with($number, '55') && strlen($number) === 13 && $number[4] === '9') {
                return substr($number, 0, 4).substr($number, 5);
            }

            return $number;
        };

        return $strip($a) === $strip($b);
    }

    public function find(int $tenantId, int $id): object
    {
        return DB::table('whatsapp_connections')->where('tenant_id', $tenantId)->where('id', $id)->firstOrFail();
    }

    /**
     * @return array<int, object>
     */
    public function events(int $connectionId, int $limit = 8): array
    {
        return DB::table('whatsapp_connection_events')->where('connection_id', $connectionId)->orderByDesc('id')->limit($limit)->get()->all();
    }

    /**
     * Applies a state reported by the server, by webhook or by a query, and returns the updated row.
     */
    public function applyState(int $connectionId, ?string $state, string $source): object
    {
        return DB::transaction(function () use ($connectionId, $state, $source): object {
            $connection = DB::table('whatsapp_connections')->where('id', $connectionId)->lockForUpdate()->firstOrFail();
            $update = ['last_event_at' => now(), 'updated_at' => now()];
            if ($state === 'open') {
                $update += $this->checkNumber($connection);
            } elseif ($state === 'close' || $state === null) {
                $update += $this->closedUpdate($connection, $state === null && $connection->status === 'pending');
            } elseif ($state === 'connecting' && ! in_array($connection->status, ['connected', 'number_mismatch'], true)) {
                $update['status'] = 'connecting';
            }
            if (isset($update['status']) && $update['status'] !== $connection->status) {
                $this->record($connection->id, $update['status'], $this->describe($update['status'], $source, $update['connected_phone'] ?? null));
            }
            DB::table('whatsapp_connections')->where('id', $connectionId)->update($update);

            return DB::table('whatsapp_connections')->find($connectionId);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function closedUpdate(object $connection, bool $neverConnected): array
    {
        if ($neverConnected || in_array($connection->status, ['disconnected', 'connecting'], true)) {
            return [];
        }

        return ['status' => 'disconnected', 'disconnected_at' => now()];
    }

    /**
     * An open session is only accepted as the store number after the account that scanned the QR code is confirmed.
     *
     * @return array<string, mixed>
     */
    private function checkNumber(object $connection): array
    {
        if ($connection->status === 'connected' && $connection->connected_phone) {
            return ['status' => 'connected', 'last_error' => null];
        }
        try {
            $account = $this->evolution->account($connection->instance);
        } catch (Throwable) {
            $account = ['phone' => null, 'name' => null];
        }
        if ($account['phone'] !== null && ! self::samePhone($account['phone'], $connection->phone)) {
            return ['status' => 'number_mismatch', 'connected_phone' => $account['phone'], 'profile_name' => $account['name'], 'last_error' => 'O número conectado ('.$account['phone'].') é diferente do informado ('.$connection->phone.'). Desconecte e leia o QR Code com o número correto.'];
        }

        return ['status' => 'connected', 'connected_phone' => $account['phone'] ?? $connection->connected_phone, 'profile_name' => $account['name'] ?? $connection->profile_name, 'connected_at' => $connection->status === 'connected' ? $connection->connected_at : now(), 'disconnected_at' => null, 'last_error' => null];
    }

    private function describe(string $status, string $source, ?string $phone): string
    {
        return match ($status) {
            'connected' => 'Conectado'.($phone ? ' com o número '.$phone : '').'.',
            'disconnected' => 'A sessão do WhatsApp foi encerrada ('.($source === 'webhook' ? 'aviso do servidor' : 'verificação automática').').',
            'number_mismatch' => 'O número lido no QR Code é diferente do informado.',
            'connecting' => 'Aguardando a leitura do QR Code.',
            default => 'Situação atualizada.',
        };
    }

    private function record(int $connectionId, string $kind, string $message): void
    {
        DB::table('whatsapp_connection_events')->insert(['connection_id' => $connectionId, 'kind' => $kind, 'message' => $message, 'created_at' => now()]);
    }

    /**
     * Asks the server for the current state. A server that cannot answer never changes the stored status.
     */
    public function refresh(object $connection): object
    {
        if ($connection->mode !== 'qr') {
            return $connection;
        }
        try {
            $state = $this->evolution->state($connection->instance);
        } catch (ValidationException|ConnectionException|RequestException $e) {
            DB::table('whatsapp_connections')->where('id', $connection->id)->update(['last_checked_at' => now(), 'last_error' => 'O servidor do WhatsApp não respondeu à verificação.', 'updated_at' => now()]);

            return DB::table('whatsapp_connections')->find($connection->id);
        }
        DB::table('whatsapp_connections')->where('id', $connection->id)->update(['last_checked_at' => now()]);

        return $this->applyState($connection->id, $state, 'check');
    }

    /**
     * Ends the session on the server and marks the connection as disconnected.
     */
    public function disconnect(object $connection, ?int $userId = null): object
    {
        if ($connection->mode === 'qr') {
            try {
                $this->evolution->logout($connection->instance);
            } catch (ConnectionException|RequestException) {
                throw ValidationException::withMessages(['whatsapp' => 'O servidor do WhatsApp não respondeu. A conexão continua como estava; tente novamente.']);
            }
        }
        DB::table('whatsapp_connections')->where('id', $connection->id)->update(['status' => 'disconnected', 'disconnected_at' => now(), 'last_error' => null, 'updated_at' => now()]);
        $this->record($connection->id, 'disconnected', 'Desconectado pelo painel.');
        Audit::record('whatsapp.disconnected', ['connection_id' => $connection->id, 'store_id' => $connection->store_id, 'by' => $userId], $connection->tenant_id);

        return DB::table('whatsapp_connections')->find($connection->id);
    }

    /**
     * Checks every active QR connection and returns how many were looked at.
     */
    public function reconcile(int $limit = 40): int
    {
        if (! $this->evolution->isConfigured()) {
            return 0;
        }
        $ids = DB::table('whatsapp_connections')->where('mode', 'qr')->whereIn('status', ['connected', 'connecting', 'number_mismatch'])->where(fn ($query) => $query->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', now()->subSeconds(50)))->orderBy('last_checked_at')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $this->refresh(DB::table('whatsapp_connections')->find($id));
        }

        return $ids->count();
    }

    /**
     * Connections of the company that used to work and now need attention.
     *
     * @return Collection<int, object>
     */
    public function alerts(int $tenantId): Collection
    {
        return DB::table('whatsapp_connections')->join('stores', 'stores.id', '=', 'whatsapp_connections.store_id')->where('whatsapp_connections.tenant_id', $tenantId)
            ->where(fn ($query) => $query->where('whatsapp_connections.status', 'number_mismatch')->orWhere(fn ($lost) => $lost->where('whatsapp_connections.status', 'disconnected')->whereNotNull('whatsapp_connections.connected_at')))
            ->select('whatsapp_connections.*', 'stores.name as store_name')->get();
    }
}
