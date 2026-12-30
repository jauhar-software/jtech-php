<?php

declare(strict_types=1);

namespace Jtech\Middleware;

use Closure;
use Jtech\Http\Request;
use Jtech\Http\Response;

class CorsMiddleware
{
    private array $allowedOrigins;
    private string $allowedMethods;
    private string $allowedHeaders;

    public function __construct(
        array $allowedOrigins = ['*'],
        string $allowedMethods = 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
        string $allowedHeaders = 'Content-Type, Authorization, X-Requested-With'
    ) {
        $this->allowedOrigins = $allowedOrigins;
        $this->allowedMethods = $allowedMethods;
        $this->allowedHeaders = $allowedHeaders;
    }

    public function handle(Request $request, Closure $next): mixed
    {
        $origin = $request->header('Origin', '*');
        $allowOrigin = in_array('*', $this->allowedOrigins, true)
            ? '*'
            : (in_array($origin, $this->allowedOrigins, true) ? $origin : '');

        $corsHeaders = [
            'Access-Control-Allow-Origin'  => $allowOrigin,
            'Access-Control-Allow-Methods' => $this->allowedMethods,
            'Access-Control-Allow-Headers' => $this->allowedHeaders,
            'Access-Control-Max-Age'       => '86400',
        ];

        // Tangani preflight request OPTIONS langsung dengan 204 No Content
        if ($request->method() === 'OPTIONS') {
            $res = Response::noContent();
            foreach ($corsHeaders as $k => $v) {
                $res->header($k, $v);
            }
            return $res;
        }

        $response = $next($request);

        if ($response instanceof Response) {
            foreach ($corsHeaders as $k => $v) {
                $response->header($k, $v);
            }
            return $response;
        }

        foreach ($corsHeaders as $k => $v) {
            header("{$k}: {$v}");
        }

        return $response;
    }
}
