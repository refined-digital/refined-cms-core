<?php

namespace RefinedDigital\CMS\Modules\Core\Http\Middleware;

use Closure;
use Silber\PageCache\Cache;

class ClearPageCache
{
    /**
     * Clear the page cache after any admin write, catching query builder updates
     * and package models that don't use ClearResponseCacheTrait.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $response = $next($request);

        if (! in_array($request->method(), ['GET', 'HEAD'])) {
            app(Cache::class)->clear();
        }

        return $response;
    }
}
