<?php

use App\Exceptions\ApiProblem;
use App\Http\Middleware\RequestContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** RFC 9457 problem+json, the error format for the whole API. */
$problem = function (Request $request, int $status, string $title, ?string $detail, array $extra = [], array $headers = []): JsonResponse {
    return new JsonResponse(
        array_merge([
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            'request_id' => $request->attributes->get('request_id'),
        ], $extra),
        $status,
        array_merge(['Content-Type' => 'application/problem+json'], $headers),
    );
};

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // Health probes: no session, cookies or CSRF, just "am I up / can I reach the DB".
        then: fn () => Route::group([], __DIR__.'/../routes/health.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RequestContext::class);
        // An API has no login page to redirect to: unauthenticated requests get a 401.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($problem): void {
        $exceptions->dontReport(ApiProblem::class);

        $exceptions->render(fn (ApiProblem $e, Request $r) => $problem(
            $r, $e->status, $e->title, $e->getMessage(), [],
            $e->status === 401 ? ['WWW-Authenticate' => 'Bearer'] : [],
        ));
        $exceptions->render(fn (AuthenticationException $e, Request $r) => $problem(
            $r, 401, 'Unauthorized', 'Missing, invalid or expired access token. Log in again.', [],
            ['WWW-Authenticate' => 'Bearer'],
        ));
        $exceptions->render(fn (ValidationException $e, Request $r) => $problem(
            $r, 422, 'Validation failed', 'The request has invalid fields.', ['errors' => $e->errors()],
        ));
        $exceptions->render(function (HttpExceptionInterface $e, Request $r) use ($problem) {
            if (! $r->is('api/*')) {
                return null;
            }
            $status = $e->getStatusCode();

            return $problem($r, $status, JsonResponse::$statusTexts[$status] ?? 'Error', $e->getMessage() ?: null, [], $e->getHeaders());
        });
    })->create();
