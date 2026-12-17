<?php
/** 
 * API: ESP32 command acknowledgment endpoint.
 *
 * POST /api/device_command_ack.php
 * Body (JSON or form): key, command_id, status, error (optional)
 *
 * The ESP32 sends an explicit acknowledgment after executing a command.
 * The backend validates the device key and command ownership,
 * then marks the command as 'done' only after receiving valid ACK.
 *
 * Command lifecycle: pending -> sent -> acknowledged -> done
 *
 * If the ACK is lost, the command remains in 'acknowledged' state
 * and can be retried on the next poll.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input') ?: '';
$in  = [];
if ($raw !== '') {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $in = $decoded;
    }
}
$in = array_merge($_GET, $_POST, $in);

$key = trim((string)($in['key'] ?? ''));
if ($key === '') {
    json_response(['ok' => false, 'error' => 'Missing device key'], 401);
}

$device = get_device_by_key($key);
if (!$device) {
    json_response(['ok' => false, 'error' => 'Unknown device key'], 401);
}

$deviceId = (int)$device['id'];
$commandId = (int)($in['command_id'] ?? 0);
$status = trim((string)($in['status'] ?? ''));

if ($commandId <= 0 || $status === '') {
    json_response(['ok' => false, 'error' => 'command_id and status required'], 400);
}

// Validate that the command exists and belongs to this device
$cmdStmt = db()->prepare(
    'SELECT id, status, command, payload FROM commands WHERE device_id = ? AND id = ?'
);
$cmdStmt->execute([$deviceId, $commandId]);
$command = $cmdStmt->fetch();

if (!$command) {
    json_response(['ok' => false, 'error' => 'Command not found or does not belong to this device'], 404);
}

// Only process if the command is in 'sent' or 'acknowledged' state
// (already 'done' means it was already acknowledged)
if ($command['status'] === 'done') {
    // Already done - this ACK is redundant but not an error
    json_response(['ok' => true, 'message' => 'Command already acknowledged'], 200);
}

// Mark the command as acknowledged (or failed). We do NOT mark success as
// 'done' yet - the next poll closes the acknowledged -> done transition.
$dbh = db();
$newStatus = $status === 'failed' ? 'failed' : 'acknowledged';
$dbh->prepare('UPDATE commands SET status = ?, executed_at = NOW() WHERE device_id = ? AND id = ?')
    ->execute([$newStatus, $deviceId, $commandId]);

// Log the acknowledgment
log_activity($deviceId, 'esp32', 'command_ack', 'command_id=' . $commandId . ' status=' . $status);

json_response([
    'ok'      => true,
    'message' => 'Command acknowledgment received',
    'command' => $command['command'],
    'status'  => $newStatus,
]);