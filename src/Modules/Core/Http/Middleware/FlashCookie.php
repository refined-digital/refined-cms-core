<?php

namespace RefinedDigital\CMS\Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Cookie;

class FlashCookie
{
    /**
     * Queue a short-lived cookie when the next request will show flashed data,
     * so apache skips the page cache and php renders the message.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $response = $next($request);

        if ($request->hasSession()) {
            $session = $request->session();
            if (! empty($session->get('_flash.new')) || $session->has('errors')) {
                Cookie::queue('refined_flash', '1', 1);
            }
        }

        return $response;
    }
}
