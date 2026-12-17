<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PreventFraming
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Add a separate policy so existing CSP directives stay in effect.
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'", false);
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }
}
