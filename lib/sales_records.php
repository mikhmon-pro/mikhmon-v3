<?php
// Sales records are /system/script entries named "date-|-time-|-user-|-price-|-..." with comment "mikhmon".
// The on-login script asks for owner="nov2026", but newer RouterOS 7 builds (7.24 at least) ignore
// owner= on /system/script/add and store the running user ("*sys") instead, so a month is matched
// against the owner, the record date (legacy "nov/26/2026" or ISO "2026-11-26") and the source date.

function mikhmon_v3_sales_in_month(array $records, $month)
{
    $month = strtolower(trim((string) $month));
    $months = array('jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec');
    $name = substr($month, 0, 3);
    $year = substr($month, 3);
    $index = array_search($name, $months, true);
    $valid = $index !== false && preg_match('/^\d{4}$/', $year) === 1;
    $isoPrefix = $valid ? sprintf('%s-%02d-', $year, $index + 1) : '';

    $inMonth = function ($date) use ($valid, $name, $year, $isoPrefix) {
        $date = strtolower(trim((string) $date));
        if (!$valid || $date === '') {
            return false;
        }
        if (strpos($date, $isoPrefix) === 0) {
            return true;
        }
        return strpos($date, $name . '/') === 0 && substr($date, -5) === '/' . $year;
    };

    $out = array();
    foreach ($records as $record) {
        if (!is_array($record)) {
            continue;
        }
        $owner = strtolower(trim(isset($record['owner']) ? (string) $record['owner'] : ''));
        $date = explode('-|-', isset($record['name']) ? (string) $record['name'] : '')[0];
        $source = isset($record['source']) ? $record['source'] : '';
        if (($month !== '' && $owner === $month) || $inMonth($date) || $inMonth($source)) {
            $out[] = $record;
        }
    }
    return $out;
}

// mikhmon_v3_sales_record_month returns the month a record's owner should read ("nov2026"), from
// the date in its name or its source, or "" when neither is a date.
function mikhmon_v3_sales_record_month($record)
{
    $months = array('jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec');
    $name = isset($record['name']) ? (string) $record['name'] : '';
    $dates = array(explode('-|-', $name)[0], isset($record['source']) ? (string) $record['source'] : '');
    foreach ($dates as $date) {
        $date = strtolower(trim($date));
        if (preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $date, $m) && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            return $months[(int) $m[2] - 1] . $m[1];
        }
        if (preg_match('/^([a-z]{3})\/\d{2}\/(\d{4})$/', $date, $m) && in_array($m[1], $months, true)) {
            return $m[1] . $m[2];
        }
    }
    return '';
}

// mikhmon_v3_sales_owner_fixes groups, by month, the ids of the records whose owner is not their month.
function mikhmon_v3_sales_owner_fixes(array $records)
{
    $fixes = array();
    foreach ($records as $record) {
        if (!is_array($record) || !isset($record['.id']) || !preg_match('/^\*[0-9A-Fa-f]+$/', (string) $record['.id'])) {
            continue;
        }
        if (strpos(isset($record['name']) ? (string) $record['name'] : '', '-|-') === false) {
            continue;
        }
        $month = mikhmon_v3_sales_record_month($record);
        if ($month === '' || trim(isset($record['owner']) ? (string) $record['owner'] : '') === $month) {
            continue;
        }
        $fixes[$month][] = (string) $record['.id'];
    }
    ksort($fixes);
    return $fixes;
}

// mikhmon_v3_fix_sales_owners sets each sales record's owner back to its month, so WinBox shows it and an
// older Mikhmon that finds a month's sales by owner sees them. Records already right cost nothing, and a
// failure is ignored: the reports here match by date anyway.
function mikhmon_v3_fix_sales_owners($API, array $records)
{
    foreach (mikhmon_v3_sales_owner_fixes($records) as $month => $ids) {
        foreach (array_chunk($ids, 200) as $chunk) {
            $reply = $API->comm('/system/script/set', array('.id' => implode(',', $chunk), 'owner' => $month));
            if (is_array($reply) && (isset($reply['!trap']) || isset($reply['!fatal']))) {
                return;
            }
        }
    }
}

// mikhmon_v3_month_sales_records reads the month's sales records from the router, fixing owners on the way.
function mikhmon_v3_month_sales_records($API, $month, $proplist = '')
{
    $query = array('?comment' => 'mikhmon');
    if ($proplist !== '') {
        $query['.proplist'] = $proplist;
    }
    $records = $API->comm('/system/script/print', $query);
    $records = is_array($records) ? $records : array();
    mikhmon_v3_fix_sales_owners($API, $records);
    return mikhmon_v3_sales_in_month($records, $month);
}
