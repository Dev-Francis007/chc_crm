<?php
require_once '../config/db.php';
require_once '../config/security.php';
protect('Verifier');
include 'includes/header.php'; ?>

<style>
    #toast-container {
        position: fixed;
        bottom: 20px;
        right: 20px;
        z-index: 9999;
        display: flex;
        flex-direction: column;
        gap: 10px;
    }

    .toast-alert {
        background: white;
        border-left: 4px solid #ef4444;
        box-shadow: 0 10px 15px rgba(0, 0, 0, 0.1);
        border-radius: 8px;
        padding: 15px;
        width: 320px;
        display: flex;
        gap: 12px;
        align-items: flex-start;
        transform: translateX(120%);
        transition: transform 0.3s ease-out;
    }

    .toast-alert.cb-alert {
        border-left-color: #f59e0b;
    }

    .toast-alert.show {
        transform: translateX(0);
    }

    .waiting-badge {
        display: inline-block;
        background: #fee2e2;
        color: #991b1b;
        font-size: 10px;
        padding: 2px 6px;
        border-radius: 4px;
        font-weight: bold;
        margin-left: 5px;
        animation: pulse 2s infinite;
    }

    @keyframes pulse {
        0% {
            opacity: 1;
        }

        50% {
            opacity: 0.5;
        }

        100% {
            opacity: 1;
        }
    }
</style>

<div style="max-width: 1200px; margin: 40px auto; padding: 0 20px;">
    <div class="card" style="padding: 30px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h2 style="margin: 0; color: var(--primary-navy); font-size: 28px;">Verification Queue</h2>
        </div>
        <br>
        <div style="margin-bottom: 20px; display: flex; align-items: center; background: white; border-radius: 24px; border: 1px solid #dfe1e5; padding: 10px 16px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); transition: box-shadow 0.3s ease;">
            <svg style="width: 18px; height: 18px; color: #9aa0a6; margin-right: 10px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
            </svg>
            <input type="text" id="search-input" placeholder="Search entire database..." style="width: 100%; border: none; outline: none; font-size: 16px; font-family: inherit; background: transparent; color: #202124;">
        </div>

        <?php if (isset($_GET['success'])): ?>
            <div style="background: #D1FAE5; color: #065F46; padding: 15px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #A7F3D0; font-weight: 500;">Action successful.</div>
        <?php endif; ?>

        <div id="leadTableContainer" style="overflow-x:auto; overflow-y:auto; max-height: calc(100vh - 200px);">
            <table class="table" id="verifier-leads-table">
                <thead>
                    <tr>
                        <th data-filter="true">Name</th>
                        <th data-filter="true">Vertical</th>
                        <th data-filter="true">Phone Number</th>
                        <th data-filter="true">Sent Time</th>
                        <th data-filter="true">Status</th>
                        <th>Action Button</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td colspan="6" style="text-align:center; padding: 20px; color: #666; font-size: 14px;">Loading leads...</td>
                    </tr>
                </tbody>
            </table>
        </div>

    </div>
</div>

<div id="toast-container"></div>

<script>
    document.addEventListener("DOMContentLoaded", function() {
        const searchInput = document.getElementById('search-input');
        const tbody = document.querySelector('#verifier-leads-table tbody');
        const colCount = document.querySelector('thead tr').children.length;
        let searchTimeout;
        let currentOffset = 0;
        let isLoadingMore = false;
        let hasMore = true;
        const nextVerificationNotification = new Map();
        const overdueNotificationRequests = new Set();
        const myCurrentUserId = <?php echo json_encode($_SESSION['user_id'] ?? 0); ?>;

        function escapeHtml(str) {
            return String(str || '').replace(/[&<>"'`]/g, s => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
                '`': '&#96;'
            })[s]);
        }

        function formatTime(value) {
            if (!value) return 'Unknown';
            const date = new Date(value);
            if (isNaN(date.getTime())) return 'Unknown';
            return date.toLocaleTimeString([], {
                hour: '2-digit',
                minute: '2-digit',
                hour12: true
            });
        }

        function buildLeadRow(lead) {
            const customerName = escapeHtml(lead.customer_name ? lead.customer_name : `${lead.first_name || ''} ${lead.last_name || ''}`).trim();
            const vertical = escapeHtml(lead.vertical || '');
            const phone = escapeHtml(lead.phone || '');
            const status = escapeHtml(lead.status || '');
            const sentTime = formatTime(lead.updated_at);
            const elapsedSeconds = lead.updated_at ? Math.max(0, Math.floor((Date.now() - new Date(lead.updated_at).getTime()) / 1000)) : 0;
            const isStrictlyPending = lead.status === 'Pending Verification';
            const isProcessing = lead.status === 'Processing the Information';
            const isPendingPost = lead.status === 'Pending/ID Uploaded';
            const isCallback = ['Pending Verification (CB)', 'CB'].includes(lead.status);
            const isVm = lead.status === 'VM';
            const isOnCall = lead.status === 'On Call';
            const isCbPending = isCallback && lead.reminder_time;

            const statusBadge = (status.includes('Locked')) ?
                '<span class="badge" style="background:#f8d7da; color:#721c24;">In Progress (Locked)</span>' :
                isProcessing ?
                '<span class="badge" style="background:#e9d5ff; color:#6b21a8;">Waiting for Approval</span>' :
                isPendingPost ?
                '<span class="badge" style="background:#dcfce7; color:#166534;">Ready to Post</span>' :
                isStrictlyPending ?
                '<span class="badge badge-pending">Ready for Verification</span>' :
                isCallback ?
                '<span class="badge" style="background:#fef3c7; color:#92400e;">CB</span>' :
                isVm ?
                '<span class="badge" style="background:#fee2e2; color:#991b1b;">VM</span>' :
                isOnCall ?
                '<span class="badge" style="background:#dbeafe; color:#1d4ed8;">On Call</span>' :
                `<span class="badge badge-new">${status}</span>`;

            let timeExtra = '';
            if (isStrictlyPending) {
                timeExtra = '<span class="waiting-warning" style="display:none; margin-left: 8px;"><span class="waiting-badge">Overtime <span class="overtime-counter">00:00</span></span></span>';
            } else if (isCbPending) {
                const cbDate = new Date(lead.reminder_time);
                const readable = isNaN(cbDate.getTime()) ? '' : cbDate.toLocaleString([], {
                    month: 'short',
                    day: '2-digit',
                    hour: '2-digit',
                    minute: '2-digit',
                    hour12: true
                });
                timeExtra = `<br><span style="font-size: 11px; color: #f59e0b; font-weight: bold;"><i class="fas fa-calendar"></i> ${escapeHtml(readable)}</span>`;
            }

            return `
            <tr>
                <td><strong>${customerName}</strong></td>
                <td>${vertical}</td>
                <td><span class="click-to-call" data-phone="${phone}" style="cursor: pointer;" title="Double-click to call">${phone}</span></td>
                <td class="${isStrictlyPending ? 'sent-time-cell' : ''} ${isCbPending ? 'cb-time-cell' : ''}" data-lead-id="${lead.id}" data-elapsed="${elapsedSeconds}" data-cb-time="${escapeHtml(lead.reminder_time)}" data-customer="${escapeHtml(customerName)}">
                    <span style="font-weight: bold; color: #4b5563;"><i class="fas fa-clock"></i> ${escapeHtml(sentTime)}</span>${timeExtra}
                </td>
                <td>${statusBadge}</td>
                <td style="position:relative;">
                    <a href="review_lead.php?id=${lead.id}" class="btn">Review Application</a>
                </td>
            </tr>
        `;
        }

        function setMessageRow(message) {
            tbody.innerHTML = `<tr><td colspan="${colCount}" style="text-align:center; padding: 20px; color: #666; font-size: 14px;">${escapeHtml(message)}</td></tr>`;
        }

        function loadLeads(offset = 0, search = '', append = false) {
            if (!append) {
                hasMore = true;
                currentOffset = 0;
                setMessageRow(search ? `Searching for "${search}"...` : 'Loading leads...');
            }

            const url = `../api/v1/get_verifier_queue.php?offset=${offset}&search=${encodeURIComponent(search)}`;
            return fetch(url, {
                    credentials: 'same-origin'
                })
                .then(response => response.json())
                .then(data => {
                    if (data.status !== 'success') {
                        setMessageRow('Unable to load leads.');
                        hasMore = false;
                        return;
                    }
                    const rows = data.rows || [];
                    if (!append) {
                        if (rows.length === 0) {
                            setMessageRow(search ? `No matching leads found for "${search}".` : 'No pending leads found.');
                            currentOffset = 0;
                            hasMore = false;
                            return;
                        }
                        tbody.innerHTML = rows.map(buildLeadRow).join('');
                        currentOffset = rows.length;
                        hasMore = rows.length >= 20;
                        return;
                    }
                    if (rows.length === 0) {
                        hasMore = false;
                        return;
                    }
                    tbody.insertAdjacentHTML('beforeend', rows.map(buildLeadRow).join(''));
                    currentOffset += rows.length;
                    if (rows.length < 20) {
                        hasMore = false;
                    }
                })
                .catch(() => {
                    if (!append) {
                        setMessageRow('Unable to load leads due to a network error.');
                    }
                    isLoadingMore = false;
                });
        }

        function triggerToast(clientName, leadId, isCb = false) {
            const container = document.getElementById('toast-container');
            const toast = document.createElement('div');
            toast.className = isCb ? 'toast-alert cb-alert' : 'toast-alert';

            const title = isCb ? 'Callback Due!' : 'Verification Waiting!';
            const msg = isCb ? `Scheduled callback for <strong style="color:#111827;">${clientName}</strong> (#${leadId}) is now due.` : `Client <strong style="color:#111827;">${clientName}</strong> (#${leadId}) has been waiting for over 5 minutes.`;
            const iconColor = isCb ? '#f59e0b' : '#ef4444';

            toast.innerHTML = `
            <div style="padding-top:2px; color: ${iconColor};"><i class="fas fa-exclamation-circle fa-lg fa-beat"></i></div>
            <div style="flex:1;"><h4 style="margin:0; font-size:14px; font-weight:bold; color:#991b1b;">${title}</h4><p style="margin:4px 0 0; font-size:12px; color:#4b5563;">${msg}</p></div>
            <button onclick="this.parentElement.remove()" style="background:none; border:none; cursor:pointer; color:#9ca3af; font-size:16px;">&times;</button>
        `;

            container.appendChild(toast);
            setTimeout(() => toast.classList.add('show'), 100);
            setTimeout(() => {
                toast.classList.remove('show');
                setTimeout(() => toast.remove(), 300);
            }, 15000);
        }

        function notifyOverdueAdmins(leadId) {
            const leadKey = String(leadId);
            if (overdueNotificationRequests.has(leadKey)) return;
            overdueNotificationRequests.add(leadKey);

            const data = new FormData();
            data.append('lead_id', leadId);
            fetch('../api/v1/notify_overdue.php', {
                    method: 'POST',
                    body: data,
                    credentials: 'same-origin'
                })
                .then(response => response.json())
                .then(result => {
                    if (result.status === 'throttled' || result.status === 'error') {
                        overdueNotificationRequests.delete(leadKey);
                    }
                })
                .catch(() => overdueNotificationRequests.delete(leadKey));
        }

        function updateVerificationTimers() {
            document.querySelectorAll('.sent-time-cell').forEach(cell => {
                let elapsed = parseInt(cell.getAttribute('data-elapsed'), 10) || 0;
                const leadId = cell.getAttribute('data-lead-id');
                const customerName = cell.getAttribute('data-customer');

                elapsed += 1;
                cell.setAttribute('data-elapsed', elapsed);

                if (elapsed >= 300) {
                    const warningBadge = cell.querySelector('.waiting-warning');
                    if (warningBadge) warningBadge.style.display = 'inline-block';
                    const overtimeCounter = cell.querySelector('.overtime-counter');
                    if (overtimeCounter) {
                        const overtimeSeconds = elapsed - 300;
                        const minutes = String(Math.floor(overtimeSeconds / 60)).padStart(2, '0');
                        const seconds = String(overtimeSeconds % 60).padStart(2, '0');
                        overtimeCounter.textContent = `${minutes}:${seconds}`;
                    }

                    const nextNotificationAt = nextVerificationNotification.get(leadId) || 300;
                    if (elapsed >= nextNotificationAt) {
                        notifyOverdueAdmins(leadId);
                        nextVerificationNotification.set(leadId, nextNotificationAt + 300);
                    }
                }
            });

            document.querySelectorAll('.cb-time-cell').forEach(cell => {
                const cbTimeStr = cell.getAttribute('data-cb-time');
                if (cbTimeStr) {
                    const cbTime = new Date(cbTimeStr).getTime();
                    const now = Date.now();
                    const leadId = cell.getAttribute('data-lead-id');
                    const customerName = cell.getAttribute('data-customer');

                    const nextNotificationAt = nextVerificationNotification.get('cb_' + leadId) || cbTime;
                    if (now >= cbTime && now >= nextNotificationAt) {
                        triggerToast(customerName, leadId, true);
                        nextVerificationNotification.set('cb_' + leadId, nextNotificationAt + 120000);
                    }
                }
            });
        }

        setInterval(updateVerificationTimers, 1000);

        setInterval(() => {
            fetch('../shared/realtime_check.php', {
                    credentials: 'same-origin',
                    cache: 'no-store'
                })
                .then(response => response.json())
                .then(data => {
                    const pendingLeads = Number(data.currentCount || 0);
                    if (data.status === 'success' && pendingLeads > 0 && typeof window.showWorkspaceToast === 'function') {
                        window.showWorkspaceToast('You have pending leads waiting.');
                    }
                })
                .catch(() => {});
        }, 120000);

        if (searchInput) {
            searchInput.addEventListener('input', function() {
                clearTimeout(searchTimeout);
                const searchTerm = this.value.trim();

                searchTimeout = setTimeout(() => {
                    hasMore = true;
                    currentOffset = 0;
                    loadLeads(0, searchTerm, false);
                }, 500);
            });
        }

        setTimeout(() => {
            if (typeof window.tablePusher !== 'undefined') {
                const globalChannel = window.tablePusher.subscribe('global-updates');
                globalChannel.bind('lead-updated', function() {
                    if (typeof canRefresh === 'function' && canRefresh()) {
                        const searchTerm = searchInput ? searchInput.value.trim() : '';
                        loadLeads(0, searchTerm, false);
                    }
                    // Trigger Native & Popup Desktop Notification via Electron
                    if (window.electronAPI && window.electronAPI.showLeadNotification) {
                        window.electronAPI.showLeadNotification({
                            title: 'New Lead Activity',
                            body: 'A customer application has been updated and requires attention.'
                        });
                    }
                });
            }

            // --- TARGETED ROW NOTIFICATIONS ---
            if (typeof window.tablePusher !== 'undefined' && myCurrentUserId > 0) {
                const userChannel = window.tablePusher.subscribe('user-' + myCurrentUserId + '-notifications');
                userChannel.bind('new-notification', function(data) {
                    if (data.link) {
                        // Extract the lead ID from the link
                        const match = data.link.match(/id=(\d+)/);
                        if (match && match[1]) {
                            const leadId = match[1];
                            // Find this specific lead's row in the table
                            const timeCell = document.querySelector(`td[data-lead-id="${leadId}"]`);
                            if (timeCell) {
                                const actionCell = timeCell.parentElement.lastElementChild;
                                const btn = actionCell.querySelector('.btn');

                                // Inject a red dot directly onto the "Review Application" button for this specific lead
                                if (btn && !btn.querySelector('.row-unread-dot')) {
                                    btn.style.position = 'relative';
                                    btn.insertAdjacentHTML('beforeend', '<span class="row-unread-dot" style="position:absolute; top:-5px; right:-5px; width:12px; height:12px; background:#ef4444; border-radius:50%; border:2px solid #fff; box-shadow: 0 2px 4px rgba(0,0,0,0.2); animation: pulse 2s infinite;"></span>');
                                }
                            }
                        }
                    }
                });
            }
        }, 1000);

        document.getElementById('leadTableContainer').addEventListener('scroll', function() {
            if (this.scrollTop + this.clientHeight >= this.scrollHeight - 50 && !isLoadingMore && hasMore) {
                isLoadingMore = true;
                if (typeof activeInteraction === 'function') activeInteraction();
                const searchTerm = searchInput ? searchInput.value.trim() : '';
                loadLeads(currentOffset, searchTerm, true).finally(() => {
                    isLoadingMore = false;
                });
            }
        });

        loadLeads(0, '', false);
    });
</script>

<?php include 'includes/footer.php'; ?>