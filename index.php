<?php
/**
 * Dashboard - Overview of lights and usage statistics
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

// Set base URL for API requests (works in subfolder or document root)
?>
<script>
  window.APP_BASE = '<?= base_url() ?>';
</script>
<?php
require_login();

$devices = get_devices();
$siteName = (string)setting('site_name', app_config('site_name'));

// Headline stats
$totalOnline = 0;
$lightsOn    = 0;
$totalWatts  = 0.0;
foreach ($devices as $d) {
    if ($d['online']) { $totalOnline++; }
    if ($d['shown_on']) { $lightsOn++; $totalWatts += $d['watts']; }
}

// Today's energy (Wh)
$stmt = db()->prepare(
    'SELECT COALESCE(SUM(energy_wh), 0) FROM energy_readings WHERE bucket_hour >= ?'
);
$stmt->execute([date('Y-m-d 00:00:00')]);
$todayWh = (float)$stmt->fetchColumn();

// Get first device for main display
$mainDevice = !empty($devices) ? $devices[0] : null;
$mainShownOn = $mainDevice ? (bool)$mainDevice['shown_on'] : false;
$mainLastUpdateTs = $mainDevice && !empty($mainDevice['last_update'])
    ? strtotime((string)$mainDevice['last_update']) : null;
$mainLastUpdateDisplay = $mainLastUpdateTs
    ? date('M d, Y g:i:s A', $mainLastUpdateTs) : 'No data yet';

$hour   = (int)date('G');
$greet  = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');
$userNm = current_username();

// Calculate today's hours and minutes
$todayHours = floor($todayWh / 60);
$todayMinutes = floor($todayWh % 60);

render_header('Dashboard', 'dashboard');
?>

<!-- Font Awesome Icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">

<!-- Chart.js for usage statistics charts -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@3.9.1/dist/chart.min.js"></script>

<div class="dashboard-header">
  <div class="dashboard-title-group">
    <h1><?= e($greet) ?></h1>
    <p class="dashboard-subtitle">Here's your living room at a glance</p>
  </div>
  <div class="dashboard-time" id="dashboardClock">
    <?= date('h:i:s A') ?>
  </div>
</div>

<?php if ($mainDevice): ?>
<!-- Main Status Card -->
<div class="main-status-card <?= $mainShownOn ? 'is-on' : '' ?>" data-device="<?= (int)$mainDevice['id'] ?>">
  <div class="main-status-left">
    <div class="main-status-bulb">
      <i class="fa-solid fa-lightbulb"></i>
    </div>
    <div class="main-status-room">
      <?= e($mainDevice['room']) ?>
    </div>
  </div>
  
  <div class="main-status-info">
    <div class="main-status-item">
      <div class="main-status-label">LIGHT STATUS</div>
      <div class="main-status-value">
        <span class="status-dot <?= $mainShownOn ? 'on' : 'off' ?>"></span>
        <?= $mainShownOn ? 'ON' : 'OFF' ?>
      </div>
    </div>
    
    <div class="main-status-item">
      <div class="main-status-label">LDR LEVEL</div>
      <div class="main-status-value" data-role="ldr-level">
        <i class="fa-solid <?= !empty($mainDevice['room_dark']) ? 'fa-moon' : 'fa-sun' ?>"></i>
        <?= (int)($mainDevice['ldr'] ?? 0) ?> / 4095 · <?= !empty($mainDevice['room_dark']) ? 'Dark' : 'Bright' ?>
      </div>
    </div>
    
    <div class="main-status-item">
      <div class="main-status-label">CONTROL MODE</div>
      <div class="main-status-value mode-value" data-role="op-mode">
        <?= ucfirst($mainDevice['op_mode'] ?? 'auto') ?>
      </div>
    </div>
    
    <div class="main-status-item">
      <div class="main-status-label">LAST SENSOR/STATUS UPDATE</div>
      <div class="main-status-value" data-role="last-update">
        <?= e($mainLastUpdateDisplay) ?>
      </div>
    </div>
    
    <div class="main-status-item">
      <div class="main-status-label">TODAY'S USAGE</div>
      <div class="main-status-value usage-value">
        <?= $todayHours ?>h <?= $todayMinutes ?>m
      </div>
    </div>
  </div>
  
  <div class="main-status-action">
    <button class="main-status-toggle-btn" data-action="main-toggle">
      <?= $mainShownOn ? 'Turn OFF' : 'Turn ON' ?>
    </button>
  </div>
</div>
<?php endif; ?>

<!-- Usage Charts Section -->
<div class="dashboard-charts-grid">
  <div class="dashboard-chart-card">
    <div class="dashboard-chart-header">
      <div class="dashboard-chart-title-group">
        <h3>Today's Usage</h3>
        <p class="dashboard-chart-subtitle">Hourly breakdown — <?= date('F d') ?></p>
      </div>
      <div class="dashboard-chart-total"><?= $todayHours ?>h <?= $todayMinutes ?>m</div>
    </div>
    <canvas id="todayUsageChart" height="200"></canvas>
  </div>
  
  <div class="dashboard-chart-card">
    <div class="dashboard-chart-header">
      <div class="dashboard-chart-title-group">
        <h3>Weekly Overview</h3>
        <p class="dashboard-chart-subtitle">Daily hours this week</p>
      </div>
    </div>
    <canvas id="weeklyChart" height="200"></canvas>
  </div>
</div>

<!-- Statistics Cards Section -->
<div class="dashboard-stats-grid">
  <div class="dashboard-stat-card">
    <div class="dashboard-stat-label">Total Events Today</div>
    <div class="dashboard-stat-value">12</div>
    <div class="dashboard-stat-desc">switch events</div>
  </div>
  
  <div class="dashboard-stat-card">
    <div class="dashboard-stat-label">Avg Daily Usage</div>
    <div class="dashboard-stat-value">4.1h</div>
    <div class="dashboard-stat-desc">this week</div>
  </div>
  
  <div class="dashboard-stat-card">
    <div class="dashboard-stat-label">Auto Sessions</div>
    <div class="dashboard-stat-value">8</div>
    <div class="dashboard-stat-desc">today</div>
  </div>
  
  <div class="dashboard-stat-card">
    <div class="dashboard-stat-label">Manual Sessions</div>
    <div class="dashboard-stat-value">4</div>
    <div class="dashboard-stat-desc">today</div>
  </div>
</div>

<!-- Lights On Card -->
<?php if ($devices): ?>
<div class="lights-on-section">
  <h2 class="section-title">Lights On</h2>
  
  <div class="lights-on-grid">
    <?php foreach ($devices as $d): ?>
      <?php if ($d['shown_on']): ?>
      <div class="light-on-card" data-device="<?= (int)$d['id'] ?>">
        <div class="light-on-icon">
          <i class="fa-solid fa-lightbulb"></i>
        </div>
        <div class="light-on-info">
          <div class="light-on-name"><?= e($d['name']) ?></div>
          <div class="light-on-room"><?= e($d['room']) ?></div>
        </div>
        <div class="light-on-brightness">
          <?= $d['shown_brightness'] ?>%
        </div>
        <button class="light-on-toggle" data-action="light-toggle" title="Turn off">
          <i class="fa-solid fa-power-off"></i>
        </button>
      </div>
      <?php endif; ?>
    <?php endforeach; ?>
    
    <?php if ($lightsOn === 0): ?>
      <div class="lights-on-empty">
        <i class="fa-solid fa-moon"></i>
        <p>All lights are currently off</p>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<script>
(function () {
  'use strict';

  var BASE = window.APP_BASE || '';
  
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
  
  function formatLastUpdate(value) {
    if (!value) return 'No data yet';
    var d = new Date(value);
    if (isNaN(d.getTime())) return 'No data yet';
    return d.toLocaleString(undefined, {
      month: 'short', day: 'numeric', year: 'numeric',
      hour: 'numeric', minute: '2-digit', second: '2-digit'
    });
  }
  
  // Update clock
  function updateClock() {
    var clockEl = document.getElementById('dashboardClock');
    if (clockEl) {
      var now = new Date();
      var hours = now.getHours();
      var minutes = now.getMinutes();
      var seconds = now.getSeconds();
      var ampm = hours >= 12 ? 'PM' : 'AM';
      hours = hours % 12;
      hours = hours ? hours : 12;
      minutes = minutes < 10 ? '0' + minutes : minutes;
      seconds = seconds < 10 ? '0' + seconds : seconds;
      clockEl.textContent = hours + ':' + minutes + ':' + seconds + ' ' + ampm;
    }
  }
  
  updateClock();
  setInterval(updateClock, 1000);
  
  // Main status toggle
  var mainToggleBtn = document.querySelector('.main-status-card [data-action="main-toggle"]');
  if (mainToggleBtn) {
    mainToggleBtn.addEventListener('click', async function () {
      var card = document.querySelector('.main-status-card');
      var deviceId = card ? card.getAttribute('data-device') : null;
      if (!deviceId) return;
      
      this.disabled = true;
      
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
        // error already toasted
      }
      
      this.disabled = false;
    });
  }
  
  // Light on cards toggle
  var lightToggles = document.querySelectorAll('.light-on-card [data-action="light-toggle"]');
  lightToggles.forEach(function (btn) {
    btn.addEventListener('click', async function () {
      var card = this.closest('.light-on-card');
      var deviceId = card ? card.getAttribute('data-device') : null;
      if (!deviceId) return;
      
      this.disabled = true;
      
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
        // error already toasted
      }
      
      this.disabled = false;
    });
  });
  
  // Today's Usage Chart
  var todayCtx = document.getElementById('todayUsageChart');
  if (todayCtx) {
    fetch(api('api/stats.php?period=today'))
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (!data.ok) return;
        
        var hours = data.hours || [];
        var labels = hours.map(function (h) { return h.label; });
        var values = hours.map(function (h) { return h.minutes; });
        
        new Chart(todayCtx, {
          type: 'line',
          data: {
            labels: labels,
            datasets: [{
              label: 'Minutes',
              data: values,
              borderColor: '#FF9D00',
              backgroundColor: 'rgba(255, 157, 0, 0.1)',
              borderWidth: 3,
              fill: true,
              tension: 0.4,
              pointRadius: 0,
              pointHoverRadius: 6,
              pointHoverBackgroundColor: '#FF9D00',
              pointHoverBorderColor: '#fff',
              pointHoverBorderWidth: 2
            }]
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
              legend: { display: false },
              tooltip: {
                backgroundColor: 'rgba(15, 23, 35, 0.95)',
                titleColor: '#F8FAFC',
                bodyColor: '#8494AE',
                borderColor: '#252D3A',
                borderWidth: 1,
                padding: 12,
                displayColors: false,
                callbacks: {
                  label: function (context) {
                    return context.parsed.y + ' minutes';
                  }
                }
              }
            },
            scales: {
              y: {
                beginAtZero: true,
                grid: {
                  color: 'rgba(255, 255, 255, 0.05)',
                  drawBorder: false
                },
                ticks: {
                  color: '#8494AE',
                  font: { size: 11 },
                  callback: function (value) {
                    return value + 'm';
                  }
                }
              },
              x: {
                grid: {
                  display: false,
                  drawBorder: false
                },
                ticks: {
                  color: '#8494AE',
                  font: { size: 11 }
                }
              }
            }
          }
        });
      })
      .catch(function (err) {
        console.error('Failed to load today chart:', err);
      });
  }
  
  // Weekly Chart
  var weeklyCtx = document.getElementById('weeklyChart');
  if (weeklyCtx) {
    fetch(api('api/stats.php?period=week'))
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (!data.ok) return;
        
        var days = data.days || [];
        var labels = days.map(function (d) { return d.label; });
        var values = days.map(function (d) { return d.hours; });
        
        new Chart(weeklyCtx, {
          type: 'bar',
          data: {
            labels: labels,
            datasets: [{
              label: 'Hours',
              data: values,
              backgroundColor: '#FF9D00',
              borderRadius: 8,
              borderSkipped: false
            }]
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
              legend: { display: false },
              tooltip: {
                backgroundColor: 'rgba(15, 23, 35, 0.95)',
                titleColor: '#F8FAFC',
                bodyColor: '#8494AE',
                borderColor: '#252D3A',
                borderWidth: 1,
                padding: 12,
                displayColors: false,
                callbacks: {
                  label: function (context) {
                    return context.parsed.y.toFixed(1) + ' hours';
                  }
                }
              }
            },
            scales: {
              y: {
                beginAtZero: true,
                grid: {
                  color: 'rgba(255, 255, 255, 0.05)',
                  drawBorder: false
                },
                ticks: {
                  color: '#8494AE',
                  font: { size: 11 },
                  callback: function (value) {
                    return value + 'h';
                  }
                }
              },
              x: {
                grid: {
                  display: false,
                  drawBorder: false
                },
                ticks: {
                  color: '#8494AE',
                  font: { size: 11 }
                }
              }
            }
          }
        });
      })
      .catch(function (err) {
        console.error('Failed to load weekly chart:', err);
      });
  }

  // ---------- periodic device status refresh (4s) ----------
  var refreshTimer = null;
  function startRefresh() {
    if (refreshTimer) clearInterval(refreshTimer);
    refreshTimer = setInterval(function () {
      getState().then(function (json) {
        if (!json || !json.devices) return;
        json.devices.forEach(function (d) {
          var mainCard = document.querySelector('.main-status-card[data-device="' + d.id + '"]');
          if (mainCard) {
            mainCard.classList.toggle('is-on', !!d.shown_on);
            var val = mainCard.querySelector('.main-status-value');
            if (val) {
              val.innerHTML = '<span class="status-dot ' + (d.shown_on ? 'on' : 'off') + '"></span> ' + (d.shown_on ? 'ON' : 'OFF');
            }
            var btn = mainCard.querySelector('[data-action="main-toggle"]');
            if (btn) {
              btn.textContent = d.shown_on ? 'Turn OFF' : 'Turn ON';
            }
            var updated = mainCard.querySelector('[data-role="last-update"]');
            if (updated) {
              updated.textContent = formatLastUpdate(d.last_update);
            }
            var ldr = mainCard.querySelector('[data-role="ldr-level"]');
            if (ldr) {
              var dark = !!d.room_dark;
              ldr.innerHTML = '<i class="fa-solid ' + (dark ? 'fa-moon' : 'fa-sun') + '"></i> ' +
                (d.ldr || 0) + ' / 4095 · ' + (dark ? 'Dark' : 'Bright');
            }
            var mode = mainCard.querySelector('[data-role="op-mode"]');
            if (mode && d.op_mode) {
              mode.textContent = d.op_mode.charAt(0).toUpperCase() + d.op_mode.slice(1);
            }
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
