<?php

namespace Ginjer\Network\Http\Controllers;

use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Metrics\PrometheusText;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * A network's metrics for Prometheus: GET /ginjer-metrics/<token>, or GET /ginjer-metrics with
 * "Authorization: Bearer <token>". Only for a network that turned it on; its token is its own (the
 * public status page has another), and a wrong one is a plain 404.
 */
class MetricsController
{
    public function __invoke(Request $request, PrometheusText $metrics, ?string $token = null): BaseResponse
    {
        $token ??= (string) $request->bearerToken();
        $network = strlen($token) >= 32 && strlen($token) <= 64 && preg_match('/^[A-Za-z0-9]+$/', $token) === 1
            ? Network::where('metrics_token', $token)->where('metrics_enabled', true)->first()
            : null;
        abort_if($network === null, 404);

        return new Response($metrics->render($network), 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']);
    }
}
