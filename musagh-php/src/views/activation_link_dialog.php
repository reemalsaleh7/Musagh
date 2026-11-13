<?php
/*
 * Dialog shown after an invitation is sent. In local development (mail mode "outbox")
 * it also shows the activation link, because no real email is delivered.
 * Filled and opened by showActivationResult() in assets/js/activation-dialog.js.
 */
?>
<dialog class="dialog" id="activation-result-dialog" aria-labelledby="activation-result-title">
  <div class="dialog-header">
    <?= bilingual('تم إرسال الدعوة', 'Invitation sent', 'h2', 'dialog-title') ?>
  </div>
  <div class="dialog-body">
    <?= bilingual('أُرسل رابط التفعيل إلى البريد الإلكتروني للحساب.', 'The activation link was sent to the account\'s email.', 'p') ?>
    <div class="note" id="development-link-box" hidden>
      <?= icon('info') ?>
      <div>
        <?= bilingual('وضع التطوير المحلي: البريد محفوظ في storage/outbox ولم يُرسل فعليًا. يمكنك فتح الرابط مباشرة:',
            'Local development mode: the email was saved in storage/outbox, not actually sent. You can open the link directly:', 'p') ?>
        <p class="ltr development-link" id="development-link-text"></p>
        <button type="button" class="button button-outline button-small" id="copy-development-link">
          <?= icon('copy') ?><?= bilingual('نسخ الرابط', 'Copy link') ?>
        </button>
      </div>
    </div>
  </div>
  <div class="dialog-footer">
    <button type="button" class="button button-primary" id="activation-result-done"><?= translated('common.close') ?></button>
  </div>
</dialog>
