<?php
/*
 * Sends emails (activation links, password reset links and confirmations).
 *
 * mail.mode = 'outbox' (local development) writes each email to storage/outbox/ as a text file,
 * so you can open the link without a mail server.
 * mail.mode = 'smtp' sends real email with PHPMailer (installed with Composer: run
 * "composer install" in musagh-php/). SMTP settings live only in config/config.local.php.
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
    if ($mode === 'smtp') {
        send_email_with_smtp($config['mail'], $to_address, $subject, $body);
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

function send_email_with_smtp(array $mail_config, string $to_address, string $subject, string $body): void
{
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!file_exists($autoload)) {
        throw new RuntimeException('PHPMailer is not installed. Run "composer install" in musagh-php/.');
    }
    require_once $autoload;

    $smtp = $mail_config['smtp'] ?? [];
    $from_address = (string) ($mail_config['from_address'] ?? '');
    if (($smtp['host'] ?? '') === '' || $from_address === '') {
        throw new RuntimeException('SMTP is not configured (mail.smtp.host and mail.from_address).');
    }

    $mailer = new PHPMailer\PHPMailer\PHPMailer(true);   // true: throw exceptions on errors
    try {
        $mailer->isSMTP();
        $mailer->Host = (string) $smtp['host'];
        $mailer->Port = (int) ($smtp['port'] ?? 587);
        $mailer->Timeout = (int) ($smtp['timeout'] ?? 15);
        $mailer->SMTPDebug = 0;                          // never print the SMTP conversation

        // 'tls' = STARTTLS (usually port 587), 'ssl' = implicit TLS (usually port 465)
        $encryption = $smtp['encryption'] ?? 'tls';
        $mailer->SMTPSecure = $encryption === 'ssl'
            ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;

        if (($smtp['username'] ?? '') !== '') {
            $mailer->SMTPAuth = true;
            $mailer->Username = (string) $smtp['username'];
            $mailer->Password = (string) ($smtp['password'] ?? '');
        }

        $mailer->CharSet = PHPMailer\PHPMailer\PHPMailer::CHARSET_UTF8;
        $mailer->setFrom($from_address, (string) ($mail_config['from_name'] ?? 'Musagh'));
        $mailer->addAddress($to_address);
        $mailer->isHTML(false);
        $mailer->Subject = $subject;
        $mailer->Body = $body;
        $mailer->send();
    } catch (PHPMailer\PHPMailer\Exception $error) {
        // ErrorInfo describes the SMTP failure; it never contains the SMTP password.
        throw new RuntimeException('SMTP send failed: ' . $mailer->ErrorInfo, 0, $error);
    }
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

function send_password_reset_email(string $email, string $name_ar, string $name_en, string $plain_token, int $valid_minutes): void
{
    $link = get_app_base_url() . '/reset-password.php?token=' . urlencode($plain_token);

    $body = "مرحبًا {$name_ar}،\n"
          . "تلقّينا طلبًا لإعادة تعيين كلمة مرور حسابك في مُصاغ. افتح الرابط التالي لإنشاء كلمة مرور جديدة "
          . "(صالح لمدة {$valid_minutes} دقيقة ولمرة واحدة فقط):\n"
          . "{$link}\n"
          . "إذا لم تطلب ذلك فتجاهل هذه الرسالة، وستبقى كلمة مرورك كما هي.\n\n"
          . "Hello {$name_en},\n"
          . "We received a request to reset the password of your Musagh account. Open this link to create a new password "
          . "(valid for {$valid_minutes} minutes, one use only):\n"
          . "{$link}\n"
          . "If you did not ask for this, ignore this email. Your password will not change.\n";

    send_email($email, 'إعادة تعيين كلمة المرور في مُصاغ · Reset your Musagh password', $body);
}

function send_password_changed_email(string $email, string $name_ar, string $name_en): void
{
    $time = date('Y-m-d H:i');

    $body = "مرحبًا {$name_ar}،\n"
          . "تم تغيير كلمة مرور حسابك في مُصاغ ({$time} بتوقيت البحرين)، وتم تسجيل الخروج من جميع الأجهزة.\n"
          . "إذا لم تقم بذلك فتواصل فورًا مع مسؤول منصة مُصاغ.\n\n"
          . "Hello {$name_en},\n"
          . "The password of your Musagh account was changed ({$time} Bahrain time) and every device was signed out.\n"
          . "If this was not you, contact the Musagh platform administrator immediately.\n";

    send_email($email, 'تم تغيير كلمة المرور في مُصاغ · Your Musagh password was changed', $body);
}
