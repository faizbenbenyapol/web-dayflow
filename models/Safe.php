<?php
// =====================================================
// models/Safe.php — ตู้เซฟส่วนตัว (ฝั่งเซิร์ฟเวอร์)
//
// กุญแจข้อมูล (DK) สุ่ม 32 ไบต์ต่อบัญชี ใช้เข้ารหัสรายการทั้งหมด
// DK ถูกเก็บสองครั้งแบบผนึก: ด้วย KEK จาก PIN (pin_wrap) และจากคำตอบกู้คืน
// (answer_wrap) ส่วน KEK derive จากความลับ + เกลือ + APP_KEY ของเซิร์ฟเวอร์
// เป็น pepper ฐานข้อมูลที่หลุดไปจึงเดา PIN หกหลักแทนเจ้าของไม่ได้
// =====================================================

class Safe
{
    /** อายุการปลดล็อกในคำขอนับจากกิจกรรมล่าสุด (15 นาที ตาม REQ-15) */
    public const UNLOCK_TTL = 900;

    /** อายุของสถานะ "ผ่านคำถามกู้คืนแล้ว" ก่อนตั้ง PIN ใหม่ (5 นาที) */
    public const RECOVER_TTL = 300;

    /** จำนวนครั้งที่ผิดได้ก่อนพัก (REQ-16) */
    public const MAX_ATTEMPTS = 5;

    /**
     * สร้าง KEK จากความลับ (PIN/คำตอบ) ด้วย Argon2id + pepper จาก APP_KEY
     *
     * ใช้สูตรเดียวกันทั้ง PIN และคำตอบ ต่างกันที่เกลือและความลับที่ป้อนเข้ามา
     */
    public static function deriveKek(string $secret, string $salt): string
    {
        $pepper = hex2bin(substr(appKey(), 0, 64));
        if ($pepper === false || strlen($pepper) < 32) {
            throw new RuntimeException('APP_KEY ไม่ถูกต้องสำหรับตู้เซฟ');
        }

        $keyed = hash_hmac('sha256', $secret, $pepper, true);
        $kek   = sodium_crypto_pwhash(
            32,
            $keyed,
            $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
        );
        sodium_memzero($keyed);
        return $kek;
    }

    /**
     * ผนึก DK ด้วย KEK: nonce (24 ไบต์) ต่อด้วย secretbox
     */
    public static function seal(string $plain, string $kek): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $nonce . sodium_crypto_secretbox($plain, $nonce, $kek);
    }

    /**
     * เปิดผนึกด้วย KEK; PIN/คำตอบผิดจะได้ null โดยไม่มี hash แยกให้ตรวจ
     */
    public static function open(string $sealed, string $kek): ?string
    {
        $minimum = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
        if (strlen($sealed) < $minimum) return null;

        $nonce  = substr($sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($sealed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain  = sodium_crypto_secretbox_open($cipher, $nonce, $kek);
        return $plain === false ? null : $plain;
    }

    /**
     * ปรับคำตอบก่อน derive: NBSP เป็นช่องว่าง, ยุบช่องว่างซ้ำ, trim, ตัวพิมพ์เล็ก
     *
     * ใช้ฟังก์ชันเดียวกันตอนตั้งค่าและตอนกู้คืน (REQ-14, EDGE-4)
     */
    public static function normaliseAnswer(string $answer): string
    {
        $answer = str_replace("\u{00A0}", ' ', $answer);
        $answer = preg_replace('/\s+/u', ' ', $answer) ?? '';
        return mb_strtolower(trim($answer), 'UTF-8');
    }

    /**
     * แถวการตั้งค่าตู้เซฟของบัญชี หรือ null เมื่อยังไม่ตั้ง
     */
    public static function settings(int $userId): ?array
    {
        return DB::run('SELECT * FROM safe_settings WHERE user_id = ?', [$userId])->fetch() ?: null;
    }

    /**
     * สถานะสำหรับหน้าเว็บ: ตั้งแล้วหรือยัง ปลดล็อกอยู่ไหม และเหลือกี่วินาที
     *
     * คำถาม/คำใบ้ส่งออกเฉพาะเมื่อตั้งตู้เซฟแล้ว
     */
    public static function status(int $userId): array
    {
        $row     = self::settings($userId);
        $seconds = self::secondsLeft($userId);

        return [
            'setup'               => $row !== null,
            'unlocked'            => $seconds !== null,
            'seconds_left'        => $seconds,
            'question'            => $row['question'] ?? null,
            'hint'                => $row['hint'] ?? null,
            'pin_locked_until'    => $row['pin_locked_until'] ?? null,
            'answer_locked_until' => $row['answer_locked_until'] ?? null,
        ];
    }

    /**
     * ตั้งตู้เซฟครั้งแรก: สุ่ม DK, ผนึกด้วย PIN และคำตอบ แล้วเปิดตู้ให้ทันที
     *
     * @param string $answer คำตอบที่ normalize แล้ว (ผู้เรียกตรวจความยาวมาแล้ว)
     */
    public static function createSettings(int $userId, string $pin, string $question, string $answer, ?string $hint): void
    {
        $dk = random_bytes(32);

        $pinSalt    = random_bytes(16);
        $answerSalt = random_bytes(16);
        $pinKek     = self::deriveKek($pin, $pinSalt);
        $answerKek  = self::deriveKek($answer, $answerSalt);

        $pinWrap    = self::seal($dk, $pinKek);
        $answerWrap = self::seal($dk, $answerKek);
        sodium_memzero($pinKek);
        sodium_memzero($answerKek);

        DB::run(
            'INSERT INTO safe_settings (user_id, question, hint, pin_salt, pin_wrap, answer_salt, answer_wrap)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$userId, $question, $hint, $pinSalt, $pinWrap, $answerSalt, $answerWrap]
        );

        self::setUnlocked($userId, $dk);
        sodium_memzero($dk);
    }

    /**
     * ปลดล็อกด้วย PIN ภายใต้ transaction ที่ล็อกแถว settings ไว้ก่อน
     *
     * นับครั้งผิดในฐานข้อมูลเพื่อให้คำขอคู่ขนานข้ามการนับไม่ได้ (REQ-16)
     * คืน ['status' => 200] เมื่อสำเร็จ หรือ ['status', 'error', ...] เมื่อไม่สำเร็จ
     */
    public static function unlock(int $userId, string $pin): array
    {
        $db = DB::conn();
        $db->beginTransaction();
        try {
            $row = DB::run('SELECT * FROM safe_settings WHERE user_id = ? FOR UPDATE', [$userId])->fetch();
            if (!$row) {
                $db->commit();
                return ['status' => 409, 'error' => 'ยังไม่ได้ตั้งค่าตู้เซฟ'];
            }

            $lockedUntil = self::futureLock($row['pin_locked_until']);
            if ($lockedUntil !== null) {
                $db->commit();
                return self::lockedResponse('pin', $lockedUntil);
            }

            $kek = self::deriveKek($pin, (string)$row['pin_salt']);
            $dk  = self::open((string)$row['pin_wrap'], $kek);
            sodium_memzero($kek);

            if ($dk === null) {
                $failed = (int)$row['failed_pin'] + 1;
                if ($failed >= self::MAX_ATTEMPTS) {
                    DB::run(
                        'UPDATE safe_settings
                         SET failed_pin = 0, pin_locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE), updated_at = updated_at
                         WHERE user_id = ?',
                        [$userId]
                    );
                    $untilRow = DB::run('SELECT pin_locked_until FROM safe_settings WHERE user_id = ?', [$userId])->fetch();
                    $db->commit();
                    return self::lockedResponse('pin', (string)($untilRow['pin_locked_until'] ?? ''));
                }

                DB::run(
                    'UPDATE safe_settings SET failed_pin = ?, updated_at = updated_at WHERE user_id = ?',
                    [$failed, $userId]
                );
                $db->commit();
                return self::wrongResponse('pin', self::MAX_ATTEMPTS - $failed);
            }

            DB::run(
                'UPDATE safe_settings SET failed_pin = 0, updated_at = updated_at WHERE user_id = ?',
                [$userId]
            );
            $db->commit();

            self::setUnlocked($userId, $dk);
            sodium_memzero($dk);
            return ['status' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /**
     * ตรวจคำตอบกู้คืนแล้วเก็บ DK ชั่วคราวใน session เพื่อรอตั้ง PIN ใหม่
     *
     * นับครั้งผิดแบบเดียวกับ PIN แต่พักนาน 1 ชั่วโมง (REQ-16)
     */
    public static function checkAnswer(int $userId, string $answer): array
    {
        $db = DB::conn();
        $db->beginTransaction();
        try {
            $row = DB::run('SELECT * FROM safe_settings WHERE user_id = ? FOR UPDATE', [$userId])->fetch();
            if (!$row) {
                $db->commit();
                return ['status' => 409, 'error' => 'ยังไม่ได้ตั้งค่าตู้เซฟ'];
            }

            $lockedUntil = self::futureLock($row['answer_locked_until']);
            if ($lockedUntil !== null) {
                $db->commit();
                return self::lockedResponse('answer', $lockedUntil);
            }

            $kek = self::deriveKek(self::normaliseAnswer($answer), (string)$row['answer_salt']);
            $dk  = self::open((string)$row['answer_wrap'], $kek);
            sodium_memzero($kek);

            if ($dk === null) {
                $failed = (int)$row['failed_answer'] + 1;
                if ($failed >= self::MAX_ATTEMPTS) {
                    DB::run(
                        'UPDATE safe_settings
                         SET failed_answer = 0, answer_locked_until = DATE_ADD(NOW(), INTERVAL 1 HOUR), updated_at = updated_at
                         WHERE user_id = ?',
                        [$userId]
                    );
                    $untilRow = DB::run('SELECT answer_locked_until FROM safe_settings WHERE user_id = ?', [$userId])->fetch();
                    $db->commit();
                    return self::lockedResponse('answer', (string)($untilRow['answer_locked_until'] ?? ''));
                }

                DB::run(
                    'UPDATE safe_settings SET failed_answer = ?, updated_at = updated_at WHERE user_id = ?',
                    [$failed, $userId]
                );
                $db->commit();
                return self::wrongResponse('answer', self::MAX_ATTEMPTS - $failed);
            }

            DB::run(
                'UPDATE safe_settings SET failed_answer = 0, updated_at = updated_at WHERE user_id = ?',
                [$userId]
            );
            $db->commit();

            $_SESSION['safe_recover'] = [
                'user'  => $userId,
                'key'   => base64_encode($dk),
                'until' => time() + self::RECOVER_TTL,
            ];
            sodium_memzero($dk);
            return ['status' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /**
     * ตั้ง PIN ใหม่หลังผ่านคำถามกู้คืน: ผนึก DK เดิมด้วยเกลือ/KEK ชุดใหม่
     *
     * รายการในตู้ไม่ถูกแตะเลย และรีเซ็ตตัวนับทั้ง PIN และคำตอบ (REQ-14)
     */
    public static function rewrapPin(int $userId, string $pin, string $dk): bool
    {
        $salt = random_bytes(16);
        $kek  = self::deriveKek($pin, $salt);
        $wrap = self::seal($dk, $kek);
        sodium_memzero($kek);

        $stmt = DB::run(
            'UPDATE safe_settings
             SET pin_salt = ?, pin_wrap = ?, failed_pin = 0, pin_locked_until = NULL, failed_answer = 0
             WHERE user_id = ?',
            [$salt, $wrap, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * ล้างตู้เซฟทั้งบัญชี: รายการทั้งหมดและการตั้งค่า (REQ-17)
     */
    public static function reset(int $userId): void
    {
        DB::run('DELETE FROM safe_items WHERE user_id = ?', [$userId]);
        DB::run('DELETE FROM safe_settings WHERE user_id = ?', [$userId]);
        self::lock();
    }

    /**
     * เก็บ DK ที่ปลดล็อกแล้วลง session พร้อมเวลาหมดอายุและเจ้าของคีย์
     *
     * ผูกกับ user_id เพื่อไม่ให้คีย์ของบัญชีหนึ่งถูกอ่านในเซสชันของอีกบัญชี
     */
    public static function setUnlocked(int $userId, string $dk): void
    {
        $_SESSION['safe'] = [
            'user'  => $userId,
            'key'   => base64_encode($dk),
            'until' => time() + self::UNLOCK_TTL,
        ];
    }

    /**
     * คืน DK ที่ยังไม่หมดอายุและเป็นของบัญชีนี้ หรือ null เมื่อล็อก/หมดเวลา/เป็นของคนอื่น
     *
     * เวลาที่ผ่านไปแล้วหรือเจ้าของไม่ตรงถือว่าล็อกและล้างค่าออกทันที (REQ-15)
     */
    public static function activeKey(int $userId): ?string
    {
        if (!isset($_SESSION['safe']['key'], $_SESSION['safe']['until'])) return null;

        if ((int)($_SESSION['safe']['user'] ?? 0) !== $userId) {
            unset($_SESSION['safe']);
            return null;
        }

        if ((int)$_SESSION['safe']['until'] <= time()) {
            unset($_SESSION['safe']);
            return null;
        }

        $dk = base64_decode((string)$_SESSION['safe']['key'], true);
        if ($dk === false || strlen($dk) !== 32) {
            unset($_SESSION['safe']);
            return null;
        }
        return $dk;
    }

    /**
     * เลื่อนเวลาหมดอายุหลังใช้ตู้สำเร็จ (ทุกคำขอที่ใช้ DK)
     *
     * Router ปิด session ไปแล้วสำหรับ GET API จึงต้องเปิดใหม่ก่อนเขียน
     */
    public static function slide(): void
    {
        if (!isset($_SESSION['safe']['until'])) return;

        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (headers_sent() || !@session_start()) return;
        }
        $_SESSION['safe']['until'] = time() + self::UNLOCK_TTL;
    }

    /**
     * วินาทีที่เหลือก่อนล็อกอัตโนมัติสำหรับบัญชีนี้ หรือ null เมื่อยังไม่ปลดล็อก
     */
    public static function secondsLeft(int $userId): ?int
    {
        if (!isset($_SESSION['safe']['until'])) return null;

        if ((int)($_SESSION['safe']['user'] ?? 0) !== $userId) {
            unset($_SESSION['safe']);
            return null;
        }

        $left = (int)$_SESSION['safe']['until'] - time();
        if ($left <= 0) {
            unset($_SESSION['safe']);
            return null;
        }
        return $left;
    }

    /**
     * ล็อกตู้ทันที: ล้าง DK ที่ปลดล็อกและสถานะกู้คืนออกจาก session
     */
    public static function lock(): void
    {
        unset($_SESSION['safe'], $_SESSION['safe_recover']);
    }

    /**
     * DK ที่ผ่านคำถามกู้คืนแล้วของบัญชีนี้และยังไม่หมดอายุ หรือ null
     *
     * สถานะที่เขียนไว้ตอนเป็นบัญชีอื่นต้องใช้กับบัญชีนี้ไม่ได้
     */
    public static function recoverKey(int $userId): ?string
    {
        if (!isset($_SESSION['safe_recover']['key'], $_SESSION['safe_recover']['until'])) return null;

        if ((int)($_SESSION['safe_recover']['user'] ?? 0) !== $userId) {
            unset($_SESSION['safe_recover']);
            return null;
        }

        if ((int)$_SESSION['safe_recover']['until'] <= time()) {
            unset($_SESSION['safe_recover']);
            return null;
        }

        $dk = base64_decode((string)$_SESSION['safe_recover']['key'], true);
        if ($dk === false || strlen($dk) !== 32) {
            unset($_SESSION['safe_recover']);
            return null;
        }
        return $dk;
    }

    /**
     * ล้างสถานะกู้คืนหลังตั้ง PIN ใหม่เสร็จ
     */
    public static function clearRecover(): void
    {
        unset($_SESSION['safe_recover']);
    }

    /**
     * แปลงเวลา lock ในอนาคตเป็น string หรือ null เมื่อไม่มี/ผ่านไปแล้ว
     */
    private static function futureLock(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') return null;
        $ts = strtotime($value);
        return ($ts !== false && $ts > time()) ? $value : null;
    }

    /**
     * คำตอบ 429 เมื่อถูกล็อกอยู่ พร้อมเวลาเปิดให้ลองใหม่
     */
    private static function lockedResponse(string $kind, string $until): array
    {
        $ts = strtotime($until) ?: time();
        $message = $kind === 'pin'
            ? 'ใส่ PIN ผิดหลายครั้ง ลองใหม่ได้เวลา ' . date('H:i', $ts) . ' น.'
            : 'ตอบคำถามผิดหลายครั้ง ลองใหม่ได้เวลา ' . date('H:i', $ts) . ' น.';

        return [
            'status' => 429,
            'error'  => $message,
            'until'  => date('c', $ts),
        ];
    }

    /**
     * คำตอบ 422 เมื่อผิดแต่ยังไม่ถึงเพดาน พร้อมจำนวนครั้งที่เหลือ
     */
    private static function wrongResponse(string $kind, int $attemptsLeft): array
    {
        $message = $kind === 'pin'
            ? 'PIN ไม่ถูก เหลืออีก ' . $attemptsLeft . ' ครั้งก่อนพัก 15 นาที'
            : 'คำตอบไม่ถูก เหลืออีก ' . $attemptsLeft . ' ครั้งก่อนพัก 1 ชั่วโมง';

        return [
            'status'        => 422,
            'error'         => $message,
            'attempts_left' => $attemptsLeft,
        ];
    }
}
