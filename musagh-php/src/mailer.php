<?php
/*
 * Sends emails (activation links).
 *
 * Local development: mail.mode = 'outbox' writes each email to storage/outbox/ as a text file,
 * so you can open the link without a mail server. Real email delivery (SMTP) is added later
 * by adding another mode here; the rest of the app does not change.
 */

require_once __DIR__ . '/config.php';

function send_email(string $to_address, string $subject, string $body): void
{
    $config = load_config();
    $mode = $config['mail']['mode'] ?? 'outbox';

    if ($mode === 'outbox') {
        write_email_to_outbox($to_address, $subject, $body);
        return;
    }

    throw new RuntimeException('Unknown mail mode: ' . $mode);
}

function write_email_to_outbox(string $to_address, string $subject, string $body): void
{
    $outbox_folder = __DIR__ . '/../storage/outbox';
    if (!is_dir($outbox_folder)) {
        mkdir($outbox_folder, 0700, true);
    }

    $file_name = date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.txt';
    $content = "To: {$to_address}\nSubject: {$subject}\n\n{$body}\n";
    file_put_contents($outbox_folder . '/' . $file_name, $content);
}

function get_app_base_url(): string
{
    $config = load_config();
    return rtrim($config['app_url'] ?? 'http://localhost:8000', '/');
}

function send_activation_email(string $email, string $display_name, string $plain_token): void
{
    $link = get_app_base_url() . '/activate.php?token=' . urlencode($plain_token);

    $body = "مرحبًا {$display_name}،\n"
          . "افتح الرابط التالي لتفعيل حسابك في مُصاغ وإنشاء كلمة المرور (صالح لمدة 72 ساعة):\n"
          . "{$link}\n\n"
          . "Hello {$display_name},\n"
          . "Open this link to activate your Musagh account and create your password (valid for 72 hours):\n"
          . "{$link}\n";

    send_email($email, 'تفعيل حسابك في مُصاغ · Activate your Musagh account', $body);
}
