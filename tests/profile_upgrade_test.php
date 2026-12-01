<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/profile_upgrade.php';

function upgrade_assert_same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . '.');
    }
}

// The scripts the original Mikhmon v3 (laksa19) wrote, which cut RouterOS 7 ISO dates at fixed places.
function legacy_onlogin(string $mode, string $price, string $validity, string $sprice, string $lockLabel, string $name): string
{
    $lock = $lockLabel === 'Enable' ? '; :local mac $"mac-address"; /ip hotspot user set mac-address=$mac [find where name=$user]' : '';
    if ($mode === '0') {
        return ':put (",,' . $price . ',,,noexp,' . $lockLabel . ',")' . $lock;
    }
    $record = '; :local mac $"mac-address"; :local time [/system clock get time ]; /system script add name="$date-|-$time-|-$user-|-' . $price . '-|-$address-|-$mac-|-' . $validity . '-|-' . $name . '-|-$comment" owner="$month$year" source="$date" comment="mikhmon"';
    $onlogin = ':put (",' . $mode . ',' . $price . ',' . $validity . ',' . $sprice . ',,' . $lockLabel . ',"); {:local comment [ /ip hotspot user get [/ip hotspot user find where name="$user"] comment]; :local ucode [:pic $comment 0 2]; :if ($ucode = "vc" or $ucode = "up" or $comment = "") do={ :local date [ /system clock get date ];:local year [ :pick $date 7 11 ];:local month [ :pick $date 0 3 ]; /sys sch add name="$user" disable=no start-date=$date interval="' . $validity . '"; :delay 5s; :local exp [ /sys sch get [ /sys sch find where name="$user" ] next-run]; :local getxp [len $exp]; :if ($getxp = 15) do={ :local d [:pic $exp 0 6]; :local t [:pic $exp 7 16]; :local s ("/"); :local exp ("$d$s$year $t"); /ip hotspot user set comment="$exp" [find where name="$user"];}; :if ($getxp = 8) do={ /ip hotspot user set comment="$date $exp" [find where name="$user"];}; :if ($getxp > 15) do={ /ip hotspot user set comment="$exp" [find where name="$user"];};:delay 5s; /sys sch remove [find where name="$user"]';
    $withRecord = $mode === 'remc' || $mode === 'ntfc';
    return $onlogin . ($withRecord ? $record : '') . $lock . '}}';
}

function legacy_monitor(string $name, string $mode): string
{
    return ':local dateint do={:local montharray ( "jan","feb","mar","apr","may","jun","jul","aug","sep","oct","nov","dec" );:local days [ :pick $d 4 6 ];:local month [ :pick $d 0 3 ];:local year [ :pick $d 7 11 ];:local monthint ([ :find $montharray $month]);:local month ($monthint + 1);:if ( [len $month] = 1) do={:local zero ("0");:return [:tonum ("$year$zero$month$days")];} else={:return [:tonum ("$year$month$days")];}}; :local timeint do={ :local hours [ :pick $t 0 2 ]; :local minutes [ :pick $t 3 5 ]; :return ($hours * 60 + $minutes) ; }; :local date [ /system clock get date ]; :local time [ /system clock get time ]; :local today [$dateint d=$date] ; :local curtime [$timeint t=$time] ; :foreach i in [ /ip hotspot user find where profile="' . $name . '" ] do={ :local comment [ /ip hotspot user get $i comment]; :local name [ /ip hotspot user get $i name]; :local gettime [:pic $comment 12 20]; :if ([:pic $comment 3] = "/" and [:pic $comment 6] = "/") do={:local expd [$dateint d=$comment] ; :local expt [$timeint t=$gettime] ; :if (($expd < $today and $expt < $curtime) or ($expd < $today and $expt > $curtime) or ($expd = $today and $expt < $curtime)) do={ [ /ip hotspot user ' . $mode . ' $i ]; [ /ip hotspot active remove [find where user=$name] ];}}}';
}

upgrade_assert_same(
    array('mode' => 'remc', 'price' => '2000', 'validity' => '6h', 'selling_price' => '2500', 'lock' => 'Disable'),
    mikhmon_v3_profile_header(legacy_onlogin('remc', '2000', '6h', '2500', 'Disable', '6-JAM')),
    'The header must give back the profile settings.'
);
upgrade_assert_same(null, mikhmon_v3_profile_header(':log info "hello"'), 'A script without the Mikhmon header is not Mikhmon\'s.');
upgrade_assert_same(null, mikhmon_v3_profile_header(''), 'An empty on-login is not Mikhmon\'s.');

// An old laksa19 profile with its monitor: outdated on both scripts, rebuilt from the same settings.
$legacy = mikhmon_v3_profile_upgrade_check(
    array('.id' => '*1', 'name' => '6-JAM', 'on-login' => legacy_onlogin('remc', '2000', '6h', '2500', 'Disable', '6-JAM')),
    array('.id' => '*A', 'name' => '6-JAM', 'on-event' => legacy_monitor('6-JAM', 'remove'))
);
upgrade_assert_same('outdated', $legacy['status'], 'An old Mikhmon profile must be outdated.');
upgrade_assert_same(true, $legacy['on_login_changed'] && $legacy['monitor_changed'], 'Both the on-login and the monitor must be rewritten.');
upgrade_assert_same(mikhmon_v3_profile_onlogin_source('remc', '2000', '6h', '2500', 'Disable', '6-JAM'), $legacy['on_login'], 'The new on-login must keep the profile settings.');
upgrade_assert_same(mikhmon_v3_profile_expiration_monitor_source('6-JAM', 'remove'), $legacy['monitor'], 'The new monitor must keep the expiry action.');
upgrade_assert_same('*A', $legacy['monitor_id'], 'The existing monitor must be reused.');

// Every old mode and the lock option must be rewritable.
foreach (array('rem', 'ntf', 'remc', 'ntfc', '0') as $mode) {
    foreach (array('Enable', 'Disable') as $lockLabel) {
        $check = mikhmon_v3_profile_upgrade_check(array('.id' => '*2', 'name' => 'p', 'on-login' => legacy_onlogin($mode, '1000', '1d', '1500', $lockLabel, 'p')), null);
        $expected = $mode === '0' && mikhmon_v3_profile_onlogin_source('0', '1000', '1d', '1500', $lockLabel, 'p') === legacy_onlogin($mode, '1000', '1d', '1500', $lockLabel, 'p') ? 'current' : 'outdated';
        upgrade_assert_same($expected, $check['status'], "Old $mode/$lockLabel profile status.");
    }
}

// A profile this Mikhmon wrote is current.
$current = mikhmon_v3_profile_upgrade_check(
    array('.id' => '*3', 'name' => '12-Jam', 'on-login' => mikhmon_v3_profile_onlogin_source('ntfc', '2500', '12h', '0', 'Enable', '12-Jam')),
    array('.id' => '*B', 'name' => '12-Jam', 'on-event' => mikhmon_v3_profile_expiration_monitor_source('12-Jam', 'set limit-uptime=1s'))
);
upgrade_assert_same('current', $current['status'], 'A profile with today\'s scripts must be current.');
upgrade_assert_same(true, mikhmon_v3_script_is_mikhmon_only(mikhmon_v3_profile_onlogin_source('ntfc', '2500', '12h', '0', 'Enable', '12-Jam')), 'Today\'s on-login must pass the command check.');
upgrade_assert_same(true, mikhmon_v3_script_is_mikhmon_only(mikhmon_v3_profile_expiration_monitor_source('12-Jam', 'remove')), 'Today\'s monitor must pass the command check.');

// A current on-login with a missing monitor gets the monitor added.
$noMonitor = mikhmon_v3_profile_upgrade_check(array('.id' => '*4', 'name' => 'd', 'on-login' => mikhmon_v3_profile_onlogin_source('rem', '5000', '1d', '0', 'Disable', 'd')), null);
upgrade_assert_same(array('outdated', false, true, ''), array($noMonitor['status'], $noMonitor['on_login_changed'], $noMonitor['monitor_changed'], $noMonitor['monitor_id']), 'A missing monitor must be added.');

// Custom code is never overwritten.
$custom = mikhmon_v3_profile_upgrade_check(array('.id' => '*5', 'name' => 'tg', 'on-login' => substr(legacy_onlogin('remc', '2000', '6h', '0', 'Disable', 'tg'), 0, -2) . '; /tool fetch url="https://api.telegram.org/bot/x" keep-result=no}}'), null);
upgrade_assert_same(array('manual', 'custom'), array($custom['status'], $custom['reason']), 'A script with a Telegram notice must be left for a manual look.');
$customMonitor = mikhmon_v3_profile_upgrade_check(
    array('.id' => '*6', 'name' => 'm', 'on-login' => mikhmon_v3_profile_onlogin_source('rem', '1000', '1d', '0', 'Disable', 'm')),
    array('.id' => '*C', 'name' => 'm', 'on-event' => legacy_monitor('m', 'remove') . '; :log info "expired"')
);
upgrade_assert_same('manual', $customMonitor['status'], 'A monitor with extra code must be left for a manual look.');

// Settings this Mikhmon cannot write again are left for a manual look.
$unreadable = mikhmon_v3_profile_upgrade_check(array('.id' => '*7', 'name' => 'x', 'on-login' => legacy_onlogin('remc', 'abc', '6h', '0', 'Disable', 'x')), null);
upgrade_assert_same(array('manual', 'unreadable'), array($unreadable['status'], $unreadable['reason']), 'A price that is not a number must be left for a manual look.');
upgrade_assert_same(null, mikhmon_v3_profile_upgrade_check(array('.id' => '*8', 'name' => 'default', 'on-login' => ''), null), 'A profile without Mikhmon scripts is not listed.');

upgrade_assert_same(array('6-JAM', 'tg'), array_column(mikhmon_v3_profile_upgrade_outdated(array($legacy, $current, $custom)), 'name'), 'Only profiles that need work are listed.');

// Applying rewrites outdated profiles only, through the scan.
final class UpgradeApiDouble
{
    public $calls = array();
    public $profiles = array();
    public $schedulers = array();

    public function comm($command, $args = array())
    {
        if ($command === '/ip/hotspot/user/profile/print') {
            return $this->profiles;
        }
        if ($command === '/system/scheduler/print') {
            return $this->schedulers;
        }
        $this->calls[] = array($command, $args);
        return array();
    }
}
$api = new UpgradeApiDouble();
$api->profiles = array(
    array('.id' => '*1', 'name' => '6-JAM', 'on-login' => legacy_onlogin('remc', '2000', '6h', '0', 'Disable', '6-JAM')),
    array('.id' => '*2', 'name' => 'new', 'on-login' => legacy_onlogin('ntf', '1000', '1d', '0', 'Disable', 'new')),
    array('.id' => '*3', 'name' => 'tg', 'on-login' => $custom['on_login'] . '; /tool fetch url="x"'),
    array('.id' => '*4', 'name' => 'default', 'on-login' => ''),
);
$api->schedulers = array(array('.id' => '*A', 'name' => '6-JAM', 'on-event' => legacy_monitor('6-JAM', 'remove')));
upgrade_assert_same(array('6-JAM'), mikhmon_v3_profile_upgrade_apply($api, array('*1', '*3', '*4')), 'Only the chosen outdated profiles are updated.');
upgrade_assert_same(array('/ip/hotspot/user/profile/set', '/system/scheduler/set'), array_column($api->calls, 0), 'The on-login and the existing monitor are set.');
upgrade_assert_same(array('.id' => '*A', 'on-event' => mikhmon_v3_profile_expiration_monitor_source('6-JAM', 'remove')), $api->calls[1][1], 'Only the monitor script changes, not its timing.');
$api->calls = array();
upgrade_assert_same(array('6-JAM', 'new'), mikhmon_v3_profile_upgrade_apply($api), 'Without a choice every outdated profile is updated.');
upgrade_assert_same('/system/scheduler/add', $api->calls[3][0], 'A missing monitor is added.');
upgrade_assert_same('Monitor Profile new', $api->calls[3][1]['comment'], 'The added monitor is named like saving the profile names it.');

echo "profile upgrade tests passed\n";
