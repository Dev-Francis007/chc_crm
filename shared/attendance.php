<?php

function ensure_attendance_schema(mysqli $conn): void
{
    $createAttendanceTable = "CREATE TABLE IF NOT EXISTS daily_attendance (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id INT NOT NULL,
        work_date DATE NOT NULL,
        login_time DATETIME NOT NULL,
        base_shift_start DATETIME NOT NULL,
        base_shift_end DATETIME NOT NULL,
        actual_logout_time DATETIME NULL,
        required_logout_time DATETIME NOT NULL,
        overtime_minutes INT UNSIGNED NOT NULL DEFAULT 0,
        break_minutes INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        UNIQUE KEY uq_daily_attendance_user_work_date (user_id, work_date),
        KEY idx_daily_attendance_work_date (work_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$conn->query($createAttendanceTable)) {
        throw new RuntimeException('Unable to initialize daily attendance: ' . $conn->error);
    }

    $columnResult = $conn->query("SHOW COLUMNS FROM teams LIKE 'allowed_break_minutes'");
    if (!$columnResult) {
        throw new RuntimeException('Unable to check team break allowance schema: ' . $conn->error);
    }
    if ($columnResult->num_rows === 0 && !$conn->query(
        'ALTER TABLE teams ADD COLUMN allowed_break_minutes INT NOT NULL DEFAULT 60'
    )) {
        throw new RuntimeException('Unable to add team break allowance column: ' . $conn->error);
    }
}

function calculate_required_logout_time(
    DateTimeImmutable $loginTime,
    DateTimeImmutable $baseShiftStart,
    int $standardBreakMinutes,
    int $breakMinutes,
    ?DateTimeImmutable $referenceEndTime = null
): array {
    if ($standardBreakMinutes < 0 || $breakMinutes < 0) {
        throw new InvalidArgumentException('Break minutes cannot be negative.');
    }

    $baseShiftEnd = $baseShiftStart->modify('+' . (8 * 60 + $standardBreakMinutes) . ' minutes');
    $loginOffsetMinutes = (int)floor(($loginTime->getTimestamp() - $baseShiftStart->getTimestamp()) / 60);
    $lateMinutes = max(0, $loginOffsetMinutes);
    $earlyMinutes = max(0, -$loginOffsetMinutes);
    $excessBreakMinutes = max(0, $breakMinutes - $standardBreakMinutes);
    $overtimeUsedForBreak = min($earlyMinutes, $excessBreakMinutes);
    $uncoveredBreakMinutes = $excessBreakMinutes - $overtimeUsedForBreak;

    $requiredLogoutTime = $baseShiftEnd
        ->modify('+' . $lateMinutes . ' minutes')
        ->modify('+' . $uncoveredBreakMinutes . ' minutes');
    $earlyOvertimeMinutes = $earlyMinutes - $overtimeUsedForBreak;
    $lateLogoutOvertimeMinutes = 0;
    if ($referenceEndTime !== null && $referenceEndTime > $requiredLogoutTime) {
        $lateLogoutOvertimeMinutes = (int)floor(
            ($referenceEndTime->getTimestamp() - $requiredLogoutTime->getTimestamp()) / 60
        );
    }

    return [
        'base_shift_end' => $baseShiftEnd,
        'required_logout_time' => $requiredLogoutTime,
        'overtime_minutes' => $earlyOvertimeMinutes + $lateLogoutOvertimeMinutes,
    ];
}

function record_daily_attendance_login(mysqli $conn, int $userId, string $team): void
{
    ensure_attendance_schema($conn);

    $teamStmt = $conn->prepare('SELECT login_time, logout_time, allowed_break_minutes FROM teams WHERE name = ? LIMIT 1');
    if (!$teamStmt) {
        throw new RuntimeException('Unable to prepare attendance shift lookup: ' . $conn->error);
    }
    $teamStmt->bind_param('s', $team);
    if (!$teamStmt->execute()) {
        $error = $teamStmt->error;
        $teamStmt->close();
        throw new RuntimeException('Unable to load attendance shift: ' . $error);
    }
    $schedule = $teamStmt->get_result()->fetch_assoc();
    $teamStmt->close();
    if (!$schedule) {
        $schedule = [
            'login_time' => '18:00',
            'logout_time' => '03:00',
            'allowed_break_minutes' => 60,
        ];
    }

    $shiftStartTime = (string)$schedule['login_time'];
    $shiftEndTime = (string)$schedule['logout_time'];
    if (
        !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $shiftStartTime)
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $shiftEndTime)
    ) {
        throw new RuntimeException('The configured attendance shift has invalid times.');
    }

    $timezone = new DateTimeZone('Asia/Kolkata');
    $loginTime = new DateTimeImmutable('now', $timezone);
    $today = $loginTime->setTime(0, 0);
    $shiftStart = new DateTimeImmutable($today->format('Y-m-d') . ' ' . $shiftStartTime, $timezone);
    $startMinutes = ((int)substr($shiftStartTime, 0, 2) * 60) + (int)substr($shiftStartTime, 3, 2);
    $endMinutes = ((int)substr($shiftEndTime, 0, 2) * 60) + (int)substr($shiftEndTime, 3, 2);
    $nowMinutes = ((int)$loginTime->format('H') * 60) + (int)$loginTime->format('i');

    if ($startMinutes > $endMinutes && $nowMinutes <= $endMinutes) {
        $shiftStart = $shiftStart->modify('-1 day');
    }

    $standardBreakMinutes = (int)$schedule['allowed_break_minutes'];
    if ($standardBreakMinutes < 0) {
        throw new RuntimeException('The configured attendance break cannot be negative.');
    }
    $calculation = calculate_required_logout_time($loginTime, $shiftStart, $standardBreakMinutes, 0);
    $workDate = $shiftStart->format('Y-m-d');
    $loginValue = $loginTime->format('Y-m-d H:i:s');
    $shiftStartValue = $shiftStart->format('Y-m-d H:i:s');
    $shiftEndValue = $calculation['base_shift_end']->format('Y-m-d H:i:s');
    $requiredLogoutValue = $calculation['required_logout_time']->format('Y-m-d H:i:s');
    $overtimeMinutes = $calculation['overtime_minutes'];

    $insertStmt = $conn->prepare(
        'INSERT INTO daily_attendance
            (user_id, work_date, login_time, base_shift_start, base_shift_end, required_logout_time, overtime_minutes)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE actual_logout_time = NULL'
    );
    if (!$insertStmt) {
        throw new RuntimeException('Unable to prepare attendance record: ' . $conn->error);
    }
    $insertStmt->bind_param(
        'isssssi',
        $userId,
        $workDate,
        $loginValue,
        $shiftStartValue,
        $shiftEndValue,
        $requiredLogoutValue,
        $overtimeMinutes
    );
    if (!$insertStmt->execute()) {
        $error = $insertStmt->error;
        $insertStmt->close();
        throw new RuntimeException('Unable to save attendance record: ' . $error);
    }
    $insertStmt->close();
}

function refresh_daily_attendance(mysqli $conn, int $userId, ?DateTimeImmutable $logoutTime = null): void
{
    ensure_attendance_schema($conn);

    $attendanceStmt = $conn->prepare(
        'SELECT id, login_time, base_shift_start, base_shift_end
         FROM daily_attendance
         WHERE user_id = ? AND actual_logout_time IS NULL
         ORDER BY work_date DESC LIMIT 1'
    );
    if (!$attendanceStmt) {
        throw new RuntimeException('Unable to prepare attendance refresh: ' . $conn->error);
    }
    $attendanceStmt->bind_param('i', $userId);
    if (!$attendanceStmt->execute()) {
        $error = $attendanceStmt->error;
        $attendanceStmt->close();
        throw new RuntimeException('Unable to load attendance for refresh: ' . $error);
    }
    $attendance = $attendanceStmt->get_result()->fetch_assoc();
    $attendanceStmt->close();
    if (!$attendance) {
        return;
    }

    $timezone = new DateTimeZone('Asia/Kolkata');
    $cutoffTime = $logoutTime ?? new DateTimeImmutable('now', $timezone);
    $loginTime = new DateTimeImmutable((string)$attendance['login_time'], $timezone);
    $baseShiftStart = new DateTimeImmutable((string)$attendance['base_shift_start'], $timezone);
    $baseShiftEnd = new DateTimeImmutable((string)$attendance['base_shift_end'], $timezone);
    $standardBreakMinutes = max(
        0,
        (int)(($baseShiftEnd->getTimestamp() - $baseShiftStart->getTimestamp()) / 60) - (8 * 60)
    );

    $breakSeconds = 0;
    $breakTable = $conn->query("SHOW TABLES LIKE 'break_logs'");
    if ($breakTable && $breakTable->num_rows > 0) {
        $breakStmt = $conn->prepare(
            'SELECT COALESCE(SUM(GREATEST(0, TIMESTAMPDIFF(SECOND, start_time, LEAST(COALESCE(end_time, ?), ?)))), 0) AS break_seconds
             FROM break_logs
             WHERE user_id = ? AND start_time >= ? AND start_time < ?'
        );
        if (!$breakStmt) {
            throw new RuntimeException('Unable to prepare break duration lookup: ' . $conn->error);
        }
        $cutoffValue = $cutoffTime->format('Y-m-d H:i:s');
        $loginValue = $loginTime->format('Y-m-d H:i:s');
        $breakStmt->bind_param('ssiss', $cutoffValue, $cutoffValue, $userId, $loginValue, $cutoffValue);
        if (!$breakStmt->execute()) {
            $error = $breakStmt->error;
            $breakStmt->close();
            throw new RuntimeException('Unable to calculate attendance breaks: ' . $error);
        }
        $breakSeconds = (int)($breakStmt->get_result()->fetch_assoc()['break_seconds'] ?? 0);
        $breakStmt->close();
    } elseif (!$breakTable) {
        throw new RuntimeException('Unable to check for break logs: ' . $conn->error);
    }

    $breakMinutes = (int)floor($breakSeconds / 60);
    $calculation = calculate_required_logout_time(
        $loginTime,
        $baseShiftStart,
        $standardBreakMinutes,
        $breakMinutes,
        $cutoffTime
    );
    $requiredLogoutValue = $calculation['required_logout_time']->format('Y-m-d H:i:s');
    $actualLogoutValue = $logoutTime ? $cutoffTime->format('Y-m-d H:i:s') : null;
    $attendanceId = (int)$attendance['id'];
    $overtimeMinutes = $calculation['overtime_minutes'];
    $updateStmt = $conn->prepare(
        'UPDATE daily_attendance
         SET required_logout_time = ?, overtime_minutes = ?, break_minutes = ?,
             actual_logout_time = COALESCE(?, actual_logout_time)
         WHERE id = ?'
    );
    if (!$updateStmt) {
        throw new RuntimeException('Unable to prepare attendance update: ' . $conn->error);
    }
    $updateStmt->bind_param(
        'siisi',
        $requiredLogoutValue,
        $overtimeMinutes,
        $breakMinutes,
        $actualLogoutValue,
        $attendanceId
    );
    if (!$updateStmt->execute()) {
        $error = $updateStmt->error;
        $updateStmt->close();
        throw new RuntimeException('Unable to update attendance: ' . $error);
    }
    $updateStmt->close();
}
