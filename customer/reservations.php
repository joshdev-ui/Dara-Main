<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/expiry.php';
$u = require_role('customer');
expire_stale_pending();
$title = 'My Rentals';

// Cancel own pending reservation (and its linked pending order).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $rid = $_POST['reservation_id'] ?? '';
    if (uuid_ok($rid)) {
        $db = db();
        $db->beginTransaction();
        try {
            $paidStmt = $db->prepare(
                "SELECT COALESCE(t.amount_paid, 0) AS amount_paid
                   FROM reservations r
                   LEFT JOIN orders o ON o.reservation_id = r.id
                   LEFT JOIN transactions t ON t.order_id = o.id
                  WHERE r.id = :id AND r.customer_id = :cid AND r.status = 'pending'
                  FOR UPDATE OF r"
            );
            $paidStmt->execute(['id' => $rid, 'cid' => $u['id']]);
            $paidRow = $paidStmt->fetch();
            if (!$paidRow) {
                $db->rollBack();
                flash_set('error', 'Could not cancel - only pending reservations can be cancelled.');
            } elseif ((float) $paidRow['amount_paid'] > 0.005) {
                $db->rollBack();
                flash_set('error', 'This reservation already has a payment recorded. Please contact the shop to cancel and arrange a refund.');
            } else {
                $db->prepare(
                    "UPDATE reservations SET status = 'cancelled', updated_at = now()
                      WHERE id = :id AND customer_id = :cid AND status = 'pending'"
                )->execute(['id' => $rid, 'cid' => $u['id']]);
                $db->prepare(
                    "UPDATE orders SET status = 'cancelled', updated_at = now()
                      WHERE reservation_id = :id AND customer_id = :cid AND status = 'pending'"
                )->execute(['id' => $rid, 'cid' => $u['id']]);
                $db->commit();
                flash_set('ok', 'Reservation cancelled.');
            }
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error', 'Could not cancel reservation.');
        }
    }
    redirect('/customer/reservations.php');
}

$stmt = db()->prepare(
    'SELECT r.*, ri.quantity, ri.unit_cost, ri.quantity_returned, ri.quantity_damaged, i.name AS item_name,
            o.id AS order_id, o.status AS order_status,
            t.id AS txn_id, t.amount_paid, t.balance_due, t.payment_status,
            (SELECT p.checkout_url FROM payments p
              WHERE p.transaction_id = t.id AND p.gateway = \'paymongo\' AND p.status = \'pending\'
              ORDER BY p.created_at DESC LIMIT 1) AS pending_checkout
       FROM reservations r
       JOIN reservation_items ri ON ri.reservation_id = r.id
       JOIN items i ON i.id = ri.item_id
       LEFT JOIN orders o ON o.reservation_id = r.id
       LEFT JOIN transactions t ON t.order_id = o.id
      WHERE r.customer_id = :cid
      ORDER BY r.created_at DESC'
);
$stmt->execute(['cid' => $u['id']]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$byRes = [];
foreach ($rows as $row) {
    $byRes[$row['id']]['r'] = $row;
    $byRes[$row['id']]['lines'][] = $row;
}

require __DIR__ . '/../partials/head.php';
?>

<div class="admin-shell customer-shell">
    <header class="admin-hero">
        <div class="admin-hero-copy">
            <p class="eyebrow">Aria Aeshia Rental Service</p>
            <h1>My Rentals</h1>
            <p class="admin-subtitle">Every event rental booking you&rsquo;ve requested, from approval to return</p>
        </div>
        <div class="admin-hero-actions">
            <a class="btn" href="<?= url('/customer/reserve.php') ?>">
                <?= icon_calendar_days(16) ?>
                <span>Reserve Multiple Items</span>
            </a>
            <a class="btn gray" href="<?= url('/customer/catalog.php?type=rental') ?>">
                <span>Browse Rentals</span>
            </a>
        </div>
    </header>

    <?php if (!$byRes): ?>
        <section class="panel-card">
            <div class="portal-empty">
                <h3>No rentals booked yet</h3>
                <p>Reserve chairs, tables, and event tents online for your upcoming occasion.</p>
                <a class="btn" href="<?= url('/customer/catalog.php?type=rental') ?>">Browse the rental collection</a>
            </div>
        </section>
    <?php else: ?>
        <?php foreach ($byRes as $rid => $g):
            $r = $g['r'];
            $tone = match ($r['status']) {
                'completed', 'approved' => 'ok',
                'pending' => 'amber',
                'cancelled' => 'warn',
                default => 'neutral',
            };
        ?>
            <article class="panel-card">
                <div class="panel-head">
                    <div>
                        <p class="panel-eyebrow">Rental Schedule</p>
                        <h2 class="panel-title">
                            <?= e(date('M j, Y', strtotime($r['start_date']))) ?> - <?= e(date('M j, Y', strtotime($r['end_date']))) ?>
                        </h2>
                    </div>
                    <span class="status-chip status-chip-<?= $tone ?>"><?= label($r['status']) ?></span>
                </div>

                <?php if ($r['status'] === 'pending' && (float) ($r['amount_paid'] ?? 0) <= 0.005):
                    $dl = pending_deadline_info(pending_rental_deadline((string) $r['created_at'], (string) $r['start_date']));
                ?>
                    <div class="hold-deadline<?= $dl['urgent'] ? ' is-urgent' : '' ?>">
                        <?= icon_clock_3(15) ?>
                        <span>
                            Hold expires <strong><?= e($dl['until']) ?></strong>
                            <span class="hold-deadline-rem">(<?= e($dl['remaining']) ?>)</span>
                            - pay a down payment or await shop approval before this deadline so your dates stay held
                        </span>
                    </div>
                <?php endif; ?>

                <div class="table-wrap">
                    <table class="console-table">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th class="num-col">Qty</th>
                                <th class="num-col">Rate / Day</th>
                                <th class="num-col">Returned</th>
                                <th class="num-col">Damaged</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($g['lines'] as $l): ?>
                            <tr>
                                <td><strong><?= e($l['item_name']) ?></strong></td>
                                <td class="num-col"><?= (int) $l['quantity'] ?></td>
                                <td class="num-col"><?= money($l['unit_cost']) ?></td>
                                <td class="num-col"><?= (int) $l['quantity_returned'] ?></td>
                                <td class="num-col <?= (int) $l['quantity_damaged'] > 0 ? 'txt-alert' : 'muted' ?>"><?= (int) $l['quantity_damaged'] ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($r['damage_notes']): ?>
                    <p class="muted"><strong>Damage notes:</strong> <?= e($r['damage_notes']) ?></p>
                <?php endif; ?>

                <div class="portal-card-foot">
                    <div class="portal-price-summary">
                        <span>Quoted Total: <strong><?= money($r['total_cost']) ?></strong></span>
                        <?php if ($r['balance_due'] !== null): ?>
                            <span class="muted">
                                Balance: <strong><?= money($r['balance_due']) ?></strong>
                                (&middot; <?= label($r['payment_status']) ?>)
                            </span>
                        <?php endif; ?>
                    </div>
                    <?php if ($r['status'] === 'pending'): ?>
                        <form method="post" class="inline" onsubmit="return confirm('Cancel this reservation?')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="reservation_id" value="<?= e($rid) ?>">
                            <button class="red" type="submit">Cancel reservation</button>
                        </form>
                    <?php endif; ?>
                </div>

                <?php // GCash online payment (Ch. 3: down payment or balance, any time) ?>
                <?php if ($r['balance_due'] !== null && (float) $r['balance_due'] > 0.005 && !in_array($r['order_status'], ['cancelled'], true)): ?>
                    <div class="portal-card-foot">
                        <?php if ($r['pending_checkout']): ?>
                            <a class="btn" href="<?= e($r['pending_checkout']) ?>">Resume GCash payment</a>
                        <?php else: ?>
                            <form method="post" action="<?= url('/customer/pay.php') ?>" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="order_id" value="<?= e($r['order_id']) ?>">
                                <input type="hidden" name="amount_kind" value="down">
                                <button class="btn" type="submit">Pay 50% down payment (<?= money(max(1.0, round($r['balance_due'] * 0.5, 2))) ?>)</button>
                            </form>
                            <form method="post" action="<?= url('/customer/pay.php') ?>" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="order_id" value="<?= e($r['order_id']) ?>">
                                <button class="btn gray" type="submit">Pay full balance</button>
                            </form>
                        <?php endif; ?>
                        <span class="muted">secure payment via GCash / PayMongo</span>
                    </div>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../partials/foot.php'; ?>
