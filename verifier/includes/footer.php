<div style="text-align: center; margin-top: 50px; padding-top: 20px; border-top: 1px solid #E0E0E0; color: #888; font-size: 13px;">
    &copy; <?php echo date("Y"); ?> Consumer Healthcare Compliance Workspace. All rights reserved.
</div>
</div>

<script>
    // ==========================================
    // 1. INTERACTION TRACKER (Pauses Auto-Refresh)
    // ==========================================
    let isInteracting = false;
    let interactionTimeout;

    function activeInteraction() {
        isInteracting = true;
        clearTimeout(interactionTimeout);
        interactionTimeout = setTimeout(() => {
            isInteracting = false;
        }, 3000);
    }

    document.addEventListener('input', activeInteraction);
    document.addEventListener('focusin', activeInteraction);
    window.addEventListener('scroll', activeInteraction, true);

    function canRefresh() {
        const hasOpenModals = document.querySelector('.modal-overlay.show') ||
            (document.getElementById('detailsModal') && document.getElementById('detailsModal').style.display === 'flex') ||
            document.querySelector('.filter-menu.show') ||
            document.querySelector('.action-dropdown.show');

        const hasSearchTerm = document.getElementById('search-input') && document.getElementById('search-input').value.trim() !== '';
        return !isInteracting && !hasOpenModals && !hasSearchTerm;
    }
</script>

<?php
// Global Tracking
if (file_exists($_SERVER['DOCUMENT_ROOT'] . '../../shared/global_tracking.php')) {
    include $_SERVER['DOCUMENT_ROOT'] . '../../shared/global_tracking.php';
}

?>
<script>
    document.addEventListener('DOMContentLoaded', function() {
        document.addEventListener('dblclick', function(e) {
            const phoneElement = e.target.closest('.click-to-call');
            if (phoneElement) {
                const phoneNumber = phoneElement.getAttribute('data-phone');
                if (phoneNumber) {
                    window.location.href = 'tel:' + phoneNumber.replace(/[^\d+]/g, '');
                }
            }
        });
    });
</script>
</body>

</html>