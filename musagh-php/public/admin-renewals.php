<?php
/*
 * Platform administrator: Subscriptions & Renewals (FR03, FR30).
 * Every shop that is not a cancelled registration, with its plan, current period, days remaining
 * and subscription status; search, status filter, manual renewal and subscription history.
 * Renewal requests from managers and payments are not part of this page yet.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/renewal_views.php';

$account = require_capability_page('admin');
$today = get_today();

$status_filter = $_GET['status'] ?? '';
$filters = [
    'search' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60),
    'status' => in_array($status_filter, SUBSCRIPTION_STATUSES, true) ? $status_filter : null,
];
$shops = list_shop_subscriptions_for_admin($filters, $today);
$counts = count_subscription_statuses($today);

render_app_start($account, '/admin-renewals.php', 'Subscriptions & Renewals');
render_page_header('الاشتراكات والتجديد', 'Subscriptions & Renewals',
    'حالة اشتراك كل محل، وتجديد الاشتراك يدويًا مع حفظ السجل الكامل.',
    'Each shop\'s subscription status, with manual renewal and the full history.');
?>

<div class="stat-grid">
  <?php render_stat('سارية', 'Valid', (string) $counts['valid']); ?>
  <?php render_stat('تنتهي خلال 30 يومًا', 'Expiring within 30 days', (string) $counts['expiring']); ?>
  <?php render_stat('لم تبدأ بعد', 'Upcoming', (string) $counts['upcoming']); ?>
  <?php render_stat('منتهية', 'Expired', (string) ($counts['expired'] + $counts['none'])); ?>
</div>

<form class="panel filter-bar" id="renewal-filters" method="get" action="/admin-renewals.php" role="search">
  <div class="form-field filter-search">
    <label class="visually-hidden" for="filter-q"><?= translated('common.search') ?></label>
    <input class="form-input form-input-small" id="filter-q" name="q" type="search" value="<?= escape_html($filters['search']) ?>"
           data-ar-placeholder="بحث باسم المحل أو رقم السجل التجاري" data-en-placeholder="Search shop name or CR number"
           placeholder="<?= tx('بحث باسم المحل أو رقم السجل التجاري', 'Search shop name or CR number') ?>">
  </div>
  <select class="form-input form-input-small" name="status" aria-label="<?= tx('حالة الاشتراك', 'Subscription status') ?>">
    <option value="" data-ar="كل الحالات" data-en="All statuses"><?= tx('كل الحالات', 'All statuses') ?></option>
    <?php foreach (SUBSCRIPTION_STATUSES as $status): ?>
      <?php $label = get_translations()['sub.' . $status]; ?>
      <option value="<?= $status ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>
              data-ar="<?= escape_html($label[0]) ?>" data-en="<?= escape_html($label[1]) ?>"><?= escape_html(tx($label[0], $label[1])) ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="button button-outline button-small"><?= translated('common.filter') ?></button>
  <?php if ($filters['search'] !== '' || $filters['status'] !== null): ?>
    <a class="button button-ghost button-small" href="/admin-renewals.php"><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></a>
  <?php endif; ?>
</form>

<?php if ($shops === []): ?>
  <div class="panel">
    <?php render_empty_state('refresh-ccw', 'لا توجد محلات', 'No shops',
        'لا توجد محلات تطابق البحث أو الحالة المختارة.', 'No shops match the search or the chosen status.'); ?>
  </div>
<?php else: ?>
  <div class="panel table-wrapper">
    <table class="data-table">
      <thead>
        <tr>
          <th><?= translated('nav.shops') ?></th>
          <th><?= bilingual('السجل التجاري', 'CR number') ?></th>
          <th><?= bilingual('الباقة', 'Plan') ?></th>
          <th><?= bilingual('الفترة الحالية', 'Current period') ?></th>
          <th><?= bilingual('مشمول حتى', 'Covered until') ?></th>
          <th><?= bilingual('المتبقي', 'Remaining') ?></th>
          <th><?= bilingual('حالة الاشتراك', 'Subscription status') ?></th>
          <th><?= translated('common.actions') ?></th>
        </tr>
      </thead>
      <tbody id="renewal-rows">
        <?php foreach ($shops as $shop): ?>
          <?php render_renewal_row($shop, $today); ?>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<!--
  Renew subscription, in three steps (shown and hidden by admin-renewals.js):
    edit    -> choose the new period, then "Review renewal" (the server checks it; nothing is saved)
    confirm -> read the summary, then "Confirm renewal" (saved once)
    done    -> success message; the table row and History are already updated
-->
<dialog class="dialog dialog-wide" id="renew-dialog" aria-labelledby="renew-dialog-title">
  <form id="renew-form" novalidate>
    <input type="hidden" name="shop_id">
    <div class="dialog-header">
      <?= bilingual('تجديد الاشتراك', 'Renew subscription', 'h2', 'dialog-title') ?>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
    </div>

    <div class="dialog-body">
      <p class="strong-text"><span id="renew-shop-name"></span> · <bdi class="isolate-ltr" id="renew-shop-cr"></bdi></p>
      <div class="note note-error" id="renew-error" role="alert" hidden>
        <?= icon('info') ?>
        <div id="renew-error-text"></div>
      </div>
    </div>

    <div class="dialog-body" id="renew-step-edit">
      <?= bilingual('الاشتراك الحالي', 'Current subscription', 'h3', 'form-section-title') ?>
      <dl class="details-list">
        <div><dt><?= bilingual('الباقة', 'Plan') ?></dt><dd id="renew-current-plan"></dd></div>
        <div><dt><?= bilingual('الفترة', 'Period') ?></dt><dd><bdi class="isolate-ltr" id="renew-current-period"></bdi></dd></div>
        <div><dt><?= bilingual('مشمول حتى', 'Covered until') ?></dt><dd><bdi class="isolate-ltr" id="renew-covered-until"></bdi></dd></div>
        <div><dt><?= bilingual('الحالة', 'Status') ?></dt><dd id="renew-current-status"></dd></div>
        <div><dt><?= bilingual('آخر تجديد', 'Last renewal') ?></dt><dd id="renew-last-renewal"></dd></div>
      </dl>

      <?= bilingual('الفترة الجديدة', 'New period', 'h3', 'form-section-title') ?>
      <div class="form-grid">
        <div class="form-field">
          <label class="form-label" for="renew-plan"><?= bilingual('الباقة', 'Plan') ?></label>
          <select class="form-input" id="renew-plan" name="plan">
            <?php foreach (SUBSCRIPTION_PLANS as $plan): ?>
              <?php $label = get_translations()['plan.' . $plan]; ?>
              <option value="<?= $plan ?>" data-ar="<?= escape_html($label[0]) ?>" data-en="<?= escape_html($label[1]) ?>"><?= escape_html(tx($label[0], $label[1])) ?></option>
            <?php endforeach; ?>
          </select>
          <p class="field-error" role="alert"></p>
        </div>
        <div class="form-field">
          <label class="form-label" for="renew-months"><?= bilingual('المدة', 'Duration') ?></label>
          <select class="form-input" id="renew-months" name="months">
            <?php foreach (RENEWAL_DURATIONS_MONTHS as $months): ?>
              <option value="<?= $months ?>" <?= $months === 12 ? 'selected' : '' ?> data-ar="<?= $months ?> شهر" data-en="<?= $months ?> month<?= $months === 1 ? '' : 's' ?>"><?= tx($months . ' شهر', $months . ' month' . ($months === 1 ? '' : 's')) ?></option>
            <?php endforeach; ?>
            <option value="" data-ar="تاريخ انتهاء مخصص" data-en="Custom end date"><?= tx('تاريخ انتهاء مخصص', 'Custom end date') ?></option>
          </select>
        </div>
        <div class="form-field">
          <label class="form-label" for="renew-start"><?= bilingual('تاريخ البدء', 'Start date') ?></label>
          <input class="form-input" id="renew-start" name="start_date" type="date" required>
          <p class="field-error" role="alert"></p>
        </div>
        <div class="form-field">
          <label class="form-label" for="renew-end"><?= bilingual('تاريخ الانتهاء', 'End date') ?></label>
          <input class="form-input" id="renew-end" name="end_date" type="date" required>
          <p class="field-error" role="alert"></p>
        </div>
      </div>
      <div class="note">
        <?= icon('info') ?>
        <div>
          <?= bilingual('الاشتراك الساري يُجدَّد من اليوم التالي لنهايته، والمنتهي من اليوم. لا يمكن أن تتداخل الفترات، والفترات السابقة تبقى محفوظة.',
              'A valid subscription is renewed from the day after it ends; an expired one from today. Periods cannot overlap, and earlier periods are kept.') ?>
          <?= bilingual(' التجديد لا يرفع إيقاف المحل ولا يفعّل أي حساب.', ' Renewing does not lift a shop suspension or activate any account.') ?>
        </div>
      </div>
    </div>

    <div class="dialog-body" id="renew-step-confirm" hidden>
      <?= bilingual('راجع التجديد قبل الحفظ', 'Check the renewal before saving', 'h3', 'form-section-title') ?>
      <dl class="details-list">
        <div><dt><?= bilingual('الباقة', 'Plan') ?></dt><dd id="renew-confirm-plan"></dd></div>
        <div><dt><?= bilingual('الفترة الجديدة', 'New period') ?></dt><dd><bdi class="isolate-ltr" id="renew-confirm-period"></bdi></dd></div>
        <div><dt><?= bilingual('عدد الأيام', 'Days') ?></dt><dd class="num" id="renew-confirm-days"></dd></div>
      </dl>
      <p class="muted-text small-text" id="renew-confirm-future" hidden>
        <?= bilingual('تبدأ الفترة الجديدة لاحقًا، لذلك تبقى الفترة الحالية كما هي حتى تنتهي، ويتغير "مشمول حتى".',
            'The new period starts later, so the current period stays as it is until it ends, and "Covered until" changes.') ?>
      </p>
      <p class="muted-text small-text" id="renew-confirm-suspended" hidden>
        <?= bilingual('هذا المحل موقوف وسيبقى موقوفًا بعد التجديد. يمكن إعادة تفعيله من صفحة المحلات عند الحاجة.',
            'This shop is suspended and stays suspended after renewal. Reactivate it from the Shops page if needed.') ?>
      </p>
    </div>

    <div class="dialog-body" id="renew-step-done" hidden>
      <div class="note note-success" role="status">
        <?= icon('circle-check') ?>
        <div>
          <strong><?= bilingual('تم حفظ التجديد.', 'The renewal was saved.') ?></strong>
          <div><?= bilingual('الفترة الجديدة: ', 'New period: ') ?><bdi class="isolate-ltr" id="renew-done-period"></bdi></div>
          <div><?= bilingual('مشمول حتى: ', 'Covered until: ') ?><bdi class="isolate-ltr" id="renew-done-covered"></bdi></div>
        </div>
      </div>
    </div>

    <div class="dialog-footer">
      <button type="button" class="button button-outline" data-action="close-dialog" id="renew-cancel"><?= translated('common.cancel') ?></button>
      <button type="button" class="button button-outline" id="renew-back" hidden><?= translated('common.back') ?></button>
      <button type="submit" class="button button-primary" id="renew-submit"></button>
    </div>
  </form>
</dialog>

<!-- Subscription history -->
<dialog class="dialog dialog-wide" id="history-dialog" aria-labelledby="history-dialog-title">
  <div class="dialog-header">
    <?= bilingual('سجل الاشتراكات', 'Subscription history', 'h2', 'dialog-title') ?>
    <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
  </div>
  <div class="dialog-body">
    <p class="strong-text"><span id="history-shop-name"></span> · <bdi class="isolate-ltr" id="history-shop-cr"></bdi></p>
    <div class="table-wrapper">
      <table class="data-table">
        <thead>
          <tr>
            <th><?= bilingual('الباقة', 'Plan') ?></th>
            <th><?= bilingual('الفترة', 'Period') ?></th>
            <th><?= bilingual('النوع', 'Type') ?></th>
            <th><?= bilingual('أُضيف في', 'Added on') ?></th>
            <th><?= bilingual('بواسطة', 'By') ?></th>
          </tr>
        </thead>
        <tbody id="history-rows"></tbody>
      </table>
    </div>
  </div>
  <div class="dialog-footer">
    <button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.close') ?></button>
  </div>
</dialog>

<script type="application/json" id="plan-names"><?= json_encode(array_combine(SUBSCRIPTION_PLANS, array_map(fn ($plan) => get_translations()['plan.' . $plan], SUBSCRIPTION_PLANS)), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
<?php
render_app_end(['/assets/js/admin-renewals.js']);
