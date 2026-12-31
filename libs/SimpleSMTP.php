<?php
/**
 * SimpleSMTP — Klien SMTP ringan (SSL / STARTTLS + AUTH LOGIN + HTML + Lampiran PDF).
 * Jika PHPMailer tersedia di libs/PHPMailer/, otomatis bisa dipakai; jika tidak, klien ini
 * langsung bekerja menggunakan stream_socket_client bawaan PHP (ekstensi openssl).
 */

declare(strict_types=1);

if (!defined('HRIS_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class SimpleSMTP
{
    public static function send(
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody,
        ?string $attachmentPath = null,
        ?string $attachmentName = null
    ): void {
        if (defined('BREVO_API_KEY') && trim((string) BREVO_API_KEY) !== '') {
            self::sendViaBrevoApi($toEmail, $toName, $subject, $htmlBody, $attachmentPath, $attachmentName);
            return;
        }

        $host   = SMTP_HOST;
        $port   = SMTP_PORT;
        $user   = SMTP_USER;
        $pass   = SMTP_PASS;
        $secure = strtolower(SMTP_SECURE);
        $from   = SMTP_FROM_EMAIL;
        $fromN  = SMTP_FROM_NAME;

        $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx    = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $sock   = @stream_socket_client($remote, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            throw new RuntimeException("Koneksi SMTP gagal ({$errno}): {$errstr}");
        }
        stream_set_timeout($sock, 20);

        $read = static function () use ($sock): string {
            $resp = '';
            while ($line = fgets($sock, 515)) {
                $resp .= $line;
                if (isset($line[3]) && $line[3] === ' ') break;
            }
            return $resp;
        };
        $cmd = static function (string $c, int $expect, ?string $label = null) use ($sock, $read): void {
            fwrite($sock, $c . "\r\n");
            $r = $read();
            if ((int) substr($r, 0, 3) !== $expect) {
                $what = $label ?? $c;
                throw new RuntimeException("SMTP error pada '{$what}': " . trim($r));
            }
        };

        try {
            $greet = $read();
            if ((int) substr($greet, 0, 3) !== 220) {
                throw new RuntimeException('SMTP greeting tidak valid: ' . trim($greet));
            }
            $ehloHost = $_SERVER['SERVER_NAME'] ?? '';
            if ($ehloHost === '' || $ehloHost === 'localhost') {
                $fromParts = explode('@', $from);
                $ehloHost  = $fromParts[1] ?? (gethostname() ?: 'localhost');
            }
            $cmd('EHLO ' . $ehloHost, 250);

            if ($secure === 'tls') {
                $cmd('STARTTLS', 220);
                if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('Gagal mengaktifkan enkripsi STARTTLS.');
                }
                $cmd('EHLO ' . $ehloHost, 250);
            }

            if ($user !== '') {
                $cmd('AUTH LOGIN', 334);
                $cmd(base64_encode($user), 334, 'SMTP_USER');
                $cmd(base64_encode($pass), 235, 'SMTP_PASS');
            }

            $cmd("MAIL FROM:<{$from}>", 250);
            $cmd("RCPT TO:<{$toEmail}>", 250);
            $cmd('DATA', 354);

            $cleanFromName = str_replace(["\r", "\n", '"'], '', $fromN);
            $cleanToName   = str_replace(["\r", "\n", '"'], '', $toName);
            $msgDomain     = (explode('@', $from)[1] ?? 'milirejeki.my.id');
            $boundary      = 'MRHRIS_' . bin2hex(random_bytes(8));
            $encSubj       = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $headers       = [
                'Date: ' . date('r'),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $msgDomain . '>',
                "From: \"{$cleanFromName}\" <{$from}>",
                "Reply-To: \"{$cleanFromName}\" <{$from}>",
                "To: \"{$cleanToName}\" <{$toEmail}>",
                "Subject: {$encSubj}",
                'MIME-Version: 1.0',
                "Content-Type: multipart/mixed; boundary=\"{$boundary}\"",
            ];

            $body  = implode("\r\n", $headers) . "\r\n\r\n";
            $body .= "--{$boundary}\r\n";
            $body .= "Content-Type: text/html; charset=UTF-8\r\n";
            $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
            $body .= chunk_split(base64_encode($htmlBody)) . "\r\n";

            if ($attachmentPath && is_file($attachmentPath)) {
                $fname = $attachmentName ?: basename($attachmentPath);
                $body .= "--{$boundary}\r\n";
                $body .= "Content-Type: application/pdf; name=\"{$fname}\"\r\n";
                $body .= "Content-Transfer-Encoding: base64\r\n";
                $body .= "Content-Disposition: attachment; filename=\"{$fname}\"\r\n\r\n";
                $body .= chunk_split(base64_encode((string) file_get_contents($attachmentPath))) . "\r\n";
            }
            $body .= "--{$boundary}--\r\n.";

            $cmd($body, 250, 'DATA_BODY');
            $cmd('QUIT', 221);
        } finally {
            fclose($sock);
        }
    }

    /**
     * Kirim email via Brevo HTTP REST API (HTTPS port 443) — bebas blokir SMTP cPanel.
     */
    private static function sendViaBrevoApi(
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody,
        ?string $attachmentPath = null,
        ?string $attachmentName = null
    ): void {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Ekstensi cURL PHP tidak aktif di server.');
        }

        $apiKey = trim((string) BREVO_API_KEY);
        $from   = trim((string) SMTP_FROM_EMAIL);
        $fromN  = trim((string) SMTP_FROM_NAME);

        $payload = [
            'sender'      => ['name' => $fromN ?: 'HRIS', 'email' => $from],
            'to'          => [['email' => trim($toEmail), 'name' => trim($toName) ?: trim($toEmail)]],
            'subject'     => $subject,
            'htmlContent' => $htmlBody,
        ];

        if ($attachmentPath && is_file($attachmentPath)) {
            $payload['attachment'] = [[
                'name'    => $attachmentName ?: basename($attachmentPath),
                'content' => base64_encode((string) file_get_contents($attachmentPath)),
            ]];
        }

        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_HTTPHEADER     => [
                'accept: application/json',
                'content-type: application/json',
                'api-key: ' . $apiKey,
            ],
        ]);
        $resp   = (string) curl_exec($ch);
        $curlEr = curl_error($ch);
        $code   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($curlEr !== '') {
            throw new RuntimeException('Koneksi Brevo API gagal: ' . $curlEr);
        }
        if ($code < 200 || $code >= 300) {
            $decoded = json_decode($resp, true);
            $msg = is_array($decoded) && !empty($decoded['message'])
                ? (string) $decoded['message']
                : trim(mb_substr($resp, 0, 200));
            throw new RuntimeException("Brevo API error (HTTP {$code}): {$msg}");
        }
    }
}
