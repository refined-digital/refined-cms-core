<?php

namespace RefinedDigital\CMS\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Silber\PageCache\Cache;

class WarmPageCache extends Command
{
    protected $signature = 'refinedCMS:page-cache-warm
                            {--clear : Clear the page cache first}';

    protected $description = 'Rebuild the static page cache by requesting every url in sitemap.xml';

    /**
     * Request every sitemap url over http, so the web server user owns the cache files.
     *
     * @return int
     */
    public function handle(): int
    {
        if ($this->option('clear')) {
            app(Cache::class)->clear();
            $this->info('Page cache cleared');
        }

        try {
            $sitemap = Http::timeout(30)->get(url('sitemap.xml'));
        } catch (\Throwable $e) {
            $this->error('Could not fetch sitemap.xml: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $sitemap->successful()) {
            $this->error('Could not fetch sitemap.xml: HTTP '.$sitemap->status());

            return self::FAILURE;
        }

        preg_match_all('#<loc>\s*(.*?)\s*</loc>#s', $sitemap->body(), $matches);
        $urls = array_unique(array_map('html_entity_decode', $matches[1]));

        $warmed = 0;
        foreach ($urls as $url) {
            try {
                if (Http::timeout(30)->get($url)->successful()) {
                    $warmed++;
                }
            } catch (\Throwable $e) {
                // one slow or broken page shouldn't stop the rest
            }
        }

        $this->info(sprintf('Warmed %d of %d url%s', $warmed, count($urls), count($urls) === 1 ? '' : 's'));

        return self::SUCCESS;
    }
}
