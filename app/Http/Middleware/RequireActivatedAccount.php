<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RequireActivatedAccount
{
    public function handle(Request $request, Closure $next): mixed
    {
        abort_if($request->user()?->activation_pending_at, 401, 'Unauthenticated.');
        return $next($request);
    }
}
