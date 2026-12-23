<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/expiry.php';
$u = require_role('customer');
expire_stale_pending();
$title = 'My Appointments';

// Cancel own pending appointment.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $aid = $_POST['appointment_id'] ?? '';
    if (uuid_ok($aid)) {
        $stmt = db()->prepare(
            "UPDATE appointments SET status = 'cancelled', updated_at = now()
              WHERE id = :id AND customer_id = :cid AND status = 'pending'"
        );
        $stmt->execute(['id' => $aid, 'cid' => $u['id']]);
        flash_set($stmt->rowCount() ? 'ok' : 'error',
            $stmt->rowCount() ? 'Appointment cancelled.' : 'Could not cancel - only pending appointments can be cancelled.');
    }
    redirect('/customer/appointments.php');
}

$stmt = db()->prepare(
    'SELECT a.*, h.first_name AS h_first, h.last_name AS h_last
       FROM appointments a
       LEFT JOIN users h ON h.id = a.handled_by
      WHERE a.customer_id = :cid
      ORDER BY a.appointment_date DESC'
);
$stmt->execute(['cid' => $u['id']]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

require __DIR__ . '/../partials/head.php';
?>

<div class="admin-shell customer-shell">
    <header class="admin-hero">
        <div class="admin-hero-copy">
            <p class="eyebrow">Dahab&rsquo;s Upholstery Shop</p>
            <h1>My Appointments</h1>
            <p class="admin-subtitle">Upholstery assessments and custom restoration requests, scheduled and tracked here</p>
        </div>
        <div class="admin-hero-actions">
            <a class="btn" href="<?= url('/customer/book.php') ?>">
                <?= icon_clock_3(16) ?>
                <span>Book New Appointment</span>
            </a>
        </div>
    </header>

    <section class="panel-card">
        <?php if (!$rows): ?>
            <div class="portal-empty">
                <h3>No appointments yet</h3>
                <p>Schedule an upholstery assessment so our team can inspect your furniture and discuss fabric options.</p>
                <a class="btn" href="<?= url('/customer/book.php') ?>">Book an appointment</a>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="console-table">
                    <thead>
                        <tr>
                            <th>Schedule</th>
                            <th>My Request</th>
                            <th>Shop&rsquo;s Assessment</th>
                            <th>Handled By</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $a):
                            $ts = strtotime($a['appointment_date']);
                            $tone = match ($a['status']) {
                                'completed', 'approved' => 'ok',
                                'pending' => 'amber',
                                'cancelled' => 'warn',
                                default => 'neutral',
                            };
                        ?>
                        <tr>
                            <td style="white-space:nowrap">
                                <strong><?= e($ts ? date('M j, Y · g:i A', $ts) : substr(str_replace('T', ' ', $a['appointment_date']), 0, 16)) ?></strong>
                            </td>
                            <td><?= e($a['customer_request']) ?></td>
                            <td class="muted"><?= e($a['service_details'] ?? 'Pending inspection') ?></td>
                            <td><?= $a['h_first'] ? e($a['h_first'] . ' ' . $a['h_last']) : '-' ?></td>
                            <td><span class="status-chip status-chip-<?= $tone ?>"><?= label($a['status']) ?></span></td>
                            <td style="text-align:right">
                                <?php if ($a['status'] === 'pending'): ?>
                                <form method="post" class="inline" onsubmit="return confirm('Cancel this appointment?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="appointment_id" value="<?= e($a['id']) ?>">
                                    <button class="red" type="submit">Cancel</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="muted">&ldquo;Shop&rsquo;s Assessment&rdquo; is filled in by our team after physically inspecting your piece.</p>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/../partials/foot.php'; ?>
