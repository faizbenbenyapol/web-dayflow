<?php
// =====================================================
// models/SafeItem.php — รายการในตู้เซฟ
//
// ชื่อและชนิดเก็บเป็นข้อความธรรมดาเพื่อค้นหา/แสดงรายการได้
// ส่วน username, secret, url และ note รวมเป็น JSON แล้วเข้ารหัสด้วย DK ของบัญชี
// ด้วย XChaCha20-Poly1305 โดยผูก AD กับ user_id เพื่อกันการย้ายแถวข้ามบัญชี
// =====================================================

class SafeItem
{
    /** ชนิดรายการที่อนุญาต (ตรงกับ ENUM ในฐานข้อมูล) */
    public const KINDS = ['password', 'api_key', 'other'];

    /**
     * รายการทั้งหมดของผู้ใช้ (ไม่ส่ง secret ออกไป): ถอดรหัสเฉพาะฟิลด์ที่แสดง
     *
     * แถวที่ถอดรหัสไม่ได้ต้องไม่กลายเป็นรายการช่องว่าง: เขียน log และข้ามไป
     */
    public static function listForUser(int $userId, string $dk): array
    {
        $rows = DB::run(
            'SELECT id, name, kind, payload, updated_at
             FROM safe_items WHERE user_id = ?
             ORDER BY updated_at DESC, id DESC',
            [$userId]
        )->fetchAll();

        $items = [];
        foreach ($rows as $row) {
            $fields = self::decryptPayload((string)$row['payload'], $userId, $dk);
            if ($fields === null) {
                error_log('safe item ' . (int)$row['id'] . ' could not be decrypted');
                continue;
            }
            $items[] = [
                'id'         => (int)$row['id'],
                'name'       => (string)$row['name'],
                'kind'       => (string)$row['kind'],
                'username'   => (string)($fields['username'] ?? ''),
                'url'        => (string)($fields['url'] ?? ''),
                'note'       => (string)($fields['note'] ?? ''),
                'updated_at' => (string)$row['updated_at'],
            ];
        }
        return $items;
    }

    /**
     * ความลับของรายการเดียว; id ของคนอื่นหรือที่ถูกลบตอบ null เหมือนกัน
     *
     * รายการที่ถอดรหัสไม่ได้ก็ตอบ null แต่เขียน log ไว้ให้เห็นว่าเกิดอะไรขึ้น
     */
    public static function secret(int $id, int $userId, string $dk): ?string
    {
        $payload = DB::run(
            'SELECT payload FROM safe_items WHERE id = ? AND user_id = ?',
            [$id, $userId]
        )->fetchColumn();

        if ($payload === false) return null;

        $fields = self::decryptPayload((string)$payload, $userId, $dk);
        if ($fields === null) {
            error_log('safe item ' . $id . ' could not be decrypted');
            return null;
        }
        return isset($fields['secret']) ? (string)$fields['secret'] : null;
    }

    /**
     * เพิ่มรายการใหม่แล้วคืน id
     *
     * @param array{username: string, secret: string, url: string, note: string} $fields
     */
    public static function create(int $userId, string $name, string $kind, array $fields, string $dk): int
    {
        $payload = self::encryptPayload($fields, $userId, $dk);

        DB::run(
            'INSERT INTO safe_items (user_id, name, kind, payload) VALUES (?, ?, ?, ?)',
            [$userId, $name, $kind, $payload]
        );
        return (int)DB::conn()->lastInsertId();
    }

    /**
     * แก้ไขรายการ: ถ้าไม่ได้ส่ง secret มา ให้คงความลับเดิมไว้
     *
     * @param array{username: string, url: string, note: string, secret?: string} $fields
     */
    public static function update(int $id, int $userId, string $name, string $kind, array $fields, string $dk): bool
    {
        $payload = DB::run(
            'SELECT payload FROM safe_items WHERE id = ? AND user_id = ?',
            [$id, $userId]
        )->fetchColumn();

        if ($payload === false) return false;

        $existing = self::decryptPayload((string)$payload, $userId, $dk);
        if ($existing === null) return false;

        $merged = [
            'username' => $fields['username'],
            'secret'   => $fields['secret'] ?? (string)($existing['secret'] ?? ''),
            'url'      => $fields['url'],
            'note'     => $fields['note'],
        ];

        $stmt = DB::run(
            'UPDATE safe_items SET name = ?, kind = ?, payload = ? WHERE id = ? AND user_id = ?',
            [$name, $kind, self::encryptPayload($merged, $userId, $dk), $id, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * ลบรายการ; id ของคนอื่นหรือที่ถูกลบได้ false เหมือนกัน
     */
    public static function delete(int $id, int $userId): bool
    {
        $stmt = DB::run('DELETE FROM safe_items WHERE id = ? AND user_id = ?', [$id, $userId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * เข้ารหัส JSON ของฟิลด์ลับด้วย DK โดย nonce 24 ไบต์นำหน้า
     *
     * AD = 'safe-item:<userId>' ทำให้แถวที่ถูกย้ายไปบัญชีอื่นเปิดไม่ได้
     *
     * @param array{username: string, secret: string, url: string, note: string} $fields
     */
    private static function encryptPayload(array $fields, int $userId, string $dk): string
    {
        $json = json_encode([
            'username' => $fields['username'],
            'secret'   => $fields['secret'],
            'url'      => $fields['url'],
            'note'     => $fields['note'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            throw new RuntimeException('เข้ารหัสรายการตู้เซฟไม่สำเร็จ');
        }

        $nonce  = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $json,
            'safe-item:' . $userId,
            $nonce,
            $dk
        );
        return $nonce . $cipher;
    }

    /**
     * ถอดรหัส payload กลับเป็นฟิลด์; ข้อมูลเสีย/AD ไม่ตรงได้ null
     */
    private static function decryptPayload(string $payload, int $userId, string $dk): ?array
    {
        $minimum = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES
            + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
        if (strlen($payload) < $minimum) return null;

        $nonce  = substr($payload, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = substr($payload, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $json   = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $cipher,
            'safe-item:' . $userId,
            $nonce,
            $dk
        );

        if ($json === false) return null;

        $fields = json_decode($json, true);
        return is_array($fields) ? $fields : null;
    }
}
