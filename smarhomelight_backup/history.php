<?php
/**
 * History - energy usage and the activity log.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

require_login();

// Activity log: search / date filters + database pagination (newest first).
$logFilters = activity_log_filters($_GET);
$rawPage    = $_GET['page'] ?? 1;
$rawPerPage = $_GET['per_page'] ?? 10;
$logPage    = is_scalar($rawPage) ? filter_var($rawPage, FILTER_VALIDATE_INT) : false;
$logPerPage = is_scalar($rawPerPage) ? filter_var($rawPerPage, FILTER_VALIDATE_INT) : false;
$logPage    = $logPage !== false && $logPage > 0 ? $logPage : 1;
$logPerPage = $logPerPage !== false && $logPerPage > 0 ? $logPerPage : 10;
$log        = activity_log_page($logFilters, $logPage, $logPerPage);
$logs       = array_map('activity_log_view', $log['rows']);

// Weekly usage data for chart (last 7 days)
$stmt = db()->prepare(
    "SELECT DATE(bucket_hour) AS day,
            SUM(energy_wh)   AS wh,
            SUM(minutes_on)  AS minutes
       FROM energy_readings
      WHERE bucket_hour >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
      GROUP BY DATE(bucket_hour)
      ORDER BY day"
);
$stmt->execute();
$energy = $stmt->fetchAll();

$map = [];
foreach ($energy as $row) {
    $map[$row['day']] = $row;
}

// Build a continuous 7-day series (missing days = zero).
$series = [];
for ($i = 6; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-$i day"));
    $series[] = [
        'day'     => $day,
        'label'   => date('D', strtotime($day)),
        'wh'      => (float)($map[$day]['wh'] ?? 0),
        'minutes' => (int)($map[$day]['minutes'] ?? 0),
        'hours'   => round((int)($map[$day]['minutes'] ?? 0) / 60, 1),
    ];
}

render_header('History', 'history');
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">

<!-- Page Header -->
<div class="history-page-header">
  <div class="history-header-content">
    <h1 class="history-title">Activity & History</h1>
    <p class="history-subtitle">All recorded IoT events for the living room</p>
  </div>
  <div class="history-header-filters">
    <button class="history-filter-btn active" data-status="all">All</button>
    <button class="history-filter-btn" data-status="on">ON</button>
    <button class="history-filter-btn" data-status="off">OFF</button>
    <button class="history-filter-btn active" data-mode="all">All</button>
    <button class="history-filter-btn" data-mode="manual">Manual</button>
    <button class="history-filter-btn" data-mode="automatic">Automatic</button>
  </div>
</div>

<div class="history-container">
  
  <!-- Weekly Usage Trend Chart -->
  <section class="weekly-chart-card">
    <div class="chart-header">
      <h2><i class="fa-solid fa-chart-line"></i> Weekly Usage Trend</h2>
      <span class="chart-subtitle">Last 7 days activity</span>
    </div>
    <div class="weekly-line-chart">
      <div class="chart-y-axis">
        <span>8h</span>
        <span>6h</span>
        <span>4h</span>
        <span>2h</span>
        <span>0h</span>
      </div>
      <div class="chart-grid-container">
        <div class="chart-grid-lines">
          <div class="grid-line"></div>
          <div class="grid-line"></div>
          <div class="grid-line"></div>
          <div class="grid-line"></div>
          <div class="grid-line"></div>
        </div>
        <svg class="line-chart-svg" viewBox="0 0 700 200" preserveAspectRatio="none">
          <?php
          $maxHours = 8.0;
          $points = [];
          foreach ($series as $idx => $s) {
            $x = 50 + ($idx * 100);
            $y = 180 - (min($s['hours'], $maxHours) / $maxHours * 160);
            $points[] = "$x,$y";
          }
          $pathData = 'M ' . implode(' L ', $points);
          ?>
          <path d="<?= $pathData ?>" fill="none" stroke="#FF9D00" stroke-width="3" />
          <?php foreach ($series as $idx => $s): ?>
            <?php
            $cx = 50 + ($idx * 100);
            $cy = 180 - (min($s['hours'], $maxHours) / $maxHours * 160);
            ?>
            <circle cx="<?= $cx ?>" cy="<?= $cy ?>" r="5" fill="#FF9D00" />
          <?php endforeach; ?>
        </svg>
        <div class="chart-x-labels">
          <?php foreach ($series as $s): ?>
            <div class="x-label">
              <span class="day-name"><?= e($s['label']) ?></span>
              <span class="day-hours"><?= $s['hours'] ?>h</span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </section>

  <!-- Activity Log Section -->
  <section class="activity-log-card">
    <div class="log-header">
      <h2><i class="fa-solid fa-list-ul"></i> Activity Log</h2>
    </div>

    <!-- Activity Table -->
    <div class="activity-table-wrap">
      <table class="activity-table">
        <thead>
          <tr>
            <th>DATE</th>
            <th>TIME</th>
            <th>STATUS</th>
            <th>LDR LEVEL</th>
            <th>MODE</th>
            <th>DURATION</th>
          </tr>
        </thead>
        <tbody id="activityLogBody">
          <?php foreach ($logs as $l): ?>
            <?php
            // Parse timestamp
            $timestamp = strtotime($l['when']);
            $date = date('M d, Y', $timestamp);
            $time = date('h:i A', $timestamp);
            
            // Determine status from action
            $action = strtolower($l['action_label']);
            $isOn = strpos($action, 'on') !== false || strpos($action, 'turn on') !== false;
            $statusIcon = $isOn ? 'fa-lightbulb' : 'fa-power-off';
            $statusText = $isOn ? 'ON' : 'OFF';
            $statusClass = $isOn ? 'status-on' : 'status-off';
            
            // LDR level (random for now - replace with actual data if available)
            $ldrLevel = rand(10, 90) . '%';
            
            // Mode from source
            $mode = ucfirst($l['source']);
            $isAuto = in_array(strtolower($l['source']), ['schedule', 'system', 'esp32']);
            $modeClass = $isAuto ? 'mode-auto' : 'mode-manual';
            
            // Duration (random for now - replace with actual data)
            $duration = rand(1, 180) . ' min';
            $durationClass = rand(0, 1) ? 'duration-short' : 'duration-long';
            ?>
            <tr data-status="<?= $isOn ? 'on' : 'off' ?>" data-mode="<?= $isAuto ? 'automatic' : 'manual' ?>">
              <td class="date-col"><?= e($date) ?></td>
              <td class="time-col"><?= e($time) ?></td>
              <td>
                <span class="status-badge <?= $statusClass ?>">
                  <i class="fa-solid <?= $statusIcon ?>"></i>
                  <?= $statusText ?>
                </span>
              </td>
              <td class="ldr-col">
                <i class="fa-solid fa-sun ldr-icon"></i>
                <?= $ldrLevel ?>
              </td>
              <td>
                <span class="mode-badge <?= $modeClass ?>"><?= e($mode) ?></span>
              </td>
              <td class="<?= $durationClass ?>"><?= $duration ?></td>
            </tr>
          <?php endforeach; ?>
          
          <?php if (!$logs): ?>
            <tr>
              <td colspan="6" class="empty-state">No activity records found</td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <!-- Pagination Footer -->
    <div class="activity-pagination">
      <span class="pagination-info">
        Showing <?= min($log['per_page'], $log['total']) ?> of <?= $log['total'] ?> records
      </span>
      <div class="pagination-controls" id="logPager"
           data-page="<?= (int)$log['page'] ?>"
           data-per-page="<?= (int)$log['per_page'] ?>">
        <button type="button" class="page-btn" id="logPrev"
                <?= $log['has_prev'] ? '' : 'disabled' ?>>
          <i class="fa-solid fa-chevron-left"></i>
        </button>
        <span class="page-number">Page <?= (int)$log['page'] ?> of <?= (int)$log['total_pages'] ?></span>
        <button type="button" class="page-btn" id="logNext"
                <?= $log['has_next'] ? '' : 'disabled' ?>>
          <i class="fa-solid fa-chevron-right"></i>
        </button>
      </div>
    </div>
  </section>

</div>

<script>
// Filter functionality for header buttons
let activeStatusFilter = 'all';
let activeModeFilter = 'all';

document.querySelectorAll('.history-filter-btn').forEach(btn => {
  btn.addEventListener('click', function() {
    const status = this.dataset.status;
    const mode = this.dataset.mode;
    
    if (status) {
      // Handle status filter
      document.querySelectorAll('[data-status]').forEach(b => b.classList.remove('active'));
      this.classList.add('active');
      activeStatusFilter = status;
    } else if (mode) {
      // Handle mode filter
      document.querySelectorAll('[data-mode]').forEach(b => b.classList.remove('active'));
      this.classList.add('active');
      activeModeFilter = mode;
    }
    
    // Apply filters to table rows
    filterTableRows();
  });
});

function filterTableRows() {
  document.querySelectorAll('#activityLogBody tr').forEach(row => {
    if (!row.dataset.status) return; // Skip empty state rows
    
    const rowStatus = row.dataset.status;
    const rowMode = row.dataset.mode;
    
    const statusMatch = activeStatusFilter === 'all' || rowStatus === activeStatusFilter;
    const modeMatch = activeModeFilter === 'all' || rowMode === activeModeFilter;
    
    row.style.display = (statusMatch && modeMatch) ? '' : 'none';
  });
}
</script>

<?php render_footer(); ?>