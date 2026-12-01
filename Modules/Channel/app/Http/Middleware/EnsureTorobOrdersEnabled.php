<?php

namespace Modules\Channel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Channel\Models\Channel;

class EnsureTorobOrdersEnabled
{
    public function handle(Request $request, Closure $next)
    {
        $torob = Channel::where('slug', 'torob')->first();

        if (!$torob || !$torob->ordersEnabled()) {
            return response()->json([
                'error' => 'Torob orders access is disabled.',
            ], 403);
        }

        return $next($request);
    }
}
