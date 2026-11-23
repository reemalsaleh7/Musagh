<?php
/*
 * The signed-in account's own details.
 * Platform administrator and shop manager: a compact profile (initials, name, role, status), Personal details and a
 * short Security section with the real last sign-in time and the team's password reset by email (forgot-password.php
 * -> a single-use link valid PASSWORD_RESET_LINK_MINUTES; a reset signs out every session).
 * Shop manager only: name, phone and email can be edited (api/account/update-profile.php: own account only, CSRF, the
 * current password for a new email, uniqueness checked on the server). Role, shop, permissions and status stay read-only.
 * The administrator's details stay read-only. Branch accounts keep the original view unchanged.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/password_reset.php';

$account = require_signed_in_page();

render_app_start($account, '/account.php', 'Account');

if (!in_array($account['role'], ['admin', 'manager'], true)):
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
$is_manager = $account['role'] === 'manager';
$name_ar = (string) $account['display_name_ar'];
$name_en = (string) $account['display_name_en'];
$phone = (string) ($account['phone'] ?? '');
$shop = $is_manager ? get_account_shop($account) : null;
$dash = '<span class="muted-text">—</span>';
?>
<div class="admin-page account-page">
  <h1 class="page-title"><?= bilingual('الحساب', 'Account') ?></h1>

  <section class="panel account-card" aria-labelledby="account-name">
    <header class="account-profile">
      <span class="account-avatar" aria-hidden="true" data-account-initials><?= bilingual(account_initials($name_ar !== '' ? $name_ar : $name_en), account_initials($name_en !== '' ? $name_en : $name_ar)) ?></span>
      <div class="account-identity">
        <h2 class="account-profile-name" id="account-name" data-account-name><?= bilingual_field($account, 'display_name') ?></h2>
        <p class="account-role"><?= translated('role.' . $account['role']) ?><?php if ($shop): ?> · <?= bilingual_field($shop, 'name') ?><?php endif; ?> <?= status_badge('acc', $account['status']) ?></p>
      </div>
    </header>

    <div class="account-section" id="personal-details">
      <div class="account-section-head">
        <h3 class="account-section-title"><?= bilingual('البيانات الشخصية', 'Personal details') ?></h3>
        <?php if ($is_manager): ?>
          <button type="button" class="button button-outline button-small" data-action="edit-profile" aria-controls="profile-form" aria-expanded="false"><?= icon('pencil') ?><?= bilingual('تعديل', 'Edit') ?></button>
        <?php endif; ?>
      </div>
      <p class="msg" id="profile-message" role="status" data-tone="" tabindex="-1"></p>
      <dl class="account-list" data-profile-view>
        <div><dt><?= bilingual('الاسم (عربي)', 'Name (Arabic)') ?></dt><dd dir="auto" data-value="name_ar"><?= $name_ar === '' ? $dash : escape_html($name_ar) ?></dd></div>
        <div><dt><?= bilingual('الاسم (EN)', 'Name (English)') ?></dt><dd data-value="name_en"><?= $name_en === '' ? $dash : '<bdi dir="ltr">' . escape_html($name_en) . '</bdi>' ?></dd></div>
        <div><dt><?= translated('common.email') ?></dt><dd class="account-email" data-value="email"><bdi dir="ltr"><?= escape_html($account['email']) ?></bdi></dd></div>
        <?php if ($is_manager): ?>
          <div><dt><?= bilingual('الهاتف', 'Phone') ?></dt><dd data-value="phone"><?= $phone === '' ? $dash : '<bdi dir="ltr">' . escape_html($phone) . '</bdi>' ?></dd></div>
        <?php endif; ?>
      </dl>

      <?php if ($is_manager): ?>
        <form class="account-form" id="profile-form" novalidate hidden data-email="<?= escape_html(strtolower((string) $account['email'])) ?>">
          <div class="account-form-grid">
            <div class="form-field"><label class="form-label" for="pf-name-ar"><?= bilingual('الاسم (عربي)', 'Name (Arabic)') ?></label>
              <input class="form-input" id="pf-name-ar" name="name_ar" maxlength="120" dir="rtl" value="<?= escape_html($name_ar) ?>" autocomplete="name"><p class="field-error"></p></div>
            <div class="form-field"><label class="form-label" for="pf-name-en"><?= bilingual('الاسم (EN)', 'Name (English)') ?></label>
              <input class="form-input" id="pf-name-en" name="name_en" maxlength="120" dir="ltr" value="<?= escape_html($name_en) ?>"><p class="field-error"></p></div>
            <div class="form-field"><label class="form-label" for="pf-phone"><?= bilingual('الهاتف (اختياري)', 'Phone (optional)') ?></label>
              <input class="form-input" id="pf-phone" name="phone" maxlength="20" dir="ltr" inputmode="tel" autocomplete="tel" value="<?= escape_html($phone) ?>"><p class="field-error"></p></div>
            <div class="form-field"><label class="form-label" for="pf-email"><?= translated('common.email') ?></label>
              <input class="form-input" id="pf-email" name="email" type="email" maxlength="254" dir="ltr" autocomplete="email" required value="<?= escape_html($account['email']) ?>"><p class="field-error"></p></div>
          </div>
          <div class="account-email-confirm" data-email-confirm hidden>
            <p class="msg" data-tone="info"><?= bilingual('تغيير البريد يغيّر بريد تسجيل الدخول. لا تُرسل رسالة تأكيد إلى البريد الجديد، فتأكد من كتابته بشكل صحيح. سيُرسل إشعار بالتغيير إلى بريدك الحالي.',
                'Changing the email changes your sign-in email. No confirmation is sent to the new address, so check it carefully. A notice of the change is sent to your current email.') ?></p>
            <div class="form-field"><label class="form-label" for="pf-password"><?= bilingual('كلمة المرور الحالية (مطلوبة لتغيير البريد)', 'Current password (required to change the email)') ?></label>
              <input class="form-input" id="pf-password" name="current_password" type="password" autocomplete="current-password" dir="ltr"><p class="field-error"></p></div>
          </div>
          <div class="account-form-actions">
            <button type="button" class="button button-outline button-small" data-action="cancel-profile"><?= translated('common.cancel') ?></button>
            <button type="submit" class="button button-primary button-small"><?= bilingual('حفظ', 'Save') ?></button>
          </div>
        </form>
      <?php endif; ?>
    </div>

    <?php if ($is_manager): ?>
      <div class="account-section">
        <h3 class="account-section-title"><?= bilingual('الدور والصلاحيات', 'Role and permissions') ?></h3>
        <dl class="account-list">
          <div><dt><?= bilingual('الدور', 'Role') ?></dt><dd><?= translated('role.manager') ?></dd></div>
          <div><dt><?= bilingual('المحل', 'Shop') ?></dt><dd><?= $shop ? bilingual_field($shop, 'name') : $dash ?></dd></div>
          <div><dt><?= bilingual('الصلاحيات', 'Permissions') ?></dt><dd><?= bilingual('إدارة المحل والفروع والتقارير والموافقات. البيع والمسح من حسابات الفروع فقط.',
              'Manages the shop, branches, reports and approvals. Selling and scanning happen in branch accounts only.') ?></dd></div>
        </dl>
        <p class="account-hint account-readonly-note"><?= bilingual('الدور والمحل والصلاحيات وحالة الحساب تُدار من إدارة المنصة.', 'Role, shop, permissions and account status are managed by the platform administration.') ?></p>
      </div>
    <?php endif; ?>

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
render_app_end($is_manager ? ['/assets/js/account.js'] : []);
