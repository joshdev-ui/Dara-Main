<?php
// Lightweight JSON endpoint returning date-aware rental availability for a single item.
// GET /customer/availability.php?item_id=<uuid>&start=YYYY-MM-DD&end=YYYY-MM-DD
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/expiry.php';

header('Content-Type: application/json; charset=utf-8');
expire_stale_pending();

$itemId = $_GET['item_id'] ?? '';
$start  = trim($_GET['start'] ?? '');
$end    = trim($_GET['end'] ?? '');

if (!uuid_ok($itemId)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid item.']);
    exit;
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) || $end < $start) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'End date must be on or after start date.']);
    exit;
}

$db = db();
$stmt = $db->prepare(
    "SELECT id, name, rental_cost, stock_quantity
       FROM items
      WHERE id = :id AND item_type = 'rental' AND is_available = TRUE"
);
$stmt->execute(['id' => $itemId]);
$item = $stmt->fetch();
if (!$item) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Rental item not found.']);
    exit;
}

// Approved rentals already deducted stock_quantity; pending rentals have not yet deducted stock.
// Non-overlapping future approved rentals (or ones ending on/after today and before $start)
// are not occupying units during [$start, $end], so add them back to the date-window capacity.
$pend = $db->prepare(
    "SELECT COALESCE(SUM(ri.quantity), 0)::int
       FROM reservation_items ri
       JOIN reservations r ON r.id = ri.reservation_id
      WHERE r.status = 'pending'
        AND r.start_date <= :end_d
        AND r.end_date >= :start_d
        AND ri.item_id = :id"
);
$pend->execute(['end_d' => $end, 'start_d' => $start, 'id' => $itemId]);
$pendingOverlap = (int) $pend->fetchColumn();

$nonOverlapApp = $db->prepare(
    "SELECT COALESCE(SUM(ri.quantity), 0)::int
       FROM reservation_items ri
       JOIN reservations r ON r.id = ri.reservation_id
      WHERE r.status = 'approved'
        AND ri.item_id = :id
        AND (r.start_date > :end_d OR (r.end_date < :start_d AND r.end_date >= CURRENT_DATE))"
);
$nonOverlapApp->execute(['id' => $itemId, 'end_d' => $end, 'start_d' => $start]);
$freeApproved = (int) $nonOverlapApp->fetchColumn();

$stock = (int) $item['stock_quantity'];
$available = max(0, $stock + $freeApproved - $pendingOverlap);
$days = days_between($start, $end);

echo json_encode([
    'ok'              => true,
    'available'       => $available,
    'stock'           => $stock,
    'pending_overlap' => $pendingOverlap,
    'days'            => $days,
    'rate'            => (float) $item['rental_cost'],
]);
