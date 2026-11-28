<?php

namespace App\Http\Controllers\Admin\System;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the API sees of the request that reaches it, to check TRUSTED_PROXIES behind a load balancer without guessing:
 * the client IP must be the visitor's, not the balancer's, and the scheme must be https.
 * It returns only the connection facts and the X-Forwarded-* headers; never cookies, Authorization or other headers.
 */
class RequestDiagnosticsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $forwarded = [];
        foreach ($request->headers->all() as $name => $values) {
            if (str_starts_with(strtolower((string) $name), 'x-forwarded-')) {
                $forwarded[strtolower((string) $name)] = implode(', ', $values);
            }
        }
        ksort($forwarded);

        return response()->json([
            'ip' => $request->ip(),
            'ips' => $request->ips(),
            'isSecure' => $request->isSecure(),
            'scheme' => $request->getScheme(),
            'host' => $request->getHost(),
            'forwarded' => (object) $forwarded,
        ]);
    }
}
