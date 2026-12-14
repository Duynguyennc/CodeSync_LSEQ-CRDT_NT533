<?php
$chart = [];
foreach ($reports as $report) {
    if (is_array($report)) {
        $chart[$report['scenario']] = $report;
    }
}
$online = $chart['online'] ?? null;
$offline = $chart['offline_reconnect'] ?? null;
?>

<?php if ($online !== null && $offline !== null): ?>
  <div class="card mb-4">
    <div class="card-body">
      <h5>Độ trễ theo kịch bản</h5>
      <p class="text-muted small">
        Online đo từ lúc gửi thao tác. Offline đo từ lúc bắt đầu kết nối lại.
      </p>
      <div style="height: 280px">
        <canvas id="benchmarkChart" role="img" aria-label="Biểu đồ độ trễ p50 và p95"></canvas>
      </div>
    </div>
  </div>

  <script>
    document.addEventListener('DOMContentLoaded', () => {
      if (!window.Chart) return;

      new Chart(document.getElementById('benchmarkChart'), {
        type: 'bar',
        data: {
          labels: ['Online', 'Offline rồi kết nối lại'],
          datasets: [
            {
              label: 'p50',
              data: <?= json_encode([$online['p50_ms'], $offline['p50_ms']], JSON_NUMERIC_CHECK) ?>,
              backgroundColor: '#0d6efd'
            },
            {
              label: 'p95',
              data: <?= json_encode([$online['p95_ms'], $offline['p95_ms']], JSON_NUMERIC_CHECK) ?>,
              backgroundColor: '#198754'
            }
          ]
        },
        options: {
          maintainAspectRatio: false,
          scales: {
            y: { beginAtZero: true, title: { display: true, text: 'Độ trễ (ms)' } }
          }
        }
      });
    });
  </script>
<?php endif; ?>
<?php
$formatMs = static fn ($value): string =>
    is_numeric($value) ? number_format((float) $value, 3, ',', '.') : '—';
?>

<?php foreach ($reports as $title => $result): ?>
  <h5 class="mt-4"><?= e($title) ?></h5>

  <?php if ($result === null): ?>
    <p>Chưa có kết quả cho kịch bản này.</p>
  <?php else: ?>
    <div class="alert alert-info">
      <strong>PASS</strong> <?= (int) $result['passed_runs'] ?>/<?= (int) $result['total_runs'] ?>
      (<?= e((string) $result['pass_rate_pct']) ?>%)
      <span class="ms-3"><strong>p50</strong> <?= $formatMs($result['p50_ms']) ?> ms</span>
      <span class="ms-3"><strong>p95</strong> <?= $formatMs($result['p95_ms']) ?> ms</span>
    </div>

    <div class="table-responsive">
      <table class="table table-bordered bg-white">
        <thead>
          <tr>
            <th>Lượt</th>
            <th>Kết quả</th>
            <th>Độ trễ (ms)</th>
            <th>JSON gửi (byte)</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($result['runs'] as $run): ?>
            <tr>
              <td><?= (int) $run['run'] ?></td>
              <td><?= $run['passed'] ? 'PASS' : 'FAIL' ?></td>
              <td><?= $formatMs($run['latency_ms'] ?? null) ?></td>
              <td><?= e((string) ($run['sent_payload_bytes'] ?? '—')) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
<?php endforeach; ?>