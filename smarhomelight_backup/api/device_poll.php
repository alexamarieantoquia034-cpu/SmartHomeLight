<?php
/**
 * API: ESP32 long-poll endpoint.
 *
 * GET  /api/device_poll.php?key=DEVICE_KEY&ldr=1830&room_dark=1&rssi=-55&ip=192.168.1.50
 *
 * The device authenticates with its device_key, sends its LDR reading and
 * liveness info, and receives queued commands plus the desired state.
 *
 * Response JSON:
 *   { "ok":true, "server_time":"...",
 *     "commands":[ {"id":1,"status":"pending","command":"set_state","payload":{...}} ],
 *     "desired": { "is_on":1,"brightness":100,"color":[255,214,175],"mode":"white","op_mode":"auto" },
 *     "op_mode":"auto", "poll_interval":5 }
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

$key = trim((string)($_GET['key'] ?? ''));
if ($key === '') {
    json_response(['ok' => false, 'error' => 'Missing device key'], 401);
}

$device = get_device_by_key($key);
if (!$device) {
    json_response(['ok' => false, 'error' => 'Unknown device key'], 401);
}

$deviceId = (int)$device['id'];

// ---- 1. Refresh device liveness info + latest LDR reading ---------------
// The poll runs every few seconds, so storing the LDR here (when the device
// sends it) keeps the sensor value on the dashboard effectively live.
$ldrSql = '';
$ldrParams = [];
if (isset($_GET['ldr']) && $_GET['ldr'] !== '') {
    $ldrSql = ', ldr = ?';
    $ldrParams[] = clamp_int($_GET['ldr'], 0, 4095);
    if (isset($_GET['room_dark']) && $_GET['room_dark'] !== '') {
        $ldrSql .= ', room_dark = ?';
        $ldrParams[] = clamp_int($_GET['room_dark'], 0, 1);
    }
}
$stmt = db()->prepare(
    'UPDATE devices SET last_seen = NOW(), rssi = ?, ip_address = ?, is_online = 1'
    . $ldrSql . ' WHERE id = ?'
);
$stmt->execute(array_merge([
    (int)($_GET['rssi'] ?? $device['rssi']),
    substr((string)($_GET['ip'] ?? ''), 0, 45),
], $ldrParams, [$deviceId]));

// ---- 1b. Due schedules are executed HERE, server-side, on every poll ------
// This is what makes schedules browser-independent: the ESP32 polls every
// ~5 s even when nobody has a dashboard open, so a due schedule fires within
// seconds of its time. cron/run_schedules.php (Windows Task Scheduler) runs
// the same helper as a second runner - the atomic last_run claim inside
// run_due_schedules() guarantees no duplicate execution when both hit the
// same minute or when the ESP32 reconnects and polls twice in a row.
// Fires BEFORE commands are handed over, so a schedule that fires right now
// is delivered to the device in this very response.
run_due_schedules($deviceId);

// Re-read the device so the op_mode / room_dark used below reflect any
// schedule that just fired (it switches the device to 'schedule' mode).
$device = get_device_by_key($key);
if (!$device) {
    json_response(['ok' => false, 'error' => 'Unknown device key'], 401);
}
$deviceId = (int)$device['id'];

// ---- 2. The device reports its CURRENT state ---------------------
// NOTE: this is deliberately NOT written to light_state. light_state holds
// the DESIRED state (what the user asked for). If we stored the device's
// status here, a device that is still catching up would erase the user's
// command before it was ever delivered. The device's real status lives in
// the devices.actual_* columns and is updated by device_heartbeat.php.

// ---- 3. Mark previously acknowledged commands as done ------------------------
// Only mark as 'done' after we receive explicit acknowledgment from the ESP32.
// Do NOT mark 'sent' commands as 'done' merely because another poll or heartbeat arrived.
db()->prepare("UPDATE commands SET status='done', executed_at=NOW()
              WHERE device_id = ? AND status = 'acknowledged'")->execute([$deviceId]);

// ---- 4. Hand over any pending commands ------------------------------------
$stmt = db()->prepare(
    "SELECT id, command, payload, status FROM commands
      WHERE device_id = ? AND status IN ('pending','sent')
      ORDER BY id ASC LIMIT 10"
);
$stmt->execute([$deviceId]);
$commands = $stmt->fetchAll();

foreach ($commands as &$c) {
    $c['payload'] = json_decode((string)$c['payload'], true) ?: new stdClass();
    // Include the current status so the ESP32 knows if a command is pending, sent, done, or acknowledged
    $c['status'] = (string)($c['status'] ?? 'pending');
}
unset($c);

if ($commands) {
    $ids = array_column($commands, 'id');
    $in  = implode(',', array_map('intval', $ids));
    db()->prepare("UPDATE commands SET status='sent' WHERE id IN ($in) AND status='pending'")->execute();
}

// ---- 5. Return the authoritative desired state ----------------------------
ensure_state_row($deviceId);
$stmt = db()->prepare('SELECT * FROM light_state WHERE device_id = ?');
$stmt->execute([$deviceId]);
$state = $stmt->fetch() ?: [];

$opMode = in_array($device['op_mode'] ?? 'auto', ['auto','manual','schedule'], true)
    ? ($device['op_mode'] ?? 'auto') : 'auto';

// ---- Manual ownership: PERSISTS until the user or a schedule changes it -----
// Previously this endpoint flipped manual -> auto after 60 s, which meant the
// LDR took the relay back and overrode the user's ON/OFF - that was the core
// "manual mode doesn't work" bug. Manual now stays manual until:
//   * the user clicks an Auto/Manual/Schedule button (light_action.php
//     action=op_mode), or
//   * a schedule fires (run_due_schedules() moves the device to 'schedule').
// The LDR therefore never overrides a manual or scheduled state, no matter
// how long the page is left open or how many times the ESP32 reconnects.
// The mode change reaches the ESP32 on its very next poll (<= 5 s), which is
// also what survives page refreshes and Wi-Fi dropouts: mode + desired state
// both live in MySQL, and the firmware re-applies them after any reboot.

// In Auto mode the LDR owns the relay: desired state follows the sensor,
// not a possibly-stale light_state row. In Manual/Schedule the dashboard
// desired state is authoritative.
if ($opMode === 'auto') {
    $isOnDesired = (int)(!empty($device['room_dark']) ? 1 : 0);
} else {
    $isOnDesired = (int)($state['is_on'] ?? 0);
}

$desired = [
    'is_on'      => $isOnDesired,
    'brightness' => (int)($state['brightness'] ?? 0),
    'color'      => [
        (int)($state['color_r'] ?? 255),
        (int)($state['color_g'] ?? 214),
        (int)($state['color_b'] ?? 175),
    ],
    'mode'       => $state['mode'] ?? 'white',
    // Operating mode (Auto/Manual/Schedule) - ESP follows this.
    'op_mode'    => $opMode,
];

json_response([
    'ok'          => true,
    'server_time' => date('c'),
    'commands'    => $commands,
    'desired'     => $desired,
    'op_mode'     => $desired['op_mode'],
    'poll_interval' => (int)setting('poll_interval', app_config('poll_interval')),
]);

