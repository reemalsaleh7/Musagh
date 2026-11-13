<?php
/*
 * Loads the local configuration file.
 * Returns null when config/config.local.php has not been created yet.
 */

function load_config(): ?array
{
    $config_path = __DIR__ . '/../config/config.local.php';

    if (!file_exists($config_path)) {
        return null;
    }

    return require $config_path;
}
