<?php
/*
 * Shared helpers for the command-line tests: PASS/FAIL counting and a tiny "browser"
 * that keeps cookies and the CSRF token between requests.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run the tests from the command line.');
}

// Override with the MUSAGH_TEST_URL environment variable (e.g. a second test server on port 8001)
define('BASE_URL', getenv('MUSAGH_TEST_URL') ?: 'http://localhost:8000');
const TEST_EMAIL_DOMAIN = '@musagh-test.invalid';

$passed = 0;
$failed = 0;

function check(string $description, bool $condition): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  PASS  {$description}\n";
    } else {
        $failed++;
        echo "  FAIL  {$description}\n";
    }
}

/**
 * A page amount as it must be READ: thousands separator (format_fils_as_bhd_display) AND, once the separator is removed,
 * exactly the expected fils (the arithmetic is still checked, not only the look). $shown may end with a unit ("د.ب").
 */
function shown_amount_equals(string $shown, int $expected_fils): bool
{
    require_once __DIR__ . '/../src/money.php';
    if (preg_match('/^-?\d{1,3}(?:,\d{3})*\.\d{3}/', trim($shown), $m) !== 1) {
        return false;
    }
    return $m[0] === format_fils_as_bhd_display($expected_fils) && str_replace(',', '', $m[0]) === format_fils_as_bhd($expected_fils);
}

function print_summary_and_exit(): void
{
    global $passed, $failed;
    echo "\n{$passed} passed, {$failed} failed\n";
    exit($failed === 0 ? 0 : 1);
}

function random_password(): string
{
    return bin2hex(random_bytes(12));
}

/* ---------- A tiny browser ---------- */

function new_browser(string $extra_cookie = ''): array
{
    return [
        'cookie_file'  => tempnam(sys_get_temp_dir(), 'musagh-test-'),
        'csrf'         => '',
        'extra_cookie' => $extra_cookie,   // e.g. "musagh_lang=en"
    ];
}

function http_request(array &$browser, string $method, string $path, ?array $json = null, bool $send_csrf = true): array
{
    $curl = curl_init(BASE_URL . $path);
    $headers = [];
    if ($send_csrf) {
        $headers[] = 'X-CSRF-Token: ' . $browser['csrf'];
    }
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($json));
    }
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE     => $browser['cookie_file'],
        CURLOPT_COOKIEJAR      => $browser['cookie_file'],
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_HEADER         => true,
    ]);
    if ($browser['extra_cookie'] !== '') {
        curl_setopt($curl, CURLOPT_COOKIE, $browser['extra_cookie']);
    }
    $response = curl_exec($curl);
    if ($response === false) {
        // Throw instead of exit(): an exception still runs each test's "finally" block, so test data is cleaned up
        throw new RuntimeException('Cannot reach ' . BASE_URL . '. Is the PHP server running?');
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    curl_close($curl);

    $raw_headers = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match('/^Location:\s*(\S+)/mi', $raw_headers, $location);

    // Pages print a fresh CSRF token; remember it like a real browser would.
    if (preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $body, $match)) {
        $browser['csrf'] = $match[1];
    }

    return [
        'status'   => $status,
        'body'     => $body,
        'json'     => json_decode($body, true),
        'location' => $location[1] ?? null,
    ];
}

/** Sends a multipart form with one file (like a browser file upload), with the CSRF token. */
function upload_file(array &$browser, string $path, array $fields, string $file_field, string $file_path, string $file_name, string $mime_type): array
{
    $curl = curl_init(BASE_URL . $path);
    $fields[$file_field] = new CURLFile($file_path, $mime_type, $file_name);
    curl_setopt_array($curl, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $fields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE     => $browser['cookie_file'],
        CURLOPT_COOKIEJAR      => $browser['cookie_file'],
        CURLOPT_HTTPHEADER     => ['X-CSRF-Token: ' . $browser['csrf']],
    ]);
    $body = (string) curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return ['status' => $status, 'body' => $body, 'json' => json_decode($body, true)];
}

/** GET that also returns the Content-Type (for checking images). */
function http_get_with_type(array &$browser, string $path): array
{
    $curl = curl_init(BASE_URL . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE     => $browser['cookie_file'],
        CURLOPT_COOKIEJAR      => $browser['cookie_file'],
    ]);
    $body = (string) curl_exec($curl);
    $result = ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'type' => (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE), 'body' => $body,
        'location' => (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL)];
    curl_close($curl);
    return $result;
}

function post_api(array &$browser, string $path, array $json): array
{
    return http_request($browser, 'POST', $path, $json);
}

function log_in(array &$browser, string $email, string $password): array
{
    http_request($browser, 'GET', '/index.php', null, false);
    $response = post_api($browser, '/api/login.php', ['email' => $email, 'password' => $password]);
    if ($response['status'] === 200) {
        $browser['csrf'] = $response['json']['csrf_token'];
    }
    return $response;
}

/** Opens an activation link and sets the password. Returns the API response. */
function activate_with_link(string $link, string $password): array
{
    $browser = new_browser();
    $path = substr($link, strlen(BASE_URL));
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    http_request($browser, 'GET', $path, null, false);
    return post_api($browser, '/api/activate.php', ['token' => $query['token'] ?? '', 'password' => $password]);
}
