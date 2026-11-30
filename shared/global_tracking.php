<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (isset($_SESSION['user_id']) && isset($_SESSION['role'])):
    $shift_out_of_hours = false;
    if (($_SESSION['role'] ?? '') !== 'Admin') {
        $shift_user_id = (int)$_SESSION['user_id'];
        $shift_user_stmt = $conn->prepare('SELECT team FROM users WHERE id = ? LIMIT 1');
        if ($shift_user_stmt) {
            $shift_user_stmt->bind_param('i', $shift_user_id);
            $shift_user_stmt->execute();
            $shift_user = $shift_user_stmt->get_result()->fetch_assoc();
            $shift_user_stmt->close();
            $shift_out_of_hours = !$shift_user || !is_on_shift($shift_user['team'] ?? '');
        } else {
            $shift_out_of_hours = true;
        }
    }
?>
    <?php if ($shift_out_of_hours): ?>
        <div role="status" aria-live="polite" style="position: fixed; right: 16px; bottom: 16px; z-index: 999998; padding: 9px 13px; border: 1px solid #fecaca; border-radius: 6px; background: #991b1b; color: #fff; font: 700 12px/1.4 system-ui, sans-serif; box-shadow: 0 4px 14px rgba(127, 29, 29, .25); pointer-events: none;">
            Out of Hours
        </div>
    <?php endif; ?>
    <style>
        #workspace-toast-container {
            position: fixed;
            right: 20px;
            bottom: 20px;
            z-index: 1000001;
            display: flex;
            flex-direction: column;
            gap: 10px;
            width: min(360px, calc(100vw - 40px));
            pointer-events: none;
        }

        .workspace-toast {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 14px 15px;
            border: 1px solid #dbe3ed;
            border-left: 4px solid #14b8a6;
            border-radius: 8px;
            background: #fff;
            color: #1e293b;
            box-shadow: 0 12px 32px rgba(15, 23, 42, .2);
            font: 14px/1.45 system-ui, sans-serif;
            opacity: 0;
            transform: translateX(calc(100% + 24px));
            transition: opacity .22s ease, transform .22s ease;
            pointer-events: auto;
        }

        .workspace-toast.visible {
            opacity: 1;
            transform: translateX(0);
        }

        .workspace-toast p {
            flex: 1;
            margin: 0;
            overflow-wrap: anywhere;
        }

        .workspace-toast a {
            color: #0f766e;
            font-weight: 700;
            white-space: nowrap;
        }

        .workspace-toast button {
            border: 0;
            padding: 0 2px;
            background: transparent;
            color: #64748b;
            font-size: 20px;
            line-height: 1;
            cursor: pointer;
        }

        @media (prefers-reduced-motion: reduce) {
            .workspace-toast {
                transition: none;
            }
        }
    </style>
    <div id="workspace-toast-container" aria-live="polite" aria-atomic="false"></div>
    <script src="https://js.pusher.com/8.0/pusher.min.js"></script>
    <script>
        (function() {
            const electronAPI = window.electronAPI;
            const toastContainer = document.getElementById('workspace-toast-container');
            const workspaceBasePath = <?php echo json_encode(defined('BASE_PATH') ? BASE_PATH : '/workspace/'); ?>;
            let lastIdleResetAt = 0;

            window.showWorkspaceToast = function(message, link) {
                if (!toastContainer) return;
                const toast = document.createElement('div');
                toast.className = 'workspace-toast';

                const text = document.createElement('p');
                text.textContent = String(message || 'You have a new notification.');
                toast.appendChild(text);

                if (link) {
                    try {
                        const target = new URL(String(link).replace(/^\/+/, ''), window.location.origin + workspaceBasePath);
                        if (target.origin === window.location.origin) {
                            const anchor = document.createElement('a');
                            anchor.href = target.href;
                            anchor.textContent = 'Open';
                            toast.appendChild(anchor);
                        }
                    } catch (error) {}
                }

                const closeButton = document.createElement('button');
                closeButton.type = 'button';
                closeButton.setAttribute('aria-label', 'Dismiss notification');
                closeButton.textContent = '\u00d7';
                closeButton.addEventListener('click', () => toast.remove());
                toast.appendChild(closeButton);
                toastContainer.appendChild(toast);
                requestAnimationFrame(() => toast.classList.add('visible'));
                window.setTimeout(() => {
                    toast.classList.remove('visible');
                    window.setTimeout(() => toast.remove(), 250);
                }, 7000);
            };

            function resetElectronIdle() {
                if (!electronAPI || typeof electronAPI.resetSystemIdle !== 'function') return;
                const now = Date.now();
                if (now - lastIdleResetAt < 750) return;
                lastIdleResetAt = now;
                electronAPI.resetSystemIdle();
            }

            if (electronAPI && typeof electronAPI.onSystemIdle === 'function') {
                electronAPI.onSystemIdle(function() {
                    window.dispatchEvent(new CustomEvent('electron-system-idle'));
                });
            }

            let lastHeartbeat = 0;

            function sendEventBasedHeartbeat() {
                const now = Date.now();
                if (now - lastHeartbeat > 180000) {
                    lastHeartbeat = now;
                    fetch('../shared/heartbeat.php', {
                        method: 'POST'
                    }).catch(() => {});
                }
            }

            function onRendererActivity() {
                resetElectronIdle();
                sendEventBasedHeartbeat();
                window.dispatchEvent(new CustomEvent('electron-system-active'));
            }

            sendEventBasedHeartbeat();

            ['pointerdown', 'keydown', 'mousemove', 'touchstart'].forEach(function(eventName) {
                document.addEventListener(eventName, onRendererActivity, {
                    passive: true
                });
            });

            // ==========================================
            // 1. UNIVERSAL TABLE SYNC (Pusher Account B)
            // ==========================================
            window.tablePusher = window.tablePusher || new Pusher('<?php echo htmlspecialchars(defined('WORKSPACE_PUSHER_TABLE_KEY') ? WORKSPACE_PUSHER_TABLE_KEY : WORKSPACE_PUSHER_KEY, ENT_QUOTES, "UTF-8"); ?>', {
                cluster: '<?php echo htmlspecialchars(defined('WORKSPACE_PUSHER_TABLE_CLUSTER') ? WORKSPACE_PUSHER_TABLE_CLUSTER : WORKSPACE_PUSHER_CLUSTER, ENT_QUOTES, "UTF-8"); ?>',
                forceTLS: true
            });

            const globalChannel = window.tablePusher.subscribe('global-updates');

            globalChannel.bind('lead-updated', function(data) {
                // Find any active DataTables on the screen and reload them silently
                if (typeof $ !== 'undefined' && $.fn.dataTable) {
                    var tables = $.fn.dataTable.tables(true);
                    if (tables.length > 0) {
                        $(tables).DataTable().ajax.reload(null, false);
                    }
                }

                // Fallback dashboard refreshers
                if (typeof window.loadAdminLeads === 'function') window.loadAdminLeads();
                if (typeof window.fetchDashboardStats === 'function') window.fetchDashboardStats();
                if (typeof window.loadToPostLeads === 'function') window.loadToPostLeads();
            });

            globalChannel.bind('cache-invalidate', function(payload) {
                if (!payload || !payload.section) {
                    return;
                }

                if (payload.section === 'scripts' || payload.section === 'all') {
                    localStorage.removeItem('floating-script:agent');
                    localStorage.removeItem('floating-script:closer');
                    if (typeof window.invalidateFloatingScriptCache === 'function') {
                        window.invalidateFloatingScriptCache();
                    }
                }

                if (payload.section === 'criteria' || payload.section === 'all') {
                    var clientId = new URLSearchParams(window.location.search).get('client_id') || 'all';
                    localStorage.removeItem('client-criteria:' + clientId);
                    if (typeof window.invalidateClientCriteriaCache === 'function') {
                        window.invalidateClientCriteriaCache();
                    }
                }
            });

            // ==========================================
            // 2. PRESENCE HEARTBEAT
            // ==========================================
            const HEARTBEAT_INTERVAL_MS = 180000;

            const myUserId = <?php echo json_encode($_SESSION['user_id']); ?>;

            function handleUserNotification(data) {
                let payload = data;
                if (typeof data === 'string') {
                    try {
                        payload = JSON.parse(data);
                    } catch (e) {
                        payload = {
                            message: data
                        };
                    }
                }

                if (!payload || typeof payload !== 'object') {
                    payload = {
                        message: String(payload || '')
                    };
                }

                if (payload && payload.user_id !== undefined && String(payload.user_id) !== String(myUserId)) {
                    return;
                }

                const message = payload.message || 'You have a new notification.';
                const link = payload.link || null;

                window.showWorkspaceToast(message, link);

                if (window.electronAPI && typeof window.electronAPI.showLeadNotification === 'function') {
                    window.electronAPI.showLeadNotification({
                        title: payload.title || 'CRM Notification',
                        body: message,
                        link: link
                    });
                }

                ['admin-unread-badge', 'client-unread-badge', 'verifier-unread-badge', 'notification-badge', 'client-chat-badge'].forEach(id => {
                    const badge = document.getElementById(id);
                    if (badge) {
                        const current = parseInt(badge.innerText, 10);
                        badge.innerText = Number.isNaN(current) ? 1 : current + 1;
                        badge.style.display = 'block';
                    }
                });
            }

            const userNotificationsChannel = window.tablePusher.subscribe('user-' + myUserId + '-notifications');

            userNotificationsChannel.bind('new-notification', handleUserNotification);

            window.tablePusher.connection.bind('connected', function() {
                // Ensure the user notification channel stays subscribed after reconnects
                window.tablePusher.subscribe('user-' + myUserId + '-notifications');
            });

            setInterval(function() {
                if (!window.tablePusher || window.tablePusher.connection.state !== 'connected') {
                    fetch('../shared/realtime_check.php', {
                            method: 'GET'
                        })
                        .then(response => response.json())
                        .then(data => {
                            if (data && data.status === 'success') {
                                if (data.notification) {
                                    handleUserNotification(data.notification);
                                }
                            }
                        }).catch(() => {});
                }
            }, HEARTBEAT_INTERVAL_MS);


            setInterval(() => {
                if (typeof require !== 'undefined') {
                    fetch('../shared/api_check_callbacks.php')
                        .then(r => r.json())
                        .then(lead => {
                            if (lead && lead.id) {
                                const {
                                    ipcRenderer
                                } = require('electron');
                                ipcRenderer.send('trigger-cb-popup', lead);
                            }
                        }).catch(() => {});
                }
            }, 60000); // Checks every 1 minute

        })();
    </script>
<?php endif; ?>