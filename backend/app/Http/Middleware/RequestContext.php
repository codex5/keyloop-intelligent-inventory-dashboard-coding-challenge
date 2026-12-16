<?php

namespace App\Http\Middleware;

use App\Support\Metrics;
use App\Support\Tracing;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Correlation, access log, metrics and tracing for every request: takes X-Request-ID from
 * the caller (or makes one) and puts it on every log line and on the response, writes one
 * access log line, counts the request in Prometheus metrics and records a trace span.
 */
class RequestContext
{
    public function __construct(private readonly Metrics $metrics, private readonly Tracing $tracing) {}

    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->headers->get('X-Request-ID') ?: (string) Str::uuid()->getHex();
        $request->attributes->set('request_id', $id);
        $operational = $request->is('health/*') || $request->is('metrics');
        if (! $operational) {
            $this->tracing->startRequest($request);
        }
        Log::withContext(array_filter(['request_id' => $id, 'trace_id' => $this->tracing->traceId()]));
        $start = hrtime(true);

        $response = $next($request);

        $seconds = (hrtime(true) - $start) / 1e9;
        $response->headers->set('X-Request-ID', $id);
        if (gethostname()) {
            $response->headers->set('X-Served-By', gethostname());   // which API replica answered
        }
        if (! $operational) {
            $route = $request->route()?->uri();
            $route = $route ? '/'.ltrim($route, '/') : 'unmatched';
            $labels = ['method' => $request->method(), 'route' => $route, 'status' => (string) $response->getStatusCode()];
            $this->metrics->increment('http_requests_total', $labels);
            $this->metrics->observe('http_request_duration_seconds', ['method' => $request->method(), 'route' => $route], $seconds);
            $this->tracing->endRequest($request, $response);
            Log::info('request', [
                'method' => $request->method(),
                'route' => $route,
                'path' => $request->path(),
                'status' => $response->getStatusCode(),
                'duration_ms' => round($seconds * 1000, 2),
                'user_id' => $request->user()?->id,
            ]);
        }

        return $response;
    }

    /** Runs after the response has been sent: export spans without delaying the user. */
    public function terminate(Request $request, Response $response): void
    {
        $this->tracing->flush();
    }
}
