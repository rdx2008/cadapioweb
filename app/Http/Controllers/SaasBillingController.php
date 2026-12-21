<?php

namespace App\Http\Controllers;

use App\Services\SaasBilling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SaasBillingController extends Controller
{
    public function checkout(Request $request, SaasBilling $billing): RedirectResponse
    {
        $request->validate(['confirm' => 'accepted']);

        return redirect()->away($billing->checkout($this->ownerTenant($request)), 303);
    }

    public function cancel(Request $request, SaasBilling $billing, ?int $id = null): RedirectResponse
    {
        $request->validate(['confirm' => 'accepted']);
        $billing->cancel($id ?? $this->ownerTenant($request));

        return back()->with('success', 'Cobrança automática encerrada. Consulte abaixo o fim do período contratado.');
    }

    public function webhook(Request $request, SaasBilling $billing): JsonResponse
    {
        abort_unless($billing->configured() && hash_equals((string) config('services.saas_asaas.webhook_token'),
            (string) $request->header('asaas-access-token')), 403);
        $event = $request->input('event');
        if (is_string($event)) {
            $billing->webhook($event, $request->only(['checkout', 'subscription', 'payment']));
        }

        return response()->json(['received' => true]);
    }

    private function ownerTenant(Request $request): int
    {
        $user = $request->user();
        abort_unless($user->role === 'owner' && $user->access_enabled && $user->tenant_id, 403);

        return (int) $user->tenant_id;
    }
}
