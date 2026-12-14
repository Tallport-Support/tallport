<?php

namespace App\Http\Middleware;

use Closure;

class ResponseHeaders
{
    private $unwanted_headers = [
        'X-Powered-By',
        'Server',
    ];

    public function handle($request, Closure $next)
    {
        $this->removeUnwantedHeaders($this->unwanted_headers);

        $response = $next($request);
        foreach ($this->unwanted_headers as $header) {
            $response->headers->remove($header);
        }

        // Secure headers.
        //$response->headers->set('Referrer-Policy', 'no-referrer-when-downgrade');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // $response->headers->set('X-XSS-Protection', '1; mode=block');
        // $response->headers->set('X-Frame-Options', 'DENY');
        //$response->headers->set('Content-Security-Policy', "style-src 'self'");
        
        // Instruct browsers to always use HTTPS for all future requests.
        if (\Helper::isHttps()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        }

        // Disable caching, but for what is kept until its address changes (the app's words).
        if (method_exists($response, 'header') && !str_contains((string) $response->headers->get('Cache-Control'), 'immutable')) {
            $response->header('Pragma', 'no-cache');
            $response->header('Cache-Control', 'no-cache, max-age=0, must-revalidate, no-store');
        }

        return $response;
    }

    private function removeUnwantedHeaders($headerList)
    {
        // PHP's own (X-Powered-By): only while headers can still be changed.
        if (headers_sent()) {
            return;
        }
        foreach ($headerList as $header) {
            header_remove($header);
        }
    }
}
