<?php
// My Orders - a customer's product orders with live status tracking:
// Placed -> In Workshop -> Ready -> Completed (or Failed), plus delivery & GCash actions.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/paymongo.php';
require_once __DIR__ . '/../lib/expiry.php';
$u = require_role('customer');
expire_stale_pending();
$title = 'My Orders';

// Cancel own unpaid pending purchase order (restores stock immediately).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_order') {
    verify_csrf();
    $oid = $_POST['order_id'] ?? '';
    if (uuid_ok($oid)) {
        $db = db();
        $db->beginTransaction();
        try {
            $chk = $db->prepare(
                "SELECT o.id, o.fulfillment_method, t.id AS txn_id, COALESCE(t.amount_paid, 0) AS amount_paid
                   FROM orders o
                   LEFT JOIN transactions t ON t.order_id = o.id
                  WHERE o.id = :id AND o.customer_id = :cid
                    AND o.order_type = 'purchase' AND o.status = 'pending'
                  FOR UPDATE OF o"
            );
            $chk->execute(['id' => $oid, 'cid' => $u['id']]);
            $row = $chk->fetch();
            if (!$row) {
                $db->rollBack();
                flash_set('error', 'Only pending furniture orders can be cancelled here.');
            } elseif ((float) $row['amount_paid'] > 0.005) {
                $db->rollBack();
                flash_set('error', 'This order already has a payment recorded. Please contact the shop to cancel and arrange a refund.');
            } else {
                $linesStmt = $db->prepare('SELECT item_id, quantity FROM order_items WHERE order_id = :oid');
                $linesStmt->execute(['oid' => $oid]);
                $restock = $db->prepare('UPDATE items SET stock_quantity = stock_quantity + :q, updated_at = now() WHERE id = :iid');
                $log = $db->prepare(
                    "INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
                     VALUES (:iid, NULL, 'adjustment', :qc, 'Cancelled by customer before workshop start')"
                );
                foreach ($linesStmt->fetchAll(PDO::FETCH_ASSOC) as $ln) {
                    $qty = (int) $ln['quantity'];
                    if ($qty > 0) {
                        $restock->execute(['q' => $qty, 'iid' => $ln['item_id']]);
                        $log->execute(['iid' => $ln['item_id'], 'qc' => $qty]);
                    }
                }
                $db->prepare("UPDATE orders SET status = 'cancelled', updated_at = now() WHERE id = :oid")
                   ->execute(['oid' => $oid]);
                if (!empty($row['txn_id'])) {
                    $db->prepare("UPDATE payments SET status = 'failed' WHERE transaction_id = :tid AND status = 'pending'")
                       ->execute(['tid' => $row['txn_id']]);
                }
                if ($row['fulfillment_method'] === 'delivery') {
                    $db->prepare(
                        "UPDATE deliveries d
                            SET status = 'failed',
                                note = COALESCE(NULLIF(d.note, '') || ' | ', '') || 'Cancelled by customer',
                                updated_at = now()
                           FROM delivery_orders dox
                          WHERE dox.delivery_id = d.id AND dox.order_id = :oid AND d.status = 'pending'"
                    )->execute(['oid' => $oid]);
                }
                $db->commit();
                flash_set('ok', 'Order cancelled and stock released.');
            }
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error', 'Could not cancel order.');
        }
    }
    redirect('/customer/orders.php');
}

$stmt = db()->prepare(
    "SELECT o.id, o.status, o.fulfillment_method, o.failure_reason, o.created_at, o.order_type,
            t.total_due, t.amount_paid, t.balance_due, t.payment_status, t.id AS txn_id,
            r.start_date AS rent_start, r.end_date AS rent_end, r.status AS reservation_status,
            (SELECT string_agg(oi.quantity || 'x ' || i.name, ', ')
               FROM order_items oi JOIN items i ON i.id = oi.item_id
              WHERE oi.order_id = o.id) AS items,
            (SELECT d.status FROM delivery_orders d
              WHERE d.order_id = o.id ORDER BY d.created_at DESC LIMIT 1) AS delivery_status,
            (SELECT d.delivered_at FROM delivery_orders d
              WHERE d.order_id = o.id ORDER BY d.created_at DESC LIMIT 1) AS delivered_at,
            (SELECT d.failure_reason FROM delivery_orders d
              WHERE d.order_id = o.id ORDER BY d.created_at DESC LIMIT 1) AS delivery_failure_reason,
            (SELECT p.checkout_url FROM payments p
              WHERE p.transaction_id = t.id AND p.gateway = 'paymongo' AND p.status = 'pending'
              ORDER BY p.created_at DESC LIMIT 1) AS pending_checkout
       FROM orders o
       LEFT JOIN transactions t ON t.order_id = o.id
       LEFT JOIN reservations r ON r.id = o.reservation_id
      WHERE o.customer_id = :cid AND o.order_type IN ('purchase', 'rental')
      ORDER BY o.created_at DESC"
);
$stmt->execute(['cid' => $u['id']]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

require __DIR__ . '/../partials/head.php';
?>

<div class="admin-shell customer-shell">
    <header class="admin-hero">
        <div class="admin-hero-copy">
            <p class="eyebrow">Purchases</p>
            <h1>My Orders</h1>
            <p class="admin-subtitle">Furniture you&rsquo;ve ordered, tracked from the workshop to your home</p>
        </div>
        <div class="admin-hero-actions">
            <a class="btn" href="<?= url('/customer/catalog.php?type=product') ?>">
                <?= icon_shopping_bag(16) ?>
                <span>Shop Furniture</span>
            </a>
        </div>
    </header>

    <?php if (!$rows): ?>
        <section class="panel-card">
            <div class="portal-empty">
                <h3>No orders yet</h3>
                <p>Order furniture online, or reserve rentals for your next occasion.</p>
                <a class="btn" href="<?= url('/customer/catalog.php') ?>">Browse the catalog</a>
            </div>
        </section>
    <?php else: ?>
        <?php foreach ($rows as $o):
            $isRental = $o['order_type'] === 'rental';
            $failed = in_array($o['status'], ['failed', 'cancelled'], true);
            $done = $o['status'] === 'complete';
            $readyStep = 'ready_for_' . $o['fulfillment_method'];
            $steps = ['pending' => 'Placed', 'in_progress' => 'In Workshop', $readyStep => 'Ready', 'complete' => 'Completed'];
            $stepKeys = array_keys($steps);
            $currentIdx = array_search($o['status'], $stepKeys, true);
            if ($o['status'] === 'approved') $currentIdx = 0;
            $tone = $failed ? 'warn' : ($done ? 'ok' : 'amber');
        ?>
            <article class="panel-card">
                <div class="panel-head">
                    <div>
                        <?php if ($isRental): ?>
                            <p class="panel-eyebrow">Rental &middot; Aria Aeshia &middot; <?= e(date('F j, Y', strtotime($o['created_at']))) ?></p>
                            <h2 class="panel-title"><?= e($o['items'] ?: 'Rental Order') ?></h2>
                            <p class="muted">Rental period: <?= e(date('M j', strtotime($o['rent_start']))) ?> - <?= e(date('M j, Y', strtotime($o['rent_end']))) ?></p>
                        <?php else: ?>
                            <p class="panel-eyebrow">Ordered <?= e(date('F j, Y', strtotime($o['created_at']))) ?> &middot; <?= label($o['fulfillment_method']) ?></p>
                            <h2 class="panel-title"><?= e($o['items'] ?: 'Furniture Order') ?></h2>
                        <?php endif; ?>
                    </div>
                    <span class="status-chip status-chip-<?= $tone ?>"><?= label($o['status']) ?></span>
                </div>

                <?php if (!$isRental && !$failed): ?>
                    <div class="order-stepper" aria-label="Order progress">
                        <?php foreach ($steps as $sKey => $sLabel):
                            $idx = array_search($sKey, $stepKeys, true);
                            $reached = ($done || ($currentIdx !== false && $idx <= $currentIdx));
                        ?>
                            <div class="stepper-node <?= $reached ? 'is-reached' : '' ?>">
                                <span class="stepper-dot"></span>
                                <span class="stepper-lbl"><?= e($sLabel) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php elseif ($isRental): ?>
                    <p class="muted">Rental bookings are confirmed by our sales team; the balance is settled at pickup, on delivery, or online here.</p>
                <?php endif; ?>

                <?php if ($o['status'] === 'pending' && (float) ($o['amount_paid'] ?? 0) <= 0.005):
                    $dlTs = ($isRental && !empty($o['rent_start']))
                        ? pending_rental_deadline((string) $o['created_at'], (string) $o['rent_start'])
                        : pending_order_deadline((string) $o['created_at']);
                    $dl = pending_deadline_info($dlTs);
                ?>
                    <div class="hold-deadline<?= $dl['urgent'] ? ' is-urgent' : '' ?>">
                        <?= icon_clock_3(15) ?>
                        <span>
                            Hold expires <strong><?= e($dl['until']) ?></strong>
                            <span class="hold-deadline-rem">(<?= e($dl['remaining']) ?>)</span>
                            - <?= $isRental ? 'pay a down payment or await shop approval to keep these dates held' : 'pay or confirm with the shop before this deadline so your stock stays reserved' ?>
                        </span>
                    </div>
                <?php endif; ?>

                <?php if ($o['failure_reason']): ?>
                    <div class="stock-callout stock-callout-warn">
                        <strong>Reason for failure:</strong> <?= e($o['failure_reason']) ?>
                    </div>
                <?php endif; ?>
                <?php if (!empty($o['delivery_failure_reason'])): ?>
                    <div class="stock-callout stock-callout-warn">
                        <strong>Delivery failed:</strong> <?= e($o['delivery_failure_reason']) ?>
                    </div>
                <?php endif; ?>

                <?php if ($o['fulfillment_method'] === 'delivery'): ?>
                    <p class="muted">
                        <?= icon_truck(15) ?>
                        Delivery status:
                        <?php if ($o['delivery_status']): ?>
                            <strong><?= label($o['delivery_status']) ?></strong>
                            <?= $o['delivered_at'] ? ' &middot; ' . e(date('M j, Y g:i A', strtotime($o['delivered_at']))) : '' ?>
                        <?php else: ?>
                            Awaiting schedule - our team will contact you once ready.
                        <?php endif; ?>
                    </p>
                <?php endif; ?>

                <div class="portal-card-foot">
                    <div class="portal-price-summary">
                        <span>Total: <strong><?= money($o['total_due']) ?></strong></span>
                        <?php if ($o['payment_status'] === 'paid'): ?>
                            <span class="status-chip status-chip-ok">Paid in full</span>
                        <?php else: ?>
                            <span class="status-chip status-chip-amber"><?= label($o['payment_status'] ?? 'unpaid') ?> &middot; Balance <?= money($o['balance_due']) ?></span>
                        <?php endif; ?>
                    </div>

                    <?php if ($o['payment_status'] !== 'paid' && !$failed): ?>
                        <div class="portal-pay-actions">
                            <span class="muted">Pay at the shop<?= $o['fulfillment_method'] === 'delivery' ? ' on delivery' : ' on pickup' ?>, or online:</span>
                            <?php if ($o['pending_checkout']): ?>
                                <a class="btn btn-sm" href="<?= e($o['pending_checkout']) ?>">Resume GCash payment</a>
                            <?php elseif (paymongo_configured()): ?>
                                <form method="post" action="<?= url('/customer/pay.php') ?>" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="order_id" value="<?= e($o['id']) ?>">
                                    <button type="submit">Pay with GCash</button>
                                </form>
                            <?php else: ?>
                                <span class="muted">(online payment unavailable)</span>
                            <?php endif; ?>
                            <?php if (!$isRental && $o['status'] === 'pending' && (float) ($o['amount_paid'] ?? 0) <= 0.005): ?>
                                <form method="post" class="inline" onsubmit="return confirm('Cancel this order? Reserved stock will be released.')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="cancel_order">
                                    <input type="hidden" name="order_id" value="<?= e($o['id']) ?>">
                                    <button class="red" type="submit">Cancel order</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../partials/foot.php'; ?>
