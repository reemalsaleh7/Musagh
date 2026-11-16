<?php
require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/employee_stock.php';

require_post_method();
$account = require_signed_in_api();
require_valid_csrf_token();
$input = read_json_body();
try {
    $result = match (get_string_field($input, 'operation')) {
        'scan' => employee_scan($account, $input),
        'search' => employee_search($account, $input),
        'quote' => employee_quote($account, $input),
        'discount_request' => employee_request_discount($account, $input),
        'checkout' => employee_checkout($account, $input),
        'dispatch' => employee_dispatch($account, $input),
        'receive' => employee_receive($account, $input),
        'return_request' => employee_request_return($account, $input),
        'refund' => employee_refund($account, $input),
        'support_create' => employee_create_support($account, $input),
        'support_detail' => employee_support_detail($account, employee_id($input['ticket_id'] ?? 0)),
        default => throw new EmployeeWorkflowError('VALIDATION'),
    };
    send_json($result);
} catch (EmployeeWorkflowError $error) {
    send_json(['error' => $error->getMessage()], $error->http_status);
}
