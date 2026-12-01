<?php
// Finds hotspot user profiles whose Mikhmon scripts are older than the ones this Mikhmon writes, and
// rewrites them. Scripts from before RouterOS 7.10 cut the new 2026-08-01 date at fixed places, so on
// RouterOS 7 their sales get owner "202-01" (reports show 0) and voucher expiry can go wrong. A profile
// counts as outdated when the scripts rebuilt from its own settings (the ":put" header Mikhmon writes)
// differ from the ones on the router. Scripts with commands Mikhmon never writes are left alone.
require_once __DIR__ . '/routeros_compat.php';

// mikhmon_v3_profile_header reads the settings Mikhmon keeps at the start of an on-login script
// (:put (",remc,2000,6h,2500,,Disable,")), or returns null when the script is not Mikhmon's.
function mikhmon_v3_profile_header($onLogin)
{
    $onLogin = ltrim((string) $onLogin);
    if (strpos($onLogin, ':put (",') !== 0) {
        return null;
    }
    $end = strpos($onLogin, '")', 6);
    if ($end === false) {
        return null;
    }
    $fields = explode(',', substr($onLogin, 6, $end - 6));
    if (count($fields) < 7) {
        return null;
    }
    $mode = trim($fields[1]);
    $mode = $mode === '' ? '0' : $mode;
    $price = trim($fields[2]);
    $sellingPrice = trim($fields[4]);
    $lock = trim($fields[6]);
    return array(
        'mode' => $mode,
        'price' => $price === '' ? '0' : $price,
        'validity' => trim($fields[3]),
        'selling_price' => $sellingPrice === '' ? '0' : $sellingPrice,
        'lock' => $lock === '' ? 'Disable' : $lock,
    );
}

// mikhmon_v3_script_is_mikhmon_only reports whether a script runs only commands Mikhmon writes itself,
// so rewriting it cannot drop something the owner added (a Telegram notice, a log line).
function mikhmon_v3_script_is_mikhmon_only($source)
{
    $source = (string) $source;
    if (preg_match('/:(?:execute|global|log|parse)\b/', $source) === 1) {
        return false;
    }
    preg_match_all('/(?:^|[\s\[;{(])\/([a-z][a-z0-9-]*)(?:\s+([a-z][a-z0-9-]*))?(?:\s+([a-z][a-z0-9-]*))?/', $source, $matches, PREG_SET_ORDER);
    // Older Mikhmon scripts shorten /system scheduler to /sys sch.
    $allowed = array('ip hotspot user', 'ip hotspot active', 'system scheduler', 'sys sch', 'system script add', 'system clock get');
    foreach ($matches as $match) {
        $path = trim($match[1] . ' ' . (isset($match[2]) ? $match[2] : '') . ' ' . (isset($match[3]) ? $match[3] : ''));
        $ok = false;
        foreach ($allowed as $prefix) {
            if (strpos($path . ' ', $prefix . ' ') === 0) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            return false;
        }
    }
    return true;
}

// mikhmon_v3_profile_upgrade_check compares one profile (and its expiry monitor, the scheduler named
// after it) with the scripts this Mikhmon would write. Status is "current", "outdated" or "manual";
// profiles without a Mikhmon header return null because Mikhmon does not manage them.
function mikhmon_v3_profile_upgrade_check(array $profile, $scheduler)
{
    $name = isset($profile['name']) ? (string) $profile['name'] : '';
    $onLogin = isset($profile['on-login']) ? (string) $profile['on-login'] : '';
    $header = mikhmon_v3_profile_header($onLogin);
    if ($header === null || trim($name) === '') {
        return null;
    }
    $result = array(
        'id' => isset($profile['.id']) ? (string) $profile['.id'] : '',
        'name' => $name,
        'status' => 'current',
        'reason' => '',
        'on_login' => '',
        'monitor' => '',
        'monitor_id' => is_array($scheduler) && isset($scheduler['.id']) ? (string) $scheduler['.id'] : '',
        'monitor_changed' => false,
        'on_login_changed' => false,
    );
    try {
        $config = mikhmon_v3_expiration_mode_config($header['mode']);
        $result['on_login'] = mikhmon_v3_profile_onlogin_source($header['mode'], $header['price'], $header['validity'], $header['selling_price'], $header['lock'], $name);
        if ($config['monitor']) {
            $result['monitor'] = mikhmon_v3_profile_expiration_monitor_source($name, $config['action']);
        }
    } catch (InvalidArgumentException $error) {
        $result['status'] = 'manual';
        $result['reason'] = 'unreadable';
        return $result;
    }

    $currentMonitor = is_array($scheduler) && isset($scheduler['on-event']) ? (string) $scheduler['on-event'] : '';
    $result['on_login_changed'] = $result['on_login'] !== $onLogin;
    $result['monitor_changed'] = $result['monitor'] !== '' && $result['monitor'] !== $currentMonitor;
    if (!$result['on_login_changed'] && !$result['monitor_changed']) {
        return $result;
    }
    if (($result['on_login_changed'] && !mikhmon_v3_script_is_mikhmon_only($onLogin))
        || ($result['monitor_changed'] && $currentMonitor !== '' && !mikhmon_v3_script_is_mikhmon_only($currentMonitor))) {
        $result['status'] = 'manual';
        $result['reason'] = 'custom';
        return $result;
    }
    $result['status'] = 'outdated';
    return $result;
}

// mikhmon_v3_profile_upgrade_scan checks every hotspot user profile on the router.
function mikhmon_v3_profile_upgrade_scan($API)
{
    $profiles = $API->comm('/ip/hotspot/user/profile/print', array('.proplist' => '.id,name,on-login'));
    $schedulers = $API->comm('/system/scheduler/print', array('.proplist' => '.id,name,on-event'));
    $byName = array();
    foreach (is_array($schedulers) ? $schedulers : array() as $scheduler) {
        if (is_array($scheduler) && isset($scheduler['name']) && !isset($byName[$scheduler['name']])) {
            $byName[(string) $scheduler['name']] = $scheduler;
        }
    }
    $out = array();
    foreach (is_array($profiles) ? $profiles : array() as $profile) {
        if (!is_array($profile) || !isset($profile['.id'])) {
            continue;
        }
        $name = isset($profile['name']) ? (string) $profile['name'] : '';
        $check = mikhmon_v3_profile_upgrade_check($profile, isset($byName[$name]) ? $byName[$name] : null);
        if ($check !== null) {
            $out[] = $check;
        }
    }
    return $out;
}

// mikhmon_v3_profile_upgrade_outdated keeps the profiles that need rewriting or a manual look.
function mikhmon_v3_profile_upgrade_outdated(array $checks)
{
    return array_values(array_filter($checks, function ($check) {
        return $check['status'] !== 'current';
    }));
}

// mikhmon_v3_profile_upgrade_apply rewrites the outdated profiles among $ids (all outdated ones when
// $ids is null) and returns the names it updated. Only the on-login script and the expiry monitor's
// script change; a missing monitor is added the way saving the profile adds it.
function mikhmon_v3_profile_upgrade_apply($API, $ids = null)
{
    $updated = array();
    foreach (mikhmon_v3_profile_upgrade_scan($API) as $check) {
        if ($check['status'] !== 'outdated' || ($ids !== null && !in_array($check['id'], $ids, true))) {
            continue;
        }
        if ($check['on_login_changed']) {
            $API->comm('/ip/hotspot/user/profile/set', array('.id' => $check['id'], 'on-login' => $check['on_login']));
        }
        if ($check['monitor_changed']) {
            if ($check['monitor_id'] !== '') {
                $API->comm('/system/scheduler/set', array('.id' => $check['monitor_id'], 'on-event' => $check['monitor']));
            } else {
                $API->comm('/system/scheduler/add', array(
                    'name' => $check['name'],
                    'start-time' => '0' . rand(1, 5) . ':' . rand(10, 59) . ':' . rand(10, 59),
                    'interval' => '00:02:' . rand(10, 59),
                    'on-event' => $check['monitor'],
                    'disabled' => 'no',
                    'comment' => 'Monitor Profile ' . $check['name'],
                ));
            }
        }
        $updated[] = $check['name'];
    }
    return $updated;
}
