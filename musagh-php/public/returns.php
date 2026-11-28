<?php
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
$account = employee_page('sell', '/returns.php', 'nav.returns');
$list = employee_records($account, 'returns', (int) ($_GET['page'] ?? 1));
$statement = get_database_connection()->prepare("SELECT l.id, l.item_code, s.invoice_no, l.total_fils FROM sale_lines l JOIN sales s ON s.id = l.sale_id
    WHERE s.shop_id = :shop AND s.branch_id = :branch AND s.created_at + interval '72 hours' >= clock_timestamp()
      AND NOT EXISTS (SELECT 1 FROM return_requests r WHERE r.sale_line_id = l.id AND r.status IN ('pending', 'approved', 'refunded')) ORDER BY s.created_at DESC, l.id DESC");
$statement->execute(['shop' => $account['shop_id'], 'branch' => $account['branch_id']]);
$eligible = $statement->fetchAll();
render_app_start($account, '/returns.php', 'Returns');
render_page_header('طلبات الإرجاع', 'Return requests');
?>
<section class="panel"><?= bilingual('يجب تقديم الطلب خلال 72 ساعة من البيع. يلزم اعتماد المدير قبل تسجيل رد المبلغ، ويُرد المبلغ الأصلي المدفوع للقطعة.',
    'Submit within 72 hours of sale. Manager approval is required before recording a refund, using the original amount paid for the item.', 'p') ?>
<form class="employee-operation" data-operation="return_request">
  <label class="form-label"><?= bilingual('القطعة والفاتورة الأصلية', 'Item and original invoice') ?><select class="form-input" name="sale_line_id" required>
    <option value="">—</option><?php foreach ($eligible as $line): ?><option value="<?= (int) $line['id'] ?>"><?= escape_html($line['invoice_no'] . ' · ' . $line['item_code'] . ' · ' . format_fils_as_bhd_display((int) $line['total_fils'])) ?></option><?php endforeach; ?>
  </select></label>
  <?php employee_input('reason', 'سبب الإرجاع', 'Return reason', 'text', true); employee_submit('إرسال طلب للمدير', 'Submit request to manager'); ?>
</form></section>
<section class="panel"><table class="data-table"><thead><tr><th><?= bilingual('الفاتورة / القطعة', 'Invoice / item') ?></th><th><?= translated('common.status') ?></th><th><?= bilingual('المبلغ الأصلي', 'Original amount') ?></th><th><?= translated('common.actions') ?></th></tr></thead><tbody>
<?php foreach ($list['rows'] as $request): ?><tr id="return-<?= (int) $request['id'] ?>" tabindex="-1">
  <td><?= escape_html($request['invoice_no'] . ' · ' . $request['code']) ?><br><?= employee_time($request['requested_at']) ?><br><?= escape_html($request['reason']) ?></td>
  <td><?= status_badge('ret', $request['status']) ?><br><?= escape_html($request['decision_reason'] ?? '') ?></td><td><?= employee_money($request['paid_fils']) ?></td>
  <td><?php if ($request['status'] === 'approved'): ?>
    <form class="employee-operation" data-operation="refund"><input type="hidden" name="return_id" value="<?= (int) $request['id'] ?>">
      <label class="form-label"><?= bilingual('حالة القطعة', 'Item condition') ?><select class="form-input" name="condition" required>
        <option value="">—</option><option value="good"><?= tx('سليمة ومتوفرة للبيع', 'Good and available for sale') ?></option>
        <option value="damaged"><?= tx('تالفة', 'Damaged') ?></option><option value="needs_inspection"><?= tx('غير مؤكدة / تحتاج فحصًا', 'Uncertain / needs inspection') ?></option>
      </select></label>
      <label><input type="checkbox" name="condition_confirmed" required><?= bilingual('أؤكد استلام القطعة والتحقق من حالتها وتوفرها.', 'I confirm physical receipt and verification of the item condition and availability.') ?></label>
      <?php employee_submit('تسجيل رد المبلغ الأصلي', 'Record original-price refund'); ?>
    </form>
  <?php elseif ($request['status'] === 'refunded'): ?><?= ($request['kind'] ?? 'return') === 'void' ? bilingual('أُلغي البيع (بدون صرف)', 'Sale cancelled (no payout)') . ' · ' : '' ?><?= employee_money($request['refund_fils']) ?> · <?= employee_time($request['refunded_at']) ?><?php endif; ?></td>
</tr><?php endforeach; ?></tbody></table><?php employee_empty($list); employee_pagination($list); ?></section>
<?php render_app_end(['/assets/js/employee-workflows.js']); ?>
