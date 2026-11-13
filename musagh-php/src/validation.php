<?php
/*
 * Input validation for forms.
 *
 * Each function reads one field, checks it, and records an error code for that field
 * in $errors when something is wrong. At the end, call send_validation_errors_if_any($errors).
 * The browser shows the message for each code under the matching input.
 *
 * Error codes: required, too_long, invalid_email, invalid_phone, invalid_date,
 *              end_before_start, invalid_percent, invalid_choice, duplicate, not_editable
 */

require_once __DIR__ . '/json_response.php';
require_once __DIR__ . '/money.php';

const MAX_NAME_LENGTH = 120;
const MAX_ADDRESS_LENGTH = 250;

function read_text(array $data, string $field, array &$errors, bool $required, int $max_length = MAX_NAME_LENGTH): string
{
    $value = $data[$field] ?? '';
    $value = is_string($value) ? trim($value) : '';

    if ($required && $value === '') {
        $errors[$field] = 'required';
    } elseif (mb_strlen($value) > $max_length) {
        $errors[$field] = 'too_long';
    }
    return $value;
}

function read_email(array $data, string $field, array &$errors, bool $required = true): string
{
    $email = read_text($data, $field, $errors, $required, 254);
    if ($email !== '' && !isset($errors[$field]) && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $errors[$field] = 'invalid_email';
    }
    return strtolower($email);
}

function read_phone(array $data, string $field, array &$errors, bool $required = false): string
{
    $phone = read_text($data, $field, $errors, $required, 20);
    if ($phone !== '' && !isset($errors[$field]) && !preg_match('/^\+?[0-9 ()-]{6,20}$/', $phone)) {
        $errors[$field] = 'invalid_phone';
    }
    return $phone;
}

/** Reads a date in YYYY-MM-DD format. */
function read_date(array $data, string $field, array &$errors): string
{
    $date = read_text($data, $field, $errors, true, 10);
    if (isset($errors[$field])) {
        return $date;
    }
    $parts = explode('-', $date);
    $is_valid = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
        && checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0]);
    if (!$is_valid) {
        $errors[$field] = 'invalid_date';
    }
    return $date;
}

/** Reads one value that must be in the allowed list. */
function read_choice(array $data, string $field, array $allowed_values, array &$errors): string
{
    $value = $data[$field] ?? '';
    if (!is_string($value) || !in_array($value, $allowed_values, true)) {
        $errors[$field] = 'invalid_choice';
        return '';
    }
    return $value;
}

/**
 * Reads a percentage such as "5" or "7.5" (0 to 100, at most 2 decimals)
 * and returns it in basis points (5% = 500 bp) so no decimals are stored.
 */
function read_percent_as_basis_points(array $data, string $field, array &$errors): int
{
    $value = $data[$field] ?? '';
    $text = is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';

    if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $text)) {
        $errors[$field] = 'invalid_percent';
        return 0;
    }
    [$whole, $fraction] = array_pad(explode('.', $text), 2, '');
    $basis_points = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

    if ($basis_points > 10000) {
        $errors[$field] = 'invalid_percent';
        return 0;
    }
    return $basis_points;
}

/** Reads an amount in BHD such as "12.5" (at most 3 decimals) and returns whole fils. */
function read_bhd_as_fils(array $data, string $field, array &$errors, bool $required = true): int
{
    $value = $data[$field] ?? '';
    $text = is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
    if ($text === '') {
        if ($required) {
            $errors[$field] = 'required';
        }
        return 0;
    }
    $fils = parse_bhd_to_fils($text);
    if ($fils === null) {
        $errors[$field] = 'invalid_amount';
        return 0;
    }
    return $fils;
}

/** Reads a whole number between $minimum and $maximum. */
function read_whole_number(array $data, string $field, int $minimum, int $maximum, array &$errors): int
{
    $value = $data[$field] ?? '';
    $text = is_string($value) || is_int($value) ? trim((string) $value) : '';
    if (!ctype_digit($text) || (int) $text < $minimum || (int) $text > $maximum) {
        $errors[$field] = 'out_of_range';
        return 0;
    }
    return (int) $text;
}

function read_boolean(array $data, string $field): bool
{
    return ($data[$field] ?? false) === true;
}

/** Reads an optional positive whole-number ID (null when missing). */
function read_optional_id(array $data, string $field): ?int
{
    $value = $data[$field] ?? null;
    if ($value === null || $value === '') {
        return null;
    }
    if (is_int($value) && $value > 0) {
        return $value;
    }
    if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
        return (int) $value;
    }
    send_json(['error' => 'VALIDATION'], 422);
}

/** Bilingual name: at least one language is required; the empty one copies the other. */
function read_bilingual_text(array $data, string $field_ar, string $field_en, array &$errors, bool $required, int $max_length = MAX_NAME_LENGTH): array
{
    $arabic = read_text($data, $field_ar, $errors, false, $max_length);
    $english = read_text($data, $field_en, $errors, false, $max_length);

    if ($required && $arabic === '' && $english === '') {
        $errors[$field_ar] = 'required';
        $errors[$field_en] = 'required';
    }
    return ['ar' => $arabic !== '' ? $arabic : $english, 'en' => $english !== '' ? $english : $arabic];
}

function send_validation_errors_if_any(array $errors): void
{
    if ($errors !== []) {
        send_json(['error' => 'VALIDATION', 'fields' => $errors], 422);
    }
}

/** True when a PDO error is PostgreSQL's "unique value already exists" (code 23505). */
function is_unique_violation(PDOException $error, string $constraint_name): bool
{
    return $error->getCode() === '23505' && str_contains($error->getMessage(), $constraint_name);
}
