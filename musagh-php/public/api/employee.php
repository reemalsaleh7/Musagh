<?php
require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/employee_stock.php';
require_once __DIR__ . '/../../src/employee_inventory.php';
require_once __DIR__ . '/../../src/customer_display_sales.php';
require_once __DIR__ . '/../../src/cash_register.php';

require_post_method();
$account = require_signed_in_api();
require_valid_csrf_token();
$input = read_json_body();
try {
    $result = match (get_string_field($input, 'operation')) {
        'scan' => employee_scan($account, $input),
        'search' => employee_search($account, $input),
        // quote and checkout also update the customer display of the tab that sent them (if it has one)
        'quote' => employee_quote($account, $input, publish_sales_quote_to_display($account, $input)),
        'discount_request' => employee_request_discount($account, $input),
        'checkout' => show_sale_thank_you_on_display($account, employee_checkout($account, $input)),
        'dispatch' => employee_dispatch($account, $input),
        'receive' => employee_receive($account, $input),
        'transfer_issue' => employee_report_transfer_issue($account, $input),
        'item_archive' => employee_archive_item($account, $input),
        'item_restore' => employee_archive_item($account, $input, true),
        'photo_remove' => employee_remove_item_photo($account, $input),
        'return_request' => employee_request_return($account, $input),
        'refund' => employee_refund($account, $input),
        'support_create' => employee_create_support($account, $input),
        'support_reply' => employee_reply_support($account, $input),
        'support_detail' => employee_support_detail($account, employee_id($input['ticket_id'] ?? 0)),
        // Cash register of the branch (src/cash_register.php)
        'register_status' => employee_register_status($account),
        'register_open' => employee_register_open($account, $input),
        'register_movement' => employee_register_movement($account, $input),
        'register_close' => employee_register_close($account, $input),
        default => throw new EmployeeWorkflowError('VALIDATION'),
    };
    send_json($result);
} catch (EmployeeWorkflowError $error) {
    send_json(['error' => $error->getMessage()], $error->http_status);
}
