<?php

namespace RefinedDigital\CMS\Modules\Core\Traits;

use Silber\PageCache\Cache;

trait ClearResponseCacheTrait
{
    /**
     * Clear the page cache whenever the model is written.
     *
     * @return void
     */
    public static function bootClearResponseCacheTrait()
    {
        // a no-op when the cache folder doesn't exist. clear() then returns false, and a
        // listener returning false stops the later saved listeners, so never return it
        $clear = function (): void {
            app(Cache::class)->clear();
        };

        // saved, not updated: a page save that only changes content blocks leaves the page clean
        static::saved($clear);
        static::deleted($clear);
        static::registerModelEvent('restored', $clear);
    }
}
