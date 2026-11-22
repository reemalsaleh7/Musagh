<?php
/*
 * Reading the billing forms (subscription-billing API and shop registration) the same way everywhere.
 * Values are checked again by the billing service (subscription_billing.php).
 */

require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/subscription_billing.php';

/** "12.500" -> 12500 fils; "" -> null (not configured); anything else -> field error. */
function read_optional_bhd(array $data, string $field, array &$errors): ?int
{
    $text = trim((string) ($data[$field] ?? ''));
    if ($text === '') {
        return null;
    }
    $fils = parse_bhd_to_fils($text);
    if ($fils === null) {
        $errors[$field] = 'invalid_amount';
    }
    return $fils;
}

function read_optional_whole(array $data, string $field, int $min, int $max, array &$errors): ?int
{
    $text = trim((string) ($data[$field] ?? ''));
    if ($text === '') {
        return null;
    }
    if (!ctype_digit($text) || (int) $text < $min || (int) $text > $max) {
        $errors[$field] = 'invalid_number';
        return null;
    }
    return (int) $text;
}

/** Enforced plan modules: null = not configured, or {module: true|false} for every module of PLAN_MODULES. */
function read_plan_modules(array $data, array &$errors): ?array
{
    $modules = $data['modules'] ?? null;
    if ($modules === null) {
        return null;
    }
    if (!is_array($modules) || array_diff(array_keys($modules), PLAN_MODULES) !== []) {
        $errors['modules'] = 'invalid_choice';
        return null;
    }
    $result = [];
    foreach (PLAN_MODULES as $module) {
        if (!is_bool($modules[$module] ?? null)) {
            $errors['modules'] = 'invalid_choice';
            return null;
        }
        $result[$module] = $modules[$module];
    }
    return $result;
}

function read_request_key(array $data): string
{
    $key = get_string_field($data, 'request_key');
    if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $key)) {
        send_json(['error' => 'VALIDATION', 'fields' => ['request_key' => 'invalid']], 422);
    }
    return $key;
}

function read_period_input(array $data, array &$errors): array
{
    $start = trim((string) ($data['start_date'] ?? ''));
    if ($start !== '') {
        read_date($data, 'start_date', $errors);
    }
    $cycle = read_choice($data, 'billing_cycle', BILLING_CYCLES, $errors);
    $max = BILLING_MAX_CYCLES[$cycle] ?? 1;
    // A FREE period is never a default: it needs complimentary = true, an explicit confirmation and a reason
    $complimentary = ($data['complimentary'] ?? false) === true;
    if ($complimentary && ($data['complimentary_confirm'] ?? false) !== true) {
        $errors['complimentary_confirm'] = 'required';
    }
    return [
        'complimentary'   => $complimentary,
        'complimentary_reason' => $complimentary ? read_text($data, 'complimentary_reason', $errors, true, MAX_ADDRESS_LENGTH) : '',
        'plan_version_id' => read_optional_id($data, 'plan_version_id') ?? 0,
        'billing_cycle'   => $cycle,
        'cycles'          => read_whole_number($data, 'cycles', 1, $max, $errors),
        'start_date'      => $start,
        'discount_fils'   => read_optional_bhd($data, 'discount', $errors) ?? 0,
        'discount_reason' => read_text($data, 'discount_reason', $errors, false, MAX_ADDRESS_LENGTH),
    ];
}
