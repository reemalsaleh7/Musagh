<?php
/*
 * Where a customer display on ANOTHER device (iPad) opens its pairing link (src/customer_display.php display_link_origin):
 *   - the shop's Wi-Fi first (MUSAGH_LAN_ORIGIN from scripts/start-app-lan.cmd, private addresses only): unchanged;
 *   - otherwise the site's own HTTPS address (config 'app_url') on a hosted server;
 *   - never plain http, localhost, a bare IP address or an address with a path over the internet.
 * Unit test: no database, no web server. Uses temporary config files (MUSAGH_CONFIG_FILE) and removes them.
 *   C:\xampp\php\php.exe musagh-php/tests/customer_display_origin_test.php
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/customer_display.php';

$folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'musagh-origin-test-' . bin2hex(random_bytes(4));
mkdir($folder, 0700);

/** Runs display_link_origin() with this app_url and this MUSAGH_LAN_ORIGIN (null = not set). */
function origin_for(string $folder, ?string $app_url, ?string $lan): ?string
{
    $file = $folder . DIRECTORY_SEPARATOR . 'config-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($file, '<?php return ' . var_export($app_url === null ? [] : ['app_url' => $app_url], true) . ';');
    putenv('MUSAGH_CONFIG_FILE=' . $file);
    putenv($lan === null ? 'MUSAGH_LAN_ORIGIN' : 'MUSAGH_LAN_ORIGIN=' . $lan);
    $origin = display_link_origin();
    unlink($file);
    return $origin;
}

$saved_config = getenv('MUSAGH_CONFIG_FILE');
$saved_lan = getenv('MUSAGH_LAN_ORIGIN');
try {
    echo "Local use (laptop), unchanged\n";
    check('local only (http://localhost:8000, no Wi-Fi mode): another device cannot be linked',
        origin_for($folder, 'http://localhost:8000', null) === null);
    check('Wi-Fi mode (start-app-lan.cmd): the laptop\'s private address',
        origin_for($folder, 'http://localhost:8000', 'http://192.168.8.147:8000') === 'http://192.168.8.147:8000');
    check('Wi-Fi mode with a 10.x and a 172.16-31.x address', origin_for($folder, null, 'http://10.0.0.5:8000') === 'http://10.0.0.5:8000'
        && origin_for($folder, null, 'http://172.20.1.9:8000') === 'http://172.20.1.9:8000');
    check('a public address in MUSAGH_LAN_ORIGIN is still ignored', origin_for($folder, 'http://localhost:8000', 'http://8.8.8.8:8000') === null);

    echo "Hosted server (HTTPS)\n";
    check('https app_url: the site\'s own address', origin_for($folder, 'https://musagh.example', null) === 'https://musagh.example');
    check('a trailing slash and upper case are normalised', origin_for($folder, 'https://Musagh.Example/', null) === 'https://musagh.example');
    check('a sub-domain and a port are kept', origin_for($folder, 'https://shop.musagh.example:8443', null) === 'https://shop.musagh.example:8443');
    check('Wi-Fi mode wins when both are set (a laptop in the shop)',
        origin_for($folder, 'https://musagh.example', 'http://192.168.1.20:8000') === 'http://192.168.1.20:8000');
    check('an invalid Wi-Fi address falls back to the https site', origin_for($folder, 'https://musagh.example', 'http://8.8.8.8:8000') === 'https://musagh.example');

    echo "Refused over the internet\n";
    foreach (['http://musagh.example' => 'plain http', 'https://localhost' => 'localhost', 'https://127.0.0.1' => '127.0.0.1',
              'https://app.localhost' => '*.localhost', 'https://203.0.113.7' => 'a bare IP address', 'https://musagh.example/app' => 'a path',
              'https://musagh.example/?x=1' => 'a query', 'https://user@musagh.example' => 'a user name', 'ftp://musagh.example' => 'another scheme',
              'https://musagh' => 'a host without a domain', '' => 'an empty app_url'] as $url => $why) {
        check("refused: {$why}", origin_for($folder, $url, null) === null);
    }
    check('no app_url at all: refused', origin_for($folder, null, null) === null);
} finally {
    putenv($saved_config === false ? 'MUSAGH_CONFIG_FILE' : 'MUSAGH_CONFIG_FILE=' . $saved_config);
    putenv($saved_lan === false ? 'MUSAGH_LAN_ORIGIN' : 'MUSAGH_LAN_ORIGIN=' . $saved_lan);
    @rmdir($folder);
}
check('temporary config files removed', !is_dir($folder));
print_summary_and_exit();
