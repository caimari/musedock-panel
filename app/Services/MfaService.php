<?php
namespace MuseDockPanel\Services;

class MfaService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(int $length = 32): string
    {
        $length = max(16, min(64, $length));
        $secret = '';
        $max = strlen(self::BASE32_ALPHABET) - 1;
        for ($i = 0; $i < $length; $i++) {
            $secret .= self::BASE32_ALPHABET[random_int(0, $max)];
        }
        return $secret;
    }

    public static function buildOtpAuthUri(string $issuer, string $account, string $secret): string
    {
        $label = rawurlencode($issuer . ':' . $account);
        return 'otpauth://totp/' . $label
            . '?secret=' . rawurlencode($secret)
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=6&period=30';
    }

    public static function verifyCode(string $secret, string $code, int $window = 1): bool
    {
        return self::matchStep($secret, $code, $window) !== null;
    }

    /**
     * Auditoría 2026-11-30: como verifyCode(), pero un código solo vale una vez por admin.
     * Se guarda el último paso temporal (30 s) aceptado y se rechazan los pasos <= a él,
     * así un código visto u oído no se puede reutilizar dentro de la ventana de ±30 s.
     * Almacén: storage/state/mfa-step-<id> (0600), sin cambiar el esquema de la BD.
     */
    public static function verifyCodeOnce(int $adminId, string $secret, string $code, int $window = 1): bool
    {
        $step = self::matchStep($secret, $code, $window);
        if ($step === null) {
            return false;
        }
        if ($adminId <= 0) {
            return true;
        }

        $dir = dirname(__DIR__, 2) . '/storage/state';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $file = $dir . '/mfa-step-' . $adminId;
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            // Sin almacén no se bloquea el acceso: se acepta como antes (verifyCode).
            return true;
        }
        @chmod($file, 0600);
        try {
            flock($fh, LOCK_EX);
            $last = (int)trim((string)stream_get_contents($fh));
            if ($step <= $last) {
                return false;
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string)$step);
            fflush($fh);
            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Paso temporal (time/30) cuyo código coincide, o null. */
    private static function matchStep(string $secret, string $code, int $window): ?int
    {
        $secret = strtoupper(trim($secret));
        $code = preg_replace('/\s+/', '', trim($code));
        if ($secret === '' || !preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        $slice = (int)floor(time() / 30);
        for ($i = -$window; $i <= $window; $i++) {
            $expected = self::totpAt($secret, $slice + $i);
            if (hash_equals($expected, $code)) {
                return $slice + $i;
            }
        }
        return null;
    }

    private static function totpAt(string $secret, int $timeSlice): string
    {
        $key = self::base32Decode($secret);
        if ($key === '') {
            return '000000';
        }

        $binaryTime = pack('N*', 0, $timeSlice);
        $hash = hash_hmac('sha1', $binaryTime, $key, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $segment = substr($hash, $offset, 4);
        $value = unpack('N', $segment)[1] & 0x7FFFFFFF;
        $otp = $value % 1000000;
        return str_pad((string)$otp, 6, '0', STR_PAD_LEFT);
    }

    private static function base32Decode(string $input): string
    {
        $input = strtoupper(trim($input));
        $input = preg_replace('/[^A-Z2-7]/', '', $input) ?? '';
        if ($input === '') {
            return '';
        }

        $alphabetMap = array_flip(str_split(self::BASE32_ALPHABET));
        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        foreach (str_split($input) as $char) {
            if (!isset($alphabetMap[$char])) {
                continue;
            }
            $buffer = ($buffer << 5) | $alphabetMap[$char];
            $bitsLeft += 5;

            while ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }
}

