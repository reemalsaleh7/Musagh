<?php
/*
 * The invoice sheet (screen and A4 print), shared by invoice.php (a real invoice) and invoice-preview.php (the design
 * preview in Settings). Every amount and detail comes from the $sale / $lines given: for a real invoice that is the
 * invoice as SAVED at sale time, never recalculated with today's gold price or tax settings.
 *
 * $options: logo_url (the invoice's own copy, or null), stamp ('none' | 'real' | 'sample'), stamp_url (real stamp),
 *           sample_name (the shop name written on the sample stamp, preview only).
 * The customer signature area is always left empty.
 */

require_once __DIR__ . '/components.php';

/** Sale line ids of a sale whose record was cancelled (return_requests kind 'void', completed); [] before migration 017. */
function invoice_voided_line_ids(int $sale_id): array
{
    $database = get_database_connection();
    $ready = $database->query("SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'return_requests' AND column_name = 'kind')")->fetchColumn() === true;
    if (!$ready) {
        return [];
    }
    $statement = $database->prepare("SELECT sale_line_id FROM return_requests WHERE sale_id = :id AND kind = 'void' AND status = 'refunded'");
    $statement->execute(['id' => $sale_id]);
    return array_fill_keys(array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)), true);
}

function render_invoice_sheet(array $sale, array $lines, array $options = []): void
{
    $payment = match ($sale['payment_method']) { 'cash' => ['نقدًا', 'Cash'], 'card' => ['بطاقة', 'Card'], default => ['تحويل بنكي', 'Bank transfer'] };
    $bhd = fn ($fils) => '<bdi dir="ltr" class="num">' . escape_html(format_fils_as_bhd_display((int) $fils)) . '</bdi>';
    $time = fn (string $value) => escape_html((new DateTimeImmutable($value))->setTimezone(new DateTimeZone('Asia/Bahrain'))->format('Y-m-d H:i'));
    $contact = array_filter([(string) $sale['shop_phone'], (string) $sale['shop_email']], fn ($v) => trim($v) !== '');
    $stamp = $options['stamp'] ?? 'none';
    // Lines whose sale record was cancelled (an item marked sold by mistake, migration 017): kept, marked "cancelled"
    $voided = invoice_voided_line_ids((int) $sale['id']);
    ?>
    <article class="panel invoice-document invoice-sheet" aria-label="<?= escape_html(tx('فاتورة ', 'Invoice ') . $sale['invoice_no']) ?>">
      <header class="inv-head">
        <div class="inv-brand">
          <?php if (!empty($options['logo_url'])): ?><span class="inv-logo"><img src="<?= escape_html($options['logo_url']) ?>" alt=""></span><?php endif; ?>
          <div>
            <?= bilingual_field($sale, 'shop_name', 'h2', 'inv-shop') ?>
            <p class="inv-branch"><?= bilingual_field($sale, 'branch_name') ?></p>
          </div>
        </div>
        <div class="inv-title-box">
          <p class="inv-title"><?= $sale['tax_enabled'] ? bilingual('فاتورة ضريبية', 'Tax invoice') : bilingual('فاتورة بيع', 'Sales invoice') ?></p>
          <dl class="inv-meta">
            <div><dt><?= bilingual('رقم الفاتورة', 'Invoice no.') ?></dt><dd><bdi dir="ltr"><?= escape_html($sale['invoice_no']) ?></bdi></dd></div>
            <div><dt><?= bilingual('التاريخ', 'Date') ?></dt><dd><bdi dir="ltr" class="num"><?= $time($sale['created_at']) ?></bdi></dd></div>
          </dl>
        </div>
      </header>

      <section class="inv-parties">
        <div>
          <h3 class="inv-label"><?= bilingual('المحل', 'Shop') ?></h3>
          <p><?= bilingual('السجل التجاري', 'CR') ?>: <bdi dir="ltr"><?= escape_html($sale['shop_cr_number']) ?></bdi></p>
          <?php if ($contact !== []): ?><p><bdi dir="ltr"><?= escape_html(implode(' · ', $contact)) ?></bdi></p><?php endif; ?>
          <?php if (trim($sale['shop_address_ar'] . $sale['shop_address_en']) !== ''): ?><p><?= bilingual_field($sale, 'shop_address') ?></p><?php endif; ?>
          <?php if (trim($sale['branch_address_ar'] . $sale['branch_address_en']) !== ''): ?><p><?= bilingual('الفرع', 'Branch') ?>: <?= bilingual_field($sale, 'branch_address') ?>
            <?php if (trim((string) $sale['branch_phone']) !== ''): ?> · <bdi dir="ltr"><?= escape_html($sale['branch_phone']) ?></bdi><?php endif; ?></p><?php endif; ?>
        </div>
        <div>
          <h3 class="inv-label"><?= bilingual('العميل', 'Customer') ?></h3>
          <p dir="auto"><?= trim((string) $sale['customer_name']) !== '' ? escape_html($sale['customer_name']) : '—' ?></p>
          <p><?= bilingual('الدفع', 'Payment') ?>: <?= bilingual(...$payment) ?><?php if (trim((string) $sale['payment_reference']) !== ''): ?> · <bdi dir="ltr"><?= escape_html($sale['payment_reference']) ?></bdi><?php endif; ?></p>
          <p><?= bilingual('البائع', 'Seller') ?>: <?= bilingual_field($sale, 'seller_name') ?></p>
        </div>
      </section>

      <div class="inv-table-wrap">
        <table class="inv-lines">
          <thead><tr>
            <th scope="col">#</th>
            <th scope="col"><?= bilingual('القطعة', 'Item') ?></th>
            <th scope="col" class="inv-num"><?= translated('item.karat') ?></th>
            <th scope="col" class="inv-num"><?= bilingual('الوزن (غ)', 'Weight (g)') ?></th>
            <th scope="col" class="inv-num"><?= bilingual('سعر الغرام', 'Rate / g') ?></th>
            <th scope="col" class="inv-num"><?= translated('price.gold') ?></th>
            <th scope="col" class="inv-num"><?= translated('price.making') ?></th>
            <th scope="col" class="inv-num"><?= translated('price.fees') ?></th>
            <th scope="col" class="inv-num"><?= bilingual('الخصم', 'Discount') ?></th>
            <th scope="col" class="inv-num"><?= translated('price.vat') ?></th>
            <th scope="col" class="inv-num"><?= translated('price.total') ?></th>
          </tr></thead>
          <tbody>
            <?php foreach ($lines as $i => $line): ?>
              <?php $is_voided = isset($voided[(int) $line['id']]); ?>
              <tr<?= $is_voided ? ' class="inv-line-voided"' : '' ?>>
                <td class="inv-num"><?= $i + 1 ?></td>
                <td><span class="inv-item"><?= bilingual_field($line, 'description') ?></span><?= $is_voided ? '<span class="inv-void-badge">' . bilingual('ملغاة', 'Cancelled') . '</span>' : '' ?>
                  <span class="inv-sub"><bdi dir="ltr"><?= escape_html($line['item_code']) ?></bdi> · <?= bilingual('سعر الذهب وقت البيع', 'Gold rate at sale') ?>: <?= escape_html($line['rate_source']) ?>, <bdi dir="ltr"><?= $time($line['rate_fetched_at']) ?></bdi></span></td>
                <td class="inv-num"><bdi dir="ltr"><?= (int) $line['karat'] ?>K</bdi></td>
                <td class="inv-num"><bdi dir="ltr" class="num"><?= escape_html(format_mg_as_grams((int) $line['weight_mg'])) ?></bdi></td>
                <?php foreach (['karat_rate_fils', 'gold_fils', 'making_fils', 'fees_fils', 'discount_fils', 'vat_fils'] as $field): ?>
                  <td class="inv-num"><?= $bhd($line[$field]) ?></td>
                <?php endforeach; ?>
                <td class="inv-num inv-strong"><?= $bhd($line['total_fils']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="inv-end">
        <section class="inv-bottom">
          <p class="inv-note"><?= bilingual('المبالغ بالدينار البحريني (د.ب)، محسوبة وقت البيع بسعر الذهب المسجل لكل قطعة.', 'Amounts in Bahraini dinars (BHD), calculated at sale time with the gold rate recorded for each item.') ?>
            <?= $sale['tax_enabled']
                ? bilingual('ضريبة القيمة المضافة ' . format_bp_as_percent((int) $sale['tax_rate_bp']) . '% على ' . ($sale['tax_base'] === 'full' ? 'كامل القيمة' : 'المصنعية والرسوم') . '.',
                    'VAT ' . format_bp_as_percent((int) $sale['tax_rate_bp']) . '% on ' . ($sale['tax_base'] === 'full' ? 'the full value' : 'making charges and fees') . '.')
                : bilingual('بدون ضريبة.', 'No VAT.') ?></p>
          <dl class="inv-summary">
            <div><dt><?= bilingual('قبل الخصم والضريبة', 'Subtotal') ?></dt><dd><?= $bhd($sale['subtotal_fils']) ?></dd></div>
            <?php if ((int) $sale['discount_fils'] !== 0): ?><div><dt><?= bilingual('الخصم', 'Discount') ?></dt><dd>− <?= $bhd($sale['discount_fils']) ?></dd></div><?php endif; ?>
            <div><dt><?= bilingual('ضريبة القيمة المضافة', 'VAT') ?></dt><dd><?= $bhd($sale['vat_fils']) ?></dd></div>
            <div class="inv-total"><dt><?= bilingual('الإجمالي', 'Total') ?></dt><dd><?= $bhd($sale['total_fils']) ?> <span class="inv-unit"><?= bilingual('د.ب', 'BHD') ?></span></dd></div>
          </dl>
        </section>

        <footer class="inv-sign">
          <div class="inv-sign-box">
            <span class="inv-label"><?= bilingual('ختم المحل', 'Shop stamp') ?></span>
            <div class="inv-stamp-area">
              <?php if ($stamp === 'real' && !empty($options['stamp_url'])): ?>
                <img class="inv-real-stamp" src="<?= escape_html($options['stamp_url']) ?>" alt="<?= escape_html(tx('ختم المحل', 'Shop stamp')) ?>">
              <?php elseif ($stamp === 'sample'): ?>
                <?php // Preview only: the shop's name with "sample - not valid". Never printed on an issued invoice. ?>
                <svg class="inv-sample-stamp" viewBox="0 0 160 160" role="img" aria-label="<?= escape_html(tx('ختم تجريبي: نموذج غير معتمد', 'Sample stamp: not valid')) ?>">
                  <circle cx="80" cy="80" r="74" fill="none" stroke="currentColor" stroke-width="3"/>
                  <circle cx="80" cy="80" r="62" fill="none" stroke="currentColor" stroke-width="1.5" stroke-dasharray="4 3"/>
                  <?php $name = (string) ($options['sample_name'] ?? ''); $size = mb_strlen($name) > 16 ? 11 : (mb_strlen($name) > 11 ? 13 : 16); ?>
                  <text x="80" y="72" text-anchor="middle" font-size="<?= $size ?>" font-weight="700" fill="currentColor"><?= escape_html(mb_strimwidth($name, 0, 26, '…')) ?></text>
                  <text x="80" y="96" text-anchor="middle" font-size="11" fill="currentColor">نموذج غير معتمد</text>
                  <text x="80" y="112" text-anchor="middle" font-size="8.5" fill="currentColor" font-family="sans-serif">SAMPLE · NOT VALID</text>
                </svg>
              <?php endif; ?>
            </div>
          </div>
          <div class="inv-sign-box">
            <span class="inv-label"><?= bilingual('توقيع العميل', 'Customer signature') ?></span>
            <div class="inv-sign-line" aria-hidden="true"></div>
          </div>
        </footer>
      </div>
    </article>
    <?php
}
