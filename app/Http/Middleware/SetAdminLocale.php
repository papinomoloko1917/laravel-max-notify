<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetAdminLocale
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = app()->getLocale();
        app()->setLocale('ru');

        try {
            return $next($request);
        } finally {
            app()->setLocale($locale);
        }
    }
}
