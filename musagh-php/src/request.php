<?php
/*
 * Helpers for reading the incoming HTTP request.
 */

function require_post_method(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        send_json(['error' => 'METHOD_NOT_ALLOWED'], 405);
    }
}

/** Reads a JSON request body and returns it as an array (empty array when missing or invalid). */
function read_json_body(): array
{
    $raw_body = file_get_contents('php://input');
    $data = json_decode($raw_body ?: '', true);
    return is_array($data) ? $data : [];
}

/** Returns a trimmed string field from the request data, or '' when missing. */
function get_string_field(array $data, string $field_name): string
{
    $value = $data[$field_name] ?? '';
    return is_string($value) ? trim($value) : '';
}

function get_client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function is_valid_email(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 254;
}
