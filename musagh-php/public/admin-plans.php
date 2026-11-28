<?php
/*
 * Platform administrator: subscription plans and prices (management page, not a checkout).
 * Editing a plan saves a NEW version (names, features, branch limit, modules, monthly / annual BHD prices);
 * subscriptions keep the version they were agreed with. An empty price or limit is "not configured" (never 0).
 * Plans are archived, never deleted, because periods and invoices refer to them.
 *
 * Layout: one row of cards (active plans by price, then archived ones marked "Archived"; at most three per row), the
 * highest tier (active, sellable, highest monthly price) in the middle with a gold border and a gold top strip carrying
 * its own name. The monthly / yearly pill only changes the prices shown (admin-plans.js); savings appear only when
 * computed from configured prices.
 * Create / edit: a three-step dialog (details; prices and limits; modules and features + review).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/billing_views.php';

$account = require_capability_page('admin');
require_billing_schema(false);
$plans = list_plans();
// Recorded periods per plan VERSION (all periods, cancelled ones included, like the plan total)
$version_usage = get_database_connection()->query(
    'SELECT plan_version_id, COUNT(*) FROM subscriptions WHERE plan_version_id IS NOT NULL GROUP BY plan_version_id'
)->fetchAll(PDO::FETCH_KEY_PAIR);
$active = array_values(array_filter($plans, fn ($p) => $p['status'] === 'active'));
$archived = array_values(array_filter($plans, fn ($p) => $p['status'] !== 'active'));

/** The plan id with the highest price for a cycle among active plans that can be sold (configured), or null. */
function premium_plan_id(array $plans, string $field): ?int
{
    $best = null;
    foreach ($plans as $plan) {
        if ($plan[$field] !== null && plan_configuration_gaps($plan) === [] && ($best === null || $plan[$field] > $best[$field])) {
            $best = $plan;
        }
    }
    return $best === null ? null : (int) $best['id'];
}
// The highest tier: the active, sellable plan with the highest monthly price (yearly if no monthly price). It does not
// change with the monthly / yearly switch, so the cards never move.
$tier_id = premium_plan_id($active, 'monthly_price_fils') ?? premium_plan_id($active, 'annual_price_fils');
$premium = ['monthly' => $tier_id, 'annual' => $tier_id];

// One row of plans: active ones by price (unpriced last), then archived ones; the highest tier in the middle
$by_price = fn ($a, $b) => [($a['monthly_price_fils'] ?? $a['annual_price_fils']) === null, $a['monthly_price_fils'] ?? $a['annual_price_fils'] ?? 0, $a['id']]
    <=> [($b['monthly_price_fils'] ?? $b['annual_price_fils']) === null, $b['monthly_price_fils'] ?? $b['annual_price_fils'] ?? 0, $b['id']];
usort($active, $by_price);
$lineup = array_merge($active, $archived);
if ($tier_id !== null && count($lineup) >= 3) {
    $index = array_search($tier_id, array_map(fn ($p) => (int) $p['id'], $lineup), true);
    $tier = array_splice($lineup, $index, 1);
    array_splice($lineup, 1, 0, $tier);   // middle of the first row of three
}

/** Yearly saving compared with 12 monthly payments, only when both prices are configured and yearly is cheaper. */
function yearly_saving(array $plan): ?array
{
    if ($plan['monthly_price_fils'] === null || $plan['annual_price_fils'] === null) {
        return null;
    }
    $saving = 12 * $plan['monthly_price_fils'] - $plan['annual_price_fils'];
    return $saving > 0 ? ['fils' => $saving, 'percent' => round(100 * $saving / (12 * $plan['monthly_price_fils']), 1)] : null;
}
$best_saving = null;
foreach ($active as $plan) {
    $saving = yearly_saving($plan);
    if ($saving !== null && ($best_saving === null || $saving['percent'] > $best_saving)) {
        $best_saving = $saving['percent'];
    }
}

function plan_is_demo(array $plan): bool
{
    return str_starts_with((string) $plan['note'], 'DEMO') || stripos((string) $plan['name_en'], 'demo') !== false;
}

function plan_edit_values(array $plan): string
{
    return escape_html(json_encode(['plan_id' => (int) $plan['id'], 'code' => $plan['code'], 'name_ar' => $plan['name_ar'], 'name_en' => $plan['name_en'],
        'features' => $plan['features'], 'modules' => $plan['modules'], 'max_branches' => $plan['max_branches'],
        'monthly_price' => $plan['monthly_price_fils'] === null ? '' : format_fils_as_bhd($plan['monthly_price_fils']),
        'annual_price' => $plan['annual_price_fils'] === null ? '' : format_fils_as_bhd($plan['annual_price_fils'])], JSON_UNESCAPED_UNICODE));
}

function branch_limit_text(?int $max): string
{
    if ($max === null) {
        return bilingual('حد الفروع غير مُعدّ', 'Branch limit not configured', 'span', 'badge badge-warning');
    }
    return $max === 1 ? bilingual('فرع نشط واحد', '1 active branch') : bilingual('حتى ' . $max . ' فروع نشطة', 'Up to ' . $max . ' active branches');
}

/** Earlier versions of a plan, each with its own prices, limit, date and usage. */
function render_plan_versions(array $plan, array $version_usage): void
{
    $versions = array_slice(list_plan_versions((int) $plan['id']), 1);
    if ($versions === []) {
        return;
    }
    ?>
    <details class="plan-details plan-versions">
      <summary><?= bilingual('الإصدارات السابقة', 'Earlier versions') ?> <span class="num">(<?= count($versions) ?>)</span></summary>
      <ul class="version-list">
        <?php foreach ($versions as $version): ?>
          <li>
            <div class="version-head"><span class="badge badge-neutral num">v<?= (int) $version['version'] ?></span>
              <span><?= bilingual($version['name_ar'], $version['name_en']) ?></span>
              <span class="muted-text"><?= format_date_time($version['created_at']) ?></span></div>
            <div class="version-facts">
              <span><?= bilingual('شهري', 'Monthly') ?>: <?= money_cell($version['monthly_price_fils'], 'not_configured') ?></span>
              <span><?= bilingual('سنوي', 'Annual') ?>: <?= money_cell($version['annual_price_fils'], 'not_configured') ?></span>
              <span><?= bilingual('الفروع', 'Branches') ?>: <?= $version['max_branches'] ?? bilingual('غير مُعدّ', 'not configured') ?></span>
              <span><?= bilingual('فترات على هذا الإصدار', 'Periods on this version') ?>: <strong class="num"><?= (int) ($version_usage[$version['id']] ?? 0) ?></strong></span>
            </div>
            <?php if ($version['note'] !== ''): ?><p class="muted-text version-note"><?= escape_html($version['note']) ?></p><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </details>
    <?php
}

/** One plan card. Its children are rows of the grid (subgrid), so headings, prices and actions line up across cards. */
function render_plan_card(array $plan, array $premium, array $version_usage): void
{
    $sellable = plan_configuration_gaps($plan) === [];
    $features = $plan['features'];
    $first = array_slice($features, 0, 6);
    $more = array_slice($features, 6);
    $price = fn (?int $fils) => $fils === null ? '' : format_fils_as_bhd_display($fils);
    $is_premium = (int) $plan['id'] === $premium['monthly'];
    // The "demo" label once: a badge only when the name itself does not already say it
    $demo_badge = plan_is_demo($plan) && stripos((string) $plan['name_en'], 'demo') === false;
    ?>
    <?php $saving = yearly_saving($plan); ?>
    <article class="plan-card<?= $is_premium ? ' is-premium' : '' ?><?= $plan['status'] !== 'active' ? ' is-archived' : '' ?>" data-plan-id="<?= (int) $plan['id'] ?>" data-plan-code="<?= escape_html($plan['code']) ?>"
             data-premium-monthly="<?= (int) $plan['id'] === $premium['monthly'] ? '1' : '0' ?>" data-premium-annual="<?= (int) $plan['id'] === $premium['annual'] ? '1' : '0' ?>"
             aria-labelledby="plan-<?= (int) $plan['id'] ?>-name">
      <header class="plan-row plan-head">
        <?php if ($is_premium): ?><div class="plan-ribbon" aria-hidden="true"><?= bilingual($plan['name_ar'], $plan['name_en']) ?></div><?php endif; ?>
        <div class="plan-title-line">
          <h2 class="plan-name" id="plan-<?= (int) $plan['id'] ?>-name"><?= bilingual($plan['name_ar'], $plan['name_en']) ?></h2>
          <span class="plan-code"><?= ltr_text($plan['code']) ?></span>
        </div>
        <div class="plan-badges">
          <?= $plan['status'] === 'active' ? bilingual('نشطة', 'Active', 'span', 'badge badge-success') : bilingual('مؤرشفة', 'Archived', 'span', 'badge badge-neutral') ?>
          <?= bilingual('الإصدار ' . (int) $plan['version'], 'Version ' . (int) $plan['version'], 'span', 'badge badge-neutral num') ?>
          <?php if ($demo_badge): ?><?= bilingual('سعر تجريبي', 'Demo price', 'span', 'badge badge-info') ?><?php endif; ?>
        </div>
      </header>

      <div class="plan-row plan-key">
        <div class="plan-price" data-price-monthly="<?= escape_html($price($plan['monthly_price_fils'])) ?>" data-price-annual="<?= escape_html($price($plan['annual_price_fils'])) ?>"
             <?= $saving ? 'data-saving="' . escape_html(format_fils_as_bhd_display($saving['fils'])) . '" data-saving-percent="' . $saving['percent'] . '"' : '' ?>>
          <?php if ($plan['monthly_price_fils'] === null): ?>
            <span class="plan-price-missing"><?= bilingual('السعر غير مُعدّ', 'Price not configured') ?></span>
          <?php else: ?>
            <span class="plan-price-amount num"><?= format_fils_as_bhd_display($plan['monthly_price_fils']) ?></span>
            <span class="plan-price-unit"><?= bilingual('د.ب', 'BHD') ?> <?= bilingual('/ شهريًا', '/ month', 'span', 'plan-price-period') ?></span>
          <?php endif; ?>
        </div>
        <ul class="plan-facts">
          <li><?= icon('building-2') ?><?= branch_limit_text($plan['max_branches']) ?></li>
          <li><?= icon('user-round') ?><?= plan_accounts_text($plan['max_branches']) ?></li>
        </ul>
      </div>

      <section class="plan-row plan-section" aria-label="<?= escape_html(tx('المزايا (وصف)', 'Features (description)')) ?>">
        <?php if (!$sellable && $plan['status'] === 'active'): ?>
          <p class="admin-msg plan-warning" data-tone="warning" data-plan-not-sellable><?= icon('settings', 'icon admin-msg-icon') ?>
            <span><?= bilingual('لا تُباع مدفوعة حتى يُحدد حد الفروع والوحدات.', 'Cannot be sold (paid) until the branch limit and modules are set.') ?></span></p>
        <?php endif; ?>
        <h3 class="plan-section-title"><?= bilingual('المزايا', 'Features') ?> <span class="plan-section-hint"><?= bilingual('وصف فقط', 'description only') ?></span></h3>
        <?php if ($features === []): ?>
          <p class="muted-text"><?= bilingual('لا توجد مزايا مسجلة لهذا الإصدار.', 'No features recorded for this version.') ?></p>
        <?php else: ?>
          <ul class="plan-features"><?php foreach ($first as $f): ?><li><?= icon('check') ?><?= bilingual($f['ar'], $f['en']) ?></li><?php endforeach; ?></ul>
          <?php if ($more !== []): ?>
            <details class="plan-details"><summary><?= bilingual('عرض كل المزايا', 'Show all features') ?> <span class="num">(+<?= count($more) ?>)</span></summary>
              <ul class="plan-features"><?php foreach ($more as $f): ?><li><?= icon('check') ?><?= bilingual($f['ar'], $f['en']) ?></li><?php endforeach; ?></ul></details>
          <?php endif; ?>
        <?php endif; ?>
      </section>

      <details class="plan-row plan-details plan-modules">
        <summary><?= bilingual('الوحدات المُطبّقة على الخادم', 'Modules enforced on the server') ?>
          <?php if ($plan['modules'] === null): ?><span class="plan-summary-note"><?= bilingual('غير مُعدّة', 'not configured') ?></span>
          <?php else: ?><span class="plan-summary-note num"><?= count(array_filter($plan['modules'])) ?>/<?= count($plan['modules']) ?> <?= bilingual('مفعّلة', 'on') ?></span><?php endif; ?></summary>
        <?= plan_modules_cell($plan['modules']) ?>
      </details>

      <p class="plan-row plan-usage">
        <?= bilingual('مستخدمة في', 'Used by') ?> <strong class="num"><?= (int) $plan['period_count'] ?></strong> <?= bilingual('فترة (كل إصدارات الباقة)', 'periods (all versions of the plan)') ?>
        · <strong class="num"><?= (int) ($version_usage[$plan['version_id']] ?? 0) ?></strong> <?= bilingual('على هذا الإصدار', 'on this version') ?> <span class="num">v<?= (int) $plan['version'] ?></span>
      </p>

      <div class="plan-row plan-versions-slot"><?php render_plan_versions($plan, $version_usage); ?></div>

      <footer class="plan-row plan-actions">
        <?php if ($plan['status'] === 'active'): ?>
          <button type="button" class="button button-outline button-small" data-action="edit-plan" data-plan="<?= plan_edit_values($plan) ?>"><?= icon('pencil') ?><?= bilingual('تعديل (إصدار جديد)', 'Edit (new version)') ?></button>
          <button type="button" class="button button-ghost button-small" data-action="plan-status" data-plan-id="<?= (int) $plan['id'] ?>" data-archive="1"><?= bilingual('أرشفة', 'Archive') ?></button>
        <?php else: ?>
          <button type="button" class="button button-outline button-small" data-action="plan-status" data-plan-id="<?= (int) $plan['id'] ?>" data-archive="0"><?= bilingual('استعادة', 'Restore') ?></button>
        <?php endif; ?>
      </footer>
    </article>
    <?php
}

render_app_start($account, '/admin-plans.php', 'Plans & prices');
?>
<div class="admin-page admin-plans">
<div class="page-header">
  <div>
    <h1 class="page-title"><?= bilingual('الباقات والأسعار', 'Plans & prices') ?></h1>
    <p class="page-description"><?= bilingual('كل تعديل يحفظ إصدارًا جديدًا ولا يغيّر الاشتراكات أو الفواتير أو المدفوعات القائمة.',
        'Every edit saves a new version and never changes existing subscriptions, invoices or payments.') ?></p>
  </div>
  <div class="page-actions">
    <button type="button" class="button button-primary" data-action="new-plan"><?= icon('plus') ?><?= bilingual('باقة جديدة', 'New plan') ?></button>
  </div>
</div>

<p class="admin-msg" data-tone="info"><?= icon('user-round', 'icon admin-msg-icon') ?>
  <span><?= bilingual('لكل محل حساب مدير واحد، وحساب واحد لكل فرع. لا يوجد تسعير لكل موظف: تُحدَّد الباقة بعدد الفروع النشطة.',
      'Each shop has one manager account and one account per branch. There is no per-employee pricing: a plan is defined by its number of active branches.') ?></span></p>

<p class="admin-msg" id="plans-message" role="status" hidden></p>

<div class="cycle-bar">
  <div class="cycle-toggle" role="group" data-cycle="monthly" aria-label="<?= escape_html(tx('دورة الفوترة المعروضة', 'Billing cycle shown')) ?>">
    <span class="cycle-indicator" aria-hidden="true"></span>
    <button type="button" data-cycle="monthly" aria-pressed="true"><?= bilingual('شهري', 'Monthly') ?></button>
    <button type="button" data-cycle="annual" aria-pressed="false"><?= bilingual('سنوي', 'Yearly') ?></button>
  </div>
  <?php if ($best_saving !== null): ?>
    <p class="cycle-saving"><?= bilingual('الدفع السنوي يوفّر حتى ' . rtrim(rtrim(number_format($best_saving, 1), '0'), '.') . '% (محسوب من الأسعار المُعدّة)',
        'Yearly billing saves up to ' . rtrim(rtrim(number_format($best_saving, 1), '0'), '.') . '% (calculated from the configured prices)') ?></p>
  <?php endif; ?>
</div>

<?php if ($lineup === []): ?>
  <div class="panel"><?php render_empty_state('credit-card', 'لا توجد باقات', 'No plans', 'أنشئ باقة من زر "باقة جديدة".', 'Create one with "New plan".'); ?></div>
<?php else: ?>
  <div class="plan-grid" style="--plan-columns: <?= min(3, count($lineup)) ?>">
    <?php foreach ($lineup as $plan): ?><?php render_plan_card($plan, $plan['status'] === 'active' ? $premium : ['monthly' => null, 'annual' => null], $version_usage); ?><?php endforeach; ?>
  </div>
<?php endif; ?>
</div>

<?php
/** A labelled switch row for one module (checkbox with role="switch"). */
function render_module_switch(string $key, array $label): void
{
    ?>
    <label class="module-switch">
      <span class="module-switch-text"><strong><?= bilingual($label[0], $label[1]) ?></strong><span class="field-help"><?= bilingual($label[2], $label[3]) ?></span></span>
      <input type="checkbox" role="switch" name="module_<?= $key ?>" value="1">
      <span class="switch-track" aria-hidden="true"><span class="switch-thumb"></span></span>
    </label>
    <?php
}
?>
<dialog class="dialog admin-dialog plan-wizard" id="plan-dialog" aria-labelledby="plan-dialog-title">
  <form id="plan-form" novalidate>
    <div class="wizard-header">
      <div class="wizard-title-row">
        <h2 class="dialog-title" id="plan-dialog-title"><?= bilingual('باقة', 'Plan') ?></h2>
        <button type="button" class="button button-ghost button-icon" data-action="close-dialog" aria-label="<?= tx('إغلاق', 'Close') ?>"
                data-ar-title="إغلاق" data-en-title="Close" title="<?= tx('إغلاق', 'Close') ?>"><?= icon('x') ?></button>
      </div>
      <ol class="wizard-steps">
        <li data-step-tab="1"><span class="wizard-step-number num">1</span><?= bilingual('تفاصيل الباقة', 'Plan details') ?></li>
        <li data-step-tab="2"><span class="wizard-step-number num">2</span><?= bilingual('الأسعار والحدود', 'Pricing and limits') ?></li>
        <li data-step-tab="3"><span class="wizard-step-number num">3</span><?= bilingual('الوحدات والمزايا', 'Modules and features') ?></li>
      </ol>
    </div>

    <div class="wizard-body">
      <input type="hidden" name="plan_id">
      <p class="admin-msg" id="plan-message" role="status" hidden></p>

      <section class="wizard-step" data-step="1" aria-labelledby="step-1-title">
        <h3 class="wizard-step-title" id="step-1-title"><?= bilingual('تفاصيل الباقة', 'Plan details') ?></h3>
        <div class="wizard-grid">
          <div class="form-field"><label class="form-label" for="plan-name-ar"><?= bilingual('الاسم بالعربية', 'Arabic name') ?></label>
            <input class="form-input" id="plan-name-ar" name="name_ar" dir="rtl" required maxlength="100">
            <p class="field-help"><?= bilingual('يظهر للمسؤول وعلى الفواتير.', 'Shown to administrators and on invoices.') ?></p><p class="field-error" data-error-for="name_ar"></p></div>
          <div class="form-field"><label class="form-label" for="plan-name-en"><?= bilingual('الاسم بالإنجليزية', 'English name') ?></label>
            <input class="form-input" id="plan-name-en" name="name_en" dir="ltr" required maxlength="100">
            <p class="field-help"><?= bilingual('النسخة الإنجليزية من الاسم.', 'The English version of the name.') ?></p><p class="field-error" data-error-for="name_en"></p></div>
          <div class="form-field" id="code-field"><label class="form-label" for="plan-code"><?= bilingual('الرمز', 'Code') ?></label>
            <input class="form-input" id="plan-code" name="code" dir="ltr" maxlength="40" pattern="[a-z][a-z0-9_]{1,39}" autocomplete="off">
            <p class="field-help"><?= bilingual('حروف إنجليزية صغيرة وأرقام و _ ، يبدأ بحرف. لا يتغير بعد الإنشاء.', 'Lowercase letters, digits and _, starting with a letter. Cannot change after creation.') ?></p>
            <p class="field-error" data-error-for="code"></p></div>
        </div>
      </section>

      <section class="wizard-step" data-step="2" aria-labelledby="step-2-title" hidden>
        <h3 class="wizard-step-title" id="step-2-title"><?= bilingual('الأسعار والحدود', 'Pricing and limits') ?></h3>
        <div class="wizard-grid">
          <div class="form-field"><label class="form-label" for="plan-monthly"><?= bilingual('السعر الشهري (د.ب)', 'Monthly price (BHD)') ?></label>
            <input class="form-input" id="plan-monthly" name="monthly_price" inputmode="decimal" dir="ltr" placeholder="0.000" autocomplete="off">
            <p class="field-help"><?= bilingual('حتى 3 خانات عشرية. اتركه فارغًا = غير مُعدّ (ليس صفرًا).', 'Up to 3 decimals. Leave empty = not configured (not zero).') ?></p>
            <p class="field-error" data-error-for="monthly_price"></p></div>
          <div class="form-field"><label class="form-label" for="plan-annual"><?= bilingual('السعر السنوي (د.ب)', 'Yearly price (BHD)') ?></label>
            <input class="form-input" id="plan-annual" name="annual_price" inputmode="decimal" dir="ltr" placeholder="0.000" autocomplete="off">
            <p class="field-help"><?= bilingual('اتركه فارغًا إن لم تُبع الباقة سنويًا.', 'Leave empty if the plan is not sold yearly.') ?></p>
            <p class="field-error" data-error-for="annual_price"></p></div>
          <div class="form-field"><label class="form-label" for="plan-branches"><?= bilingual('حد الفروع النشطة', 'Active branch limit') ?></label>
            <input class="form-input" id="plan-branches" name="max_branches" inputmode="numeric" dir="ltr" autocomplete="off">
            <p class="field-help"><?= bilingual('من 1 إلى 1000. فارغ = غير مُعدّ (لا تُباع مدفوعة).', 'From 1 to 1000. Empty = not configured (cannot be sold as paid).') ?></p>
            <p class="field-error" data-error-for="max_branches"></p></div>
        </div>
        <p class="admin-msg" data-tone="info"><?= icon('user-round', 'icon admin-msg-icon') ?>
          <span><?= bilingual('لا تسعير لكل موظف: لكل محل حساب مدير واحد وحساب واحد لكل فرع.', 'No per-employee pricing: each shop has one manager account and one account per branch.') ?></span></p>
      </section>

      <section class="wizard-step" data-step="3" aria-labelledby="step-3-title" hidden>
        <h3 class="wizard-step-title" id="step-3-title"><?= bilingual('الوحدات والمزايا', 'Modules and features') ?></h3>
        <fieldset class="wizard-fieldset" id="plan-modules">
          <legend class="form-label"><?= bilingual('الوحدات المُطبّقة على الخادم', 'Modules enforced on the server') ?></legend>
          <p class="field-help"><?= bilingual('الوحدة المطفأة تُرفض على الخادم لكل حسابات المحل طوال فترة هذه الباقة.', 'A module switched off is refused on the server for every account of the shop during this plan.') ?></p>
          <div class="mode-choice" role="radiogroup" aria-label="<?= escape_html(tx('إعداد الوحدات', 'Module setting')) ?>">
            <label><input type="radio" name="modules_mode_choice" value="not_configured">
              <span><strong><?= bilingual('غير مُعدّة', 'Not configured') ?></strong><span class="field-help"><?= bilingual('لا تُطفأ أي وحدة (لا تُباع مدفوعة).', 'No module is switched off (cannot be sold as paid).') ?></span></span></label>
            <label><input type="radio" name="modules_mode_choice" value="configured">
              <span><strong><?= bilingual('مُعدّة صراحة', 'Set explicitly') ?></strong><span class="field-help"><?= bilingual('كل وحدة مفعّلة أو مطفأة كما تحددها أدناه.', 'Each module is on or off as set below.') ?></span></span></label>
          </div>
          <input type="hidden" name="modules_mode" value="not_configured">
          <div class="module-switches">
            <?php foreach (PLAN_MODULE_LABELS as $key => $label): ?><?php render_module_switch($key, $label); ?><?php endforeach; ?>
          </div>
          <p class="field-error" data-error-for="modules"></p>
        </fieldset>
        <div class="wizard-grid wizard-grid-2">
          <div class="form-field"><label class="form-label" for="plan-features"><?= bilingual('المزايا الوصفية', 'Descriptive features') ?></label>
            <textarea class="form-input" id="plan-features" name="features_text" rows="5" placeholder="فرعان | Two branches"></textarea>
            <p class="field-help"><?= bilingual('للعرض فقط ولا تُطبّق. سطر لكل ميزة: بالعربية | بالإنجليزية.', 'Display text only, not enforced. One line per feature: Arabic | English.') ?></p>
            <p class="field-error" data-error-for="features"></p></div>
          <div class="form-field"><label class="form-label" for="plan-note"><?= bilingual('ملاحظة عن هذا الإصدار', 'Note about this version') ?></label>
            <textarea class="form-input" id="plan-note" name="note" rows="5" maxlength="200"></textarea>
            <p class="field-help"><?= bilingual('اختياري، حتى 200 حرف. تظهر في الإصدارات السابقة.', 'Optional, up to 200 characters. Shown in earlier versions.') ?></p></div>
        </div>
        <section class="wizard-review" aria-labelledby="review-title">
          <h4 id="review-title"><?= bilingual('مراجعة قبل الحفظ', 'Review before saving') ?></h4>
          <dl class="review-list" id="plan-review"></dl>
        </section>
      </section>
    </div>

    <div class="wizard-footer">
      <span class="wizard-progress num" id="wizard-progress"></span>
      <div class="wizard-buttons">
        <button type="button" class="button button-outline" data-action="wizard-back"><?= bilingual('السابق', 'Back') ?></button>
        <button type="button" class="button button-primary" data-action="wizard-next"><?= bilingual('التالي', 'Next') ?></button>
        <button type="submit" class="button button-primary" data-action="wizard-save"><span data-save-label></span></button>
      </div>
    </div>
  </form>
</dialog>
<?php render_app_end(['/assets/js/admin-plans.js']); ?>
