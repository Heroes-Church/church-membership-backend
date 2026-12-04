<?php

namespace App\Http\Middleware;

use App\Models\Ministry;
use App\Support\MinistryAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AuthorizeMinistry
{
    public function handle(Request $request, Closure $next, string $permission): mixed
    {
        abort_unless(MinistryAccess::schemaReady(), 403, 'Ministry Management is unavailable.');

        $ministry = $request->route('ministry');
        if (!($ministry === null && $permission === 'ministries.view' && Gate::allows('access', [Ministry::class, 'ministries.create']))) {
            Gate::authorize('access', [Ministry::class, $permission, $ministry === null ? null : (int) $ministry]);
        }

        if ($ministry !== null) {
            Ministry::query()->findOrFail($ministry);
        }

        return $next($request);
    }
}
