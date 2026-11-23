<?php
require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/support_attachments.php';
require_post_method();
$account = require_capability_api('use_support');
require_valid_csrf_token();
try {
    send_json(employee_attach_support_screenshot($account, $_POST, is_array($_FILES['screenshot'] ?? null) ? $_FILES['screenshot'] : []));
} catch (EmployeeWorkflowError $error) {
    send_json(['error' => $error->getMessage()], $error->http_status);
}
