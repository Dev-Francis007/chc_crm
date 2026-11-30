<?php
require_once __DIR__ . '/includes/bootstrap.php';

$message = '';
$message_type = 'success';
$can_assign_leads = in_array($admin_role, ['Admin', 'Jr. Admin'], true);
$is_ajax_assignment = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && isset($_POST['assign_lead'])
    && strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
$assignment_success = false;
$assigned_verifier_name = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_lead'])) {
    $submitted_token = (string)($_POST['csrf_token'] ?? '');
    $lead_id = filter_input(INPUT_POST, 'lead_id', FILTER_VALIDATE_INT) ?: 0;
    $verifier_id = filter_input(INPUT_POST, 'verifier_id', FILTER_VALIDATE_INT) ?: 0;

    if (!$can_assign_leads) {
        $message = 'Your account has read-only access to lead assignments.';
        $message_type = 'error';
    } elseif (!hash_equals($admin_csrf_token, $submitted_token) || $lead_id <= 0 || $verifier_id <= 0) {
        $message = 'The assignment request was invalid. Refresh the page and try again.';
        $message_type = 'error';
    } else {
        $verifier_stmt = $conn->prepare("SELECT username FROM users WHERE id = ? AND role = 'Verifier' AND status_state = 'Active' LIMIT 1");
        if (!$verifier_stmt) {
            error_log('[Admin dashboard] Verifier lookup prepare failed: ' . $conn->error);
            $verifier = null;
        } else {
            $verifier_stmt->bind_param('i', $verifier_id);
            $verifier = $verifier_stmt->execute() ? $verifier_stmt->get_result()->fetch_assoc() : null;
            if (!$verifier) error_log('[Admin dashboard] Verifier lookup failed: ' . $verifier_stmt->error);
            $verifier_stmt->close();
        }

        if (!$verifier) {
            $message = 'Choose an active receptionist.';
            $message_type = 'error';
        } else {
            $assign_stmt = $conn->prepare(
                "UPDATE leads
                 SET verifier_id = ?, verifier_name = ?, updated_at = NOW()
                 WHERE id = ? AND status IN (
                     'Pending Verification', 'Pending Verification (CB)', 'VM', 'CB',
                     'On Call', 'Processing the Information', 'Pending Post', 'Pending', 'id uploaded'
                 )"
            );
            if (!$assign_stmt) {
                error_log('[Admin dashboard] Assignment prepare failed: ' . $conn->error);
                $message = 'Unable to assign this lead right now.';
                $message_type = 'error';
            } else {
                $assign_stmt->bind_param('isi', $verifier_id, $verifier['username'], $lead_id);
                $executed = $assign_stmt->execute();
                $assignment_success = $executed && $assign_stmt->affected_rows > 0;
                if ($executed && !$assignment_success) {
                    $confirm_stmt = $conn->prepare(
                        "SELECT id FROM leads
                         WHERE id = ? AND verifier_id = ? AND verifier_name = ?
                           AND status IN (
                               'Pending Verification', 'Pending Verification (CB)', 'VM', 'CB',
                               'On Call', 'Processing the Information', 'Pending Post', 'Pending', 'id uploaded'
                           )
                         LIMIT 1"
                    );
                    if ($confirm_stmt) {
                        $confirm_stmt->bind_param('iis', $lead_id, $verifier_id, $verifier['username']);
                        $assignment_success = $confirm_stmt->execute()
                            && (bool)$confirm_stmt->get_result()->fetch_assoc();
                        $confirm_stmt->close();
                    }
                }
                if (!$assignment_success) error_log('[Admin dashboard] Assignment update failed: ' . $assign_stmt->error);
                $assign_stmt->close();
            }
            $assigned_verifier_name = $assignment_success ? $verifier['username'] : '';
            if ($assignment_success) {
                $message = 'Lead assigned to ' . $verifier['username'] . '.';
                $message_type = 'success';
                try {
                    if (function_exists('notify')) notify($verifier_id, 'A new lead has been assigned to you.', 'verifier/index.php', $conn);
                } catch (Throwable $notification_error) {
                    error_log('[Admin dashboard] Assignment notification failed: ' . $notification_error->getMessage());
                }
                try {
                    require_once __DIR__ . '/../config/pusher.php';
                    if (function_exists('workspace_pusher_server')) {
                        $pusher = workspace_pusher_server();
                        if ($pusher) {
                            $pusher->trigger('global-updates', 'lead-updated', [
                                'lead_id' => $lead_id,
                                'decision' => 'assigned',
                            ]);
                        }
                    }
                } catch (Throwable $pusher_error) {
                    error_log('[Admin dashboard] Lead update broadcast failed: ' . $pusher_error->getMessage());
                }
            } elseif ($message_type !== 'error' || $message === '') {
                $message = 'This lead is no longer available for assignment.';
                $message_type = 'error';
            }
        }
    }
}

if ($is_ajax_assignment) {
    header('Content-Type: application/json');
    if (!$assignment_success) http_response_code(409);
    echo json_encode([
        'success' => $assignment_success,
        'message' => $message,
        'verifier_name' => $assigned_verifier_name
    ]);
    exit;
}

$verifiers = [];
$verifier_result = $conn->query("SELECT id, username FROM users WHERE role = 'Verifier' AND status_state = 'Active' ORDER BY username");
if ($verifier_result) {
    while ($verifier = $verifier_result->fetch_assoc()) $verifiers[] = $verifier;
}

$leads = [];
$lead_result = $conn->query("SELECT l.id, l.customer_name, l.first_name, l.last_name, l.vertical, l.phone,
                                    l.jornaya_leadid, l.trustedform_cert_url, l.ip_address,
                                    l.status, l.verifier_id, l.verifier_name, l.updated_at,
                                    v.username AS assigned_receptionist
                             FROM leads l
                             LEFT JOIN users v ON v.id = l.verifier_id
                             WHERE l.status IN (
                                 'Pending Verification', 'Pending Verification (CB)', 'VM', 'CB',
                                 'On Call', 'Processing the Information', 'Pending Post', 'Pending', 'id uploaded'
                             )
                             ORDER BY l.updated_at DESC");
if ($lead_result) {
    while ($lead = $lead_result->fetch_assoc()) $leads[] = decrypt_fields($lead);
} else {
    error_log('[Admin dashboard] Pending lead query failed: ' . $conn->error);
}

$dashboard_counts = ['pending' => 0, 'assigned' => 0, 'unassigned' => 0, 'urgent' => 0];
$count_stmt = $conn->prepare(
    "SELECT COUNT(*) AS total,
            SUM(verifier_id IS NOT NULL) AS assigned,
            SUM(verifier_id IS NULL) AS unassigned,
            SUM(status IN ('On Call', 'Pending Verification (CB)', 'VM', 'CB')) AS urgent
     FROM leads
     WHERE status IN (
         'Pending Verification', 'Pending Verification (CB)', 'VM', 'CB',
         'On Call', 'Processing the Information', 'Pending Post', 'Pending', 'id uploaded'
     )"
);
if ($count_stmt) {
    if ($count_stmt->execute()) {
        $counts = $count_stmt->get_result()->fetch_assoc() ?: [];
        $dashboard_counts['pending'] = (int)($counts['total'] ?? 0);
        $dashboard_counts['assigned'] = (int)($counts['assigned'] ?? 0);
        $dashboard_counts['unassigned'] = (int)($counts['unassigned'] ?? 0);
        $dashboard_counts['urgent'] = (int)($counts['urgent'] ?? 0);
    } else {
        error_log('[Admin dashboard] Count query failed: ' . $count_stmt->error);
    }
    $count_stmt->close();
} else {
    error_log('[Admin dashboard] Count query prepare failed: ' . $conn->error);
}
$page_title = 'Dashboard';
require __DIR__ . '/includes/header.php';
?>
<style>
    .verification-page {
        max-width: 1600px;
        margin: 0 auto;
        padding: 24px;
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, 0.05);
    }

    .verification-heading {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 16px;
        margin: 0 0 18px;
    }

    .verification-heading h1 {
        margin: 0;
        color: #0f172a;
        font-size: 25px;
    }

    .verification-heading p {
        margin: 5px 0 0;
        color: #64748b;
        font-size: 13px;
    }

    .verification-count {
        color: #334155;
        font-weight: 700;
        white-space: nowrap;
    }

    .verification-search {
        display: flex;
        align-items: center;
        gap: 10px;
        margin-bottom: 12px;
        max-width: 460px;
        padding: 9px 12px;
        background: #f8fafc;
        border: 1px solid #cbd5e1;
        border-radius: 7px;
        color: #64748b;
    }

    .verification-search input {
        width: 100%;
        border: 0;
        outline: 0;
        background: transparent;
        color: #0f172a;
    }

    .excel-container {
        max-height: 70vh;
        overflow: auto;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        background: #ffffff;
    }

    .excel-table {
        width: 100%;
        min-width: 1400px;
        border-collapse: separate;
        border-spacing: 0;
        color: #1e293b;
        font-size: 13px;
    }

    .excel-table th {
        position: sticky;
        top: 0;
        z-index: 2;
        padding: 11px 12px;
        background: #f1f5f9;
        color: #334155;
        border-bottom: 1px solid #cbd5e1;
        text-align: left;
        white-space: nowrap;
    }

    .excel-table th[data-filter="true"] {
        position: sticky;
        padding-right: 30px;
    }

    .excel-table td {
        padding: 9px 12px;
        border-top: 1px solid #e2e8f0;
        vertical-align: top;
    }

    .excel-table a {
        color: #2563eb;
    }

    .excel-table tbody tr:hover {
        background: #f8fafc;
    }

    .verifier-select {
        min-width: 180px;
        padding: 7px 8px;
        border: 1px solid #cbd5e1;
        border-radius: 5px;
        background: #ffffff;
        color: #0f172a;
    }

    .assignment-indicator {
        position: fixed;
        right: 20px;
        bottom: 20px;
        z-index: 1000;
        padding: 11px 16px;
        border: 1px solid #cbd5e1;
        border-radius: 7px;
        background: #ffffff;
        color: #0f172a;
        box-shadow: 0 10px 25px rgba(15, 23, 42, 0.12);
        opacity: 0;
        transform: translateY(8px);
        transition: .2s;
        pointer-events: none;
    }

    .assignment-indicator.show {
        opacity: 1;
        transform: translateY(0);
    }

    .filter-icon {
        position: absolute;
        right: 9px;
        top: 50%;
        transform: translateY(-50%);
        border: 0;
        background: transparent;
        color: #64748b;
        cursor: pointer;
    }

    .filter-icon.active {
        color: #2563eb;
    }

    .filter-menu {
        display: none;
        position: absolute;
        top: calc(100% - 1px);
        left: 0;
        z-index: 20;
        width: 220px;
        max-height: 280px;
        padding: 10px;
        overflow: hidden;
        border: 1px solid #cbd5e1;
        border-radius: 7px;
        background: #ffffff;
        box-shadow: 0 12px 24px rgba(15, 23, 42, 0.15);
        color: #1e293b;
        font-weight: 400;
        text-transform: none;
        white-space: normal;
    }

    .filter-menu.show {
        display: block;
    }

    .filter-search {
        box-sizing: border-box;
        width: 100%;
        margin-bottom: 8px;
        padding: 6px;
        border: 1px solid #cbd5e1;
        border-radius: 4px;
        background: #f8fafc;
        color: #0f172a;
    }

    .filter-options-container {
        display: flex;
        max-height: 165px;
        flex-direction: column;
        gap: 3px;
        overflow-y: auto;
    }

    .filter-option {
        display: flex;
        align-items: center;
        gap: 7px;
        padding: 4px;
        cursor: pointer;
    }

    .filter-option:hover {
        background: #f1f5f9;
        border-radius: 4px;
    }

    .filter-actions {
        display: flex;
        justify-content: space-between;
        margin-top: 8px;
        padding-top: 8px;
        border-top: 1px solid #e2e8f0;
    }

    .filter-btn {
        padding: 4px 8px;
        border: 0;
        background: transparent;
        color: #2563eb;
        font-weight: 700;
        cursor: pointer;
    }
</style>

<main class="verification-page">
    <div class="verification-heading">
        <div>
            <h1>Pending Verification</h1>
            <p>Review leads and assign or reassign a Verifier.</p>
        </div>
        <span class="verification-count">Leads: <span id="visible-lead-count"><?= count($leads) ?></span> / <?= count($leads) ?></span>
    </div>
    <?php if ($message !== ''): ?>
        <div style="margin-bottom:12px;color:<?= $message_type === 'error' ? '#fca5a5' : '#86efac' ?>;"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <label class="verification-search">
        <i class="fas fa-search" aria-hidden="true"></i>
        <input type="search" id="global-search-input" placeholder="Search pending verifications..." aria-label="Search pending verifications">
    </label>
    <div class="excel-container" id="table-container">
        <table class="excel-table" id="pending-verifications-table">
            <thead>
                <tr>
                    <th data-filter="true">Customer Name</th>
                    <th data-filter="true">Phone</th>
                    <th data-filter="true">Vertical</th>
                    <th data-filter="true">Jornaya</th>
                    <th data-filter="true">Trusted Form</th>
                    <th data-filter="true">IP Address</th>
                    <th data-filter="true">Status</th>
                    <th data-filter="true">Assigned Verifier</th>
                    <th data-filter="true">Last Updated</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$leads): ?>
                    <tr class="empty-row">
                        <td colspan="9" style="padding:24px;text-align:center;color:#94a3b8;">No leads are pending verification.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($leads as $lead):
                        $customer_name = trim((string)($lead['customer_name'] ?? ''));
                        if ($customer_name === '') {
                            $customer_name = trim((string)($lead['first_name'] ?? '') . ' ' . (string)($lead['last_name'] ?? ''));
                        }
                        $lead_status = (string)($lead['status'] ?? '');
                        $status_style = match ($lead_status) {
                            'Pending Verification' => 'background:#fef3c7;color:#92400e;',
                            'On Call' => 'background:#dcfce7;color:#166534;animation:admin-pulse 1.5s infinite;',
                            'Pending Verification (CB)', 'CB', 'VM' => 'background:#ffedd5;color:#9a3412;',
                            'Processing the Information' => 'background:#e0e7ff;color:#3730a3;',
                            default => 'background:#f1f5f9;color:#334155;',
                        };
                        $trusted_form_url = trim((string)($lead['trustedform_cert_url'] ?? ''));
                        $trusted_form_scheme = strtolower((string)parse_url($trusted_form_url, PHP_URL_SCHEME));
                        $current_verifier_id = (int)($lead['verifier_id'] ?? 0);
                        $assigned_receptionist = trim((string)($lead['verifier_name'] ?? '')) ?: (string)($lead['assigned_receptionist'] ?? '');
                        $updated_value = (string)($lead['updated_at'] ?? '');
                        if ($updated_value === '') $updated_value = (string)($lead['created_at'] ?? '');
                        $updated_timestamp = strtotime($updated_value);
                    ?>
                        <tr data-lead-id="<?= (int)$lead['id'] ?>">
                            <td><strong><?= htmlspecialchars($customer_name !== '' ? $customer_name : 'Unknown Customer', ENT_QUOTES, 'UTF-8') ?></strong></td>
                            <td><span class="click-to-call" data-phone="<?= htmlspecialchars((string)($lead['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="cursor: pointer;" title="Double-click to call"><?= htmlspecialchars((string)($lead['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td><?= htmlspecialchars((string)($lead['vertical'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)($lead['jornaya_leadid'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <?php if ($trusted_form_url !== '' && in_array($trusted_form_scheme, ['http', 'https'], true)): ?>
                                    <a href="<?= htmlspecialchars($trusted_form_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($trusted_form_url, ENT_QUOTES, 'UTF-8') ?></a>
                                <?php else: ?>
                                    <?= htmlspecialchars($trusted_form_url, ENT_QUOTES, 'UTF-8') ?>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars((string)($lead['ip_address'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><span class="badge" style="<?= $status_style ?>"><?= htmlspecialchars($lead_status, ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td>
                                <?php if ($can_assign_leads): ?>
                                    <select class="verifier-select" data-lead-id="<?= (int)$lead['id'] ?>" data-csrf-token="<?= htmlspecialchars($admin_csrf_token, ENT_QUOTES, 'UTF-8') ?>" data-current-value="<?= $current_verifier_id ?>" aria-label="Assigned Verifier" required <?= !$verifiers ? 'disabled' : '' ?>>
                                        <option value="">Choose Verifier</option>
                                        <?php foreach ($verifiers as $verifier): ?>
                                            <option value="<?= (int)$verifier['id'] ?>" <?= $current_verifier_id === (int)$verifier['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$verifier['username'], ENT_QUOTES, 'UTF-8') ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php elseif ($assigned_receptionist !== ''): ?>
                                    <?= htmlspecialchars($assigned_receptionist, ENT_QUOTES, 'UTF-8') ?>
                                <?php else: ?>
                                    <span>Unassigned</span>
                                <?php endif; ?>
                            </td>
                            <td><?= $updated_timestamp ? date('m/d/y h:ia', $updated_timestamp) : 'N/A' ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
<div class="assignment-indicator" id="assignment-indicator" role="status" aria-live="polite"></div>
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const table = document.getElementById('pending-verifications-table');
        const searchInput = document.getElementById('global-search-input');
        const visibleCount = document.getElementById('visible-lead-count');
        const indicator = document.getElementById('assignment-indicator');
        const activeFilters = new Map();
        let searchTimer;
        let indicatorTimer;

        function showAssignmentMessage(message, isError = false) {
            indicator.textContent = message;
            indicator.style.borderColor = isError ? '#ef4444' : '#10b981';
            indicator.classList.add('show');
            window.clearTimeout(indicatorTimer);
            indicatorTimer = window.setTimeout(() => indicator.classList.remove('show'), 3500);
        }

        function cellValue(cell) {
            const select = cell.querySelector('select');
            return select ? select.options[select.selectedIndex].text.trim() : cell.textContent.trim().replace(/\s+/g, ' ');
        }

        function applyFilters() {
            const rows = Array.from(table.tBodies[0].rows).filter(row => !row.classList.contains('empty-row'));
            const searchTerm = searchInput.value.trim().toLocaleLowerCase();
            let visible = 0;
            rows.forEach(row => {
                let matches = Array.from(activeFilters.entries()).every(([column, values]) => values.includes(cellValue(row.cells[column])));
                if (matches && searchTerm) {
                    matches = Array.from(row.cells).some(cell => cellValue(cell).toLocaleLowerCase().includes(searchTerm));
                }
                row.hidden = !matches;
                if (matches) visible++;
            });
            visibleCount.textContent = String(visible);
        }

        table.querySelectorAll('thead th[data-filter="true"]').forEach((header, column) => {
            const values = new Set(Array.from(table.tBodies[0].rows)
                .filter(row => !row.classList.contains('empty-row'))
                .map(row => cellValue(row.cells[column]))
                .filter(value => value !== ''));
            const icon = document.createElement('button');
            icon.type = 'button';
            icon.className = 'filter-icon';
            icon.setAttribute('aria-label', `Filter ${header.textContent.trim()}`);
            icon.innerHTML = '<i class="fas fa-filter" aria-hidden="true"></i>';
            const menu = document.createElement('div');
            menu.className = 'filter-menu';
            const search = document.createElement('input');
            search.type = 'search';
            search.className = 'filter-search';
            search.placeholder = 'Search options...';
            search.setAttribute('aria-label', 'Search filter options');
            const options = document.createElement('div');
            options.className = 'filter-options-container';
            const actions = document.createElement('div');
            actions.className = 'filter-actions';
            const clear = document.createElement('button');
            clear.type = 'button';
            clear.className = 'filter-btn clear-btn';
            clear.textContent = 'Clear';
            const apply = document.createElement('button');
            apply.type = 'button';
            apply.className = 'filter-btn apply-btn';
            apply.textContent = 'Apply';

            Array.from(values).sort((a, b) => a.localeCompare(b)).forEach(value => {
                const label = document.createElement('label');
                label.className = 'filter-option';
                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.value = value;
                checkbox.checked = activeFilters.has(column) && activeFilters.get(column).includes(value);
                label.append(checkbox, document.createTextNode(value));
                options.appendChild(label);
            });
            actions.append(clear, apply);
            menu.append(search, options, actions);
            header.append(icon, menu);

            icon.addEventListener('click', event => {
                event.stopPropagation();
                document.querySelectorAll('.filter-menu.show').forEach(openMenu => {
                    if (openMenu !== menu) {
                        openMenu.classList.remove('show');
                        openMenu.closest('th').style.zIndex = '2';
                    }
                });
                const isOpen = menu.classList.toggle('show');
                header.style.zIndex = isOpen ? '30' : '2';
            });
            menu.addEventListener('click', event => event.stopPropagation());
            search.addEventListener('input', () => {
                const term = search.value.toLocaleLowerCase();
                options.querySelectorAll('.filter-option').forEach(label => {
                    label.hidden = !label.textContent.toLocaleLowerCase().includes(term);
                });
            });
            apply.addEventListener('click', () => {
                const checked = Array.from(options.querySelectorAll('input:checked'), checkbox => checkbox.value);
                if (checked.length) {
                    activeFilters.set(column, checked);
                    icon.classList.add('active');
                } else {
                    activeFilters.delete(column);
                    icon.classList.remove('active');
                }
                applyFilters();
                menu.classList.remove('show');
                header.style.zIndex = '2';
            });
            clear.addEventListener('click', () => {
                options.querySelectorAll('input:checked').forEach(checkbox => {
                    checkbox.checked = false;
                });
                activeFilters.delete(column);
                icon.classList.remove('active');
                applyFilters();
            });
        });

        searchInput.addEventListener('input', () => {
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(applyFilters, 250);
        });
        document.addEventListener('click', event => {
            if (!event.target.closest('.filter-menu') && !event.target.closest('.filter-icon')) {
                document.querySelectorAll('.filter-menu.show').forEach(menu => {
                    menu.classList.remove('show');
                    menu.closest('th').style.zIndex = '2';
                });
            }
        });

        table.querySelectorAll('.verifier-select').forEach(select => {
            select.dataset.currentValue = select.value;
            select.addEventListener('change', async () => {
                if (!select.value) return;
                const previousValue = select.dataset.currentValue ?? '';
                const body = new FormData();
                body.append('assign_lead', '1');
                body.append('lead_id', select.dataset.leadId);
                body.append('verifier_id', select.value);
                body.append('csrf_token', select.dataset.csrfToken);
                select.disabled = true;
                try {
                    const response = await fetch(window.location.pathname, {
                        method: 'POST',
                        body,
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    });
                    const result = await response.json();
                    if (!response.ok || !result.success) throw new Error(result.message || 'Unable to update the verifier assignment.');
                    select.dataset.currentValue = select.value;
                    showAssignmentMessage(result.message);
                } catch (error) {
                    select.value = previousValue;
                    showAssignmentMessage(error.message || 'Unable to update the verifier assignment.', true);
                } finally {
                    select.disabled = false;
                    applyFilters();
                }
            });
        });
    });
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>