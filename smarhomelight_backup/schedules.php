<?php
/**
 * Schedules - time based automation for each light.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

require_login();

$devices = get_devices();

// Handle create / delete / toggle from this page.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $deviceId = (int)($_POST['device_id'] ?? 0);
        $time     = (string)($_POST['time_of_day'] ?? '');
        $days     = (string)($_POST['days_of_week'] ?? '1111111');

        if ($deviceId > 0 && preg_match('/^\d{2}:\d{2}$/', $time) && preg_match('/^[01]{7}$/', $days)) {
            $label = trim((string)($_POST['label'] ?? 'Schedule')) ?: 'Schedule';
            $stmt = db()->prepare(
                'INSERT INTO schedules (device_id, label, time_of_day, days_of_week, is_on, brightness, color_r, color_g, color_b)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $deviceId, $label, $time . ':00', $days,
                clamp_int($_POST['is_on'] ?? 1, 0, 1),
                clamp_int($_POST['brightness'] ?? 100, 0, 100),
                clamp_channel($_POST['r'] ?? 255),
                clamp_channel($_POST['g'] ?? 214),
                clamp_channel($_POST['b'] ?? 175),
            ]);
            log_activity($deviceId, 'web', 'schedule_created', "$label at $time");
        }
        header('Location: ' . url('schedules.php'));
        exit;
    }

    if ($action === 'delete') {
        $stmt = db()->prepare('DELETE FROM schedules WHERE id = ?');
        $stmt->execute([(int)($_POST['id'] ?? 0)]);
        header('Location: ' . url('schedules.php'));
        exit;
    }

    if ($action === 'toggle') {
        $stmt = db()->prepare('UPDATE schedules SET enabled = 1 - enabled WHERE id = ?');
        $stmt->execute([(int)($_POST['id'] ?? 0)]);
        header('Location: ' . url('schedules.php'));
        exit;
    }

    if ($action === 'update') {
        // Edit an existing schedule - same validation as create.
        $id       = (int)($_POST['id'] ?? 0);
        $deviceId = (int)($_POST['device_id'] ?? 0);
        $time     = (string)($_POST['time_of_day'] ?? '');
        $days     = (string)($_POST['days_of_week'] ?? '');

        if ($id > 0 && $deviceId > 0 && preg_match('/^\d{2}:\d{2}$/', $time)
            && preg_match('/^[01]{7}$/', $days)) {
            $label = trim((string)($_POST['label'] ?? '')) ?: 'Schedule';
            $stmt = db()->prepare(
                'UPDATE schedules
                    SET device_id = ?, label = ?, time_of_day = ?, days_of_week = ?,
                        is_on = ?, brightness = ?, color_r = ?, color_g = ?, color_b = ?
                  WHERE id = ?'
            );
            $stmt->execute([
                $deviceId, $label, $time . ':00', $days,
                clamp_int($_POST['is_on'] ?? 1, 0, 1),
                clamp_int($_POST['brightness'] ?? 100, 0, 100),
                clamp_channel($_POST['r'] ?? 255),
                clamp_channel($_POST['g'] ?? 214),
                clamp_channel($_POST['b'] ?? 175),
                $id,
            ]);
            log_activity($deviceId, 'web', 'schedule_updated', "$label at $time");
        }
        header('Location: ' . url('schedules.php'));
        exit;
    }
}

$schedules = db()->query(
    'SELECT s.*, d.name AS device_name, d.room
       FROM schedules s
       JOIN devices d ON d.id = s.device_id
      ORDER BY s.time_of_day'
)->fetchAll();

$dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

// Editing an existing schedule via schedules.php?edit=ID - prefill the form.
$editId = (int)($_GET['edit'] ?? 0);
$edit   = null;
if ($editId > 0) {
    foreach ($schedules as $s) {
        if ((int)$s['id'] === $editId) { $edit = $s; break; }
    }
}
$labelOptions = ['Morning', 'Afternoon', 'Evening', 'Early Morning'];

render_header('Schedules', 'schedules');
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">

<!-- Schedules Page Header -->
<div class="schedules-page-header">
  <div class="schedules-header-content">
    <h1 class="schedules-title"><i class="fa-solid fa-clock"></i> Schedules</h1>
    <p class="schedules-subtitle">Automatically switch lights on or off at a set time</p>
  </div>
  <div class="schedules-header-stats">
    <div class="header-stat">
      <span class="stat-value"><?= count($schedules) ?></span>
      <span class="stat-label">Total</span>
    </div>
    <div class="header-stat">
      <span class="stat-value"><?= count(array_filter($schedules, fn($s) => $s['enabled'])) ?></span>
      <span class="stat-label">Active</span>
    </div>
  </div>
</div>

<div class="schedules-container">

<!-- Schedule Form Card -->
<div class="schedule-form-card">
  <div class="schedule-form-header">
    <h2>
      <i class="fa-solid <?= $edit ? 'fa-pen-to-square' : 'fa-plus-circle' ?>"></i>
      <?= $edit ? 'Edit Schedule' : 'Create New Schedule' ?>
    </h2>
  </div>
  
  <?php if ($devices): ?>
  <form method="post" action="<?= url('schedules.php') ?>" class="schedule-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="<?= $edit ? 'update' : 'create' ?>">
    <?php if ($edit): ?>
      <input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
    <?php endif; ?>
    
    <div class="form-grid">
      <label class="schedule-field">
        <span class="field-label"><i class="fa-solid fa-lightbulb"></i> Device</span>
        <select name="device_id" required class="schedule-select">
          <?php foreach ($devices as $d): ?>
            <option value="<?= (int)$d['id'] ?>"<?= ($edit && (int)$edit['device_id'] === (int)$d['id']) ? ' selected' : '' ?>>
              <?= e($d['name']) ?> (<?= e($d['room']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </label>

      <label class="schedule-field">
        <span class="field-label"><i class="fa-solid fa-tag"></i> Time Period</span>
        <select name="label" required class="schedule-select">
          <option value="" disabled <?= $edit ? '' : 'selected' ?>>Select Time Period</option>
          <?php foreach ($labelOptions as $lo): ?>
            <option value="<?= e($lo) ?>"<?= ($edit && $edit['label'] === $lo) ? ' selected' : '' ?>><?= e($lo) ?></option>
          <?php endforeach; ?>
          <?php if ($edit && !in_array($edit['label'], $labelOptions, true)): ?>
            <option value="<?= e($edit['label']) ?>" selected><?= e($edit['label']) ?></option>
          <?php endif; ?>
        </select>
      </label>

      <label class="schedule-field">
        <span class="field-label"><i class="fa-solid fa-clock"></i> Time</span>
        <input type="time" name="time_of_day" value="<?= $edit ? e(substr((string)$edit['time_of_day'], 0, 5)) : '07:00' ?>" required class="schedule-input">
      </label>

      <label class="schedule-field">
        <span class="field-label"><i class="fa-solid fa-toggle-on"></i> Action</span>
        <select name="is_on" required class="schedule-select">
          <option value="" disabled <?= $edit ? '' : 'selected' ?>>Select Action</option>
          <option value="1"<?= ($edit && (int)$edit['is_on'] === 1) ? ' selected' : '' ?>>Turn On</option>
          <option value="0"<?= ($edit && (int)$edit['is_on'] === 0) ? ' selected' : '' ?>>Turn Off</option>
        </select>
      </label>

      <label class="schedule-field">
        <span class="field-label"><i class="fa-solid fa-sun"></i> Brightness</span>
        <div class="brightness-input-group">
          <input type="range" name="brightness" min="0" max="100" value="<?= $edit ? (int)$edit['brightness'] : 100 ?>" class="brightness-slider" id="brightnessSlider">
          <span class="brightness-value" id="brightnessValue"><?= $edit ? (int)$edit['brightness'] : 100 ?>%</span>
        </div>
      </label>
    </div>

    <div class="schedule-field days-field">
      <span class="field-label"><i class="fa-solid fa-calendar-days"></i> Repeat Days</span>
      <div class="day-picker-modern">
        <?php for ($i = 0; $i < 7; $i++):
          $dayOn = $edit ? (((string)$edit['days_of_week'])[$i] === '1') : true; ?>
          <label class="day-toggle">
            <input type="checkbox" class="day-checkbox" data-index="<?= $i ?>"<?= $dayOn ? ' checked' : '' ?>>
            <span class="day-label"><?= $dayNames[$i] ?></span>
          </label>
        <?php endfor; ?>
        <input type="hidden" name="days_of_week" id="daysOfWeek" value="<?= $edit ? e($edit['days_of_week']) : '1111111' ?>">
      </div>
    </div>

    <div class="form-actions">
      <button class="btn-schedule btn-schedule-primary" type="submit">
        <i class="fa-solid <?= $edit ? 'fa-save' : 'fa-plus' ?>"></i>
        <?= $edit ? 'Save Changes' : 'Create Schedule' ?>
      </button>
      <?php if ($edit): ?>
        <a class="btn-schedule btn-schedule-ghost" href="<?= url('schedules.php') ?>">
          <i class="fa-solid fa-xmark"></i> Cancel
        </a>
      <?php endif; ?>
    </div>
  </form>
  <?php else: ?>
    <div class="empty-state">
      <i class="fa-solid fa-lightbulb"></i>
      <p>No devices found. Add a device first to create schedules.</p>
    </div>
  <?php endif; ?>
</div>

<!-- Schedules List Card -->
<div class="schedules-list-card">
  <div class="schedules-list-header">
    <h2><i class="fa-solid fa-list"></i> Active Schedules</h2>
  </div>

  <?php if ($schedules): ?>
    <div class="schedules-grid">
      <?php foreach ($schedules as $s): ?>
        <?php
          $daysActive = [];
          for ($i = 0; $i < 7; $i++) {
              if ($s['days_of_week'][$i] === '1') $daysActive[] = $dayNames[$i];
          }
          $daysDisplay = implode(', ', $daysActive);
        ?>
        <div class="schedule-card <?= $s['enabled'] ? '' : 'schedule-disabled' ?>">
          <div class="schedule-card-header">
            <div class="schedule-time">
              <i class="fa-solid fa-clock"></i>
              <span><?= date('g:i A', strtotime($s['time_of_day'])) ?></span>
            </div>
            <span class="schedule-badge schedule-badge-<?= $s['is_on'] ? 'on' : 'off' ?>">
              <i class="fa-solid <?= $s['is_on'] ? 'fa-lightbulb' : 'fa-power-off' ?>"></i>
              <?= $s['is_on'] ? 'Turn On' : 'Turn Off' ?>
            </span>
          </div>

          <div class="schedule-card-body">
            <div class="schedule-info-row">
              <span class="info-label">Label</span>
              <span class="info-value"><?= e($s['label']) ?></span>
            </div>
            <div class="schedule-info-row">
              <span class="info-label">Device</span>
              <span class="info-value"><?= e($s['device_name']) ?></span>
            </div>
            <div class="schedule-info-row">
              <span class="info-label">Days</span>
              <span class="info-value"><?= e($daysDisplay) ?></span>
            </div>
            <div class="schedule-info-row">
              <span class="info-label">Brightness</span>
              <span class="info-value"><?= (int)$s['brightness'] ?>%</span>
            </div>
            <?php if ($s['last_run']): ?>
            <div class="schedule-info-row">
              <span class="info-label">Last Run</span>
              <span class="info-value"><?= e(time_ago($s['last_run'])) ?></span>
            </div>
            <?php endif; ?>
          </div>

          <div class="schedule-card-actions">
            <button class="schedule-action-btn" onclick="runNow(<?= (int)$s['id'] ?>, this)" title="Run Now">
              <i class="fa-solid fa-play"></i>
            </button>
            <a class="schedule-action-btn" href="<?= url('schedules.php') ?>?edit=<?= (int)$s['id'] ?>" title="Edit">
              <i class="fa-solid fa-pen"></i>
            </a>
            <form method="post" action="<?= url('schedules.php') ?>" class="inline-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
              <button class="schedule-action-btn" type="submit" title="<?= $s['enabled'] ? 'Disable' : 'Enable' ?>">
                <i class="fa-solid <?= $s['enabled'] ? 'fa-toggle-on' : 'fa-toggle-off' ?>"></i>
              </button>
            </form>
            <form method="post" action="<?= url('schedules.php') ?>" class="inline-form" onsubmit="return confirm('Delete this schedule?')">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
              <button class="schedule-action-btn schedule-action-delete" type="submit" title="Delete">
                <i class="fa-solid fa-trash"></i>
              </button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <div class="empty-state">
      <i class="fa-solid fa-calendar-xmark"></i>
      <p>No schedules created yet. Add your first schedule above.</p>
    </div>
  <?php endif; ?>
</div>

<!-- Info Card -->
<div class="schedule-info-card">
  <div class="info-card-header">
    <i class="fa-solid fa-circle-info"></i>
    <h3>Automation Info</h3>
  </div>
  <p class="info-text">
    Schedules run automatically via ESP32 device polling (every ~5 seconds) and can optionally be triggered by a cron job for redundancy.
  </p>
  <details class="info-details">
    <summary>Windows Task Scheduler Setup</summary>
    <pre class="code-block">"C:\xampp\php\php.exe" "C:\xampp\htdocs\smarhomelight_backup\cron\run_schedules.php"</pre>
    <p class="info-text-small">Run this command once per minute for server-side schedule execution.</p>
  </details>
</div>

</div>

<script>
// Day picker functionality
document.querySelectorAll('.day-checkbox').forEach(box => {
  box.addEventListener('change', () => {
    const bits = Array.from(document.querySelectorAll('.day-checkbox'))
      .map(b => b.checked ? '1' : '0')
      .join('');
    document.getElementById('daysOfWeek').value = bits;
  });
});

// Brightness slider
const slider = document.getElementById('brightnessSlider');
const valueDisplay = document.getElementById('brightnessValue');
if (slider && valueDisplay) {
  slider.addEventListener('input', function() {
    valueDisplay.textContent = this.value + '%';
  });
}

// Run a schedule now via AJAX
async function runNow(id, btn) {
  var origDisabled = btn.disabled;
  btn.disabled = true;
  var origHtml = btn.innerHTML;
  btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i>';
  
  try {
    var body = new FormData();
    body.append('csrf', document.querySelector('input[name="csrf"]').value);
    body.append('action', 'run_now');
    body.append('id', id);
    
    var res = await fetch('api/schedule_action.php', {
      method: 'POST',
      body: body,
      credentials: 'same-origin'
    });
    
    if (res.status === 401 || (res.redirected && res.url.indexOf('login') !== -1)) {
      window.location.href = 'login.php';
      throw new Error('Session expired');
    }
    
    var text = await res.text();
    var json;
    try {
      json = text ? JSON.parse(text) : { ok: false, error: 'Empty response' };
    } catch (e) {
      throw new Error('Server returned invalid JSON: ' + text.substring(0, 200));
    }
    
    if (!json.ok) throw new Error(json.error || 'Schedule run failed');
    
    btn.innerHTML = '<i class="fa-solid fa-check"></i>';
    btn.classList.add('btn-ok');
    setTimeout(function () {
      btn.innerHTML = origHtml;
      btn.classList.remove('btn-ok');
      btn.disabled = false;
    }, 1200);
    
    // Refresh the page to show updated last_run
    setTimeout(function () { window.location.reload(); }, 800);
    
  } catch (err) {
    btn.innerHTML = origHtml;
    btn.disabled = false;
    alert(err.message);
  }
}
</script>

<?php render_footer(); ?>