<?php
/*
 * Gold rate panel (FR17): BHD per gram for 24K, 22K, 21K, 18K and 14K, with the source and update times.
 * PHP prints the last saved rate; assets/js/gold-rate.js shows it and checks for a newer one.
 * Include assets/js/gold-rate.js on any page that uses this panel.
 *
 * $auto_check_seconds > 0 makes the page ask /api/gold-rate.php again every N seconds. The endpoint
 * answers from the database and only calls the provider when the saved price is due (every 10 minutes).
 */

require_once __DIR__ . '/../gold_rates.php';
require_once __DIR__ . '/components.php';

function render_gold_rate_panel(array $account, int $auto_check_seconds = 0): void
{
    $max_age_hours = get_shop_rate_max_age_hours($account['shop_id'] === null ? null : (int) $account['shop_id']);
    $initial = describe_gold_rate(get_latest_gold_rate(), $max_age_hours);
    ?>
    <section class="panel gold-rate-panel" id="gold-rate-panel" data-initial="<?= escape_html(json_encode($initial)) ?>"
             data-auto-check-seconds="<?= $auto_check_seconds ?>" aria-live="polite">
      <div class="gold-rate-header">
        <div>
          <?= bilingual('سعر الذهب العالمي (السعر الفوري)', 'International gold price (spot)', 'h2', 'section-title') ?>
          <?= bilingual('بالدينار البحريني لكل غرام', 'Bahraini dinars per gram', 'p', 'muted-text small-text') ?>
        </div>
        <div class="gold-rate-actions">
          <span class="badge" id="gold-rate-status"></span>
          <button type="button" class="button button-outline button-small" id="gold-rate-refresh">
            <?= icon('refresh-ccw') ?><?= translated('rate.refresh') ?>
          </button>
        </div>
      </div>

      <div class="gold-rate-grid" id="gold-rate-grid"></div>

      <p class="gold-rate-updated small-text" id="gold-rate-updated"></p>

      <div class="note" id="gold-rate-message" hidden>
        <?= icon('info') ?>
        <div id="gold-rate-message-text"></div>
      </div>

      <?= bilingual(
          'هذه قيمة الذهب الخام فقط، ولا تشمل المصنعية أو الرسوم أو ضريبة القيمة المضافة أو هامش ربح المحل.',
          'Raw gold value only: excludes making charges, fees, VAT and the shop\'s profit margin.',
          'p', 'muted-text small-text') ?>

      <?php // Technical details (provider, spot price, conversion, fetch time): collapsed, never needed to read the price ?>
      <details class="gold-rate-details">
        <summary><?= bilingual('المصدر وتفاصيل التحويل', 'Source and conversion details') ?></summary>
        <p class="gold-rate-source small-text muted-text" id="gold-rate-source"></p>
      </details>
    </section>
    <?php
}
