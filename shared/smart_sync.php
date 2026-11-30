<?php
function workspace_normalize_sync_phone(string $phone): string
{
    $clean_phone = preg_replace('/[^\d+]/', '', $phone) ?? '';
    if ($clean_phone !== '' && strpos($clean_phone, '+1') !== 0) {
        $clean_phone = '+1' . ltrim($clean_phone, '1+');
    }
    return $clean_phone;
}

function workspace_prepare_lead_sync_changes(mysqli $conn, int $lead_id, array $input): array
{
    $allowed_fields = [
        'customer_name',
        'first_name',
        'last_name',
        'phone',
        'email',
        'address',
        'city',
        'state',
        'zip_code',
        'vertical',
        'quick_update',
        'application_text',
        'questions',
        'verifier_id',
        'verifier_name'
    ];
    $encrypted_fields = [
        'customer_name',
        'first_name',
        'last_name',
        'phone',
        'email',
        'address',
        'city',
        'state',
        'zip_code',
        'application_text',
        'questions',
        'verifier_id',
        'verifier_name'
    ];
    $fields = array_values(array_intersect(array_keys($input), $allowed_fields));
    if (!$fields) return [];

    $select_fields = implode(', ', array_map(static fn($field) => '`' . $field . '`', $fields));
    $stmt = $conn->prepare('SELECT ' . $select_fields . ' FROM leads WHERE id = ? LIMIT 1');
    if (!$stmt) return [];
    $stmt->bind_param('i', $lead_id);
    if (!$stmt->execute()) {
        $stmt->close();
        return [];
    }
    $current = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$current) return [];

    $changes = [];
    foreach ($fields as $field) {
        $new_value = trim((string)$input[$field]);
        if ($field === 'phone') $new_value = workspace_normalize_sync_phone($new_value);
        $old_value = (string)($current[$field] ?? '');
        if (in_array($field, $encrypted_fields, true)) $old_value = (string)decryptData($old_value);
        if ($field === 'phone') $old_value = workspace_normalize_sync_phone($old_value);
        if ($old_value === $new_value) continue;

        $changes[$field] = $new_value;
        if ($field === 'phone') $changes['phone_hash'] = createBlindHash($new_value);
    }
    return $changes;
}

function workspace_send_lead_sync_update(int $lead_id, array $changes): bool
{
    $allowed_fields = [
        'customer_name',
        'first_name',
        'last_name',
        'phone',
        'phone_hash',
        'email',
        'address',
        'city',
        'state',
        'zip_code',
        'vertical',
        'quick_update',
        'application_text',
        'questions',
        'verifier_id',
        'verifier_name',
        'customer_id'
    ];
    $payload = ['id' => $lead_id];
    foreach ($changes as $field => $value) {
        if (in_array($field, $allowed_fields, true)) $payload[$field] = $value;
    }
    if (count($payload) === 1) return true;
    $payload['auth_key'] = 'MakeMoney$$';
    return workspace_post_smart_sync_payload($payload);
}

function workspace_sync_c2c_id_to_live(int $lead_id, string $c2c_id): bool
{
    return workspace_post_smart_sync_payload([
        'id' => $lead_id,
        'c2c_id' => $c2c_id,
        'auth_key' => 'MakeMoney$$'
    ]);
}

function workspace_post_smart_sync_payload(array $payload): bool
{
    $live_host = "192.185.129.79";
    $live_user = "a175911e";
    $live_pass = "MakeMoney2025";
    $live_name = "a175911e_chc_workspace";

    $live_conn = new mysqli($live_host, $live_user, $live_pass, $live_name);
    if ($live_conn->connect_error) {
        error_log('[Live DB] Sync connection failed: ' . $live_conn->connect_error);
        return false;
    }

    $id = (int)($payload['id'] ?? 0);
    $phone_hash = trim((string)($payload['phone_hash'] ?? ''));
    if ($id <= 0 && $phone_hash === '') {
        $live_conn->close();
        return false;
    }

    $allowed_fields = [
        'customer_name',
        'first_name',
        'last_name',
        'phone',
        'phone_hash',
        'email',
        'address',
        'city',
        'state',
        'zip_code',
        'vertical',
        'quick_update',
        'application_text',
        'questions',
        'verifier_id',
        'verifier_name',
        'c2c_id',
        'id_upload_token',
        'id_front_path',
        'id_back_path',
        'customer_id',
        'status',
        'closer_status',
        'reference_updates',
        'ref_approved',
        'reference_comments',
        'reference_token',
        'reference_signed',
        'reference_policy_active'
    ];

    $updates = [];
    $types = '';
    $params = [];

    foreach ($allowed_fields as $field) {
        if (array_key_exists($field, $payload)) {
            $updates[] = "`$field` = ?";
            $types .= 's';

            // Encrypt PII fields
            if (in_array($field, ['customer_name', 'first_name', 'last_name', 'phone', 'email', 'address', 'city', 'state', 'zip_code', 'application_text', 'questions', 'verifier_name'])) {
                $val = trim((string)$payload[$field]);
                $params[] = $val === '' ? '' : encryptData($val);
            } else {
                $params[] = trim((string)$payload[$field]);
            }
        }
    }

    if (empty($updates)) {
        $live_conn->close();
        return true;
    }

    $success = false;
    $matched_rows = 0;

    if ($id > 0) {
        $id_types = $types . 'i';
        $id_params = array_merge($params, [$id]);
        $stmt = $live_conn->prepare("UPDATE leads SET " . implode(', ', $updates) . " WHERE id = ?");
        if (!$stmt) {
            error_log('[Live DB] Sync prepare failed: ' . $live_conn->error);
            $live_conn->close();
            return false;
        }
        $stmt->bind_param($id_types, ...$id_params);
        $success = $stmt->execute();
        if (!$success) {
            error_log('[Live DB] Sync execute failed: ' . $stmt->error);
        } else {
            $matched_rows = $stmt->affected_rows;
        }
        $stmt->close();
    }

    if ($success && $matched_rows === 0 && $phone_hash !== '') {
        $hash_types = $types . 's';
        $hash_params = array_merge($params, [$phone_hash]);
        $fallback_stmt = $live_conn->prepare("UPDATE leads SET " . implode(', ', $updates) . " WHERE phone_hash = ? ORDER BY id DESC LIMIT 1");
        if ($fallback_stmt) {
            $fallback_stmt->bind_param($hash_types, ...$hash_params);
            $success = $fallback_stmt->execute();
            if (!$success) {
                error_log('[Live DB] Fallback phone_hash sync execute failed: ' . $fallback_stmt->error);
            }
            $fallback_stmt->close();
        }
    }

    $live_conn->close();
    return $success;
}
