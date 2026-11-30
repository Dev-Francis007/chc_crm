<?php
header('Location: call_bacs.php', true, 301);
exit;

require_once '../config/db.php';
require_once '../config/security.php';

protect('Verifier');
$date_query = "";

include 'includes/header.php';
if (file_exists('includes/filter_bar.php')) {
    include 'includes/filter_bar.php';
}

// Fetch Refresh (Reverify), Voicemails (VM), and Callbacks (CB) - OPTIMIZED
$query_str = "SELECT l.id, l.customer_name, l.first_name, l.last_name, l.vertical, l.status, l.verification_count, u.username as closer_name
              FROM leads l
              JOIN users u ON l.closer_id = u.id
              WHERE (l.status = 'Reverify' OR l.status = 'VM' OR l.status = 'CB') $date_query
              ORDER BY l.created_at DESC";
$leads = mysqli_query($conn, $query_str);
?>

<div class="card" style="margin-top: 20px;">
    <h3 style="margin-top: 0; color: #ffc107;">QC needed, VM & Callback Leads</h3>
    <p style="font-size: 14px; color: #666;">Leads sent back for corrections (QC needed), or marked as Voicemail/Callback waiting for live connection.</p>

    <table id="closer-table" class="table" style="width: 100%; border-collapse: collapse; font-size: 13px;">
        <thead>
            <tr style="background: #f1f5f9; text-align: left;">
                <th data-filter="true" style="padding: 10px; border: 1px solid #cbd5e1;">Customer</th>
                <th data-filter="true" style="padding: 10px; border: 1px solid #cbd5e1;">Assigned Closer</th>
                <th data-filter="true" style="padding: 10px; border: 1px solid #cbd5e1;">Vertical</th>
                <th data-filter="true" style="padding: 10px; border: 1px solid #cbd5e1;">Current Status</th>
                <th data-filter="true" style="padding: 10px; border: 1px solid #cbd5e1;">Verification Count</th>
                <th data-filter="false" style="padding: 10px; border: 1px solid #cbd5e1; text-align: center;">Action</th>
            </tr>
        </thead>
        <tbody>
            <?php while ($row = mysqli_fetch_assoc($leads)):
                $row = decrypt_fields($row);
                $customer_name = htmlspecialchars($row['customer_name'] ?? $row['first_name'] . ' ' . $row['last_name']);
                $is_vm_cb = ($row['status'] === 'VM' || $row['status'] === 'CB');
            ?>
                <tr style="border-bottom: 1px solid #e2e8f0;">
                    <td style="padding: 10px; border: 1px solid #cbd5e1;"><strong><?php echo $customer_name; ?></strong></td>
                    <td style="padding: 10px; border: 1px solid #cbd5e1;"><?php echo htmlspecialchars($row['closer_name']); ?></td>
                    <td style="padding: 10px; border: 1px solid #cbd5e1;"><?php echo htmlspecialchars($row['vertical'] ?? 'N/A'); ?></td>
                    <td style="padding: 10px; border: 1px solid #cbd5e1;">
                        <?php if ($row['status'] === 'VM'): ?>
                            <span style="background:#e0f2fe; color:#0284c7; padding:4px 10px; border-radius:4px; font-size:12px; font-weight:bold; border: 1px solid #bae6fd;">VOICEMAIL (VM)</span>
                        <?php elseif ($row['status'] === 'CB'): ?>
                            <span style="background:#fef3c7; color:#d97706; padding:4px 10px; border-radius:4px; font-size:12px; font-weight:bold; border: 1px solid #fde68a;">CALLBACK (CB)</span>
                        <?php else: ?>
                            <span style="background:#fef3c7; color:#b45309; padding:4px 10px; border-radius:4px; font-size:12px; font-weight:bold; border: 1px solid #fde68a;">QC NEEDED</span>
                        <?php endif; ?>
                    </td>
                    <td style="padding: 10px; border: 1px solid #cbd5e1;">
                        <span style="background:#f1f5f9; padding:4px 8px; border-radius:4px; font-size:12px; font-weight: bold; color: #475569;">
                            Attempts: <?php echo $row['verification_count']; ?>
                        </span>
                    </td>
                    <td style="padding: 10px; border: 1px solid #cbd5e1; text-align: center;">
                        <div style="display: flex; gap: 8px; justify-content: center;">
                            <a href="review_lead.php?id=<?php echo $row['id']; ?>" class="btn" style="background: var(--primary-navy); padding: 6px 12px; font-size: 12px; text-decoration: none; border-radius: 4px; color: white;">View Lead</a>

                            <?php if ($is_vm_cb): ?>
                                <!-- INSTANT QUIZ BUTTON FOR VM/CB LEADS -->
                                <form method="POST" action="quiz.php" style="margin: 0;">
                                    <input type="hidden" name="lead_id" value="<?php echo $row['id']; ?>">
                                    <button type="submit" name="start_verification" class="btn" style="background: #28a745; padding: 6px 12px; font-size: 12px; border: none; border-radius: 4px; font-weight: bold; cursor: pointer; color: white;">
                                        <i class="fas fa-phone-volume" style="margin-right: 4px;"></i> Cust Online
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endwhile; ?>
            <?php if (mysqli_num_rows($leads) == 0): ?>
                <tr>
                    <td colspan="6" style="text-align: center; color: #888; padding: 20px;">No leads currently in QC needed, VM, or CB.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<style>
    th {
        position: relative;
        vertical-align: middle;
        padding-right: 25px !important;
    }

    .filter-icon {
        position: absolute;
        right: 8px;
        top: 50%;
        transform: translateY(-50%);
        font-size: 10px;
        color: #6b7280;
        cursor: pointer;
        padding: 4px;
        border-radius: 4px;
        transition: background-color 0.2s, color 0.2s;
    }

    .filter-icon:hover,
    .filter-icon.active {
        background-color: #e5e7eb;
        color: #0A2540;
    }

    .filter-menu {
        display: none;
        position: absolute;
        top: 100%;
        left: 0;
        min-width: 180px;
        max-height: 250px;
        overflow-y: auto;
        background: white;
        border: 1px solid #d1d5db;
        border-radius: 6px;
        box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
        z-index: 1000;
        padding: 8px 0;
        font-weight: normal;
        text-align: left;
    }

    .filter-menu.show {
        display: block;
    }

    .filter-option {
        display: flex;
        align-items: center;
        padding: 6px 12px;
        cursor: pointer;
        font-size: 12px;
        color: #374151;
        transition: background-color 0.2s;
        margin: 0;
    }

    .filter-option:hover {
        background: #f3f4f6;
    }

    .filter-option input[type="checkbox"] {
        margin-right: 8px;
        cursor: pointer;
        accent-color: #0A2540;
    }

    .filter-actions {
        display: flex;
        justify-content: space-between;
        padding: 8px 12px 0;
        border-top: 1px solid #e5e7eb;
        margin-top: 4px;
    }

    .filter-btn {
        background: none;
        border: none;
        font-size: 11px;
        color: #0A2540;
        cursor: pointer;
        font-weight: bold;
        padding: 4px;
    }

    .filter-btn:hover {
        text-decoration: underline;
    }
</style>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        const table = document.getElementById('closer-table');
        const tbody = table.querySelector('tbody');
        const rows = Array.from(tbody.querySelectorAll('tr'));
        const headers = table.querySelectorAll('th[data-filter="true"]');
        let activeFilters = {};

        headers.forEach((th) => {
            let actualColIndex = Array.from(th.parentNode.children).indexOf(th);
            let uniqueValues = new Set();

            rows.forEach(row => {
                const cell = row.cells[actualColIndex];
                if (!cell) return;
                const inputElement = cell.querySelector('input[type="text"], select');
                let text = inputElement ? inputElement.value.trim() : cell.textContent.trim();
                text = text.replace(/[\n\r]+|[\s]{2,}/g, ' ').trim();
                if (text !== "") uniqueValues.add(text);
            });

            if (uniqueValues.size === 0) return;

            th.innerHTML += `
            <i class="fas fa-filter filter-icon" id="icon-col-${actualColIndex}"></i>
            <div class="filter-menu" id="menu-col-${actualColIndex}">
                <div class="filter-options-container"></div>
                <div class="filter-actions">
                    <button class="filter-btn clear-btn">Clear</button>
                    <button class="filter-btn apply-btn">Apply</button>
                </div>
            </div>
        `;

            const icon = th.querySelector('.filter-icon');
            const menu = th.querySelector('.filter-menu');
            const optionsContainer = th.querySelector('.filter-options-container');
            const applyBtn = th.querySelector('.apply-btn');
            const clearBtn = th.querySelector('.clear-btn');

            Array.from(uniqueValues).sort().forEach(val => {
                optionsContainer.innerHTML += `
                <label class="filter-option">
                    <input type="checkbox" value="${val.replace(/"/g, '&quot;')}">
                    ${val}
                </label>
            `;
            });

            icon.addEventListener('click', function(e) {
                e.stopPropagation();
                document.querySelectorAll('.filter-menu.show').forEach(m => {
                    if (m !== menu) m.classList.remove('show');
                });
                menu.classList.toggle('show');
            });

            menu.addEventListener('click', function(e) {
                e.stopPropagation();
            });

            applyBtn.addEventListener('click', function() {
                const checkedBoxes = Array.from(optionsContainer.querySelectorAll('input:checked')).map(cb => cb.value);
                if (checkedBoxes.length > 0) {
                    activeFilters[actualColIndex] = checkedBoxes;
                    icon.classList.add('active');
                } else {
                    delete activeFilters[actualColIndex];
                    icon.classList.remove('active');
                }
                applyAllFilters();
                menu.classList.remove('show');
            });

            clearBtn.addEventListener('click', function() {
                optionsContainer.querySelectorAll('input:checked').forEach(cb => cb.checked = false);
                delete activeFilters[actualColIndex];
                icon.classList.remove('active');
                applyAllFilters();
                menu.classList.remove('show');
            });
        });

        function applyAllFilters() {
            rows.forEach(row => {
                let rowMatchesAll = true;
                for (const colIndex in activeFilters) {
                    const allowedValues = activeFilters[colIndex];
                    const cell = row.cells[colIndex];
                    if (cell) {
                        const inputElement = cell.querySelector('input[type="text"], select');
                        let cellText = inputElement ? inputElement.value.trim() : cell.textContent.trim();
                        cellText = cellText.replace(/[\n\r]+|[\s]{2,}/g, ' ').trim();
                        if (!allowedValues.includes(cellText)) {
                            rowMatchesAll = false;
                            break;
                        }
                    }
                }
                row.style.display = rowMatchesAll ? '' : 'none';
            });
        }

        document.addEventListener('click', function(e) {
            if (!e.target.closest('.filter-menu') && !e.target.closest('.filter-icon')) {
                document.querySelectorAll('.filter-menu.show').forEach(m => m.classList.remove('show'));
            }
        });
    });
</script>

<?php include 'includes/footer.php'; ?>