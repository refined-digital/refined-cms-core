<?php

namespace RefinedDigital\CMS\Modules\Core\Classes;

use Silber\PageCache\Cache;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Silber's page cache, but written atomically so apache never serves a half-written file
 */
class PageCache extends Cache
{
    /**
     * Cache the response to a file via a temp file and rename.
     *
     * @param  \Symfony\Component\HttpFoundation\Request  $request
     * @param  \Symfony\Component\HttpFoundation\Response  $response
     * @return void
     */
    public function cache(Request $request, Response $response)
    {
        [$path, $file] = $this->getDirectoryAndFileNames($request, $response);

        // group writable: the web server writes the cache but cli users in its group (deploys, cron) clear it
        $umask = umask(0002);

        try {
            $this->files->makeDirectory($path, 0775, true, true);

            $target = $this->join([$path, $file]);
            // same dir so the rename is atomic, and .tmp so the .html rewrite never matches it
            $temp = $target.'.'.bin2hex(random_bytes(4)).'.tmp';

            $this->files->put($temp, $response->getContent());

            if (! @rename($temp, $target)) {
                $this->files->delete($temp);
            }
        } finally {
            umask($umask);
        }
    }

    /**
     * Clear the full cache directory, or a subdirectory. A no-op when it doesn't exist.
     *
     * @param  string|null  $path
     * @return bool
     */
    public function clear($path = null)
    {
        // silber passes the null on to trim(), deprecated in php 8.4
        $dir = $path === null ? $this->getCachePath() : $this->getCachePath($path);

        return $this->files->deleteDirectory($dir, true);
    }
}
