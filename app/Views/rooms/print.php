<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <title><?= e($pageTitle) ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="<?= e(asset('css/print.css')) ?>" rel="stylesheet" />
</head>
<body>
  <div class="print-sheet">
    <div class="no-print d-flex justify-content-between align-items-center mb-4 pb-3 border-bottom">
      <a href="<?= e(url('rooms/' . $room['room_code'])) ?>" class="btn btn-outline-secondary btn-sm">&larr; Quay lại phòng Editor</a>
      <button onclick="window.print()" class="btn btn-primary btn-sm fw-semibold">In ngay / Xuất PDF</button>
    </div>

    <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3">
      <div>
        <h3 class="fw-bold mb-1"><?= e($room['title']) ?></h3>
        <div class="small text-muted">
          Mã phòng: <code><?= e($room['room_code']) ?></code> • Ngôn ngữ: <strong><?= e($room['language_name']) ?></strong> • Chủ phòng: <strong><?= e($room['owner_name']) ?></strong>
        </div>
      </div>
      <div class="text-end small text-muted">
        <div><strong>CodeSync Workspace</strong></div>
        <div>Ngày in: <?= date('d/m/Y H:i') ?></div>
      </div>
    </div>

    <div class="mb-3 small">
      <strong>Phiên bản Snapshot:</strong>
      <?= $snapshot ? e($snapshot['version_label']) . ' (' . e($snapshot['author_name']) . ' • ' . e(formatDate($snapshot['created_at'])) . ')' : 'Bản khởi tạo trống' ?>
      <br />
      <strong>Thành viên cộng tác:</strong>
      <?php
        $names = array_map(fn($m) => $m['full_name'] . ' (' . $m['permission'] . ')', $members);
        echo e(implode(', ', $names));
      ?>
    </div>

    <?php
      $lines = preg_split("/\r\n|\n|\r/", $snapshot ? $snapshot['content'] : '');
    ?>
    <table class="code-print-table">
      <tbody>
        <?php foreach ($lines as $idx => $line): ?>
          <tr>
            <td class="ln"><?= $idx + 1 ?></td>
            <td class="src"><?= e($line === '' ? ' ' : $line) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</body>
</html>
