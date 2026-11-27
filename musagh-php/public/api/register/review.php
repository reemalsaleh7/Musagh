<?php
/*
 * POST /api/register/review.php   body: { "closing_id": 12, "decision": "approve" | "return", "note": "..." }
 * The manager's decision on a register closing (src/cash_register_review.php). Manager only (capability
 * 'register_review'), CSRF required, the closing must belong to the manager's shop. The note is required to return a
 * closing, and to approve one with a difference.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/cash_register_review.php';

require_post_method();
$manager = require_capability_api('register_review');
require_valid_csrf_token();
$body = read_json_body();
$closing_id = read_optional_id($body, 'closing_id');
$decision = is_string($body['decision'] ?? null) ? $body['decision'] : '';
$note = is_string($body['note'] ?? null) ? $body['note'] : '';
if ($closing_id === null) {
    send_json(['error' => 'VALIDATION'], 422);
}
try {
    send_json(register_review_decide($manager, $closing_id, $decision, $note));
} catch (RegisterReviewError $error) {
    send_json(['error' => $error->getMessage()], $error->http_status);
}
