<?php
declare(strict_types=1);

/**
 * WebPush VAPID + RFC 8291 (aes128gcm) native PHP tanpa dependensi Composer.
 * Membutuhkan ekstensi PHP openssl & curl.
 */
final class WebPush
{
    public static function b64uEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        $res = base64_decode(strtr($data, '-_', '+/'), true);
        return $res === false ? '' : $res;
    }

    /**
     * Generate pasangan kunci VAPID (ECDSA P-256 / prime256v1).
     * Mengembalikan ['publicKey' => base64url(65 bytes), 'privatePem' => string PEM].
     */
    public static function generateVapidKeys(): array
    {
        $key = openssl_pkey_new([
            'curve_name'       => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if (!$key) {
            throw new RuntimeException('Gagal membuat kunci VAPID OpenSSL.');
        }
        $details = openssl_pkey_get_details($key);
        if (!$details || empty($details['ec']['x']) || empty($details['ec']['y'])) {
            throw new RuntimeException('Detail kunci EC VAPID tidak valid.');
        }
        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $publicRaw = "\x04" . $x . $y;

        $privatePem = '';
        if (!openssl_pkey_export($key, $privatePem)) {
            throw new RuntimeException('Gagal mengekspor private key VAPID.');
        }

        return [
            'publicKey'  => self::b64uEncode($publicRaw),
            'privatePem' => $privatePem,
        ];
    }

    /**
     * Konversi signature DER (ASN.1) dari openssl_sign ke format raw R||S (64 byte) untuk JWT ES256.
     */
    private static function derToRawSignature(string $der): string
    {
        $pos = 0;
        if (ord($der[$pos++]) !== 0x30) {
            return '';
        }
        $len = ord($der[$pos++]);
        if ($len & 0x80) {
            $pos += ($len & 0x7f);
        }
        if (ord($der[$pos++]) !== 0x02) {
            return '';
        }
        $rLen = ord($der[$pos++]);
        $r = substr($der, $pos, $rLen);
        $pos += $rLen;
        if (ord($der[$pos++]) !== 0x02) {
            return '';
        }
        $sLen = ord($der[$pos++]);
        $s = substr($der, $pos, $sLen);

        $r = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT);
        $s = str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);
        return substr($r, -32) . substr($s, -32);
    }

    private static function createVapidJwt(string $audience, string $subject, string $privatePem): string
    {
        $header  = self::b64uEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_UNESCAPED_SLASHES));
        $payload = self::b64uEncode(json_encode([
            'aud' => $audience,
            'exp' => time() + 43200, // 12 jam
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $header . '.' . $payload;
        $privKey = openssl_pkey_get_private($privatePem);
        if (!$privKey) {
            throw new RuntimeException('Private key VAPID tidak valid.');
        }
        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Gagal menandatangani JWT VAPID.');
        }
        $rawSig = self::derToRawSignature($derSig);
        return $signingInput . '.' . self::b64uEncode($rawSig);
    }

    /**
     * Buat keypair ephemeral P-256 dan hitung ECDH shared secret dengan public key subscriber (65 byte).
     */
    private static function deriveSharedSecret(string $userPubRaw): array
    {
        if (strlen($userPubRaw) !== 65 || $userPubRaw[0] !== "\x04") {
            throw new RuntimeException('Public key subscriber tidak valid.');
        }
        $ephKey = openssl_pkey_new([
            'curve_name'       => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $ephDetails = openssl_pkey_get_details($ephKey);
        $sx = str_pad($ephDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $sy = str_pad($ephDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $serverPubRaw = "\x04" . $sx . $sy;

        // Bungkus $userPubRaw (65 byte) ke SubjectPublicKeyInfo DER untuk P-256
        $spkiHeader = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        $userPem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spkiHeader . $userPubRaw), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        $userPubKey = openssl_pkey_get_public($userPem);
        if (!$userPubKey) {
            throw new RuntimeException('Gagal memuat public key subscriber.');
        }

        $sharedSecret = openssl_pkey_derive($userPubKey, $ephKey, 32);
        if ($sharedSecret === false) {
            throw new RuntimeException('Gagal melakukan ECDH derive.');
        }

        return [$serverPubRaw, $sharedSecret];
    }

    /**
     * Enkripsi payload sesuai RFC 8291 (aes128gcm).
     */
    private static function encryptPayload(string $payload, string $userPubB64, string $userAuthB64): string
    {
        $userPubRaw  = self::b64uDecode($userPubB64);
        $userAuthRaw = self::b64uDecode($userAuthB64);
        if (strlen($userAuthRaw) !== 16) {
            throw new RuntimeException('Auth secret subscriber tidak valid.');
        }

        [$serverPubRaw, $sharedSecret] = self::deriveSharedSecret($userPubRaw);
        $salt = random_bytes(16);

        // RFC 8291 Section 3.3
        $prkKey = hash_hmac('sha256', $sharedSecret, $userAuthRaw, true);
        $keyInfo = "WebPush: info\x00" . $userPubRaw . $serverPubRaw;
        $ikm = substr(hash_hmac('sha256', $keyInfo . "\x01", $prkKey, true), 0, 32);

        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cekInfo   = "Content-Encoding: aes128gcm\x00";
        $nonceInfo = "Content-Encoding: nonce\x00";
        $cek   = substr(hash_hmac('sha256', $cekInfo . "\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', $nonceInfo . "\x01", $prk, true), 0, 12);

        $plaintext = $payload . "\x02"; // delimiter record terakhir
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('Gagal mengenkripsi payload WebPush.');
        }

        // Header aes128gcm: salt (16) || rs (4) || idlen (1) || keyid (65)
        $header = $salt . pack('N', 4096) . chr(strlen($serverPubRaw)) . $serverPubRaw;
        return $header . $ciphertext . $tag;
    }

    /**
     * Kirim satu notifikasi ke endpoint. Mengembalikan HTTP status code.
     */
    public static function send(
        string $endpoint,
        string $p256dh,
        string $auth,
        string $payloadJson,
        string $vapidPublicKey,
        string $vapidPrivatePem,
        string $subject = 'mailto:admin@hris.milirejeki.my.id'
    ): int {
        $parts = parse_url($endpoint);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return 400;
        }
        $audience = $parts['scheme'] . '://' . $parts['host'] . (!empty($parts['port']) ? ':' . $parts['port'] : '');
        $jwt = self::createVapidJwt($audience, $subject, $vapidPrivatePem);
        $body = self::encryptPayload($payloadJson, $p256dh, $auth);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => [
                'Authorization: vapid t=' . $jwt . ', k=' . $vapidPublicKey,
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'TTL: 86400',
                'Urgency: normal',
            ],
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $status;
    }
}

final class PushHelper
{
    public static function ensureSchema(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $pdo = db();
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS push_subscriptions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                endpoint VARCHAR(500) NOT NULL,
                p256dh VARCHAR(255) NOT NULL,
                auth VARCHAR(255) NOT NULL,
                user_agent VARCHAR(255) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_endpoint (endpoint(255)),
                INDEX idx_push_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS push_settings (
                id TINYINT PRIMARY KEY,
                vapid_public_key VARCHAR(255) NOT NULL,
                vapid_private_pem TEXT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    public static function getVapidKeys(): array
    {
        self::ensureSchema();
        $pdo = db();
        $row = $pdo->query('SELECT vapid_public_key, vapid_private_pem FROM push_settings WHERE id = 1')->fetch();
        if ($row && !empty($row['vapid_public_key']) && !empty($row['vapid_private_pem'])) {
            return [
                'publicKey'  => $row['vapid_public_key'],
                'privatePem' => $row['vapid_private_pem'],
            ];
        }
        $keys = WebPush::generateVapidKeys();
        $stmt = $pdo->prepare('INSERT IGNORE INTO push_settings (id, vapid_public_key, vapid_private_pem) VALUES (1, ?, ?)');
        $stmt->execute([$keys['publicKey'], $keys['privatePem']]);
        return $keys;
    }

    public static function subscribe(int $userId, string $endpoint, string $p256dh, string $auth, string $ua = ''): void
    {
        self::ensureSchema();
        $pdo = db();
        $stmt = $pdo->prepare(
            'INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth, user_agent)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth), user_agent = VALUES(user_agent), updated_at = NOW()'
        );
        $stmt->execute([$userId, mb_substr($endpoint, 0, 500), $p256dh, $auth, mb_substr($ua, 0, 255)]);
    }

    public static function unsubscribe(int $userId, string $endpoint): void
    {
        self::ensureSchema();
        db()->prepare('DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint = ?')->execute([$userId, $endpoint]);
    }

    public static function sendToSubscriptions(array $subs, array $payload): int
    {
        if (empty($subs) || !function_exists('curl_init') || !function_exists('openssl_pkey_derive')) {
            return 0;
        }
        $keys = self::getVapidKeys();
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sent = 0;
        $deadIds = [];

        foreach ($subs as $s) {
            try {
                $status = WebPush::send(
                    $s['endpoint'],
                    $s['p256dh'],
                    $s['auth'],
                    $json,
                    $keys['publicKey'],
                    $keys['privatePem']
                );
                if ($status >= 200 && $status < 300) {
                    $sent++;
                } elseif ($status === 404 || $status === 410) {
                    $deadIds[] = (int) $s['id'];
                }
            } catch (Throwable $e) {
                // Abaikan error per-device agar tidak mengganggu proses utama
            }
        }

        if ($deadIds) {
            $in = implode(',', array_fill(0, count($deadIds), '?'));
            db()->prepare("DELETE FROM push_subscriptions WHERE id IN ($in)")->execute($deadIds);
        }
        return $sent;
    }

    public static function sendToUser(int $userId, array $payload): int
    {
        self::ensureSchema();
        $stmt = db()->prepare('SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?');
        $stmt->execute([$userId]);
        return self::sendToSubscriptions($stmt->fetchAll(), $payload);
    }

    public static function broadcastAnnouncement(string $title, string $body, string $url = ''): int
    {
        self::ensureSchema();
        $subs = db()->query('SELECT id, endpoint, p256dh, auth FROM push_subscriptions')->fetchAll();
        return self::sendToSubscriptions($subs, [
            'title' => $title,
            'body'  => mb_strimwidth(trim(preg_replace('/\s+/', ' ', $body)), 0, 140, '...'),
            'url'   => $url ?: url('modules/announcements/index.php'),
            'tag'   => 'hris-announcement-' . date('YmdHis'),
        ]);
    }
}
