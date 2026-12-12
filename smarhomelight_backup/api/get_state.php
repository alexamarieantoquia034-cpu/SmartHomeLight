<?php
/**
 * API: current state of all lights (used by the dashboard auto-refresh).
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();

$devices = get_devices();

$online = 0;
$lightsOn = 0;
$totalWatts = 0.0;
foreach ($devices as $d) {
    if ($d['online']) { $online++; }
    // Count lights by the hardware-reported state (shown_on), so the headline
    // tiles reflect what the LED is actually doing rather than a stale request.
    if ($d['shown_on']) {
        $lightsOn++;
        $totalWatts += $d['watts'];
    }
}

json_response([
    'ok'         => true,
    'server_time' => date('c'),
    'summary'    => [
        'total'      => count($devices),
        'online'     => $online,
        'lights_on'  => $lightsOn,
        'total_watts' => round($totalWatts, 2),
    ],
    'devices'    => $devices,
]);