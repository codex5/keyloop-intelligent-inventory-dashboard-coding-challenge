<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Correlation and access logging: takes X-Request-ID from the caller (or makes one),
 * puts it on every log line and on the response, and writes one access log per request.
 */
class RequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->headers->get('X-Request-ID') ?: (string) Str::uuid()->getHex();
        $request->attributes->set('request_id', $id);
        Log::withContext(['request_id' => $id]);
        $start = hrtime(true);

        $response = $next($request);

        $response->headers->set('X-Request-ID', $id);
        if (! $request->is('health/*')) {
            Log::info('request', [
                'method' => $request->method(),
                'route' => $request->route()?->uri() ?? 'unmatched',
                'path' => $request->path(),
                'status' => $response->getStatusCode(),
                'duration_ms' => round((hrtime(true) - $start) / 1e6, 2),
                'user_id' => $request->user()?->id,
            ]);
        }

        return $response;
    }
}
