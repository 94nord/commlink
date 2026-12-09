<?php

namespace App\Http\Middleware;

use App\Enums\Module;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for a feature module: `->middleware('module:invitations')`.
 *
 * Refuses with 404 rather than 403 when the firm is not switched on, so a
 * feature a firm has not bought is not advertised by its own error message.
 * Hiding the menu item in web/ is presentation; this is the gate.
 */
class EnsureModuleEnabled
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        abort_unless(
            $request->user()?->corporation?->hasModule(Module::from($module)),
            404,
        );

        return $next($request);
    }
}
