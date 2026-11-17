<?php

require_once __DIR__ . '/activity_views.php';

/** Translate only recorded field labels; historical values and free text stay as recorded. */
function item_history_detail_text(string $details, string $language): string
{
    if ($language === 'en') {
        return $details;
    }
    $labels = [
        'type' => 'النوع', 'karat' => 'العيار', 'weight' => 'الوزن',
        'purchase cost' => 'تكلفة الشراء', 'making basis' => 'طريقة المصنعية',
        'making value' => 'قيمة المصنعية', 'fees' => 'الرسوم',
        'description (AR)' => 'الوصف (عربي)', 'description (EN)' => 'الوصف (إنجليزي)', 'supplier' => 'المورد',
    ];
    return preg_replace_callback(
        '/(^| · |; )(type|karat|weight|purchase cost|making basis|making value|fees|description \(AR\)|description \(EN\)|supplier): /u',
        fn ($match) => $match[1] . $labels[$match[2]] . ': ', $details
    );
}

function render_item_history(array $history): void
{
    ?>
    <section class="panel history-panel" aria-labelledby="item-history-title">
      <h2 id="item-history-title" class="section-title"><?= bilingual('سجل القطعة', 'Item history') ?></h2>
      <?= bilingual('الأحداث المسجلة من الأقدم إلى الأحدث · بتوقيت البحرين',
          'Recorded events, oldest first · Bahrain time', 'p', 'muted-text small-text') ?>
      <?php if ($history === []): ?>
        <?= bilingual('لا توجد أحداث مسجلة متاحة للعرض.', 'No recorded item events are available.', 'p', 'muted-text') ?>
      <?php else: ?>
        <ol class="history-list item-history-list">
          <?php foreach ($history as $entry): ?>
            <?php $time = (new DateTimeImmutable($entry['created_at']))->setTimezone(new DateTimeZone('Asia/Bahrain')); ?>
            <li>
              <time class="num ltr small-text muted-text" datetime="<?= escape_html($time->format('c')) ?>"><?= escape_html($time->format('Y-m-d H:i:s')) ?></time>
              <span><?= activity_label($entry['action']) ?></span>
              <span class="muted-text small-text">
                <?= ($entry['display_name_ar'] ?? '') !== '' || ($entry['display_name_en'] ?? '') !== ''
                    ? bilingual_field($entry, 'display_name')
                    : bilingual('اسم الحساب غير متاح', 'Account name unavailable') ?>
              </span>
              <?php if ($entry['details_restricted']): ?>
                <?= bilingual('التفاصيل الإضافية غير متاحة لهذا الحساب.', 'Additional details are restricted for this account.', 'p', 'item-history-details muted-text small-text') ?>
              <?php elseif ($entry['details'] !== ''): ?>
                <div class="item-history-details" dir="auto"><?= bilingual(item_history_detail_text($entry['details'], 'ar'), $entry['details']) ?></div>
              <?php else: ?>
                <?= bilingual('لم تُسجّل تفاصيل إضافية.', 'No additional details were recorded.', 'p', 'item-history-details muted-text small-text') ?>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </section>
    <?php
}
