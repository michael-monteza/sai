<?php
declare(strict_types=1);

namespace Saip;

/** Trial wrap-up: the production readiness checklist run before a trial is converted, and the start-of-production snapshot taken when it is. */
final class Trial
{
    /** @return list<array{key:string,label:string,ok:bool,detail:string}> */
    public static function readiness(int $t): array
    {
        $c = static fn (string $sql): int => (int)Db::val($sql, [$t]);
        $users = $c('SELECT COUNT(*) FROM admin_users WHERE tenant_id = ?'); $tokens = $c('SELECT COUNT(*) FROM api_tokens WHERE tenant_id = ? AND revoked = 0');
        $pending = $c("SELECT COUNT(*) FROM collectors WHERE tenant_id = ? AND status = 'pending'"); $suspended = $c("SELECT COUNT(*) FROM collectors WHERE tenant_id = ? AND status IN ('suspended','revoked')");
        $priv = $c('SELECT COUNT(*) FROM privacy_profiles WHERE tenant_id = ?'); $snap = $c('SELECT COUNT(*) FROM compliance_snapshots WHERE tenant_id = ?');
        $admins = $c("SELECT COUNT(*) FROM admin_users WHERE tenant_id = ? AND role = 'it_admin' AND active = 1");
        return [
            ['key' => 'users', 'label' => 'Remove test users', 'ok' => $users <= 3, 'detail' => "$users console account(s). Disable or delete accounts that were only for the trial."],
            ['key' => 'tokens', 'label' => 'Revoke trial API tokens', 'ok' => $tokens === 0, 'detail' => "$tokens active API token(s). Create new ones for production."],
            ['key' => 'collectors', 'label' => 'Review agents', 'ok' => $pending === 0, 'detail' => "$pending agent(s) waiting for approval, $suspended suspended or revoked. Revoke any you do not recognise."],
            ['key' => 'enrollment', 'label' => 'Regenerate the enrollment key and require manual approval', 'ok' => !Config::get('auto_authorize', false), 'detail' => Config::get('auto_authorize', false) ? 'Automatic agent approval is on (config auto_authorize).' : 'Automatic approval is off. Regenerate the enrollment key under Companies before rolling out to production.'],
            ['key' => 'admins', 'label' => 'Keep at least two administrators', 'ok' => $admins >= 2, 'detail' => "$admins active IT administrator(s)."],
            ['key' => 'privacy', 'label' => 'Confirm the Data Privacy Act role and DPO details', 'ok' => $priv > 0, 'detail' => $priv ? 'Privacy profile recorded.' : 'No privacy profile yet (Privacy registers).'],
            ['key' => 'snapshot', 'label' => 'Start-of-production compliance snapshot', 'ok' => $snap > 0, 'detail' => $snap ? "$snap snapshot(s) exist." : 'One is taken automatically when the production licence is installed.'],
        ];
    }

    /** Called when a licence that converts a trial is installed. Never blocks the installation. */
    public static function converted(int $t, array $payload, string $by): void
    {
        try { Snapshots::take($t, 'Start of production', 'manual', $by); } catch (\Throwable) {}
        Audit::log($by, 'trial_converted', (string)Db::val('SELECT name FROM tenants WHERE id = ?', [$t]), ['from' => $payload['converted_from'], 'licence_id' => $payload['licence_id']], $t);
    }
}
