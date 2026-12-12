<?php
/**
 * Mailer: Luu nhat ky email offline ra storage/mail_logs/ de kiem tra truc quan
 * va ho tro gui that qua SMTP (STARTTLS - vd Gmail App Password) khi MAIL_MODE = 'smtp'.
 */
class Mailer
{
    public static function send(string $to, string $subject, string $htmlBody): array
    {
        $logDir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'mail_logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0777, true);
        }

        $timestamp = date('Ymd_His');
        $slug = substr(bin2hex(random_bytes(4)), 0, 8);
        $baseName = $timestamp . '_' . $slug;
        $metaFile = $baseName . '.json';
        $htmlFile = $baseName . '.html';

        file_put_contents($logDir . DIRECTORY_SEPARATOR . $htmlFile, $htmlBody);

        $mode = defined('MAIL_MODE') ? MAIL_MODE : 'log';
        $ok = true;
        $statusMsg = 'Đã ghi nhận email vào hộp thư cục bộ (Mail Logs).';

        if ($mode === 'smtp' && SMTP_USER !== '' && SMTP_PASS !== '') {
            $smtpResult = self::sendViaSmtp($to, $subject, $htmlBody);
            $ok = $smtpResult['ok'];
            $statusMsg = $smtpResult['message'];
        } elseif ($mode === 'smtp') {
            $ok = false;
            $statusMsg = 'Chưa cấu hình SMTP_USER/SMTP_PASS trong config/config.php; đã lưu bản xem trước tại Mail Logs.';
        }

        $meta = [
            'id' => $baseName,
            'to' => $to,
            'from' => MAIL_FROM_NAME . ' <' . MAIL_FROM . '>',
            'subject' => $subject,
            'mode' => $mode,
            'ok' => $ok,
            'message' => $statusMsg,
            'html_file' => $htmlFile,
            'created_at' => date('Y-m-d H:i:s'),
        ];
        file_put_contents(
            $logDir . DIRECTORY_SEPARATOR . $metaFile,
            json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );

        return [
            'ok' => $ok,
            'mode' => $mode,
            'message' => $statusMsg,
            'log_file' => $baseName,
        ];
    }

    private static function sendViaSmtp(string $to, string $subject, string $htmlBody): array
    {
        $host = SMTP_HOST;
        $port = (int)SMTP_PORT;
        $errno = 0;
        $errstr = '';

        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 10);
        if (!$socket) {
            return ['ok' => false, 'message' => "Không kết nối được SMTP ({$errno}: {$errstr})"];
        }
        stream_set_timeout($socket, 10);

        $readResponse = static function ($sock): array {
            $data = '';
            while (($line = fgets($sock, 515)) !== false) {
                $data .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            $code = (int)substr($data, 0, 3);
            return [$code, trim($data)];
        };

        $sendCmd = static function ($sock, string $cmd) use ($readResponse): array {
            fwrite($sock, $cmd . "\r\n");
            return $readResponse($sock);
        };

        try {
            [$code, $msg] = $readResponse($socket);
            if ($code !== 220) {
                throw new RuntimeException("SMTP banner loi: {$msg}");
            }

            [$code, $msg] = $sendCmd($socket, 'EHLO localhost');
            if ($code !== 250) {
                throw new RuntimeException("EHLO loi: {$msg}");
            }

            if ($port === 587) {
                [$code, $msg] = $sendCmd($socket, 'STARTTLS');
                if ($code !== 220) {
                    throw new RuntimeException("STARTTLS loi: {$msg}");
                }
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('Khong kich hoat duoc TLS.');
                }
                [$code, $msg] = $sendCmd($socket, 'EHLO localhost');
                if ($code !== 250) {
                    throw new RuntimeException("EHLO sau TLS loi: {$msg}");
                }
            }

            [$code, $msg] = $sendCmd($socket, 'AUTH LOGIN');
            if ($code !== 334) {
                throw new RuntimeException("AUTH LOGIN loi: {$msg}");
            }
            [$code, $msg] = $sendCmd($socket, base64_encode(SMTP_USER));
            if ($code !== 334) {
                throw new RuntimeException("SMTP User loi: {$msg}");
            }
            [$code, $msg] = $sendCmd($socket, base64_encode(SMTP_PASS));
            if ($code !== 235) {
                throw new RuntimeException("Xac thuc SMTP that bai: {$msg}");
            }

            $fromAddress = SMTP_USER ?: MAIL_FROM;
            [$code, $msg] = $sendCmd($socket, "MAIL FROM:<{$fromAddress}>");
            if ($code !== 250) {
                throw new RuntimeException("MAIL FROM loi: {$msg}");
            }
            [$code, $msg] = $sendCmd($socket, "RCPT TO:<{$to}>");
            if ($code !== 250 && $code !== 251) {
                throw new RuntimeException("RCPT TO loi: {$msg}");
            }
            [$code, $msg] = $sendCmd($socket, 'DATA');
            if ($code !== 354) {
                throw new RuntimeException("DATA loi: {$msg}");
            }

            $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $headers = [
                'From: ' . MAIL_FROM_NAME . " <{$fromAddress}>",
                "To: <{$to}>",
                "Subject: {$encodedSubject}",
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];
            $payload = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($htmlBody)) . "\r\n.";
            [$code, $msg] = $sendCmd($socket, $payload);
            if ($code !== 250) {
                throw new RuntimeException("Gui noi dung mail loi: {$msg}");
            }

            $sendCmd($socket, 'QUIT');
            fclose($socket);
            return ['ok' => true, 'message' => 'Đã gửi email thành công qua SMTP!'];
        } catch (Throwable $e) {
            @fclose($socket);
            return ['ok' => false, 'message' => 'Lỗi SMTP: ' . $e->getMessage()];
        }
    }
}
