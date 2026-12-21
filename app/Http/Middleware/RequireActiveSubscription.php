<?php

namespace App\Http\Middleware;

use App\Services\SaasSubscriptions;
use App\Services\TenantState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireActiveSubscription
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! in_array($user->role, ['owner', 'staff'], true)
            || $request->is('minha-assinatura', 'minha-assinatura/*', 'logout', 'app')) {
            return $next($request);
        }
        $state = app(TenantState::class);
        if (! $state->active($user->tenant_id)) {
            if ($user->role === 'owner' && $state->administrativelyActive($user->tenant_id) && ! $request->expectsJson()) {
                return redirect()->route('saas.mine');
            }
            abort(403, 'O acesso desta empresa está indisponível. Entre em contato com a administração.');
        }

        $feature = SaasSubscriptions::featureForPath('/'.$request->path());
        if ($feature && ! app(SaasSubscriptions::class)->features((int) $user->tenant_id)[$feature]) {
            abort(403, 'Este recurso está indisponível no plano da empresa.');
        }

        return $next($request);
    }
}
