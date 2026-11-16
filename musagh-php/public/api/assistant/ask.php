<?php
/*
 * POST /api/assistant/ask.php   (shop manager only, capability 'insights')
 *   { "question": "..." }   -> { "question": {...}, "answer": {...} }
 *   { "action": "clear" }   -> clears this session's conversation
 *
 * Rule-based and free: no AI service is called (src/assistant.php). Read only: the answer comes from
 * the manager's own shop data. Questions: 1 to 300 characters, at most 20 per minute per session.
 * The last 30 messages are kept in the session (there is no database table for conversations).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/assistant.php';

require_post_method();
$manager = require_capability_api('insights');
require_valid_csrf_token();

$data = read_json_body();

if (($data['action'] ?? null) === 'clear') {
    assistant_forget();
    send_json(['cleared' => true]);
}

$question = is_string($data['question'] ?? null) ? trim($data['question']) : '';
if ($question === '') {
    send_json(['error' => 'QUESTION_REQUIRED'], 422);
}
if (mb_strlen($question) > ASSISTANT_MAX_QUESTION_LENGTH) {
    send_json(['error' => 'QUESTION_TOO_LONG'], 422);
}
if (assistant_rate_limited()) {
    send_json(['error' => 'RATE_LIMITED'], 429);
}

$answer = assistant_reply($manager, $question, account_can($manager, 'view_cost'));
assistant_remember($question, $answer);

send_json(['question' => ['role' => 'user', 'text' => $question, 'asked_at' => $answer['asked_at']], 'answer' => $answer]);
