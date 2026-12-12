<?php
$totals = $stats['totals'] ?? [];
$byLanguage = $stats['by_language'] ?? [];
$dailyRooms = $stats['daily_rooms'] ?? [];
$topRooms = $stats['top_rooms'] ?? [];
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h4 class="fw-bold mb-1">Bảng điều khiển Thống kê Hệ thống</h4>
    <div class="text-muted small">Theo dõi tăng trưởng phòng cộng tác, người dùng, Snapshot và trạng thái WebSocket Relay.</div>
  </div>
  <a href="<?= e(url('admin/print-report')) ?>" target="_blank" class="btn btn-primary btn-sm fw-semibold">
    <i class="bi bi-printer me-1"></i>In báo cáo thống kê
  </a>
</div>

<!-- KPI Cards -->
<div class="row g-3 mb-4">
  <div class="col-md-6 col-xl-3">
    <div class="card border-0 shadow-sm h-100 border-start border-4 border-primary">
      <div class="card-body">
        <div class="text-muted small fw-semibold text-uppercase">Tổng người dùng</div>
        <div class="fs-3 fw-bold mt-1"><?= (int)($totals['total_users'] ?? 0) ?></div>
        <div class="small text-success">Đang hoạt động: <?= (int)($totals['active_users'] ?? 0) ?></div>
      </div>
    </div>
  </div>
  <div class="col-md-6 col-xl-3">
    <div class="card border-0 shadow-sm h-100 border-start border-4 border-info">
      <div class="card-body">
        <div class="text-muted small fw-semibold text-uppercase">Tổng phòng Code</div>
        <div class="fs-3 fw-bold mt-1"><?= (int)($totals['total_rooms'] ?? 0) ?></div>
        <div class="small text-muted">Công khai: <?= (int)($totals['public_rooms'] ?? 0) ?></div>
      </div>
    </div>
  </div>
  <div class="col-md-6 col-xl-3">
    <div class="card border-0 shadow-sm h-100 border-start border-4 border-success">
      <div class="card-body">
        <div class="text-muted small fw-semibold text-uppercase">Tổng phiên bản Snapshot</div>
        <div class="fs-3 fw-bold mt-1"><?= (int)($totals['total_snapshots'] ?? 0) ?></div>
        <div class="small text-muted">Lời mời chờ duyệt: <?= (int)($totals['pending_invitations'] ?? 0) ?></div>
      </div>
    </div>
  </div>
  <div class="col-md-6 col-xl-3">
    <div class="card border-0 shadow-sm h-100 border-start border-4 border-<?= $relayHealth['online'] ? 'success' : 'danger' ?>">
      <div class="card-body">
        <div class="text-muted small fw-semibold text-uppercase">WebSocket Relay</div>
        <div class="fs-4 fw-bold mt-1 text-<?= $relayHealth['online'] ? 'success' : 'danger' ?>">
          <?= $relayHealth['online'] ? 'ONLINE' : 'OFFLINE' ?>
        </div>
        <div class="small text-muted">
          <?= $relayHealth['online']
              ? "Phòng đang mở: {$relayHealth['active_rooms']} • Kết nối: {$relayHealth['total_connections']}"
              : 'Chưa chạy Node server.js (:8765)' ?>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Charts -->
<div class="row g-4 mb-4">
  <div class="col-lg-7">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-header bg-white fw-bold">Số phòng tạo mới (7 ngày gần nhất)</div>
      <div class="card-body">
        <canvas id="dailyRoomsChart" height="120"></canvas>
      </div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-header bg-white fw-bold">Phân bổ theo Ngôn ngữ lập trình</div>
      <div class="card-body d-flex justify-content-center align-items-center">
        <canvas id="langPieChart" height="160"></canvas>
      </div>
    </div>
  </div>
</div>

<!-- Top Active Rooms -->
<div class="card border-0 shadow-sm">
  <div class="card-header bg-white fw-bold">Top 5 Phòng hoạt động nhiều nhất</div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>Mã phòng</th>
          <th>Tên phòng</th>
          <th>Ngôn ngữ</th>
          <th>Chủ phòng</th>
          <th>Chế độ</th>
          <th class="text-center">Thành viên</th>
          <th class="text-center">Snapshots</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($topRooms as $r): ?>
          <tr>
            <td><code><?= e($r['room_code']) ?></code></td>
            <td class="fw-semibold"><a href="<?= e(url('rooms/' . $r['room_code'])) ?>" class="text-decoration-none"><?= e($r['title']) ?></a></td>
            <td><?= e($r['language_name']) ?></td>
            <td><?= e($r['owner_name']) ?></td>
            <td><span class="badge text-bg-<?= $r['visibility'] === 'public' ? 'success' : 'secondary' ?>"><?= e($r['visibility']) ?></span></td>
            <td class="text-center"><?= (int)$r['member_count'] ?></td>
            <td class="text-center fw-bold"><?= (int)$r['snapshot_count'] ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php
$dailyLabelsJson = json_encode(array_column($dailyRooms, 'date'));
$dailyDataJson = json_encode(array_column($dailyRooms, 'total'));
$langLabelsJson = json_encode(array_column($byLanguage, 'name'), JSON_UNESCAPED_UNICODE);
$langDataJson = json_encode(array_map('intval', array_column($byLanguage, 'total')));
$langColorsJson = json_encode(array_column($byLanguage, 'badge_color'));

$extraScriptsHtml = <<<HTML
<script>
(function () {
  var dailyCtx = document.getElementById('dailyRoomsChart');
  if (dailyCtx && window.Chart) {
    new Chart(dailyCtx, {
      type: 'bar',
      data: {
        labels: {$dailyLabelsJson},
        datasets: [{
          label: 'Số phòng tạo mới',
          data: {$dailyDataJson},
          backgroundColor: 'rgba(37, 99, 235, 0.75)',
          borderRadius: 6
        }]
      },
      options: {
        responsive: true,
        scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } }
      }
    });
  }

  var langCtx = document.getElementById('langPieChart');
  if (langCtx && window.Chart) {
    new Chart(langCtx, {
      type: 'doughnut',
      data: {
        labels: {$langLabelsJson},
        datasets: [{
          data: {$langDataJson},
          backgroundColor: {$langColorsJson}
        }]
      },
      options: { responsive: true, plugins: { legend: { position: 'bottom' } } }
    });
  }
})();
</script>
HTML;
?>
