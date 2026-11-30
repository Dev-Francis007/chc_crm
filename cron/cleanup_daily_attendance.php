<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';

if (!$conn->query('DELETE FROM daily_attendance WHERE work_date < DATE_SUB(CURDATE(), INTERVAL 30 DAY)')) {
    error_log('[Attendance retention] Cleanup failed: ' . $conn->error);
    exit(1);
}

echo 'Deleted ' . $conn->affected_rows . " expired attendance record(s).\n";
