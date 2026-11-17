<?php
require_once __DIR__ . '/../employee_stock.php';
require_once __DIR__ . '/app_shell.php';

/** Replace only employee placeholders; manager/admin workflows are left to teammates. */
function employee_page(string $capability, string $path, string $title_key): array
{
    $account = require_capability_page($capability);
    if ($account['role'] !== 'branch') {
        render_coming_soon_page($account, $path, $title_key);
        exit;
    }
    return employee_actor($account, $capability);
}

function employee_money($fils): string
{
    return '<span class="num ltr">' . escape_html(format_fils_as_bhd((int) $fils)) . '</span> ' . tx('د.ب', 'BHD');
}

function employee_time(string $time): string
{
    return escape_html((new DateTimeImmutable($time))->setTimezone(new DateTimeZone('Asia/Bahrain'))->format('Y-m-d H:i:s'));
}

function employee_input(string $name, string $ar, string $en, string $type = 'text', bool $required = false): void
{
    ?><div class="form-field"><label class="form-label"><?= bilingual($ar, $en) ?>
      <input class="form-input" name="<?= escape_html($name) ?>" type="<?= escape_html($type) ?>" <?= $required ? 'required' : '' ?> maxlength="200">
    </label></div><?php
}

function employee_pagination(array $list): void
{
    ?><nav class="pagination" aria-label="<?= escape_html(tx('الصفحات', 'Pages')) ?>">
    <?php for ($page = max(1, $list['page'] - 2); $page <= min($list['pages'], $list['page'] + 2); $page++): ?>
      <a class="button button-outline button-small" href="?page=<?= $page ?>" <?= $page === $list['page'] ? 'aria-current="page"' : '' ?>><?= $page ?></a>
    <?php endfor; ?></nav><?php
}

function employee_empty(array $list): void
{
    if ($list['rows'] === []) {
        echo bilingual('لا توجد سجلات متاحة لهذا الفرع.', 'No records are available for this branch.', 'p', 'muted-text');
    }
}

function employee_submit(string $ar, string $en): void
{
    echo '<button class="button button-primary" type="submit">' . bilingual($ar, $en) . '</button>';
}
