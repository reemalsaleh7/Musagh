<?php
/*
 * The version of the running program, so an open page can tell that the server was updated after it was loaded.
 *
 * Why: a page keeps its JavaScript and translations in memory. If the PHP code is updated while a page stays open,
 * that page goes on sending old requests (e.g. an old discount format) to the new server, and shows a generic
 * error. Every page carries the version it was built with (<meta name="app-version">), every API answer carries
 * the server's current version (X-App-Version header), and api.js asks the user to reload when they differ.
 * The same value is added to script and stylesheet URLs (?v=...), so a reload always gets the new files.
 *
 * The version is a short hash of the size and modification time of the program files (src/, public/assets/,
 * public/*.php). It changes whenever one of them changes; nothing has to be updated by hand.
 */

function app_version(): string
{
    static $version = null;
    if ($version !== null) {
        return $version;
    }
    $root = dirname(__DIR__);
    $parts = [];
    $folders = [$root . '/src', $root . '/public/assets/js', $root . '/public/assets/css', $root . '/public/assets/lang'];
    foreach ($folders as $folder) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $parts[] = $file->getPathname() . ':' . $file->getSize() . ':' . $file->getMTime();
        }
    }
    foreach (glob($root . '/public/*.php') ?: [] as $file) {
        $parts[] = $file . ':' . filesize($file) . ':' . filemtime($file);
    }
    sort($parts);
    return $version = substr(hash('sha256', implode("\n", $parts)), 0, 12);
}

/** A script or stylesheet URL with the version added, e.g. /assets/js/api.js?v=1a2b3c4d5e6f */
function versioned_asset(string $url): string
{
    return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . app_version();
}
