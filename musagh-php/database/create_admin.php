<?php
/*
 * Creates a platform administrator account (the first account in a new installation).
 * Run from the project folder:   C:\xampp\php\php.exe musagh-php/database/create_admin.php
 *
 * No password is typed here. The script prints a one-time activation link;
 * open it in the browser and choose the password there.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/request.php';
require_once __DIR__ . '/../src/mailer.php';

function ask(string $question): string
{
    echo $question;
    return trim((string) fgets(STDIN));
}

$email = ask('Administrator email: ');
if (!is_valid_email($email)) {
    fwrite(STDERR, "That is not a valid email address.\n");
    exit(1);
}
if (find_account_by_email($email) !== null) {
    fwrite(STDERR, "An account with this email already exists.\n");
    exit(1);
}

$name_en = ask('Name in English (e.g. Platform Admin): ') ?: 'Platform Administrator';
$name_ar = ask('الاسم بالعربية (Arabic name): ') ?: 'مسؤول المنصة';

$database = get_database_connection();
$database->beginTransaction();

$statement = $database->prepare(
    "INSERT INTO accounts (role, display_name_ar, display_name_en, email, status)
     VALUES ('admin', :name_ar, :name_en, :email, 'invited')
     RETURNING id"
);
$statement->execute(['name_ar' => $name_ar, 'name_en' => $name_en, 'email' => $email]);
$account_id = (int) $statement->fetchColumn();

$token = create_activation_token($account_id);
$database->commit();

send_activation_email($email, $name_en, $token);

echo "\nAdministrator created. Open this link in the browser to choose the password (valid 72 hours):\n";
echo get_app_base_url() . '/activate.php?token=' . $token . "\n";
