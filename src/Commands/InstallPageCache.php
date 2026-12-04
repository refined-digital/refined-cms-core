<?php

namespace RefinedDigital\CMS\Commands;

use Illuminate\Console\Command;

class InstallPageCache extends Command
{
    protected $signature = 'refinedCMS:install-page-cache';

    protected $description = 'Add the static page cache rules to public/.htaccess and .gitignore';

    const REWRITE_BLOCK = <<<'APACHE'
# BEGIN refined page cache
    # the cache folder is only reachable through the rewrites below. a direct request goes to
    # laravel, which has no such page and renders the site's own 404
    RewriteCond %{THE_REQUEST} \s/+page-cache[/?\s] [NC]
    RewriteRule ^ index.php [END]

    RewriteCond %{REQUEST_METHOD} =GET
    RewriteCond %{QUERY_STRING} ^$
    RewriteCond %{HTTP_COOKIE} !(^|;\s*)refined_(admin|flash)= [NC]
    RewriteCond %{DOCUMENT_ROOT}/page-cache/pc__index__pc.html -f
    RewriteRule ^/?$ page-cache/pc__index__pc.html [L,E=PAGE_CACHE:1]

    RewriteCond %{REQUEST_METHOD} =GET
    RewriteCond %{QUERY_STRING} ^$
    RewriteCond %{HTTP_COOKIE} !(^|;\s*)refined_(admin|flash)= [NC]
    RewriteCond %{DOCUMENT_ROOT}/page-cache%{REQUEST_URI}.html -f
    RewriteRule . page-cache%{REQUEST_URI}.html [L,E=PAGE_CACHE:1]
# END refined page cache
APACHE;

    const HEADERS_BLOCK = <<<'APACHE'
# BEGIN refined page cache headers
<IfModule mod_headers.c>
    Header set Cache-Control "no-cache, must-revalidate" env=REDIRECT_PAGE_CACHE
    Header set X-Page-Cache "HIT" env=REDIRECT_PAGE_CACHE
</IfModule>
# END refined page cache headers
APACHE;

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        if (! static::apply($this)) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->warn('The page cache is on by default outside APP_ENV=local. Set PAGE_CACHE=false in .env to turn it off.');
        $this->warn('Cron must run `php artisan schedule:run` every minute for the scheduled clear + re-warm.');

        return self::SUCCESS;
    }

    /**
     * Idempotently write the page cache rules into public/.htaccess and ignore the cache folder.
     * Shared with refinedCMS:install-full so there is one source of truth.
     *
     * @param  \Illuminate\Console\Command  $command
     * @return bool
     */
    public static function apply(Command $command): bool
    {
        $gitignore = base_path('.gitignore');
        $ignore = file_exists($gitignore) ? file_get_contents($gitignore) : '';
        if (! preg_match('#^/?public/page-cache/?\s*$#m', $ignore)) {
            $command->info('Updating .gitignore to ignore the page cache');
            file_put_contents($gitignore, rtrim($ignore)."\npublic/page-cache\n");
        }

        $htaccess = public_path('.htaccess');
        if (! file_exists($htaccess)) {
            $command->error('public/.htaccess not found');

            return false;
        }

        $contents = static::stripRules(file_get_contents($htaccess));

        // after every site redirect and the trailing slash rule, so the cache never answers first
        $anchor = '/^([ \t]*)# Send Requests To Front Controller\.\.\./m';
        if (preg_match($anchor, $contents)) {
            $contents = preg_replace_callback($anchor, fn ($m) => static::REWRITE_BLOCK."\n\n".$m[0], $contents, 1);
        } elseif (preg_match('/^[ \t]*RewriteEngine On[ \t]*\R/mi', $contents)) {
            $contents = preg_replace_callback('/^[ \t]*RewriteEngine On[ \t]*\R/mi', fn ($m) => $m[0]."\n".static::REWRITE_BLOCK."\n", $contents, 1);
            $command->warn('"# Send Requests To Front Controller..." not found, page cache rules were added after RewriteEngine On: check they run after your redirects');
        } else {
            $command->error('RewriteEngine On not found in public/.htaccess');

            return false;
        }

        $contents = rtrim($contents)."\n\n".static::HEADERS_BLOCK."\n";

        file_put_contents($htaccess, $contents);
        $command->info('Page cache rules written to public/.htaccess');

        return true;
    }

    /**
     * Remove our marked blocks and the rules older installers wrote.
     *
     * @param  string  $contents
     * @return string
     */
    protected static function stripRules(string $contents): string
    {
        return preg_replace([
            '/^[ \t]*# BEGIN refined page cache headers[ \t]*\R.*?^[ \t]*# END refined page cache headers[ \t]*(\R|$)/ms',
            '/^[ \t]*# BEGIN refined page cache[ \t]*\R.*?^[ \t]*# END refined page cache[ \t]*\R(\s*\R)?/ms',
            // old installer: this also 404'd apache's own internal rewrite to the cached file
            '/^[ \t]*RedirectMatch 404 \^\/page-cache[ \t]*\R(\s*\R)?/m',
            '/^[ \t]*RewriteCond %\{REQUEST_URI\} \^\/\?\$[ \t]*\R(?=[ \t]*RewriteCond %\{DOCUMENT_ROOT\}\/page-cache)/m',
            '/^[ \t]*RewriteCond %\{DOCUMENT_ROOT\}\/page-cache\S* -f[ \t]*\R/m',
            '/^[ \t]*RewriteRule \S+ page-cache\S* \[L\][ \t]*\R(\s*\R)?/m',
        ], '', $contents);
    }
}
