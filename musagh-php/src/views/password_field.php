<?php
/*
 * Password input with a show / hide (eye) button. Used on every page with a password field
 * (sign in, account activation, and later password reset / change password).
 *
 * - The password is hidden by default (type="password").
 * - assets/js/password-toggle.js shows the button and switches the type. Without JavaScript the
 *   button stays hidden and the field works as a normal password field.
 * - The button has a text label in both languages ("Show password" / "Hide password") and
 *   aria-pressed, so screen readers announce what it does and whether the password is shown.
 * - Include assets/js/password-toggle.js on the page.
 */

require_once __DIR__ . '/icons.php';

/**
 * $attributes: extra HTML attributes for the <input>, already escaped by the caller,
 * e.g. 'name="password" autocomplete="current-password" required'.
 */
function render_password_input(string $id, string $attributes): void
{
    $id_html = htmlspecialchars($id, ENT_QUOTES);
    ?>
    <div class="password-field">
      <input class="form-input" id="<?= $id_html ?>" type="password" dir="ltr" autocapitalize="none" spellcheck="false" <?= $attributes ?>>
      <button type="button" class="password-toggle" data-password-toggle="<?= $id_html ?>" aria-controls="<?= $id_html ?>" aria-pressed="false"
              data-ar-title="إظهار كلمة المرور" data-en-title="Show password" title="Show password" aria-label="Show password" hidden>
        <?= icon('eye', 'icon password-toggle-show') ?>
        <?= icon('eye-off', 'icon password-toggle-hide') ?>
      </button>
    </div>
    <?php
}
