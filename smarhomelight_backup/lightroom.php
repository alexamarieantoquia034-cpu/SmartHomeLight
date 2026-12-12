<?php
/**
 * Light Control - Dedicated room lighting control interface
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

require_login();

$devices = get_devices();
$siteName = (string)setting('site_name', app_config('site_name'));

// Get the first device (or you can modify to select a specific device)
$device = !empty($devices) ? $devices[0] : null;

if (!$device) {
    header('Location: ' . url('devices.php'));
    exit;
}

// Extract device data
$deviceId = (int)$device['id'];
$deviceName = $device['name'];
$deviceRoom = $device['room'];
$isOn = (bool)$device['is_on'];
$shownOn = (bool)$device['shown_on'];
$brightness = (int)$device['brightness'];
$shownBrightness = (int)$device['shown_brightness'];
$ldr = (int)($device['ldr'] ?? 0);
$roomDark = !empty($device['room_dark']);
$opMode = $device['op_mode'] ?? 'auto';
$isOnline = (bool)$device['online'];

// Status for display uses the hardware-reported state when available.
$lastUpdateTs = !empty($device['last_update']) ? strtotime((string)$device['last_update']) : null;
$lastUpdateDisplay = $lastUpdateTs ? date('M d, Y g:i:s A', $lastUpdateTs) : 'No data yet';

render_header('Light Control', 'lightcontrol');
?>
<script>
  window.APP_BASE = <?= json_encode(base_url()) ?>;
</script>
<input type="hidden" name="csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">

<!-- Font Awesome Icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">

<div class="page-head-light-control">
  <h1>Light Control</h1>
  <p class="sub"><?= e($deviceRoom) ?> — Full control panel</p>
  <span class="online-badge" data-role="online-badge"><?= $isOnline ? 'Online' : 'Offline' ?></span>
</div>

<div class="light-control-wrapper">
  <!-- Left Column: Main Light Control -->
  <div class="main-light-card <?= $shownOn ? 'is-on' : '' ?>" data-device="<?= $deviceId ?>">
    <div class="main-light-bulb-container">
      <div class="main-light-bulb">
        <i class="fa-solid fa-lightbulb"></i>
      </div>
    </div>
    
    <h2 class="main-light-status">Light is <?= $shownOn ? 'ON' : 'OFF' ?></h2>
    <p class="main-light-description"><?= e($deviceRoom) ?> is <?= $shownOn ? 'illuminated' : 'dark' ?></p>
    
    <button class="main-light-toggle-btn" data-action="main-toggle">
      <?= $shownOn ? 'Turn OFF' : 'Turn ON' ?>
    </button>
  </div>

  <!-- Right Column: Control Cards -->
  <div class="control-cards-column">
    
    <!-- LDR Sensor Card -->
    <div class="control-card">
      <div class="control-card-header">
        <h3 class="control-card-title">LDR Sensor</h3>
        <p class="control-card-subtitle">Ambient light detection</p>
      </div>
      
      <div class="ldr-status-row">
        <span class="ldr-status-label">Dark</span>
        <span class="ldr-status-badge" data-role="ldr-badge">
          <i class="fa-solid fa-moon"></i>
          <?= $roomDark ? 'Dark' : 'Bright' ?>
        </span>
        <span class="ldr-status-label">Bright</span>
      </div>
      
      <div class="ldr-sensor-bar" style="--ldr-percent: <?= min(100, ($ldr / 4095) * 100) ?>%">
        <div class="ldr-sensor-fill" data-role="ldr-fill" style="width: <?= min(100, ($ldr / 4095) * 100) ?>%"></div>
      </div>
      
      <div class="ldr-reading-row">
        <span data-role="ldr-reading"><?= $ldr ?> / 4095</span>
      </div>
    </div>

    <!-- Control Mode Card -->
    <div class="control-card">
      <div class="control-card-header">
        <h3 class="control-card-title">Control Mode</h3>
        <p class="control-card-subtitle">Choose how the light responds to LDR</p>
      </div>
      
      <div class="mode-buttons">
        <button class="mode-btn <?= $opMode === 'manual' ? 'active' : '' ?>" 
                data-action="mode-toggle" 
                data-mode="manual">
          Manual
        </button>
        <button class="mode-btn <?= $opMode === 'auto' ? 'active' : '' ?>" 
                data-action="mode-toggle" 
                data-mode="auto">
          Automatic
        </button>
      </div>
      
      <div class="mode-info-panel">
        Auto mode: light turns ON when LDR detects dark, turns OFF when bright.
      </div>
    </div>

    <!-- Current Status Card -->
    <div class="control-card">
      <div class="control-card-header">
        <h3 class="control-card-title">Current Status</h3>
      </div>
      
      <div class="status-grid">
        <div class="status-item">
          <span class="status-label">Light</span>
          <span class="status-value <?= $shownOn ? 'on' : '' ?>" data-role="status-light">
            <?php if ($shownOn): ?>
              <i class="fa-solid fa-circle" style="font-size: 8px; color: var(--accent); margin-right: 6px;"></i>ON
            <?php else: ?>
              OFF
            <?php endif; ?>
          </span>
        </div>
        
        <div class="status-item">
          <span class="status-label">LDR</span>
          <span class="status-value" data-role="status-ldr"><?= $roomDark ? 'Dark' : 'Bright' ?></span>
        </div>
        
        <div class="status-item">
          <span class="status-label">Mode</span>
          <span class="status-value" data-role="status-mode"><?= ucfirst($opMode) ?></span>
        </div>
        
        <div class="status-item">
          <span class="status-label">Brightness</span>
          <span class="status-value on" data-role="status-brightness"><?= $shownBrightness ?>%</span>
        </div>
        
        <div class="status-item">
          <span class="status-label">Last sensor/status update</span>
          <span class="status-value" data-role="status-updated"><?= e($lastUpdateDisplay) ?></span>
        </div>
      </div>
    </div>

  </div>
</div>

<script>
(function () {
  'use strict';

  var BASE = window.APP_BASE || '';
  var deviceId = <?= $deviceId ?>;
  
  function api(path) { return BASE + '/' + path; }
  
  function csrf() {
    if (window.CSRF_TOKEN) return window.CSRF_TOKEN;
    var el = document.querySelector('input[name="csrf"]');
    return el ? el.value : '';
  }
  
  function toast(msg, kind) {
    kind = kind === 'err' ? 'err' : 'ok';
    var stack = document.querySelector('.toast-stack');
    if (!stack) {
      stack = document.createElement('div');
      stack.className = 'toast-stack';
      stack.setAttribute('role', 'status');
      stack.setAttribute('aria-live', 'polite');
      document.body.appendChild(stack);
    }
    
    var el = document.createElement('div');
    el.className = 'toast ' + kind;
    var ico = document.createElement('span');
    ico.className = 't-ico';
    ico.textContent = kind === 'err' ? '\u26A0' : '\u2714';
    var txt = document.createElement('span');
    txt.textContent = msg;
    el.appendChild(ico);
    el.appendChild(txt);
    stack.appendChild(el);
    
    setTimeout(function () {
      el.classList.add('out');
      setTimeout(function () { el.remove(); }, 320);
    }, 3600);
  }
  
  async function post(path, data) {
    var body = new FormData();
    body.append('csrf', csrf());
    Object.entries(data || {}).forEach(function (e) { body.append(e[0], e[1]); });

    var controller = new AbortController();
    var timeoutId = setTimeout(function () { controller.abort(); }, 30000);

    try {
      var res = await fetch(api(path), {
        method: 'POST',
        body: body,
        credentials: 'same-origin',
        signal: controller.signal
      });
      clearTimeout(timeoutId);

      if (res.status === 401 || (res.redirected && res.url.indexOf('login') !== -1)) {
        window.location.href = api('login.php');
        throw new Error('Session expired');
      }

      var text = await res.text().catch(function () { return ''; });
      var json;
      try {
        json = text ? JSON.parse(text) : { ok: false, error: 'Empty response' };
      } catch (parseErr) {
        var preview = text.substring(0, 200).replace(/[\n\r]+/g, ' ');
        throw new Error('Server returned invalid JSON (HTTP ' + res.status + '): ' + preview);
      }

      if (!json.ok) throw new Error(json.error || 'Request failed');
      return json;
    } catch (err) {
      clearTimeout(timeoutId);
      if (err.name === 'AbortError') {
        toast('Request timed out after 30 seconds', 'err');
      } else {
        toast(err.message, 'err');
      }
      throw err;
    }
  }
  
  async function getState() {
    try {
      var res = await fetch(api('api/get_state.php'), { credentials: 'same-origin' });
      var json = await res.json();
      if (!json.ok) return null;
      return json;
    } catch (e) { return null; }
  }

  async function waitForSync(id, timeoutMs) {
    var deadline = Date.now() + (timeoutMs || 12000);
    var d = null;
    while (Date.now() < deadline) {
      var json = await getState();
      if (json && json.devices) {
        json.devices.forEach(function (x) { if (String(x.id) === String(id)) d = x; });
        if (!d) return null;
        if (d.in_sync) return d;
        if (!d.online) return d;
      }
      await new Promise(function (r) { setTimeout(r, 900); });
    }
    return d;
  }

  function formatDateTime(value) {
    if (!value) return 'No data yet';
    var d = new Date(value);
    if (isNaN(d.getTime())) return 'No data yet';
    return d.toLocaleString(undefined, {
      month: 'short', day: 'numeric', year: 'numeric',
      hour: 'numeric', minute: '2-digit', second: '2-digit'
    });
  }

  function updateUI(isOn, brightness, shownBrightness, opMode, roomDark, ldr, online, lastUpdate) {
    var mainCard = document.querySelector('.main-light-card');
    var toggleBtn = document.querySelector('.main-light-toggle-btn');
    var statusText = document.querySelector('.main-light-status');
    var descText = document.querySelector('.main-light-description');
    var brightDisplay = document.querySelector('[data-role="brightness-display"]');
    var statusLight = document.querySelector('[data-role="status-light"]');
    var statusLdr = document.querySelector('[data-role="status-ldr"]');
    var statusMode = document.querySelector('[data-role="status-mode"]');
    var statusBright = document.querySelector('[data-role="status-brightness"]');
    var statusUpdated = document.querySelector('[data-role="status-updated"]');
    
    if (mainCard) {
      mainCard.classList.toggle('is-on', isOn);
    }
    
    if (toggleBtn) {
      toggleBtn.textContent = isOn ? 'Turn OFF' : 'Turn ON';
    }
    
    if (statusText) {
      statusText.textContent = 'Light is ' + (isOn ? 'ON' : 'OFF');
    }
    
    if (descText) {
      descText.textContent = '<?= e($deviceRoom) ?> is ' + (isOn ? 'illuminated' : 'dark');
    }
    
    if (brightDisplay) {
      brightDisplay.textContent = shownBrightness + '%';
    }
    
    if (statusLight) {
      statusLight.innerHTML = isOn 
        ? '<i class="fa-solid fa-circle" style="font-size: 8px; color: var(--accent); margin-right: 6px;"></i>ON'
        : 'OFF';
      statusLight.classList.toggle('on', isOn);
    }
    
    if (statusLdr) {
      statusLdr.textContent = roomDark ? 'Dark' : 'Bright';
    }
    
    if (statusMode) {
      statusMode.textContent = opMode.charAt(0).toUpperCase() + opMode.slice(1);
    }
    
    if (statusBright) {
      statusBright.textContent = shownBrightness + '%';
    }
    if (brightDisplay) {
      brightDisplay.textContent = shownBrightness + '%';
    }
    if (statusUpdated) {
      statusUpdated.textContent = formatDateTime(lastUpdate);
    }
    
    // LDR updates
    var ldrBadge = document.querySelector('[data-role="ldr-badge"]');
    if (ldrBadge) {
      ldrBadge.innerHTML = '<i class="fa-solid fa-moon"></i> ' + (roomDark ? 'Dark' : 'Bright');
    }
    var ldrReading = document.querySelector('[data-role="ldr-reading"]');
    if (ldrReading) {
      ldrReading.textContent = ldr + ' / 4095';
    }
    var ldrFill = document.querySelector('[data-role="ldr-fill"]');
    if (ldrFill) {
      var pct = Math.min(100, Math.max(0, ((ldr || 0) / 4095) * 100));
      ldrFill.style.width = pct + '%';
      ldrFill.parentElement.style.setProperty('--ldr-percent', pct + '%');
    }
    
    // Online badge
    var badge = document.querySelector('[data-role="online-badge"]');
    if (badge) {
      badge.textContent = online ? 'Online' : 'Offline';
      badge.className = 'status-badge ' + (online ? 'badge-ok' : 'badge-off');
    }
  }
  
  // Main toggle button
  var toggleBtn = document.querySelector('[data-action="main-toggle"]');
  if (toggleBtn) {
    toggleBtn.addEventListener('click', async function () {
      var btn = this;
      btn.disabled = true;
      
      try {
        await post('api/light_action.php', {
          device_id: deviceId,
          action: 'toggle'
        });
        var d = await waitForSync(deviceId, 12000);
        if (d && d.in_sync) {
          toast('Light ' + (d.is_on ? 'turned ON' : 'turned OFF') + ' — confirmed');
        } else if (d && !d.online) {
          toast('Device offline — command queued', 'err');
        } else {
          toast('Command sent but not yet confirmed — check the relay', 'err');
        }
      } catch (err) {
        // Error already toasted
      }
      
      btn.disabled = false;
    });
  }
  
  // Brightness slider
  var slider = document.querySelector('[data-action="brightness-slider"]');
  if (slider) {
    var timer = null;
    
    function paintSlider(s) {
      if (!s) return;
      var min = Number(s.min || 0), max = Number(s.max || 100);
      var pct = ((Number(s.value) - min) / (max - min)) * 100;
      s.style.setProperty('--pct', pct + '%');
    }
    
    paintSlider(slider);
    
    slider.addEventListener('input', function () {
      var val = this.value;
      var display = document.querySelector('[data-role="brightness-display"]');
      var statusBright = document.querySelector('[data-role="status-brightness"]');
      
      if (display) display.textContent = val + '%';
      if (statusBright) statusBright.textContent = val + '%';
      paintSlider(this);
    });
    
    slider.addEventListener('change', async function () {
      clearTimeout(timer);
      var val = this.value;
      
      busy(slider, true);
      try {
        await post('api/light_action.php', {
          device_id: deviceId,
          action: 'brightness',
          brightness: val
        });
        await waitForSync(deviceId, 12000);
        toast('Brightness set to ' + val + '%');
      } catch (err) {
        // Error already toasted
      }
      busy(slider, false);
    });
  }
  
  // Mode buttons
  var modeButtons = document.querySelectorAll('[data-action="mode-toggle"]');
  modeButtons.forEach(function (btn) {
    btn.addEventListener('click', async function () {
      var mode = this.getAttribute('data-mode');
      if (!mode) return;
      
      // Disable all mode buttons
      modeButtons.forEach(function (b) { b.disabled = true; });
      
      try {
        await post('api/light_action.php', {
          device_id: deviceId,
          action: 'op_mode',
          op_mode: mode
        });
        await waitForSync(deviceId, 12000);
        toast('Mode set to ' + mode.charAt(0).toUpperCase() + mode.slice(1));
      } catch (err) {
        // Error already toasted
      }
      
      modeButtons.forEach(function (b) { b.disabled = false; });
    });
  });

  /* ---------- periodic status refresh (4s) ---------- */
  var refreshTimer = null;
  function startRefresh() {
    if (refreshTimer) clearInterval(refreshTimer);
    refreshTimer = setInterval(function () {
      getState().then(function (json) {
        if (!json || !json.devices) return;
        json.devices.forEach(function (d) {
          if (String(d.id) === String(deviceId)) {
            var ldrVal = d.ldr || 0;
            updateUI(
              d.shown_on,
              d.brightness,
              d.shown_brightness,
              d.op_mode,
              !!d.room_dark,
              ldrVal,
              d.online,
              d.last_update
            );
          }
        });
      });
    }, 4000);
  }
  startRefresh();

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) getState();
  });

})();
</script>

<?php render_footer(); ?>
