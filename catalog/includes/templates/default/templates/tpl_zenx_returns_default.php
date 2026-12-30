<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** zenX Returns & Exchanges storefront template. */
$e = static fn($v) => ZenxReturnsManager::e($v);
$storeName = defined('STORE_NAME') ? STORE_NAME : 'Our store';
?>
<div class="centerColumn zenx-rma-page">
<?php if (!empty($zenxRmaError)) { ?><div class="alert alert-danger" role="alert"><?php echo $e($zenxRmaError); ?></div><?php } ?>
<?php if (!empty($zenxRmaNotice)) { ?><div class="alert alert-success" role="alert"><?php echo $e($zenxRmaNotice); ?></div><?php } ?>

<?php if ($zenxRmaView === 'view' && $zenxRmaRequest) { $r = $zenxRmaRequest; ?>
  <?php if ($zenxRmaPrint) { ?>
    <div class="zenx-rma-slip">
      <?php echo ZenxReturnsManager::brandedHeaderHtml('Return Packing Slip', true); ?>
      <h1>Return Packing Slip</h1>
      <?php echo ZenxReturnsManager::barcodeHtml((string)$r['rma_number']); ?>
      <p><strong>RMA:</strong> <?php echo $e($r['rma_number']); ?> &nbsp; <strong>Order:</strong> #<?php echo (int)$r['orders_id']; ?><br>
      <strong>Customer:</strong> <?php echo $e($r['customer_name']); ?> (<?php echo $e($r['customer_email']); ?>)<br>
      <strong>Resolution:</strong> <?php echo $e(str_replace('_', ' ', (string)$r['resolution'])); ?></p>
      <h2>Ship to</h2>
      <p><?php echo nl2br($e(ZenxReturnsManager::returnAddress())); ?></p>
      <h2>Items in this return</h2>
      <table class="table"><thead><tr><th>Item</th><th>Model</th><th>Qty</th><th>Reason</th></tr></thead><tbody>
      <?php foreach ($zenxRmaItems as $it) { ?>
        <tr><td><?php echo $e($it['products_name']); ?></td><td><?php echo $e($it['products_model']); ?></td>
        <td><?php echo $e(rtrim(rtrim(number_format((float)$it['qty_requested'], 2), '0'), '.')); ?></td><td><?php echo $e($it['reason']); ?></td></tr>
      <?php } ?>
      </tbody></table>
      <p>Write <strong><?php echo $e($r['rma_number']); ?></strong> on the outside of the box and include this slip inside.</p>
      <?php $instr = trim(ZenxReturnsManager::cfg('INSTRUCTIONS', '')); if ($instr !== '') { ?><p><?php echo nl2br($e($instr)); ?></p><?php } ?>
      <p class="zenx-rma-noprint"><button type="button" onclick="window.print()">Print this slip</button>
      <a href="<?php echo $e(ZenxReturnsManager::viewUrl($r)); ?>">Back to your return</a></p>
    </div>
  <?php } else { ?>
    <h1>Return <?php echo $e($r['rma_number']); ?></h1>
    <p>Order #<?php echo (int)$r['orders_id']; ?> &middot; Status: <strong><?php echo $e(ZenxReturnsManager::statusLabel((string)$r['status'])); ?></strong>
    &middot; Resolution: <?php echo $e(str_replace('_', ' ', (string)$r['resolution'])); ?></p>
    <?php if ($r['status'] === 'requested') { ?><p>Your request is being reviewed. Please do not ship anything until it is approved — we will email you.</p><?php } ?>
    <?php if (in_array($r['status'], ['approved', 'in_transit'], true)) { ?>
      <div class="zenx-rma-box"><h2>Ship your return to</h2>
      <p><?php echo nl2br($e(ZenxReturnsManager::returnAddress())); ?></p>
      <p><?php echo $e(ZenxReturnsManager::whoPaysText()); ?></p>
      <p><a class="btn btn-primary" href="<?php echo $e(ZenxReturnsManager::viewUrl($r, true)); ?>">Print packing slip</a></p></div>
    <?php } ?>
    <h2>Items</h2>
    <table class="table"><thead><tr><th>Item</th><th>Qty</th><th>Reason</th><th>Condition</th><th>Amount</th></tr></thead><tbody>
    <?php foreach ($zenxRmaItems as $it) { ?>
      <tr><td><?php echo $e($it['products_name']); ?><?php if ($it['products_model'] !== '') { ?> (<?php echo $e($it['products_model']); ?>)<?php } ?>
      <?php if ($it['exchange_note'] !== '') { ?><br><small>Exchange for: <?php echo $e($it['exchange_note']); ?></small><?php } ?></td>
      <td><?php echo $e(rtrim(rtrim(number_format((float)$it['qty_requested'], 2), '0'), '.')); ?></td>
      <td><?php echo $e($it['reason']); ?></td><td><?php echo $e($it['condition_status']); ?></td>
      <td><?php echo $e(ZenxReturnsManager::money((float)$it['unit_price'] * (float)$it['qty_requested'])); ?></td></tr>
    <?php } ?>
    </tbody></table>
    <p>Items total: <?php echo $e(ZenxReturnsManager::money((float)$r['items_total'])); ?>
    <?php if ((float)$r['restocking_amount'] > 0) { ?><br>Restocking fee (<?php echo $e(rtrim(rtrim((string)$r['restocking_percent'], '0'), '.')); ?>%): &minus;<?php echo $e(ZenxReturnsManager::money((float)$r['restocking_amount'])); ?><?php } ?>
    <?php if ($r['resolution'] !== 'exchange') { ?><br><strong>Estimated <?php echo $r['resolution'] === 'store_credit' ? 'store credit' : 'refund'; ?>: <?php echo $e(ZenxReturnsManager::money((float)$r['refund_amount'])); ?></strong> (final amount confirmed after inspection)<?php } ?></p>
    <?php if (!in_array($r['status'], ['denied', 'cancelled', 'closed', 'refunded', 'exchanged'], true)) { ?>
      <div class="zenx-rma-box"><h2>Return tracking</h2>
      <?php if ($r['return_tracking'] !== '') { ?><p>Tracking: <?php echo $e(trim($r['return_carrier'] . ' ' . $r['return_tracking'])); ?></p><?php } ?>
      <?php echo zen_draw_form('zenx_rma_tracking', zen_href_link('zenx_returns', 'rma=' . urlencode((string)$r['rma_number']) . '&token=' . urlencode((string)$r['access_token']))); ?>
      <input type="hidden" name="action" value="tracking">
      <label>Carrier <input type="text" name="return_carrier" value="<?php echo $e($r['return_carrier']); ?>" placeholder="UPS, FedEx, USPS..."></label>
      <label>Tracking number <input type="text" name="return_tracking" value="<?php echo $e($r['return_tracking']); ?>" required></label>
      <button type="submit" class="btn btn-primary">Save tracking</button>
      </form></div>
    <?php } ?>
    <h2>Updates</h2>
    <ul class="zenx-rma-history">
    <?php foreach ($zenxRmaHistory as $h) { ?>
      <li><strong><?php echo $e(ZenxReturnsManager::statusLabel((string)$h['status'])); ?></strong>
      — <?php echo $e(date('M j, Y g:i A', strtotime((string)$h['date_added']))); ?>
      <?php if (trim((string)$h['comment']) !== '') { ?><br><?php echo nl2br($e($h['comment'])); ?><?php } ?></li>
    <?php } ?>
    </ul>
    <p><a href="<?php echo $e(zen_href_link('zenx_returns')); ?>">&laquo; All returns</a></p>
  <?php } ?>

<?php } elseif ($zenxRmaView === 'order' && $zenxRmaOrder) { $o = $zenxRmaOrder; ?>
  <h1>Return items from order #<?php echo (int)$o['orders_id']; ?></h1>
  <p>Ordered <?php echo $e(date('M j, Y', strtotime((string)$o['date_purchased']))); ?>.
  <?php $pct = (float)ZenxReturnsManager::cfg('RESTOCKING_PERCENT', '0'); if ($pct > 0) { ?>A <?php echo $e(rtrim(rtrim((string)$pct, '0'), '.')); ?>% restocking fee applies to refunds.<?php } ?>
  <?php echo $e(ZenxReturnsManager::whoPaysText()); ?></p>
  <p>Return quantity is pre-filled with how many you bought — change it if you are only returning some, or set it to 0 for items you are keeping.</p>
  <?php echo zen_draw_form('zenx_rma_create', zen_href_link('zenx_returns'), 'post', 'enctype="multipart/form-data"'); ?>
  <input type="hidden" name="action" value="create">
  <input type="hidden" name="orders_id" value="<?php echo (int)$o['orders_id']; ?>">
  <div class="zenx-rma-table-wrap"><table class="table zenx-rma-items"><colgroup><col class="zenx-rma-col-item"><col class="zenx-rma-col-qty"><col class="zenx-rma-col-reason"><col class="zenx-rma-col-condition"><col class="zenx-rma-col-photo"></colgroup><thead><tr><th>Item</th><th>Return qty</th><th>Reason</th><th>Condition</th><th>Photo (optional)</th></tr></thead><tbody>
  <?php foreach ($zenxRmaInfo as $opid => $info) { $it = $info['item']; ?>
    <tr>
      <td><?php echo $e($it['products_name']); ?><?php if ($it['products_model'] !== '') { ?> (<?php echo $e($it['products_model']); ?>)<?php } ?><br>
      <small><?php echo $e(ZenxReturnsManager::money((float)$it['final_price'])); ?> each &middot; ordered <?php echo $e(rtrim(rtrim(number_format($info['ordered'], 2), '0'), '.')); ?>
      <?php if ($info['claimed'] > 0) { ?> &middot; already returning <?php echo $e(rtrim(rtrim(number_format($info['claimed'], 2), '0'), '.')); ?><?php } ?>
      <?php if ($info['non_returnable']) { ?> &middot; <strong>Non-returnable</strong><?php } elseif ($info['expired']) { ?> &middot; <strong>Return window closed <?php echo $e(date('M j, Y', $info['deadline'])); ?></strong><?php } elseif ($info['available'] <= 0) { ?> &middot; <strong>Already returned</strong><?php } ?></small></td>
      <td><?php if ($info['eligible']) { ?><input type="number" name="qty[<?php echo (int)$opid; ?>]" min="0" max="<?php echo $e($info['available']); ?>" step="any" value="<?php echo $e(rtrim(rtrim(number_format($info['available'], 2), '0'), '.')); ?>" style="width:80px"><?php } else { ?>—<?php } ?></td>
      <td><?php if ($info['eligible']) { ?><select name="reason[<?php echo (int)$opid; ?>]"><?php foreach (ZenxReturnsManager::reasons() as $reason) { ?><option value="<?php echo $e($reason); ?>"><?php echo $e($reason); ?></option><?php } ?></select><?php } ?></td>
      <td><?php if ($info['eligible']) { ?><select name="condition[<?php echo (int)$opid; ?>]"><?php foreach (ZenxReturnsManager::conditions() as $cond) { ?><option value="<?php echo $e($cond); ?>"><?php echo $e($cond); ?></option><?php } ?></select><?php } ?></td>
      <td><?php if ($info['eligible']) { ?><input type="file" name="photo[<?php echo (int)$opid; ?>]" accept="image/jpeg,image/png,image/webp">
      <input type="text" name="exchange_note[<?php echo (int)$opid; ?>]" placeholder="Exchange for (if exchanging)" style="margin-top:6px"><?php } ?></td>
    </tr>
  <?php } ?>
  </tbody></table></div>
  <div class="zenx-rma-box">
    <h2>What would you like?</h2>
    <label><input type="radio" name="resolution" value="refund" checked> Refund to original payment method</label><br>
    <label><input type="radio" name="resolution" value="store_credit"> Store credit</label><br>
    <label><input type="radio" name="resolution" value="exchange"> Exchange (note the replacement item above)</label>
    <label style="display:block;margin-top:12px">Anything we should know?<br>
    <textarea name="comment" rows="3" style="width:100%"></textarea></label>
    <button type="submit" class="btn btn-primary" style="margin-top:12px">Submit return request</button>
  </div>
  </form>
  <p><a href="<?php echo $e(zen_href_link('zenx_returns')); ?>">&laquo; Back</a></p>

<?php } else { ?>
  <h1>Returns &amp; Exchanges</h1>
  <?php if (!ZenxReturnsManager::enabled()) { ?>
    <p>Online returns are not available right now. Please contact us and we will help you with your return.</p>
  <?php } else { ?>
    <?php $instr = trim(ZenxReturnsManager::cfg('INSTRUCTIONS', '')); if ($instr !== '') { ?><p><?php echo nl2br($e($instr)); ?></p><?php } ?>
    <p>Start a return within <?php echo (int)ZenxReturnsManager::cfg('WINDOW_DAYS', '30'); ?> days of purchase.
    <?php $pct = (float)ZenxReturnsManager::cfg('RESTOCKING_PERCENT', '0'); if ($pct > 0) { ?>A <?php echo $e(rtrim(rtrim((string)$pct, '0'), '.')); ?>% restocking fee applies to refunds.<?php } ?></p>
    <?php if (!empty($zenxRmaMine)) { ?>
      <h2>Your returns</h2>
      <table class="table"><thead><tr><th>RMA</th><th>Order</th><th>Status</th><th>Started</th><th></th></tr></thead><tbody>
      <?php foreach ($zenxRmaMine as $r) { ?>
        <tr><td><?php echo $e($r['rma_number']); ?></td><td>#<?php echo (int)$r['orders_id']; ?></td>
        <td><?php echo $e(ZenxReturnsManager::statusLabel((string)$r['status'])); ?></td>
        <td><?php echo $e(date('M j, Y', strtotime((string)$r['date_added']))); ?></td>
        <td><a href="<?php echo $e(ZenxReturnsManager::viewUrl($r)); ?>">View</a></td></tr>
      <?php } ?>
      </tbody></table>
    <?php } ?>
    <div class="zenx-rma-box">
      <h2>Start a return</h2>
      <?php if (empty($_SESSION['customer_id'])) { ?><p>Log in for the fastest start, or look up your order below — no account needed.</p><?php } ?>
      <?php echo zen_draw_form('zenx_rma_lookup', zen_href_link('zenx_returns')); ?>
      <input type="hidden" name="action" value="lookup">
      <label>Order number <input type="number" name="orders_id" required min="1"></label>
      <?php if (empty($_SESSION['customer_id'])) { ?><label>Email on the order <input type="email" name="email" required></label><?php } ?>
      <button type="submit" class="btn btn-primary">Find my order</button>
      </form>
    </div>
  <?php } ?>
<?php } ?>
</div>
