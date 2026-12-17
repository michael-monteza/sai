<?php
declare(strict_types=1);

namespace Saip;

/**
 * Signed licence file (Phase 1). The vendor signs a small JSON document with an Ed25519 private key (tools/licence-issue.php); the platform
 * only holds the public key (config/licence-public.key, or the SAIP_LICENCE_PUBLIC_KEY environment variable). A company without a licence file
 * behaves exactly as before: only the module switches of Licensing apply and there is no asset limit.
 *
 * File: {"v":1,"payload":"<base64 of the JSON payload>","signature":"<base64 detached signature of the payload bytes>"}
 * Payload: licence_id, company (must equal the company name), modules[], asset_limit (null = unlimited), issued_at, expires_at (null = no expiry), grace_days (0-90).
 * Version 2 (2.4.0) adds, all optional: edition, features{module:[feature]} (omitted module = all its features), limits{managed_assets,discovered_assets,collectors,users,api_tokens}
 * (null/omitted = unlimited; asset_limit stays as the managed-assets limit), trial (bool), after_expiry ("read_only" | "off"), note. A v1 file (or a v2 file that names a 2.3.x module such as
 * "assets") keeps working: old names expand to the modules that replaced them (Licensing::expand). Files are signed with the same key and format; v is 1 or 2.
 * While active or in grace, only the listed modules work (and the company's own switches still apply); after the grace, every licensed module is off but the
 * core (users, companies, audit, settings) stays reachable so a new file can be installed. Assets that count against the limit are managed assets that are not disposed or retired.
 */
final class Licence
{
    private static array $cache = [];

    public static function publicKey(): ?string
    {
        $b = (string)getenv('SAIP_LICENCE_PUBLIC_KEY');
        if ($b === '' && is_file(SAIP_ROOT . '/config/licence-public.key')) $b = trim((string)file_get_contents(SAIP_ROOT . '/config/licence-public.key'));
        if ($b === '') return null;
        $raw = base64_decode($b, true);
        return $raw !== false && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $raw : null;
    }

    /** Signs a payload; used by tools/licence-issue.php and the tests. @param string $secret raw secret key */
    public static function sign(array $payload, string $secret): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return json_encode(['v' => isset($payload['edition']) || isset($payload['features']) || isset($payload['limits']) || isset($payload['trial']) || isset($payload['after_expiry']) ? 2 : 1, 'payload' => base64_encode($json), 'signature' => base64_encode(sodium_crypto_sign_detached($json, $secret))], JSON_UNESCAPED_SLASHES);
    }

    /** Checks the signature and the fields. @return array<string,mixed> the payload */
    public static function verify(string $file, ?string $pub = null): array
    {
        $pub ??= self::publicKey();
        if ($pub === null) throw new ApiException(409, 'no_licence_key', 'No licence verification key is installed on this server (config/licence-public.key).');
        $f = json_decode($file, true);
        if (!is_array($f) || !in_array($f['v'] ?? null, [1, 2], true) || !is_string($f['payload'] ?? null) || !is_string($f['signature'] ?? null)) throw new ApiException(422, 'invalid_licence', 'This is not a licence file.');
        $json = base64_decode($f['payload'], true); $sig = base64_decode($f['signature'], true);
        if ($json === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($sig, $json, $pub)) throw new ApiException(422, 'invalid_licence', 'The licence signature is not valid.');
        $p = json_decode($json, true);
        if (!is_array($p)) throw new ApiException(422, 'invalid_licence', 'The licence content is not valid.');
        return self::check($p);
    }

    private static function date(mixed $v, bool $nullable): ?string
    {
        if ($v === null && $nullable) return null;
        $d = is_string($v) ? \DateTime::createFromFormat('!Y-m-d', $v) : false;
        if (!$d || $d->format('Y-m-d') !== $v) throw new ApiException(422, 'invalid_licence', 'The licence has an invalid date.');
        return $v;
    }

    private static function check(array $p): array
    {
        $id = $p['licence_id'] ?? null; $co = $p['company'] ?? null; $mods = $p['modules'] ?? null; $lim = $p['asset_limit'] ?? null; $grace = $p['grace_days'] ?? 0;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) || !is_string($co) || $co === '' || mb_strlen($co) > 150) throw new ApiException(422, 'invalid_licence', 'The licence content is not valid.');
        if (!is_array($mods) || $mods !== array_values(array_unique(array_filter($mods, 'is_string')))) throw new ApiException(422, 'invalid_licence', 'The licence lists modules in a form that is not valid.');
        $resolved = Licensing::expand($mods, $unknown);
        if ($unknown) throw new ApiException(422, 'invalid_licence', 'The licence lists an unknown module: ' . implode(', ', array_slice($unknown, 0, 3)) . '.');
        if ($lim !== null && (!is_int($lim) || $lim < 0 || $lim > 10000000)) throw new ApiException(422, 'invalid_licence', 'The licence has an invalid asset limit.');
        if (!is_int($grace) || $grace < 0 || $grace > 90) throw new ApiException(422, 'invalid_licence', 'The licence has an invalid grace period.');
        $limits = self::limits($p['limits'] ?? null, $lim);
        $features = self::features2($p['features'] ?? null, $resolved);
        $after = $p['after_expiry'] ?? 'off';
        if (!in_array($after, ['off', 'read_only'], true)) throw new ApiException(422, 'invalid_licence', 'The licence has an invalid after-expiry behaviour.');
        return ['licence_id' => $id, 'company' => $co, 'modules' => $resolved, 'listed' => $mods, 'edition' => isset($p['edition']) && is_string($p['edition']) ? mb_substr($p['edition'], 0, 40) : null, 'features' => $features, 'limits' => $limits, 'trial' => !empty($p['trial']), 'extended' => !empty($p['extended']), 'trial_of' => self::ref($p['trial_of'] ?? null), 'converted_from' => self::ref($p['converted_from'] ?? null), 'after_expiry' => $after, 'asset_limit' => $limits['managed_assets'], 'issued_at' => self::date($p['issued_at'] ?? null, false), 'expires_at' => self::date($p['expires_at'] ?? null, true), 'grace_days' => $grace, 'note' => isset($p['note']) && is_string($p['note']) ? mb_substr($p['note'], 0, 200) : null];
    }

    private static function ref(mixed $v): ?string
    {
        if ($v === null) return null;
        if (!is_string($v) || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $v)) throw new ApiException(422, 'invalid_licence', 'The licence has an invalid lineage reference.');
        return $v;
    }

    /** Counted limits; the v1 asset_limit is the managed-assets limit. @return array<string,?int> */
    private static function limits(mixed $in, mixed $assetLimit): array
    {
        $out = array_fill_keys(Licensing::limitKeys(), null);
        if ($in !== null && !is_array($in)) throw new ApiException(422, 'invalid_licence', 'The licence has invalid limits.');
        foreach ((array)$in as $k => $v) {
            if (!array_key_exists($k, $out) || ($v !== null && (!is_int($v) || $v < 0 || $v > 10000000))) throw new ApiException(422, 'invalid_licence', 'The licence has an invalid limit.');
            $out[$k] = $v;
        }
        if ($assetLimit !== null) $out['managed_assets'] = $out['managed_assets'] === null ? $assetLimit : min($out['managed_assets'], $assetLimit);
        return $out;
    }

    /** @param list<string> $resolved @return array<string,list<string>> module => the features it grants (only for modules that restrict them) */
    private static function features2(mixed $in, array $resolved): array
    {
        if ($in === null) return [];
        if (!is_array($in)) throw new ApiException(422, 'invalid_licence', 'The licence has invalid features.');
        $out = [];
        foreach ($in as $m => $list) {
            $def = Licensing::modules()[$m]['features'] ?? null;
            if ($def === null || !is_array($list) || array_diff($list, $def) || !in_array($m, $resolved, true)) throw new ApiException(422, 'invalid_licence', 'The licence has an invalid feature list.');
            $out[$m] = array_values(array_unique($list));
        }
        return $out;
    }

    /** Features a licence restricts, per module; a module that is absent grants all of its features. @return array<string,list<string>> */
    public static function features(int $tenant): array
    {
        $c = self::current($tenant);
        return $c && in_array($c['state'], ['active', 'grace'], true) ? $c['payload']['features'] : [];
    }

    /** A counted limit of the licence (null = none). Only enforced while the licence is active or in grace. */
    public static function limit(int $tenant, string $key): ?int
    {
        $c = self::current($tenant);
        return $c && in_array($c['state'], ['active', 'grace'], true) ? ($c['payload']['limits'][$key] ?? null) : null;
    }

    public static function flush(int $tenant): void { unset(self::$cache[$tenant]); Licensing::flush($tenant); }

    /** The installed licence with its state, or null when the company has none. state: active, grace, expired, unverified (no key, or the key no longer matches). */
    public static function current(int $tenant): ?array
    {
        if (array_key_exists($tenant, self::$cache)) return self::$cache[$tenant];
        $row = Db::one('SELECT licence_id, file_json, uploaded_by, uploaded_at FROM tenant_licences WHERE tenant_id = ?', [$tenant]);
        if (!$row) return self::$cache[$tenant] = null;
        try { $p = self::verify((string)$row['file_json']); } catch (ApiException) { return self::$cache[$tenant] = ['state' => 'unverified', 'licence_id' => $row['licence_id'], 'uploaded_by' => $row['uploaded_by'], 'uploaded_at' => $row['uploaded_at'], 'payload' => null, 'days_left' => null]; }
        $left = $p['expires_at'] === null ? null : (int)floor((strtotime($p['expires_at'] . ' 00:00:00 UTC') - strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC')) / 86400);
        $state = $left === null || $left >= 0 ? 'active' : (-$left <= $p['grace_days'] ? 'grace' : 'expired');
        return self::$cache[$tenant] = ['state' => $state, 'licence_id' => $p['licence_id'], 'uploaded_by' => $row['uploaded_by'], 'uploaded_at' => $row['uploaded_at'], 'payload' => $p, 'days_left' => $left];
    }

    /** Modules the licence allows, or null when it has no effect (no licence, or unverifiable). Expired: none. @return list<string>|null */
    public static function allowedModules(int $tenant): ?array
    {
        $c = self::current($tenant);
        if (!$c || $c['state'] === 'unverified') return null;
        return $c['state'] === 'expired' && ($c['payload']['after_expiry'] ?? 'off') !== 'read_only' ? [] : $c['payload']['modules'];
    }

    /** True when the licence has run out and its terms say to keep the data readable: modules stay on for reads, every change to a licensed module is refused. */
    public static function readOnly(int $tenant): bool
    {
        $c = self::current($tenant);
        return $c && $c['state'] === 'expired' && ($c['payload']['after_expiry'] ?? 'off') === 'read_only';
    }

    /** Trial summary for the banner and wrap-up: null when the company has no trial licence. Counts are against the licence limits. */
    public static function trial(int $tenant): ?array
    {
        $c = self::current($tenant);
        if (!$c || !($c['payload']['trial'] ?? false)) return null;
        $p = $c['payload']; $l = $p['limits'];
        $use = ['managed_assets' => self::used($tenant), 'users' => (int)Db::val('SELECT COUNT(*) FROM admin_users WHERE tenant_id = ?', [$tenant]), 'collectors' => (int)Db::val("SELECT COUNT(*) FROM collectors WHERE tenant_id = ? AND status <> 'revoked'", [$tenant]), 'api_tokens' => (int)Db::val('SELECT COUNT(*) FROM api_tokens WHERE tenant_id = ? AND revoked = 0', [$tenant])];
        $lim = []; foreach ($use as $k => $n) if (($l[$k] ?? null) !== null) $lim[$k] = ['used' => $n, 'limit' => $l[$k]];
        $d = $c['days_left'];
        return ['state' => $c['state'], 'days_left' => $d, 'expires_at' => $p['expires_at'], 'extended' => $p['extended'], 'after_expiry' => $p['after_expiry'], 'limits' => $lim,
            'warn' => $d === null ? null : ($d <= 1 ? 1 : ($d <= 7 ? 7 : ($d <= 14 ? 14 : null)))];
    }

    public static function used(int $tenant): int
    {
        return (int)Db::val("SELECT COUNT(*) FROM assets WHERE tenant_id = ? AND state = 'managed' AND lifecycle_status NOT IN ('disposed','retired')", [$tenant]);
    }

    /** @return array<string,mixed> for the Modules page and the dashboard */
    public static function status(int $tenant): array
    {
        $c = self::current($tenant); $used = self::used($tenant);
        if (!$c) return ['installed' => false, 'state' => 'none', 'assets_used' => $used, 'key_installed' => self::publicKey() !== null, 'licence_required' => Licensing::required($tenant)];
        $p = $c['payload'];
        return ['installed' => true, 'licence_required' => Licensing::required($tenant), 'state' => $c['state'], 'licence_id' => $c['licence_id'], 'uploaded_by' => $c['uploaded_by'], 'uploaded_at' => $c['uploaded_at'], 'key_installed' => self::publicKey() !== null,
            'company' => $p['company'] ?? null, 'modules' => $p['modules'] ?? [], 'edition' => $p['edition'] ?? null, 'features' => $p['features'] ?? new \stdClass(), 'limits' => $p['limits'] ?? new \stdClass(), 'trial' => $p['trial'] ?? false, 'extended' => $p['extended'] ?? false, 'trial_of' => $p['trial_of'] ?? null, 'converted_from' => $p['converted_from'] ?? null, 'after_expiry' => $p['after_expiry'] ?? 'off', 'asset_limit' => $p['asset_limit'] ?? null, 'issued_at' => $p['issued_at'] ?? null, 'expires_at' => $p['expires_at'] ?? null, 'grace_days' => $p['grace_days'] ?? 0, 'days_left' => $c['days_left'],
            'note' => $p['note'] ?? null, 'assets_used' => $used, 'assets_left' => isset($p['asset_limit']) ? max(0, $p['asset_limit'] - $used) : null];
    }

    /** Installs a licence file for a company. Replacing one is allowed; the company name in the file must match. */
    public static function install(int $tenant, string $file, string $by): array
    {
        $p = self::verify($file);
        $name = (string)Db::val('SELECT name FROM tenants WHERE id = ?', [$tenant]);
        if (mb_strtolower(trim($p['company'])) !== mb_strtolower(trim($name))) throw new ApiException(422, 'invalid_licence', 'This licence was issued for "' . $p['company'] . '", not for this company.');
        if ($p['expires_at'] !== null && gmdate('Y-m-d', strtotime($p['expires_at'] . ' UTC') + $p['grace_days'] * 86400) < gmdate('Y-m-d')) throw new ApiException(422, 'invalid_licence', 'This licence has already expired.');
        Db::run('INSERT INTO tenant_licences (tenant_id, licence_id, file_json, uploaded_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE licence_id = VALUES(licence_id), file_json = VALUES(file_json), uploaded_by = VALUES(uploaded_by), uploaded_at = UTC_TIMESTAMP()', [$tenant, $p['licence_id'], $file, $by]);
        self::flush($tenant);
        if ($p['converted_from'] !== null) Trial::converted($tenant, $p, $by);
        return $p;
    }

    public static function remove(int $tenant): void { Db::run('DELETE FROM tenant_licences WHERE tenant_id = ?', [$tenant]); self::flush($tenant); }

    /** Refuses to add beyond a counted limit of the licence (collectors, users, api_tokens). Existing records are never touched. */
    public static function assertCount(int $tenant, string $key, int $used, int $adding, string $what): void
    {
        $lim = self::limit($tenant, $key);
        if ($lim !== null && $used + $adding > $lim) throw new ApiException(409, 'licence_limit', "The licence allows $lim $what and $used are in use. Ask for a larger licence, or remove some you no longer need.");
    }

    /** Refuses new managed assets beyond the licence limit. Existing assets are never touched, so lowering a limit only stops growth. */
    public static function assertRoom(int $tenant, int $adding): void
    {
        $c = self::current($tenant);
        if (!$c || !in_array($c['state'], ['active', 'grace'], true) || ($lim = $c['payload']['asset_limit']) === null) return;
        $used = self::used($tenant);
        if ($used + $adding > $lim) throw new ApiException(409, 'licence_limit', "The licence allows $lim managed assets and $used are in use; this would add $adding. Ask for a larger licence, or dispose of or retire assets you no longer manage.");
    }
}
