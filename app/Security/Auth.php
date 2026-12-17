<?php
declare(strict_types=1);

namespace Saip\Security;

use Psr\Http\Message\ServerRequestInterface;
use Saip\{ApiException, Audit, Db, RateLimiter};

/** Console sign-in: sessions, lockout, password policy, tenant scoping. */
final class Auth
{
    public static function isHttps(ServerRequestInterface $r): bool
    {
        $h = $r->getServerParams()['HTTPS'] ?? '';
        return $h !== '' && $h !== 'off';
    }

    /** Origin (or Referer) of an unsafe request must match the host it was sent to. Absent headers are allowed (non-browser clients still need the token). */
    public static function sameOrigin(ServerRequestInterface $r): bool
    {
        $origin = $r->getHeaderLine('Origin');
        $src = $origin !== '' ? $origin : $r->getHeaderLine('Referer');
        if ($src === '') return true;
        $p = parse_url($src);
        if (!$p || empty($p['host'])) return false;
        $host = $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        return strcasecmp($host, $r->getUri()->getHost() . ($r->getUri()->getPort() ? ':' . $r->getUri()->getPort() : '')) === 0
            || strcasecmp($host, $r->getHeaderLine('Host')) === 0;
    }

    /** Session hardening: __Host- cookie over HTTPS, HttpOnly, SameSite=Strict, strict mode, idle + absolute timeouts. */
    public static function startSession(bool $https): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        session_name($https ? '__Host-saip_sid' : 'saip_sid');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();
        $now = time();
        $idle = (int)Rbac::setting('idle_timeout_minutes', 480) * 60;
        $abs = (int)Rbac::setting('absolute_timeout_hours', 12) * 3600;
        if ((isset($_SESSION['last']) && $now - $_SESSION['last'] > $idle) || (isset($_SESSION['born']) && $now - $_SESSION['born'] > $abs)) {
            self::logout();
            session_start();
        }
        $_SESSION['last'] = $now;
        $_SESSION['born'] ??= $now;
    }

    /** Argon2id where available, bcrypt otherwise. */
    public static function hashPassword(string $pw): string
    {
        return password_hash($pw, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }

    /** @return array<string,mixed>|null the signed-in, active user */
    public static function user(): ?array
    {
        $id = $_SESSION['uid'] ?? null;
        $u = $id ? Db::one('SELECT id, tenant_id, username, display_name, email, role, password_changed_at FROM admin_users WHERE id = ? AND active = 1', [$id]) : null;
        if ($u && !self::sessionAlive((int)$u['id'])) { self::logout(); return null; }
        // A password change or reset ends every session created before it.
        if ($u && $u['password_changed_at'] && ($_SESSION['born'] ?? 0) < strtotime($u['password_changed_at'] . ' UTC')) {
            self::logout();
            return null;
        }
        return $u;
    }

    private static function sid(): string { return hash('sha256', session_id()); }

    /** A session row marked revoked ends that session. A session with no row (signed in before 2.4.0) stays valid. Last-seen is refreshed once a minute. */
    private static function sessionAlive(int $uid): bool
    {
        $r = Db::one('SELECT id, revoked, last_seen FROM user_sessions WHERE sid_hash = ? AND user_id = ?', [self::sid(), $uid]);
        if (!$r) return true;
        if ((int)$r['revoked'] === 1) return false;
        if (strtotime($r['last_seen'] . ' UTC') < time() - 60) Db::run('UPDATE user_sessions SET last_seen = UTC_TIMESTAMP() WHERE id = ?', [$r['id']]);
        return true;
    }

    /** @return list<array<string,mixed>> the user's sessions that are still valid, newest first; the current one is flagged */
    public static function sessions(int $uid): array
    {
        $rows = Db::all('SELECT id, sid_hash, ip, user_agent, created_at, last_seen FROM user_sessions WHERE user_id = ? AND revoked = 0 AND created_at > UTC_TIMESTAMP() - INTERVAL 12 HOUR ORDER BY id DESC', [$uid]);
        foreach ($rows as &$r) { $r['current'] = hash_equals($r['sid_hash'], self::sid()); unset($r['sid_hash']); }
        return $rows;
    }

    public static function revokeSession(int $uid, int $id): bool { return Db::run('UPDATE user_sessions SET revoked = 1 WHERE id = ? AND user_id = ? AND sid_hash <> ?', [$id, $uid, self::sid()]) > 0; }
    public static function revokeOthers(int $uid): int { return Db::run('UPDATE user_sessions SET revoked = 1 WHERE user_id = ? AND revoked = 0 AND sid_hash <> ?', [$uid, self::sid()]); }

    public static function csrf(): string { return $_SESSION['csrf'] ?? ''; }

    /** @throws ApiException on lockout / rate limit. Returns the user row on success, null on bad credentials. */
    public static function login(string $username, string $password, string $ip): ?array
    {
        RateLimiter::hit('login:' . $ip, 10);
        $u = Db::one('SELECT * FROM admin_users WHERE username = ? AND active = 1', [$username]);
        if ($u && $u['locked_until'] && strtotime($u['locked_until'] . ' UTC') > time()) {
            Audit::log($username, 'login_blocked', null, ['reason' => 'locked'], $u['tenant_id'] !== null ? (int)$u['tenant_id'] : null);
            throw new ApiException(423, 'account_locked', 'This account is temporarily locked after repeated failed sign-ins. Try again later.');
        }
        $hash = $u['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';   // constant-ish time
        if (!password_verify($password, $hash) || !$u) {
            if ($u) {
                $max = (int)Rbac::setting('max_failed_logins', 5);
                $n = (int)$u['failed_logins'] + 1;
                Db::run('UPDATE admin_users SET failed_logins = ?, locked_until = IF(? >= ?, UTC_TIMESTAMP() + INTERVAL ? MINUTE, locked_until) WHERE id = ?',
                    [$n, $n, $max, (int)Rbac::setting('lockout_minutes', 15), $u['id']]);
            }
            Audit::log($username, 'login_failed', null, null, $u && $u['tenant_id'] !== null ? (int)$u['tenant_id'] : null);
            return null;
        }
        if (password_needs_rehash($u['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
            Db::run('UPDATE admin_users SET password_hash = ? WHERE id = ?', [self::hashPassword($password), $u['id']]);
        }
        if (!(int)$u['local_login']) {   // this account may only sign in with Google
            Audit::log($u['username'], 'login_failed', null, ['reason' => 'password sign-in disabled'], $u['tenant_id'] !== null ? (int)$u['tenant_id'] : null);
            return null;
        }
        if ((int)$u['mfa_enabled'] === 1) {   // password is right; the second step finishes the sign-in
            $_SESSION['mfa_uid'] = (int)$u['id']; $_SESSION['mfa_until'] = time() + 300;
            return ['mfa_pending' => true] + $u;
        }
        self::establish($u, $ip, 'password');
        return $u;
    }

    /** Second step of sign-in: a code from the authenticator app, or one of the one-time recovery codes. @return array|null the user on success */
    public static function completeMfa(string $code, string $ip): ?array
    {
        $uid = (int)($_SESSION['mfa_uid'] ?? 0);
        if (!$uid || (int)($_SESSION['mfa_until'] ?? 0) < time()) { unset($_SESSION['mfa_uid'], $_SESSION['mfa_until']); return null; }
        RateLimiter::hit('mfa:' . $uid, 10);
        $u = Db::one('SELECT * FROM admin_users WHERE id = ? AND active = 1 AND mfa_enabled = 1', [$uid]);
        if (!$u) return null;
        if ($u['locked_until'] && strtotime($u['locked_until'] . ' UTC') > time()) throw new ApiException(423, 'account_locked', 'This account is temporarily locked after repeated failed sign-ins. Try again later.');
        $ok = self::checkSecondFactor($u, $code);
        if (!$ok) {
            $n = (int)$u['failed_logins'] + 1;
            Db::run('UPDATE admin_users SET failed_logins = ?, locked_until = IF(? >= ?, UTC_TIMESTAMP() + INTERVAL ? MINUTE, locked_until) WHERE id = ?', [$n, $n, (int)Rbac::setting('max_failed_logins', 5), (int)Rbac::setting('lockout_minutes', 15), $u['id']]);
            Audit::log($u['username'], 'login_failed', null, ['reason' => 'second step'], $u['tenant_id'] !== null ? (int)$u['tenant_id'] : null);
            return null;
        }
        unset($_SESSION['mfa_uid'], $_SESSION['mfa_until']);
        self::establish($u, $ip, 'password+mfa');
        return $u;
    }

    /** True for a valid authenticator code (each time step works once) or an unused recovery code (which is then spent). */
    public static function checkSecondFactor(array $u, string $code): bool
    {
        $secret = Secrets::decrypt($u['mfa_secret_enc'] ?? null);
        if ($secret) { $step = Totp::verify($secret, $code, $u['mfa_last_step'] !== null ? (int)$u['mfa_last_step'] : null); if ($step !== null) { Db::run('UPDATE admin_users SET mfa_last_step = ? WHERE id = ?', [$step, $u['id']]); return true; } }
        $codes = json_decode((string)($u['mfa_recovery_json'] ?? '[]'), true) ?: [];
        $norm = strtolower(preg_replace('/[^a-z0-9]/i', '', $code));
        foreach ($codes as $i => $h) if (strlen($norm) === 10 && password_verify($norm, $h)) { unset($codes[$i]); Db::run('UPDATE admin_users SET mfa_recovery_json = ? WHERE id = ?', [json_encode(array_values($codes)), $u['id']]); Audit::log($u['username'], 'mfa_recovery_used', null, ['left' => count($codes)], $u['tenant_id'] !== null ? (int)$u['tenant_id'] : null); return true; }
        return false;
    }

    /** Starts the authenticated session for a verified user (password or Google). */
    public static function establish(array $u, string $ip, string $method): void
    {
        session_regenerate_id(true);          // fixation defence
        $_SESSION['born'] = time();
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        $_SESSION['tenant_id'] = $u['tenant_id'] !== null ? (int)$u['tenant_id'] : (int)(Db::val("SELECT id FROM tenants WHERE status = 'active' ORDER BY id LIMIT 1") ?? 0);
        Db::run('UPDATE admin_users SET last_login = UTC_TIMESTAMP(), last_login_ip = ?, failed_logins = 0, locked_until = NULL WHERE id = ?', [$ip, $u['id']]);
        Db::run('INSERT INTO user_sessions (user_id, sid_hash, ip, user_agent) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE revoked = 0, last_seen = UTC_TIMESTAMP()', [$u['id'], self::sid(), $ip, mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)]);
        $max = $u['tenant_id'] !== null ? Db::val('SELECT max_sessions FROM tenants WHERE id = ?', [$u['tenant_id']]) : null;
        if ($max) Db::run('UPDATE user_sessions SET revoked = 1 WHERE user_id = ? AND revoked = 0 AND id NOT IN (SELECT id FROM (SELECT id FROM user_sessions WHERE user_id = ? AND revoked = 0 ORDER BY id DESC LIMIT ' . (int)$max . ') k)', [$u['id'], $u['id']]);
        Audit::log($u['username'], $method === 'google' ? 'login_google' : 'login', null, ['role' => $u['role'], 'method' => $method], $u['tenant_id'] !== null ? (int)$u['tenant_id'] : null);
    }

    public static function logout(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
    }

    public static function tenantId(array $u): int
    {
        $tid = $u['role'] === 'super_admin' ? (int)($_SESSION['tenant_id'] ?? 0) : (int)$u['tenant_id'];
        if ($tid <= 0 || !Db::val("SELECT 1 FROM tenants WHERE id = ? AND status = 'active'", [$tid])) {
            throw new ApiException(409, 'no_tenant', 'No active company is selected. Create one under Companies.');
        }
        return $tid;
    }

    public static function switchTenant(int $tenantId): void
    {
        if (!Db::val('SELECT 1 FROM tenants WHERE id = ?', [$tenantId])) throw new ApiException(404, 'not_found', 'Unknown company.');
        $_SESSION['tenant_id'] = $tenantId;
    }

    private const COMMON = ['password', 'password1', 'password12', 'password123', 'password1234', 'passw0rd', 'p@ssw0rd', 'p@ssword', 'qwerty', 'qwerty123', 'qwertyuiop', 'letmein', 'welcome', 'welcome1', 'welcome123', 'admin', 'admin123', 'administrator', 'iloveyou', 'monkey', 'dragon', 'abc123', '123456', '12345678', '123456789', '1234567890', '111111', 'changeme', 'changeme123', 'summer2024', 'summer2025', 'winter2024', 'winter2025', 'spring2025', 'autumn2025', 'letmein123', 'trustno1', 'sunshine', 'football', 'baseball', 'master', 'shadow', 'superman', 'service', 'serviceit', 'argus', 'saip', 'tempo123'];

    /** True when the address is in the comma/space separated list of IPv4 addresses, IPv4 CIDR ranges or IPv6 addresses. An empty list allows everyone. */
    public static function ipAllowed(?string $list, string $ip): bool
    {
        $items = array_values(array_filter(preg_split('/[\s,;]+/', (string)$list)));
        if (!$items) return true;
        foreach ($items as $it) {
            if (strcasecmp($it, $ip) === 0) return true;
            if (!preg_match('~^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$~', $it, $m) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) continue;
            $bits = (int)$m[2]; if ($bits > 32) continue; $mask = $bits === 0 ? 0 : ((0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF);
            if (((ip2long($ip) & 0xFFFFFFFF) & $mask) === ((ip2long($m[1]) & 0xFFFFFFFF) & $mask)) return true;
        }
        return false;
    }

    /** Refuses a password that is on the built-in list of common passwords, or that this user used recently (the last 5). */
    public static function checkPasswordHistory(string $pw, ?int $userId): void
    {
        $norm = strtolower(preg_replace('/[^a-z0-9@]/i', '', $pw));
        foreach (self::COMMON as $c) if ($norm === $c || (strlen($c) >= 6 && strlen($norm) <= strlen($c) + 3 && str_starts_with($norm, $c))) throw new ApiException(422, 'validation_failed', 'That password is too common. Choose a longer, less predictable one.', ['password' => 'common']);
        if ($userId) foreach (Db::all('SELECT hash FROM password_history WHERE user_id = ? ORDER BY id DESC LIMIT 5', [$userId]) as $r) if (password_verify($pw, $r['hash'])) throw new ApiException(422, 'validation_failed', 'You used that password recently. Choose a new one.', ['password' => 'reused']);
    }

    public static function rememberPassword(int $userId, string $hash): void
    {
        Db::run('INSERT INTO password_history (user_id, hash) VALUES (?,?)', [$userId, $hash]);
        Db::run('DELETE FROM password_history WHERE user_id = ? AND id NOT IN (SELECT id FROM (SELECT id FROM password_history WHERE user_id = ? ORDER BY id DESC LIMIT 5) k)', [$userId, $userId]);
    }

    /** Throws 422 unless the password meets policy. */
    public static function checkPassword(string $pw, string $username = ''): void
    {
        $min = (int)Rbac::setting('password_min_length', 12);
        if (strlen($pw) < $min) throw new ApiException(422, 'validation_failed', "Password must be at least $min characters.", ['password' => 'too short']);
        if ($username !== '' && stripos($pw, $username) !== false) throw new ApiException(422, 'validation_failed', 'Password must not contain the username.', ['password' => 'weak']);
        if (count(array_filter([preg_match('/[a-z]/', $pw), preg_match('/[A-Z]/', $pw), preg_match('/\d/', $pw), preg_match('/[^A-Za-z0-9]/', $pw)])) < 3) {
            throw new ApiException(422, 'validation_failed', 'Use at least three of: lowercase, uppercase, digits, symbols.', ['password' => 'weak']);
        }
    }
}
