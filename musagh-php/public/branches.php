<?php
/*
 * Shop manager: branches, discount limits and each branch's shared employee account
 * with its permissions (FR05, FR06, FR08). Same layout as the original "Branches & Access" page.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/branches.php';
require_once __DIR__ . '/../src/views/password_field.php';

$account = require_capability_page('manage_branches');
$branches = list_branches_with_accounts((int) $account['shop_id']);
require_once __DIR__ . '/../src/views/branding_views.php';
$shop_logo = resolve_logo((int) $account['shop_id'], null);   // what a branch without its own logo shows

/** Values for the edit dialog, as JSON in a data attribute. */
function branch_form_values(array $branch): string
{
    $values = [
        'branch_id'              => (int) $branch['id'],
        'name_ar'                => $branch['name_ar'],
        'name_en'                => $branch['name_en'],
        'address_ar'             => $branch['address_ar'],
        'address_en'             => $branch['address_en'],
        'phone'                  => $branch['phone'],
        'discount_limit_percent' => rtrim(rtrim(number_format($branch['discount_limit_bp'] / 100, 2, '.', ''), '0'), '.'),
        'is_active'              => (bool) $branch['is_active'],
    ];
    return escape_html(json_encode($values, JSON_UNESCAPED_UNICODE));
}

/** Current permission switches of a branch account (defaults for a new account). */
function branch_permission_states(array $branch): array
{
    if ($branch['account_id'] === null) {
        return DEFAULT_BRANCH_PERMISSIONS;
    }
    $states = [];
    foreach (BRANCH_PERMISSIONS as $name => $column) {
        $states[$name] = (bool) $branch[$column];
    }
    return $states;
}

const PERMISSION_LABELS = [
    'inventory'     => 'perm.inventory',
    'transfers'     => 'perm.transfers',
    'sales'         => 'perm.sales',
    'invoice_print' => 'perm.invoicePrint',
    'support'       => 'perm.support',
];

render_app_start($account, '/branches.php', 'Branches & Access');
render_page_header('الفروع والصلاحيات', 'Branches & Access',
    'لكل فرع حساب مشترك واحد بصلاحياته.', 'Each branch has one shared account with its permissions.',
    '<button type="button" class="button button-primary" data-action="new-branch">' . icon('plus') . bilingual('فرع جديد', 'New branch') . '</button>');
?>

<?php if ($branches === []): ?>
  <div class="panel">
    <?php render_empty_state('building-2', 'لا توجد فروع بعد', 'No branches yet',
        'أضف أول فرع، ثم أنشئ حساب الموظفين المشترك له.', 'Add your first branch, then create its shared employee account.'); ?>
  </div>
<?php endif; ?>

<div class="card-grid">
  <?php foreach ($branches as $branch): ?>
    <?php $has_account = $branch['account_id'] !== null; ?>
    <article class="panel branch-card">
      <div class="branch-card-header">
        <div>
          <div class="branch-card-title">
            <?= bilingual_field($branch, 'name', 'span', 'strong-text') ?>
            <?= $branch['is_active'] ? '' : status_badge('acc', 'disabled') ?>
          </div>
          <div class="muted-text small-text">
            <?= bilingual_field($branch, 'address') ?>
            <?php if ($branch['phone'] !== ''): ?> · <span class="ltr num"><?= escape_html($branch['phone']) ?></span><?php endif; ?>
          </div>
        </div>
        <button type="button" class="button button-outline button-small" data-action="edit-branch" data-branch="<?= branch_form_values($branch) ?>">
          <?= icon('pencil') ?><?= translated('common.edit') ?>
        </button>
      </div>

      <p class="small-text">
        <?= bilingual('حد الخصم بدون موافقة', 'Discount limit without approval') ?>:
        <strong><?= format_percent((int) $branch['discount_limit_bp']) ?></strong>
      </p>

      <form class="branch-account-form" data-branch-id="<?= (int) $branch['id'] ?>" novalidate>
        <div class="branch-account-heading">
          <?= bilingual('حساب الفرع المشترك', 'Shared branch account', 'span', 'eyebrow') ?>
          <?= $has_account ? status_badge('acc', $branch['account_status']) : '' ?>
        </div>

        <div class="form-field">
          <label class="visually-hidden" for="email-<?= (int) $branch['id'] ?>"><?= translated('common.email') ?></label>
          <input class="form-input form-input-small" id="email-<?= (int) $branch['id'] ?>" name="email" type="email" dir="ltr"
                 placeholder="branch@shop.bh" maxlength="254" value="<?= escape_html($branch['account_email'] ?? '') ?>"
                 <?= $has_account && $branch['account_status'] !== 'invited' ? 'readonly' : '' ?>>
          <p class="field-error" role="alert"></p>
        </div>

        <?php $states = branch_permission_states($branch); $on = count(array_filter($states)); ?>
        <?php // Permissions collapsed under their summary (open when the account is still to be created) ?>
        <details class="branch-perms"<?= $has_account ? '' : ' open' ?>>
          <summary><?= bilingual('الصلاحيات', 'Permissions') ?>
            <span class="branch-perms-count" data-perm-count data-total="<?= count($states) ?>"><?= bilingual($on . ' من ' . count($states) . ' مفعّلة', $on . ' of ' . count($states) . ' on') ?></span></summary>
          <div class="permission-grid">
            <?php foreach ($states as $name => $is_allowed): ?>
              <?php $label = get_translations()[PERMISSION_LABELS[$name]]; ?>
              <?php render_switch('perm_' . $name, $label[0], $label[1], $is_allowed); ?>
            <?php endforeach; ?>
          </div>
        </details>

        <div class="branch-account-actions">
          <button type="submit" class="button button-primary button-small">
            <?= $has_account ? translated('common.save') : bilingual('إنشاء الحساب وإرسال الدعوة', 'Create account and send invite') ?>
          </button>
          <span class="unsaved-note" data-unsaved hidden><?= bilingual('تغييرات غير محفوظة', 'Unsaved changes') ?></span>
          <?php if ($has_account && $branch['account_status'] === 'invited'): ?>
            <button type="button" class="button button-outline button-small" data-action="resend-activation" data-account-id="<?= (int) $branch['account_id'] ?>">
              <?= icon('mail') ?><?= bilingual('إعادة إرسال التفعيل', 'Resend activation') ?>
            </button>
          <?php endif; ?>
          <?php if ($has_account && $branch['account_status'] === 'active'): ?>
            <button type="button" class="button button-outline button-small" data-action="reset-branch-password"
                    data-branch-id="<?= (int) $branch['id'] ?>"
                    data-branch-name-ar="<?= escape_html($branch['name_ar']) ?>" data-branch-name-en="<?= escape_html($branch['name_en']) ?>">
              <?= bilingual('إعادة تعيين كلمة المرور', 'Reset password') ?>
            </button>
          <?php endif; ?>
          <?php // Account on / off: kept apart from Save ?>
          <?php if ($has_account && $branch['account_status'] !== 'disabled'): ?>
            <button type="button" class="button button-ghost button-small danger-text branch-status-action" data-action="set-account-status" data-status="disabled">
              <?= bilingual('تعطيل الحساب', 'Disable account') ?>
            </button>
          <?php elseif ($has_account): ?>
            <button type="button" class="button button-ghost button-small branch-status-action" data-action="set-account-status" data-status="enabled">
              <?= bilingual('تفعيل الحساب من جديد', 'Enable account') ?>
            </button>
          <?php endif; ?>
        </div>
      </form>
      <?php if (branding_schema_ready()): ?>
        <?php // Optional branch logo; removing it brings back the shop logo ?>
        <?php // Collapsed: the branch's accounts and permissions come first; the optional logo opens when needed ?>
        <details class="branch-logo-details">
          <summary><?= bilingual('شعار الفرع (اختياري)', 'Branch logo (optional)') ?></summary>
          <?php render_logo_control('branch', (int) $branch['id'], branch_own_logo((int) $account['shop_id'], (int) $branch['id']), $shop_logo, 'شعار الفرع (اختياري)', 'Branch logo (optional)'); ?>
        </details>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
</div>

<!-- New / edit branch dialog -->
<dialog class="dialog" id="branch-dialog" aria-labelledby="branch-dialog-title">
  <form id="branch-form" novalidate>
    <div class="dialog-header">
      <h2 class="dialog-title" id="branch-dialog-title"></h2>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
    </div>
    <div class="dialog-body">
      <input type="hidden" name="branch_id">
      <div class="form-grid">
        <?php render_form_field('name_ar', 'اسم الفرع (عربي)', 'Branch name (Arabic)', 'text', 'maxlength="120" autofocus'); ?>
        <?php render_form_field('name_en', 'اسم الفرع (EN)', 'Branch name (English)', 'text', 'dir="ltr" maxlength="120"'); ?>
        <?php render_form_field('address_ar', 'العنوان (عربي)', 'Address (Arabic)', 'text', 'maxlength="250"'); ?>
        <?php render_form_field('address_en', 'العنوان (EN)', 'Address (English)', 'text', 'dir="ltr" maxlength="250"'); ?>
        <?php render_form_field('phone', 'الهاتف', 'Phone', 'tel', 'dir="ltr" maxlength="20"'); ?>
        <?php render_form_field('discount_limit_percent', 'حد الخصم %', 'Discount limit %', 'text', 'dir="ltr" inputmode="decimal" maxlength="6"'); ?>
      </div>
      <?php render_switch('is_active', 'الفرع نشط', 'Branch is active', true); ?>
      <div class="note">
        <?= icon('info') ?>
        <?= bilingual('الخصم الأعلى من هذا الحد يحتاج موافقة المدير قبل إتمام البيع.',
            'A discount above this limit needs manager approval before the sale can be completed.', 'div') ?>
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.cancel') ?></button>
      <button type="submit" class="button button-primary"><?= translated('common.save') ?></button>
    </div>
  </form>
</dialog>

<!-- Reset branch account password dialog (active accounts only) -->
<dialog class="dialog" id="reset-password-dialog" aria-labelledby="reset-password-dialog-title">
  <form id="reset-password-form" novalidate>
    <div class="dialog-header">
      <h2 class="dialog-title" id="reset-password-dialog-title"><?= bilingual('إعادة تعيين كلمة مرور الفرع', 'Reset branch password', 'span') ?></h2>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
    </div>
    <div class="dialog-body">
      <input type="hidden" name="branch_id">
      <p><span data-reset-branch-name></span></p>
      <div class="form-field">
        <label class="form-label" for="reset-new-password"><?= bilingual('كلمة المرور الجديدة', 'New password') ?></label>
        <?php render_password_input('reset-new-password', 'name="password" autocomplete="new-password" minlength="' . MIN_PASSWORD_LENGTH . '" maxlength="' . MAX_PASSWORD_BYTES . '" aria-describedby="reset-password-hint" required'); ?>
        <?php // Same policy as check_new_password() in src/auth.php ?>
        <p class="form-hint" id="reset-password-hint"><?= bilingual(
            'يجب أن تتكون كلمة المرور من ' . MIN_PASSWORD_LENGTH . ' أحرف على الأقل.',
            'Password must contain at least ' . MIN_PASSWORD_LENGTH . ' characters.') ?></p>
      </div>
      <div class="form-field">
        <label class="form-label" for="reset-confirm-password"><?= bilingual('تأكيد كلمة المرور', 'Confirm password') ?></label>
        <?php render_password_input('reset-confirm-password', 'name="password_confirmation" autocomplete="new-password" maxlength="' . MAX_PASSWORD_BYTES . '" required'); ?>
      </div>
      <p class="field-error" role="alert" data-reset-error></p>
      <div class="note">
        <?= icon('info') ?>
        <?= bilingual('سيتم تسجيل خروج جميع الأجهزة المسجّلة بهذا الحساب. تبقى الصلاحيات والمخزون وسجل العمليات كما هي.',
            'Every device signed in to this account will be signed out. Permissions, inventory and transaction history stay unchanged.', 'div') ?>
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.cancel') ?></button>
      <button type="submit" class="button button-primary"><?= bilingual('إعادة تعيين كلمة المرور', 'Reset password') ?></button>
    </div>
  </form>
</dialog>

<?php require __DIR__ . '/../src/views/activation_link_dialog.php'; ?>

<?php
render_app_end(['/assets/js/password-toggle.js', '/assets/js/branches.js', '/assets/js/logo-editor.js', '/assets/js/branding.js']);
