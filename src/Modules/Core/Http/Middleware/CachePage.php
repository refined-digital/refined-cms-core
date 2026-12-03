<?php

namespace RefinedDigital\CMS\Modules\Core\Http\Middleware;

use Closure;
use Silber\PageCache\Middleware\CacheResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class CachePage extends CacheResponse
{
    /**
     * Write a token-free copy of anonymous front-end pages to the static page cache.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if ($this->shouldCache($request, $response)) {
            // the visitor keeps the original, only the stored copy is altered
            $copy = clone $response;
            $content = $response->getContent();
            $token = csrf_token();
            if ($token) {
                // stale tokens would 419 forever, forms fall back to the X-XSRF-TOKEN header
                $content = str_replace($token, '', $content);
            }
            $copy->setContent($content.'<!-- page cache '.now()->format('Y-m-d H:i:s').' -->');

            $this->cache->cache($request, $copy);
        }

        return $response;
    }

    /**
     * Only cache what every anonymous visitor would see.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Symfony\Component\HttpFoundation\Response  $response
     * @return bool
     */
    protected function shouldCache(Request $request, Response $response)
    {
        if (! config('pages.page_cache.enabled')
            || ! self::rulesInstalled()
            || ! $request->isMethod('GET')
            || $response->getStatusCode() !== 200
            || $request->getQueryString()
            || auth()->check()
            || ! str_starts_with(strtolower($response->headers->get('Content-Type', '')), 'text/html')
        ) {
            return false;
        }

        if ($request->hasSession()) {
            $session = $request->session();
            if ($session->has('errors') || ! empty($session->get('_flash.old'))) {
                return false;
            }
        }

        $excluded = array_merge(['refined', 'api'], (array) config('pages.page_cache.exclude', []));
        foreach ($excluded as $prefix) {
            $prefix = trim($prefix, '/');
            if ($request->is($prefix, $prefix.'/*')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the site's .htaccess serves the cache. Without the rules nothing would
     * ever read the files, so a site that never ran the installer writes none.
     *
     * @return bool
     */
    public static function rulesInstalled(): bool
    {
        return once(fn () => str_contains((string) @file_get_contents(public_path('.htaccess')), '# BEGIN refined page cache'));
    }
}
