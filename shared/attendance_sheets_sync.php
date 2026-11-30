<?php

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/attendance.php';

function sync_attendance_to_google_sheet(
    mysqli $conn,
    string $mode = 'daily',
    ?string $referenceDate = null
): array {
    if (!in_array($mode, ['daily', 'weekly'], true)) {
        throw new InvalidArgumentException('Attendance sync mode must be daily or weekly.');
    }
    ensure_attendance_schema($conn);
    if (!$conn->query(
        "CREATE TABLE IF NOT EXISTS break_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            start_time DATETIME NOT NULL,
            end_time DATETIME NULL,
            duration_seconds INT UNSIGNED NULL,
            reason TEXT NULL,
            INDEX idx_break_logs_user_start (user_id, start_time),
            INDEX idx_break_logs_open (user_id, end_time)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    )) {
        throw new RuntimeException('Unable to initialize break logs for attendance sync: ' . $conn->error);
    }

    $referenceDate = $referenceDate
        ?? (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $referenceDate);
    if (!$date || $date->format('Y-m-d') !== $referenceDate) {
        throw new InvalidArgumentException('Attendance sync date must be a valid YYYY-MM-DD date.');
    }

    $env = workspace_load_env();
    $webhookUrl = trim((string)($env['GOOGLE_SHEETS_WEBHOOK_URL'] ?? ''));
    if ($webhookUrl === '') {
        throw new RuntimeException('GOOGLE_SHEETS_WEBHOOK_URL is not configured.');
    }
    if (!filter_var($webhookUrl, FILTER_VALIDATE_URL) || !in_array(
        strtolower((string)parse_url($webhookUrl, PHP_URL_SCHEME)),
        ['https'],
        true
    )) {
        throw new RuntimeException('GOOGLE_SHEETS_WEBHOOK_URL must be a valid HTTPS URL.');
    }

    $startDate = $mode === 'weekly' ? $date->modify('-6 days') : $date;
    $startValue = $startDate->format('Y-m-d');
    $endValue = $date->format('Y-m-d');
    $dateRange = ['start' => $startValue, 'end' => $endValue];
    $activeSessionsStmt = $conn->prepare(
        'SELECT DISTINCT user_id
         FROM daily_attendance
         WHERE actual_logout_time IS NULL AND work_date BETWEEN ? AND ?'
    );
    if (!$activeSessionsStmt) {
        throw new RuntimeException('Unable to prepare active attendance refresh: ' . $conn->error);
    }
    $activeSessionsStmt->bind_param('ss', $startValue, $endValue);
    if (!$activeSessionsStmt->execute()) {
        $error = $activeSessionsStmt->error;
        $activeSessionsStmt->close();
        throw new RuntimeException('Unable to load active attendance sessions: ' . $error);
    }
    $activeSessionsResult = $activeSessionsStmt->get_result();
    $activeUserIds = [];
    while ($activeSession = $activeSessionsResult->fetch_assoc()) {
        $activeUserIds[] = (int)$activeSession['user_id'];
    }
    $activeSessionsStmt->close();
    foreach ($activeUserIds as $activeUserId) {
        refresh_daily_attendance($conn, $activeUserId);
    }

    $attendanceStmt = $conn->prepare(
        'SELECT da.id, da.user_id, da.work_date, da.login_time, da.required_logout_time,
                da.actual_logout_time, da.break_minutes, da.overtime_minutes,
                da.base_shift_start, u.username, u.role, u.team
         FROM daily_attendance da
         INNER JOIN users u ON u.id = da.user_id
         WHERE da.work_date BETWEEN ? AND ?
         ORDER BY da.work_date DESC, da.login_time DESC'
    );
    if (!$attendanceStmt) {
        throw new RuntimeException('Unable to prepare attendance sheet export: ' . $conn->error);
    }
    $attendanceStmt->bind_param('ss', $startValue, $endValue);
    if (!$attendanceStmt->execute()) {
        $error = $attendanceStmt->error;
        $attendanceStmt->close();
        throw new RuntimeException('Unable to load attendance sheet export: ' . $error);
    }
    $attendanceResult = $attendanceStmt->get_result();
    $rows = [];
    $attendanceById = [];
    while ($row = $attendanceResult->fetch_assoc()) {
        $attendanceId = (int)$row['id'];
        $rows[$attendanceId] = [
            'work_date' => (string)$row['work_date'],
            'username' => (string)$row['username'],
            'role' => (string)$row['role'],
            'team' => (string)($row['team'] ?? ''),
            'login_time' => (string)$row['login_time'],
            'required_logout_time' => (string)$row['required_logout_time'],
            'actual_logout_time' => $row['actual_logout_time'],
            'break_minutes' => (int)$row['break_minutes'],
            'overtime_minutes' => (int)$row['overtime_minutes'],
            'break_details' => [],
        ];
        $attendanceById[$attendanceId] = [
            'user_id' => (int)$row['user_id'],
            'base_shift_start' => (string)$row['base_shift_start'],
            'actual_logout_time' => $row['actual_logout_time'],
        ];
    }
    $attendanceStmt->close();

    if ($attendanceById) {
        $breakStmt = $conn->prepare(
            'SELECT da.id AS attendance_id, bl.start_time, bl.end_time, bl.reason,
                    GREATEST(0, TIMESTAMPDIFF(
                        SECOND,
                        bl.start_time,
                        LEAST(COALESCE(bl.end_time, NOW()), COALESCE(da.actual_logout_time, NOW()))
                    )) AS duration_seconds
             FROM daily_attendance da
             INNER JOIN break_logs bl
                ON bl.user_id = da.user_id
               AND bl.start_time >= da.base_shift_start
               AND bl.start_time < COALESCE(da.actual_logout_time, NOW())
             WHERE da.work_date BETWEEN ? AND ?
             ORDER BY da.id, bl.start_time'
        );
        if (!$breakStmt) {
            throw new RuntimeException('Unable to prepare attendance break details: ' . $conn->error);
        }
        $breakStmt->bind_param('ss', $startValue, $endValue);
        if (!$breakStmt->execute()) {
            $error = $breakStmt->error;
            $breakStmt->close();
            throw new RuntimeException('Unable to load attendance break details: ' . $error);
        }
        $breakResult = $breakStmt->get_result();
        $breakSecondsByAttendance = [];
        while ($break = $breakResult->fetch_assoc()) {
            $attendanceId = (int)$break['attendance_id'];
            if (!isset($rows[$attendanceId])) {
                continue;
            }
            $durationSeconds = (int)$break['duration_seconds'];
            $breakSecondsByAttendance[$attendanceId] = ($breakSecondsByAttendance[$attendanceId] ?? 0) + $durationSeconds;
            $rows[$attendanceId]['break_details'][] = [
                'start_time' => (string)$break['start_time'],
                'end_time' => $break['end_time'],
                'duration_seconds' => $durationSeconds,
                'reason' => (string)($break['reason'] ?? ''),
            ];
        }
        $breakStmt->close();

        foreach ($breakSecondsByAttendance as $attendanceId => $seconds) {
            $rows[$attendanceId]['break_minutes'] = (int)floor($seconds / 60);
        }
    }

    $payload = [
        'mode' => $mode,
        'date_range' => $dateRange,
        'rows' => array_values($rows),
    ];
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The cURL extension is required for Google Sheets sync.');
    }
    $curl = curl_init($webhookUrl);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize Google Sheets sync request.');
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($curl);
    $curlError = curl_error($curl);
    $httpStatus = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($response === false) {
        throw new RuntimeException('Google Sheets sync request failed: ' . $curlError);
    }
    if ($httpStatus < 200 || $httpStatus >= 300) {
        throw new RuntimeException('Google Sheets sync returned HTTP ' . $httpStatus . '.');
    }

    return [
        'status' => 'success',
        'mode' => $mode,
        'date_range' => $dateRange,
        'row_count' => count($payload['rows']),
        'response' => $response,
    ];
}
