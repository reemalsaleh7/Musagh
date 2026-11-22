<?php
/*
 * The signed-in account's own details.
 * Platform administrator: a compact profile (initials, name, role, status), the details (name, email) and a short
 * Security section with the real last sign-in time and the team's password reset by email (forgot-password.php ->
 * a single-use link valid PASSWORD_RESET_LINK_MINUTES; a reset signs out every session). The profile itself stays
 * read-only: the app has no profile-edit workflow.
 * Other roles keep the original view unchanged.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/password_reset.php';

$account = require_signed_in_page();

render_app_start($account, '/account.php', 'Account');

if ($account['role'] !== 'admin'):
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
    return;
endif;

/** Initials for the avatar: first letters of the first two words of a name. */
function account_initials(string $name): string
{
    $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $letters = array_map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice($words, 0, 2));
    return $letters === [] ? '?' : implode('', $letters);
}
$name_ar = (string) $account['display_name_ar'];
$name_en = (string) $account['display_name_en'];
?>
<div class="admin-page account-page">
  <h1 class="page-title"><?= bilingual('الحساب', 'Account') ?></h1>

  <section class="panel account-card" aria-labelledby="account-name">
    <header class="account-profile">
      <span class="account-avatar" aria-hidden="true"><?= bilingual(account_initials($name_ar !== '' ? $name_ar : $name_en), account_initials($name_en !== '' ? $name_en : $name_ar)) ?></span>
      <div class="account-identity">
        <h2 class="account-profile-name" id="account-name"><?= bilingual_field($account, 'display_name') ?></h2>
        <p class="account-role"><?= translated('role.' . $account['role']) ?> <?= status_badge('acc', $account['status']) ?></p>
      </div>
    </header>

    <div class="account-section">
      <h3 class="account-section-title"><?= bilingual('البيانات', 'Details') ?></h3>
      <dl class="account-list">
        <div><dt><?= bilingual('الاسم (عربي)', 'Name (Arabic)') ?></dt><dd dir="auto"><?= $name_ar === '' ? '—' : escape_html($name_ar) ?></dd></div>
        <div><dt><?= bilingual('الاسم (EN)', 'Name (English)') ?></dt><dd><?= $name_en === '' ? '—' : '<bdi dir="ltr">' . escape_html($name_en) . '</bdi>' ?></dd></div>
        <div><dt><?= translated('common.email') ?></dt><dd class="account-email"><bdi dir="ltr"><?= escape_html($account['email']) ?></bdi></dd></div>
      </dl>
    </div>

    <div class="account-section">
      <h3 class="account-section-title"><?= bilingual('الأمان', 'Security') ?></h3>
      <dl class="account-list">
        <div><dt><?= bilingual('آخر تسجيل دخول', 'Last sign-in') ?></dt>
          <dd><?= $account['last_login_at'] ? format_date_time($account['last_login_at']) . ' <span class="account-hint">' . bilingual('(يشمل الجلسة الحالية)', '(includes this session)') . '</span>' : '—' ?></dd></div>
        <div><dt><?= bilingual('كلمة المرور', 'Password') ?></dt>
          <dd>
            <p class="account-hint account-reset-text"><?= bilingual('تُغيَّر برابط يُرسل إلى بريد حسابك. الرابط لمرة واحدة وصالح ' . PASSWORD_RESET_LINK_MINUTES . ' دقيقة، والتغيير يُنهي كل الجلسات المفتوحة.',
                'Changed with a link sent to your account email. The link works once, for ' . PASSWORD_RESET_LINK_MINUTES . ' minutes; the change signs out every open session.') ?></p>
            <a class="button button-outline button-small" href="/forgot-password.php"><?= icon('mail') ?><?= bilingual('طلب رابط إعادة التعيين', 'Request a reset link') ?></a>
            <?php if ((load_config()['mail']['mode'] ?? 'outbox') === 'outbox'): ?>
              <p class="account-hint account-mail-note"><?= bilingual('إرسال البريد غير مفعّل على هذا الخادم: تُحفظ الرسالة في مجلد الرسائل المحلي (storage/outbox) بدل إرسالها.',
                  'Email sending is not set up on this server: the message is saved in the local outbox folder (storage/outbox) instead of being sent.') ?></p>
            <?php endif; ?>
          </dd></div>
      </dl>
    </div>
  </section>
</div>
<?php
render_app_end();
