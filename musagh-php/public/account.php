<?php
/*
 * The signed-in account's own details (in the platform administrator's menu).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';

$account = require_signed_in_page();

render_app_start($account, '/account.php', 'Account');
render_page_header('الحساب', 'Account');
?>
<div class="panel details-panel">
  <dl class="details-list">
    <div><dt><?= translated('common.name') ?></dt><dd><?= bilingual_field($account, 'display_name') ?></dd></div>
    <div><dt><?= translated('common.email') ?></dt><dd class="ltr"><?= escape_html($account['email']) ?></dd></div>
    <div><dt><?= bilingual('الدور', 'Role') ?></dt><dd><?= translated('role.' . $account['role']) ?></dd></div>
    <div><dt><?= translated('common.status') ?></dt><dd><?= status_badge('acc', $account['status']) ?></dd></div>
    <div><dt><?= bilingual('آخر تسجيل دخول', 'Last sign-in') ?></dt><dd><?= format_date($account['last_login_at']) ?></dd></div>
  </dl>
</div>
<?php
render_app_end();
