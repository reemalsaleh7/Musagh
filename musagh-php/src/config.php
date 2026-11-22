<?php
/*
 * Loads the local configuration file.
 * Returns null when config/config.local.php has not been created yet.
 *
 * MUSAGH_CONFIG_FILE (optional, for testing): the path of another configuration file, e.g. one that points to an
 * isolated test database, so the real project folder can be tested without touching the shop's data.
 * Normal starts (start-app.cmd, start-app-lan.cmd) do not set it.
 */

function load_config(): ?array
{
    $override = (string) getenv('MUSAGH_CONFIG_FILE');
    $config_path = $override !== '' ? $override : __DIR__ . '/../config/config.local.php';

    if (!file_exists($config_path)) {
        return null;
    }

    return require $config_path;
}
