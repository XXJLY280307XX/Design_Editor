<?php
declare(strict_types=1);

final class Auth {
    const COOKIE = 'de_session';
    const TTL    = 604800; // 7 days

    private static function b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    private static function unb64(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/')); }

    public static function signJwt(int $uid): string {
        $h = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $p = self::b64(json_encode(['uid' => $uid, 'exp' => time() + self::TTL]));
        return "$h.$p." . self::b64(hash_hmac('sha256', "$h.$p", env('JWT_SECRET'), true));
    }

    public static function verifyJwt(string $t): ?int {
        $parts = explode('.', $t);
        if (count($parts) !== 3) { return null; }
        [$h, $p, $s] = $parts;
        if (!hash_equals(self::b64(hash_hmac('sha256', "$h.$p", env('JWT_SECRET'), true)), $s)) { return null; }
        $claims = json_decode(self::unb64($p), true);
        if (!is_array($claims) || ($claims['exp'] ?? 0) < time()) { return null; }
        return (int)$claims['uid'];
    }

    public static function setCookie(int $uid): string {
        $jwt = self::signJwt($uid);
        setcookie(self::COOKIE, $jwt, [
            'expires' => time() + self::TTL, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => (($_SERVER['HTTPS'] ?? '') === 'on') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
        ]);
        return $jwt;
    }

    public static function clearCookie(): void {
        setcookie(self::COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }

    private static function bearer(): string {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        return preg_match('/^Bearer\s+(.+)$/i', $h, $m) ? trim($m[1]) : '';
    }

    /** Dashboard auth: session cookie (needs CSRF header on writes) or Bearer JWT. */
    public static function requireUser(): int {
        $bearer = self::bearer();
        if ($bearer !== '' && !str_starts_with($bearer, 'dk_')) {
            $uid = self::verifyJwt($bearer);
            if ($uid) { return $uid; }
        }
        $cookie = $_COOKIE[self::COOKIE] ?? '';
        $uid = $cookie !== '' ? self::verifyJwt($cookie) : null;
        if (!$uid) { throw new HttpError(401, 'Not signed in'); }
        if ($_SERVER['REQUEST_METHOD'] !== 'GET' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'design-editor') {
            throw new HttpError(403, 'Missing CSRF header');   // cookie-authenticated writes must come from our own JS
        }
        return $uid;
    }

    public static function hashKey(string $k): string { return hash('sha256', $k); }
    public static function newApiKey(): string { return 'dk_' . bin2hex(random_bytes(24)); }

    /** Plugin auth: X-API-Key: dk_… or Authorization: Bearer dk_… */
    public static function requireApiKey(): int {
        $k = $_SERVER['HTTP_X_API_KEY'] ?? self::bearer();
        if (!str_starts_with($k, 'dk_')) { throw new HttpError(401, 'Missing API key'); }
        $row = Db::one('SELECT id, user_id FROM api_keys WHERE key_hash=? AND revoked_at IS NULL', [self::hashKey($k)]);
        if (!$row) { throw new HttpError(401, 'Invalid API key'); }
        Db::run('UPDATE api_keys SET last_used_at = NOW() WHERE id=?', [$row['id']]);
        return (int)$row['user_id'];
    }
}
