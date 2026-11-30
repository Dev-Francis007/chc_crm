<?php

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/config/security.php';

if (!function_exists('workspace_smtp_read_response')) {
    function workspace_smtp_read_response($socket, array $expected_codes): string
    {
        $response = '';
        do {
            $line = fgets($socket, 515);
            if ($line === false) {
                throw new RuntimeException('SMTP server closed the connection unexpectedly.');
            }
            $response .= $line;
        } while (isset($line[3]) && $line[3] === '-');

        $code = (int)substr($response, 0, 3);
        if (!in_array($code, $expected_codes, true)) {
            throw new RuntimeException('SMTP server returned an unexpected response code: ' . $code);
        }

        return $response;
    }
}

if (!function_exists('workspace_smtp_write')) {
    function workspace_smtp_write($socket, string $data): void
    {
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($socket, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Unable to write to the SMTP server.');
            }
            $offset += $written;
        }
    }
}

if (!function_exists('workspace_smtp_command')) {
    function workspace_smtp_command($socket, string $command, array $expected_codes): string
    {
        workspace_smtp_write($socket, $command . "\r\n");
        return workspace_smtp_read_response($socket, $expected_codes);
    }
}

if (!function_exists('workspace_smtp_send_message')) {
    function workspace_smtp_send_message(array $smtp, array $template, string $recipient, string $subject, string $html_body): bool
    {
        $host = (string)$smtp['host'];
        $port = (int)$smtp['port'];
        $encryption = strtolower((string)$smtp['encryption']);
        if (
            $host === '' || preg_match('/[\r\n]/', $host)
            || $port < 1 || $port > 65535
            || !in_array($encryption, ['none', 'tls', 'ssl'], true)
        ) {
            throw new RuntimeException('SMTP settings are invalid.');
        }

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false
            ]
        ]);
        $transport = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
        $socket = stream_socket_client(
            $transport . $host . ':' . $port,
            $errno,
            $errstr,
            15,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($socket === false) {
            throw new RuntimeException('Could not connect to the configured SMTP server (' . (int)$errno . ').');
        }

        stream_set_timeout($socket, 15);
        try {
            workspace_smtp_read_response($socket, [220]);
            workspace_smtp_command($socket, 'EHLO localhost', [250]);

            if ($encryption === 'tls') {
                workspace_smtp_command($socket, 'STARTTLS', [220]);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('Could not establish TLS with the SMTP server.');
                }
                workspace_smtp_command($socket, 'EHLO localhost', [250]);
            }

            $username = (string)$smtp['username'];
            $password = (string)$smtp['password'];
            if ($username === '' || $password === '') {
                throw new RuntimeException('SMTP username and password must be configured.');
            }

            workspace_smtp_command($socket, 'AUTH LOGIN', [334]);
            workspace_smtp_command($socket, base64_encode($username), [334]);
            workspace_smtp_command($socket, base64_encode($password), [235]);
            workspace_smtp_command($socket, 'MAIL FROM:<' . $template['from_email'] . '>', [250]);
            workspace_smtp_command($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
            workspace_smtp_command($socket, 'DATA', [354]);

            $from_name = '=?UTF-8?B?' . base64_encode((string)$template['from_name']) . '?=';
            $encoded_subject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $body = preg_replace("/\r\n|\r|\n/", "\r\n", $html_body);
            $body = preg_replace('/^\./m', '..', (string)$body);
            $headers = [
                'Date: ' . date(DATE_RFC2822),
                'To: <' . $recipient . '>',
                'From: ' . $from_name . ' <' . $template['from_email'] . '>',
                'Reply-To: ' . $template['from_email'],
                'Subject: ' . $encoded_subject,
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit'
            ];
            workspace_smtp_write($socket, implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.\r\n");
            workspace_smtp_read_response($socket, [250]);
            workspace_smtp_command($socket, 'QUIT', [221]);
            return true;
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }
}

if (!function_exists('send_dynamic_email')) {
    function send_dynamic_email($template_name, $to_email, $dynamic_data = []): bool
    {
        global $conn;

        if (!is_string($template_name) || trim($template_name) === '' || !filter_var($to_email, FILTER_VALIDATE_EMAIL)) {
            error_log('[Dynamic mailer] Invalid template name or recipient address.');
            return false;
        }
        if (!is_array($dynamic_data)) {
            error_log('[Dynamic mailer] Dynamic data must be an array.');
            return false;
        }
        if (!isset($conn) || !($conn instanceof mysqli)) {
            error_log('[Dynamic mailer] Database connection is unavailable.');
            return false;
        }

        $template_stmt = $conn->prepare(
            'SELECT from_email, from_name, subject, html_body,
                    smtp_host AS host, smtp_port AS port, smtp_user AS username,
                    smtp_password AS password, smtp_encryption AS encryption
             FROM email_templates
             WHERE template_name = ?
             LIMIT 1'
        );
        if (!$template_stmt) {
            error_log('[Dynamic mailer] Could not prepare the email template query: ' . $conn->error);
            return false;
        }
        $template_stmt->bind_param('s', $template_name);
        if (!$template_stmt->execute()) {
            error_log('[Dynamic mailer] Email template query failed: ' . $template_stmt->error);
            $template_stmt->close();
            return false;
        }
        $template = $template_stmt->get_result()->fetch_assoc();
        $template_stmt->close();
        if (!$template) {
            error_log('[Dynamic mailer] Email template not found: ' . $template_name);
            return false;
        }
        if (!filter_var($template['from_email'], FILTER_VALIDATE_EMAIL)) {
            error_log('[Dynamic mailer] Template has an invalid sender email: ' . $template_name);
            return false;
        }

        $smtp = $template;
        $smtp['port'] = (int)$smtp['port'];
        if ($smtp['password'] !== '' && function_exists('decryptData')) {
            $smtp['password'] = decryptData($smtp['password']);
        }

        $subject = (string)$template['subject'];
        $html_body = (string)$template['html_body'];
        foreach ($dynamic_data as $key => $value) {
            if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_]+$/D', $key) || (!is_scalar($value) && $value !== null)) {
                error_log('[Dynamic mailer] Invalid placeholder data supplied for template: ' . $template_name);
                return false;
            }
            $text_value = (string)($value ?? '');
            $subject = str_replace('{{' . $key . '}}', $text_value, $subject);
            $html_body = str_replace(
                '{{' . $key . '}}',
                htmlspecialchars($text_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                $html_body
            );
        }

        if (preg_match('/[\r\n]/', $subject)) {
            error_log('[Dynamic mailer] Newline found in rendered email subject.');
            return false;
        }

        try {
            return workspace_smtp_send_message($smtp, $template, $to_email, $subject, $html_body);
        } catch (Throwable $error) {
            error_log('[Dynamic mailer] Email delivery failed: ' . $error->getMessage());
            return false;
        }
    }
}
