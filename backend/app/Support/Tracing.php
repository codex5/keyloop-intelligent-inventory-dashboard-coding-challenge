<?php

namespace App\Support;

use Illuminate\Http\Request;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * OpenTelemetry tracing: one SERVER span per HTTP request, with a CLIENT child span for
 * every SQL query. Incoming W3C traceparent headers are continued, so a trace can start in
 * the load balancer or another service. Disabled (no-op) when no exporter is configured.
 */
class Tracing
{
    private ?TracerProvider $provider = null;

    private ?TracerInterface $tracer = null;

    private ?SpanInterface $requestSpan = null;

    private ?ContextInterface $requestContext = null;

    public function __construct(?SpanExporterInterface $exporter, string $serviceName, bool $batch = true)
    {
        if ($exporter === null) {
            return;
        }
        $processor = $batch ? BatchSpanProcessor::builder($exporter)->build() : new SimpleSpanProcessor($exporter);
        $this->provider = TracerProvider::builder()
            ->addSpanProcessor($processor)
            ->setResource(ResourceInfo::create(Attributes::create(['service.name' => $serviceName])))
            ->build();
        $this->tracer = $this->provider->getTracer('smart-inventory');
    }

    public static function otlp(string $endpoint, string $serviceName): self
    {
        $transport = (new OtlpHttpTransportFactory)->create(rtrim($endpoint, '/').'/v1/traces', 'application/json', timeout: 2.0, maxRetries: 1);

        return new self(new SpanExporter($transport), $serviceName);
    }

    public function enabled(): bool
    {
        return $this->tracer !== null;
    }

    public function startRequest(Request $request): void
    {
        if (! $this->tracer) {
            return;
        }
        $parent = TraceContextPropagator::getInstance()->extract($request->headers->all());
        $this->requestSpan = $this->tracer->spanBuilder($request->method())
            ->setParent($parent)
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setAttribute('http.request.method', $request->method())
            ->setAttribute('url.path', '/'.ltrim($request->path(), '/'))
            ->startSpan();
        $this->requestContext = $this->requestSpan->storeInContext(Context::getCurrent());
    }

    public function traceId(): ?string
    {
        return $this->requestSpan?->getContext()->getTraceId();
    }

    public function endRequest(Request $request, Response $response): void
    {
        if (! $this->requestSpan) {
            return;
        }
        $route = $request->route()?->uri();
        $status = $response->getStatusCode();
        $this->requestSpan->updateName($request->method().' '.($route ? '/'.ltrim($route, '/') : 'unmatched'));
        $this->requestSpan->setAttribute('http.route', $route ? '/'.ltrim($route, '/') : null);
        $this->requestSpan->setAttribute('http.response.status_code', $status);
        if ($request->user()) {
            $this->requestSpan->setAttribute('enduser.id', (string) $request->user()->id);
        }
        if ($status >= 500) {
            $this->requestSpan->setStatus(StatusCode::STATUS_ERROR);
        }
        $this->requestSpan->end();
        $this->requestSpan = null;
        $this->requestContext = null;
    }

    /** Records a finished SQL query as a child of the current request span. */
    public function recordQuery(string $sql, float $milliseconds, string $connection, ?string $readWrite, ?string $host): void
    {
        if (! $this->tracer || ! $this->requestContext) {
            return;
        }
        $end = (int) (microtime(true) * 1e9);
        $this->tracer->spanBuilder('db.query')
            ->setParent($this->requestContext)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setStartTimestamp($end - (int) ($milliseconds * 1e6))
            ->setAttribute('db.system', $connection)
            ->setAttribute('db.statement', $sql)
            ->setAttribute('server.address', $host)
            ->setAttribute('db.read_write', $readWrite ?? 'write')
            ->startSpan()
            ->end($end);
    }

    /** Called after the response has been sent, so exporting never delays the user. */
    public function flush(): void
    {
        $this->provider?->forceFlush();
    }
}
