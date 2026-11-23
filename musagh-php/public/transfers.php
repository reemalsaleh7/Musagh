<?php
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
// Shop manager: every transfer of the shop, read only (src/views/manager_transfers.php); branches keep the page below
$viewer = require_capability_page('transfer');
if ($viewer['role'] === 'manager') {
    require_once __DIR__ . '/../src/views/manager_transfers.php';
    render_manager_transfers($viewer);
    return;
}
$account = employee_page('transfer', '/transfers.php', 'nav.transfers');
$list = employee_records($account, 'transfers', (int) ($_GET['page'] ?? 1));
$statement = get_database_connection()->prepare('SELECT id, name_ar, name_en FROM branches WHERE shop_id = :shop AND id <> :branch AND is_active ORDER BY id');
$statement->execute(['shop' => $account['shop_id'], 'branch' => $account['branch_id']]);
$destinations = $statement->fetchAll();
$statement = get_database_connection()->prepare("SELECT id, code FROM items WHERE shop_id = :shop AND branch_id = :branch AND status = 'available' ORDER BY code");
$statement->execute(['shop' => $account['shop_id'], 'branch' => $account['branch_id']]);
$stock = $statement->fetchAll();
render_app_start($account, '/transfers.php', 'Transfers');
render_page_header('التحويلات بين الفروع', 'Interbranch transfers');
?>
<form class="panel employee-operation" data-operation="dispatch">
  <label class="form-label"><?= bilingual('القطعة المتوفرة', 'Available item') ?><select class="form-input" name="item_id" required>
    <option value="">—</option><?php foreach ($stock as $item): ?><option value="<?= (int) $item['id'] ?>"><?= escape_html($item['code']) ?></option><?php endforeach; ?>
  </select></label>
  <label class="form-label"><?= bilingual('الفرع المستلم', 'Receiving branch') ?><select class="form-input" name="to_branch_id" required>
    <option value="">—</option><?php foreach ($destinations as $branch): ?><option value="<?= (int) $branch['id'] ?>" data-ar="<?= escape_html($branch['name_ar']) ?>" data-en="<?= escape_html($branch['name_en']) ?>"><?= escape_html(tx($branch['name_ar'], $branch['name_en'])) ?></option><?php endforeach; ?>
  </select></label>
  <?php employee_input('note', 'ملاحظة (اختياري)', 'Note (optional)'); employee_submit('تأكيد الإرسال', 'Confirm dispatch'); ?>
</form>
<section class="panel"><table class="data-table"><thead><tr><th><?= translated('item.code') ?></th><th><?= bilingual('من / إلى', 'From / To') ?></th><th><?= translated('common.status') ?></th><th><?= translated('common.actions') ?></th></tr></thead><tbody>
<?php foreach ($list['rows'] as $transfer): ?><tr>
  <td><?= escape_html($transfer['code']) ?><br><?= employee_time($transfer['dispatched_at']) ?></td>
  <td><?= bilingual_field($transfer, 'from_name') ?> → <?= bilingual_field($transfer, 'to_name') ?></td><td><?= status_badge('trf', $transfer['status']) ?></td>
  <td><?php if ((int) $transfer['to_branch_id'] === (int) $account['branch_id'] && $transfer['status'] === 'in_transit'): ?>
    <form class="employee-operation" data-operation="receive"><input type="hidden" name="transfer_id" value="<?= (int) $transfer['id'] ?>"><?php employee_submit('تأكيد الاستلام', 'Confirm receipt'); ?></form>
    <form class="employee-operation" data-operation="transfer_issue">
      <input type="hidden" name="transfer_id" value="<?= (int) $transfer['id'] ?>">
      <label><?= bilingual('وصف مشكلة الاستلام', 'Receiving issue') ?><textarea class="form-input" name="reason" required maxlength="500"></textarea></label>
      <?php employee_submit('إبلاغ المدير بمشكلة', 'Report issue to manager'); ?>
    </form>
  <?php elseif ($transfer['status'] === 'issue_reported'): ?>
    <p><?= bilingual('بانتظار قرار المدير', 'Awaiting manager resolution') ?></p><p><?= escape_html($transfer['issue_reason'] ?? '') ?></p>
  <?php elseif ($transfer['received_at']): ?><?= employee_time($transfer['received_at']) ?><?php endif; ?></td>
</tr><?php endforeach; ?></tbody></table><?php employee_empty($list); employee_pagination($list); ?></section>
<?php render_app_end(['/assets/js/employee-workflows.js']); ?>
