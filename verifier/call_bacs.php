<?php
require_once '../config/db.php';
require_once '../config/security.php';
protect('Verifier');

$query = "SELECT l.id, l.customer_name, l.first_name, l.last_name, l.phone, l.vertical, l.status,
                 l.verification_count, u.username AS closer_name
          FROM leads l
          LEFT JOIN users u ON l.closer_id = u.id
          WHERE l.status IN ('VM', 'CB') AND l.verifier_id = ?
          ORDER BY l.updated_at DESC";
$stmt = $conn->prepare($query);
$verifier_id = (int)$_SESSION['user_id'];
$leads = false;
if (!$stmt) {
    error_log('[Verifier callbacks] Lead query prepare failed: ' . $conn->error);
} else {
    $stmt->bind_param('i', $verifier_id);
    if (!$stmt->execute()) {
        error_log('[Verifier callbacks] Lead query failed: ' . $stmt->error);
    } else {
        $leads = $stmt->get_result();
    }
    $stmt->close();
}

include 'includes/header.php';
?>
<div class="card" style="margin-top:20px;">
    <h2 style="margin-top:0;">Callbacks and Voicemails</h2>
    <table class="table" style="width:100%;">
        <thead>
            <tr>
                <th>Name</th>
                <th>Phone</th>
                <th>Closer</th>
                <th>Vertical</th>
                <th>Status</th>
                <th>Attempts</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($leads instanceof mysqli_result): while ($row = mysqli_fetch_assoc($leads)): $row = decrypt_fields($row); ?>
                <tr>
                    <td><?= htmlspecialchars($row['customer_name'] ?? trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''))) ?></td>
                    <td><span class="click-to-call" data-phone="<?= htmlspecialchars($row['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="cursor: pointer;" title="Double-click to call"><?= htmlspecialchars($row['phone'] ?? '') ?></span></td>
                    <td><?= htmlspecialchars($row['closer_name'] ?? '') ?></td>
                    <td><?= htmlspecialchars($row['vertical'] ?? 'N/A') ?></td>
                    <td><?= htmlspecialchars($row['status']) ?></td>
                    <td><?= (int)($row['verification_count'] ?? 0) ?></td>
                    <td><a class="btn" href="review_lead.php?id=<?= (int)$row['id'] ?>">Open lead</a></td>
                </tr>
            <?php endwhile; endif; ?>
            <?php if (!$leads || mysqli_num_rows($leads) === 0): ?>
                <tr>
                    <td colspan="7" style="text-align:center;">No callback or voicemail leads.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php include 'includes/footer.php'; ?>