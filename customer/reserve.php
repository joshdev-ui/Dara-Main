<?php
// Multi-item (and single-item compatible) event rental reservation builder & POST handler.
// Customers pick one shared event date range and any combination of available rental items,
// creating a single reservation + order + transaction in one atomic step.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../partials/icons.php';
$u = require_role('customer');
expire_stale_pending();
$title = 'Reserve Event Rentals';

function reserve_back(string $msg, string $to = '/customer/reserve.php'): never
{
    flash_set('error', $msg);
    redirect($to);
}

// ---------- POST: create a pending reservation (1 or more rental items) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!rate_limit_check('reserve:' . $u['id'], 10, 600)) {
        security_log('rate_limit_reserve', 'user_id=' . $u['id']);
        reserve_back('Too many reservation requests in a short time. Please wait a few minutes and try again.');
    }

    $start = trim($_POST['start_date'] ?? '');
    $end   = trim($_POST['end_date'] ?? '');
    $today = date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
        reserve_back('Please pick valid start and end dates.');
    }
    if ($start < $today) {
        reserve_back('Start date cannot be in the past.');
    }
    if ($end < $start) {
        reserve_back('End date must be on or after the start date.');
    }

    // Collect requested quantities from either multi-item form (qty[uuid] => n)
    // or legacy single-item form (item_id + quantity).
    $requested = [];
    if (isset($_POST['qty']) && is_array($_POST['qty'])) {
        foreach ($_POST['qty'] as $rawId => $rawQty) {
            $q = (int) $rawQty;
            if ($q > 0 && uuid_ok((string) $rawId)) {
                $requested[(string) $rawId] = $q;
            }
        }
    } elseif (!empty($_POST['item_id'])) {
        $singleId = (string) $_POST['item_id'];
        $singleQty = (int) ($_POST['quantity'] ?? 0);
        if (!uuid_ok($singleId)) {
            reserve_back('Invalid item.', '/customer/catalog.php?type=rental');
        }
        if ($singleQty < 1) {
            reserve_back('Quantity must be at least 1.', '/customer/item.php?id=' . urlencode($singleId));
        }
        $requested[$singleId] = $singleQty;
    }

    if (!$requested) {
        reserve_back('Please select at least one rental item and quantity.');
    }

    $db = db();
    $ids = array_keys($requested);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $days = days_between($start, $end);

    $db->beginTransaction();
    try {
        // Lock requested items so concurrent reservations cannot double-book overlapping dates.
        $stmt = $db->prepare(
            "SELECT id, name, item_type, rental_cost, stock_quantity
               FROM items
              WHERE id IN ($placeholders) AND is_available = TRUE
              FOR UPDATE"
        );
        $stmt->execute($ids);
        $byId = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byId[$r['id']] = $r;
        }

        // Approved rentals have already deducted items.stock_quantity; pending rentals
        // have not yet deducted stock. Add back non-overlapping approved rentals
        // (excluding overdue unreturned ones) and subtract overlapping pending ones.
        $pendStmt = $db->prepare(
            "SELECT ri.item_id, COALESCE(SUM(ri.quantity), 0)::int AS pending_qty
               FROM reservation_items ri
               JOIN reservations r ON r.id = ri.reservation_id
              WHERE r.status = 'pending'
                AND r.start_date <= ?
                AND r.end_date >= ?
                AND ri.item_id IN ($placeholders)
              GROUP BY ri.item_id"
        );
        $pendStmt->execute(array_merge([$end, $start], $ids));
        $pendingOverlap = [];
        foreach ($pendStmt->fetchAll(PDO::FETCH_ASSOC) as $pr) {
            $pendingOverlap[$pr['item_id']] = (int) $pr['pending_qty'];
        }

        $freeStmt = $db->prepare(
            "SELECT ri.item_id, COALESCE(SUM(ri.quantity), 0)::int AS free_qty
               FROM reservation_items ri
               JOIN reservations r ON r.id = ri.reservation_id
              WHERE r.status = 'approved'
                AND (r.start_date > ? OR (r.end_date < ? AND r.end_date >= CURRENT_DATE))
                AND ri.item_id IN ($placeholders)
              GROUP BY ri.item_id"
        );
        $freeStmt->execute(array_merge([$end, $start], $ids));
        $freeApproved = [];
        foreach ($freeStmt->fetchAll(PDO::FETCH_ASSOC) as $fr) {
            $freeApproved[$fr['item_id']] = (int) $fr['free_qty'];
        }

        $lines = [];
        $total = 0.0;
        foreach ($requested as $iid => $qty) {
            if (!isset($byId[$iid])) {
                throw new RuntimeException('One of the selected items is no longer available.');
            }
            $item = $byId[$iid];
            if ($item['item_type'] !== 'rental') {
                throw new RuntimeException('Only rental items can be reserved online.');
            }
            $availForDates = max(0, (int) $item['stock_quantity'] + ($freeApproved[$iid] ?? 0) - ($pendingOverlap[$iid] ?? 0));
            if ($qty < 1 || $qty > $availForDates) {
                throw new RuntimeException(sprintf(
                    '"%s" only has %d unit(s) available for %s to %s.',
                    $item['name'],
                    $availForDates,
                    $start,
                    $end
                ));
            }
            $rate = (float) $item['rental_cost'];
            $unitForStay = round($rate * $days, 2);
            $lineSubtotal = round($qty * $unitForStay, 2);
            $total = round($total + $lineSubtotal, 2);
            $lines[] = [
                'id'        => $item['id'],
                'name'      => $item['name'],
                'qty'       => $qty,
                'rate'      => $rate,
                'unit_stay' => $unitForStay,
                'subtotal'  => $lineSubtotal,
            ];
        }

        $insRes = $db->prepare(
            "INSERT INTO reservations (customer_id, start_date, end_date, status, total_cost)
             VALUES (:cid, :s, :e, 'pending', :t) RETURNING id"
        );
        $insRes->execute([
            'cid' => $u['id'],
            's'   => $start,
            'e'   => $end,
            't'   => number_format($total, 2, '.', ''),
        ]);
        $resId = $insRes->fetchColumn();

        $insResItem = $db->prepare(
            'INSERT INTO reservation_items (reservation_id, item_id, quantity, unit_cost)
             VALUES (:r, :i, :q, :c)'
        );

        // The order and its bill exist from the moment the request is made, so the
        // customer can pay the down payment online BEFORE sales approves (Ch. 3).
        $insOrder = $db->prepare(
            "INSERT INTO orders (customer_id, reservation_id, business, order_type, fulfillment_method, status)
             VALUES (:cid, :rid, 'rental', 'rental', 'pickup', 'pending') RETURNING id"
        );
        $insOrder->execute(['cid' => $u['id'], 'rid' => $resId]);
        $orderId = $insOrder->fetchColumn();

        $insOrderItem = $db->prepare(
            'INSERT INTO order_items (order_id, item_id, quantity, unit_price, subtotal)
             VALUES (:o, :i, :q, :up, :st)'
        );

        $summaryParts = [];
        foreach ($lines as $l) {
            $insResItem->execute([
                'r' => $resId,
                'i' => $l['id'],
                'q' => $l['qty'],
                'c' => number_format($l['rate'], 2, '.', ''),
            ]);
            $insOrderItem->execute([
                'o'  => $orderId,
                'i'  => $l['id'],
                'q'  => $l['qty'],
                'up' => number_format($l['unit_stay'], 2, '.', ''),
                'st' => number_format($l['subtotal'], 2, '.', ''),
            ]);
            $summaryParts[] = $l['qty'] . 'x ' . $l['name'];
        }

        $db->prepare(
            "INSERT INTO transactions (order_id, total_due, damage_penalty, amount_paid, balance_due, payment_status)
             VALUES (:o, :td, 0, 0, :td, 'unpaid')"
        )->execute(['o' => $orderId, 'td' => number_format($total, 2, '.', '')]);

        $itemsLabel = implode(', ', $summaryParts);
        queue_notification(
            $u['id'],
            'booking_confirmed',
            sprintf(
                'DARA - Aria Aeshia Rentals: We received your reservation for %s (%s to %s), total %s. It is pending approval. Pay the 50%% down payment online or at the shop.',
                $itemsLabel,
                $start,
                $end,
                number_format($total, 2)
            ),
            ['reservation_id' => $resId]
        );

        $db->commit();
    } catch (Throwable $ex) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        reserve_back($ex instanceof RuntimeException ? $ex->getMessage() : 'Could not save the reservation. Please try again.');
    }

    flash_set(
        'ok',
        sprintf(
            'Reservation request submitted (%s for %d day(s), total %s). You can pay the 50%% down payment online while it awaits approval.',
            $itemsLabel,
            $days,
            money($total)
        )
    );
    redirect('/customer/reservations.php');
}

// ---------- GET: multi-item event rental reservation builder ----------
$preselectId = uuid_ok($_GET['add'] ?? null) ? $_GET['add'] : '';
$preselectQty = max(1, (int) ($_GET['qty'] ?? 1));
$defaultStart = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['start_date'] ?? '') && $_GET['start_date'] >= date('Y-m-d')
    ? $_GET['start_date']
    : date('Y-m-d');
$defaultEnd = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['end_date'] ?? '') && $_GET['end_date'] >= $defaultStart
    ? $_GET['end_date']
    : date('Y-m-d', strtotime($defaultStart . ' +1 day'));

$rentalItems = db()->query(
    "SELECT i.id, i.name, i.description, i.rental_cost, i.stock_quantity, i.model_path, c.name AS category,
            COALESCE((SELECT x.image_path FROM item_images x WHERE x.item_id = i.id
                       ORDER BY x.is_primary DESC, x.sort_order ASC LIMIT 1),
                     'assets/images/7561276.jpg') AS image
       FROM items i
       JOIN categories c ON c.id = i.category_id
      WHERE i.is_available = TRUE AND i.item_type = 'rental'
      ORDER BY (i.stock_quantity > 0) DESC, c.name ASC, i.name ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$rentalCategories = [];
foreach ($rentalItems as $ri) {
    $rentalCategories[$ri['category']] = true;
}
$rentalCategoryList = array_keys($rentalCategories);
sort($rentalCategoryList);

require __DIR__ . '/../partials/head.php';
?>

<div class="page-container rb-page">
    <div class="breadcrumbs">
        <a href="<?= url('/') ?>">Home</a> <?= icon_chevron_right(12) ?>
        <a href="<?= url('/customer/catalog.php?type=rental') ?>">Event Rentals</a> <?= icon_chevron_right(12) ?>
        <span>Reserve Multiple Items</span>
    </div>

    <header class="rb-hero">
        <span class="section-mode-badge badge-rent"><?= icon_calendar_days(13) ?> Aria Aeshia Rental Service &middot; Bundle Booking</span>
        <h1>Reserve items for your event.</h1>
        <p>Pick your event dates once and add as many chairs, tables, and tents as you need into a single reservation.</p>
    </header>

    <form method="post" action="<?= url('/customer/reserve.php') ?>" class="rb-layout" id="reserveBuilderForm">
        <?= csrf_field() ?>

        <div class="rb-main">
            <!-- Step 1: Event Dates -->
            <section class="rb-card">
                <div class="rb-card-head">
                    <div>
                        <p class="eyebrow">Step 1</p>
                        <h2>Choose event dates</h2>
                    </div>
                    <span class="rb-days-pill" id="rbDaysPill">2 days</span>
                </div>
                <div class="rb-date-grid">
                    <label class="rb-date-field">
                        <span>Start date</span>
                        <input type="date" name="start_date" id="rbStartDate" required min="<?= date('Y-m-d') ?>" value="<?= e($defaultStart) ?>">
                    </label>
                    <label class="rb-date-field">
                        <span>End date</span>
                        <input type="date" name="end_date" id="rbEndDate" required min="<?= date('Y-m-d') ?>" value="<?= e($defaultEnd) ?>">
                    </label>
                </div>
                <p class="muted" style="margin-top:8px;">Rental rates apply per calendar day, inclusive of start and end dates.</p>
            </section>

            <!-- Step 2: Pick Items -->
            <section class="rb-card">
                <div class="rb-card-head">
                    <div>
                        <p class="eyebrow">Step 2</p>
                        <h2>Select rental items &amp; quantities</h2>
                    </div>
                    <span class="muted"><?= count($rentalItems) ?> rental items</span>
                </div>

                <?php if (!$rentalItems): ?>
                    <p class="muted">No rental items are available right now.</p>
                <?php else: ?>
                    <?php if (count($rentalCategoryList) > 1): ?>
                        <div class="rb-cat-chips" role="tablist" aria-label="Filter rental items by category">
                            <button type="button" class="rb-chip is-active" data-rb-cat="">All (<?= count($rentalItems) ?>)</button>
                            <?php foreach ($rentalCategoryList as $rcat): ?>
                                <button type="button" class="rb-chip" data-rb-cat="<?= e(strtolower($rcat)) ?>"><?= e($rcat) ?></button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="rb-item-grid">
                        <?php foreach ($rentalItems as $it):
                            $stock = (int) $it['stock_quantity'];
                            $rate  = (float) $it['rental_cost'];
                            $initQty = ($preselectId === $it['id'] && $stock > 0) ? min($preselectQty, $stock) : 0;
                            $has3d = !empty($it['model_path']) && is_file(__DIR__ . '/../' . $it['model_path']);
                        ?>
                            <article class="rb-item-card<?= $initQty > 0 ? ' is-selected' : '' ?><?= $stock === 0 ? ' is-out' : '' ?>"
                                     data-rb-item
                                     data-name="<?= e($it['name']) ?>"
                                     data-category="<?= e(strtolower($it['category'])) ?>"
                                     data-rate="<?= number_format($rate, 2, '.', '') ?>"
                                     data-stock="<?= $stock ?>">
                                <div class="rb-card-media">
                                    <img src="<?= url('/' . e($it['image'])) ?>" alt="<?= e($it['name']) ?>" loading="lazy">
                                    <span class="rb-card-cat"><?= e($it['category']) ?></span>
                                    <?php if ($has3d): ?>
                                        <a class="rb-card-3d" href="<?= url('/customer/item.php?id=' . urlencode($it['id'])) ?>" target="_blank" rel="noopener" title="View 3D model">
                                            <?= icon_rotate_3d(11) ?> 3D
                                        </a>
                                    <?php endif; ?>
                                    <span class="rb-card-selected-badge"><?= icon_check(12) ?> Added</span>
                                </div>

                                <div class="rb-card-body">
                                    <h3 class="rb-card-title"><?= e($it['name']) ?></h3>
                                    <?php if (!empty($it['description'])): ?>
                                        <p class="rb-card-desc"><?= e($it['description']) ?></p>
                                    <?php endif; ?>
                                    <div class="rb-card-meta">
                                        <span class="rb-item-rate"><?= money($rate) ?> <em>/ day</em></span>
                                        <span class="rb-card-stock <?= $stock === 0 ? 'is-out' : '' ?>">
                                            <i class="rb-stock-dot" aria-hidden="true"></i>
                                            <?= $stock > 0 ? number_format($stock) . ' available' : 'Out of stock' ?>
                                        </span>
                                    </div>
                                </div>

                                <div class="rb-card-foot">
                                    <?php if ($stock > 0): ?>
                                        <button type="button" class="rb-add-btn" data-rb-add<?= $initQty > 0 ? ' hidden' : '' ?>>
                                            <span class="rb-add-plus" aria-hidden="true">+</span>
                                            <span>Add to bundle</span>
                                        </button>
                                        <div class="rb-qty-bar" data-rb-qty-bar<?= $initQty > 0 ? '' : ' hidden' ?>>
                                            <div class="rb-stepper-pill">
                                                <button type="button" class="rb-pill-btn" data-step="-1" aria-label="Decrease <?= e($it['name']) ?>">&minus;</button>
                                                <input type="number"
                                                       class="rb-qty-input"
                                                       name="qty[<?= e($it['id']) ?>]"
                                                       min="0"
                                                       max="<?= $stock ?>"
                                                       value="<?= $initQty ?>"
                                                       inputmode="numeric"
                                                       aria-label="Quantity for <?= e($it['name']) ?>">
                                                <button type="button" class="rb-pill-btn" data-step="1" aria-label="Increase <?= e($it['name']) ?>">+</button>
                                            </div>
                                            <?php if ($stock >= 10): ?>
                                                <div class="rb-quick-adds">
                                                    <button type="button" class="rb-quick-btn" data-step="5">+5</button>
                                                    <?php if ($stock >= 20): ?>
                                                        <button type="button" class="rb-quick-btn" data-step="10">+10</button>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="rb-unavail-pill">Currently unavailable</span>
                                    <?php endif; ?>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <!-- Sticky Summary Sidebar -->
        <aside class="rb-summary" aria-label="Reservation summary">
            <div class="rb-card rb-summary-card">
                <p class="eyebrow">Reservation Summary</p>
                <h2>Your event bundle</h2>

                <div class="rb-summary-dates" id="rbSummaryDates">
                    <?= e(date('M j, Y', strtotime($defaultStart))) ?> - <?= e(date('M j, Y', strtotime($defaultEnd))) ?>
                </div>

                <ul class="rb-summary-lines" id="rbSummaryLines"></ul>
                <p class="rb-summary-empty muted" id="rbSummaryEmpty">Set a quantity of 1 or more on any rental item to build your reservation.</p>

                <div class="rb-totals">
                    <div class="rb-total-row">
                        <span>Estimated total</span>
                        <strong id="rbTotalAmt">&#8369;0.00</strong>
                    </div>
                    <div class="rb-total-row rb-total-sub">
                        <span>50% down payment</span>
                        <span id="rbDownAmt">&#8369;0.00</span>
                    </div>
                </div>

                <button type="submit" class="button sage rb-submit-btn" id="rbSubmitBtn" disabled>
                    Submit reservation request
                </button>
                <p class="muted rb-summary-note">
                    You can pay the 50% down payment online via GCash right after submitting, or in person at the shop.
                </p>
            </div>
        </aside>
    </form>
</div>

<script>
(function () {
    var form = document.getElementById('reserveBuilderForm');
    if (!form) return;
    var startIn = document.getElementById('rbStartDate');
    var endIn = document.getElementById('rbEndDate');
    var daysPill = document.getElementById('rbDaysPill');
    var datesEl = document.getElementById('rbSummaryDates');
    var linesEl = document.getElementById('rbSummaryLines');
    var emptyEl = document.getElementById('rbSummaryEmpty');
    var totalEl = document.getElementById('rbTotalAmt');
    var downEl = document.getElementById('rbDownAmt');
    var submitBtn = document.getElementById('rbSubmitBtn');

    var peso = function (n) {
        return '\u20B1' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };

    var fmtDate = function (ymd) {
        if (!ymd) return '';
        var p = ymd.split('-').map(Number);
        var d = new Date(p[0], p[1] - 1, p[2]);
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    };

    var calcDays = function () {
        if (!startIn.value || !endIn.value) return 0;
        var s = new Date(startIn.value + 'T00:00:00');
        var e = new Date(endIn.value + 'T00:00:00');
        var diff = Math.floor((e - s) / 86400000) + 1;
        return diff > 0 ? diff : 0;
    };

    var sync = function () {
        if (endIn.value && startIn.value && endIn.value < startIn.value) {
            endIn.value = startIn.value;
        }
        endIn.min = startIn.value || endIn.min;

        var days = calcDays();
        if (daysPill) daysPill.textContent = days + (days === 1 ? ' day' : ' days');
        if (datesEl && days > 0) {
            datesEl.textContent = fmtDate(startIn.value) + ' - ' + fmtDate(endIn.value) + ' (' + days + (days === 1 ? ' day)' : ' days)');
        }

        var grand = 0;
        var count = 0;
        var html = '';

        form.querySelectorAll('[data-rb-item]').forEach(function (row) {
            var input = row.querySelector('.rb-qty-input');
            if (!input) return;
            var max = parseInt(row.getAttribute('data-stock') || '0', 10);
            var val = parseInt(input.value || '0', 10);
            if (isNaN(val) || val < 0) val = 0;
            if (val > max) val = max;
            if (String(val) !== input.value && document.activeElement !== input) {
                input.value = String(val);
            }
            var selected = val > 0;
            row.classList.toggle('is-selected', selected);

            var addBtn = row.querySelector('[data-rb-add]');
            var qtyBar = row.querySelector('[data-rb-qty-bar]');
            if (addBtn && qtyBar && document.activeElement !== input) {
                addBtn.hidden = selected;
                qtyBar.hidden = !selected;
            }
            row.querySelectorAll('[data-step]').forEach(function (b) {
                var d = parseInt(b.getAttribute('data-step') || '0', 10);
                if (d > 0) b.disabled = val >= max;
            });

            if (selected && days > 0) {
                var name = row.getAttribute('data-name') || '';
                var rate = parseFloat(row.getAttribute('data-rate') || '0');
                var sub = val * rate * days;
                grand += sub;
                count++;
                html += '<li><span><strong>' + val + '&times;</strong> ' + name.replace(/&/g, '&amp;').replace(/</g, '&lt;') + '</span><strong>' + peso(sub) + '</strong></li>';
            }
        });

        linesEl.innerHTML = html;
        emptyEl.hidden = count > 0;
        totalEl.textContent = peso(grand);
        downEl.textContent = peso(grand * 0.5);
        submitBtn.disabled = !(count > 0 && days > 0);
    };

    form.querySelectorAll('[data-rb-add]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var card = btn.closest('[data-rb-item]');
            var input = card ? card.querySelector('.rb-qty-input') : null;
            if (!input) return;
            input.value = '1';
            sync();
        });
    });

    form.querySelectorAll('[data-step]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var card = btn.closest('[data-rb-item]');
            var input = card ? card.querySelector('.rb-qty-input') : null;
            if (!input) return;
            var max = parseInt(card.getAttribute('data-stock') || '0', 10);
            var cur = parseInt(input.value || '0', 10) || 0;
            var delta = parseInt(btn.getAttribute('data-step') || '0', 10);
            var next = Math.max(0, Math.min(max, cur + delta));
            input.value = String(next);
            sync();
        });
    });

    form.querySelectorAll('.rb-qty-input').forEach(function (input) {
        input.addEventListener('input', sync);
        input.addEventListener('change', sync);
        input.addEventListener('blur', sync);
    });
    startIn.addEventListener('change', sync);
    endIn.addEventListener('change', sync);

    // Category filter chips
    var allItems = Array.prototype.slice.call(form.querySelectorAll('[data-rb-item]'));
    form.querySelectorAll('[data-rb-cat]').forEach(function (chip) {
        chip.addEventListener('click', function () {
            var target = chip.getAttribute('data-rb-cat') || '';
            form.querySelectorAll('[data-rb-cat]').forEach(function (c) {
                c.classList.toggle('is-active', c === chip);
            });
            allItems.forEach(function (card) {
                var cat = card.getAttribute('data-category') || '';
                card.hidden = (target !== '' && cat !== target);
            });
        });
    });

    sync();
})();
</script>

<?php require __DIR__ . '/../partials/foot.php'; ?>
