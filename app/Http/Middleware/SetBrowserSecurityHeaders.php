<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetBrowserSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        if (str_starts_with(strtolower($response->headers->get('Content-Type', '')), 'text/html')) {
            $response->headers->set('X-Frame-Options', 'DENY');
            $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'", replace: false);
            if (! $response->headers->has('Referrer-Policy')) {
                $response->headers->set('Referrer-Policy', 'same-origin');
            }

            if ($request->routeIs('student.exams.*', 'tryout.*')) {
                $response->headers->addCacheControlDirective('private');
                $response->headers->addCacheControlDirective('no-store');
            }
        }

        return $response;
    }
}
