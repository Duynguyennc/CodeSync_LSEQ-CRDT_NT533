<?php
$totals = $stats['totals'] ?? [];
$byLanguage = $stats['by_language'] ?? [];
$topRooms = $stats['top_rooms'] ?? [];
?>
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
      <a href="<?= e(url('admin')) ?>" class="btn btn-outline-secondary btn-sm">&larr; Quay lại Dashboard Admin</a>
      <button onclick="window.print()" class="btn btn-primary btn-sm fw-semibold">In báo cáo / Lưu PDF</button>
    </div>

    <div class="text-center border-bottom pb-3 mb-4">
      <h3 class="fw-bold mb-1">BÁO CÁO THỐNG KÊ HỆ THỐNG CODESYNC</h3>
      <div class="small text-muted">
        Nền tảng Soạn thảo Mã nguồn Cộng tác Thời gian thực (LSEQ CRDT + PHP MVC + MySQL 3NF)<br />
        Ngày xuất báo cáo: <?= date('d/m/Y H:i:s') ?> • Người lập: <?= e(Auth::user()['full_name'] ?? 'Admin') ?>
      </div>
    </div>

    <h5 class="fw-bold mb-2">1. Chỉ số tổng quan</h5>
    <table class="table table-bordered table-sm mb-4">
      <tbody>
        <tr><th>Tổng số người dùng</th><td><?= (int)($totals['total_users'] ?? 0) ?> (Đang hoạt động: <?= (int)($totals['active_users'] ?? 0) ?>)</td></tr>
        <tr><th>Tổng số phòng cộng tác</th><td><?= (int)($totals['total_rooms'] ?? 0) ?> (Công khai: <?= (int)($totals['public_rooms'] ?? 0) ?>)</td></tr>
        <tr><th>Tổng số phiên bản Snapshot</th><td><?= (int)($totals['total_snapshots'] ?? 0) ?></td></tr>
        <tr><th>Số lời mời đang chờ xác nhận</th><td><?= (int)($totals['pending_invitations'] ?? 0) ?></td></tr>
      </tbody>
    </table>

    <h5 class="fw-bold mb-2">2. Thống kê theo ngôn ngữ lập trình</h5>
    <table class="table table-bordered table-sm mb-4">
      <thead class="table-light"><tr><th>Ngôn ngữ</th><th class="text-end">Số phòng sử dụng</th></tr></thead>
      <tbody>
        <?php foreach ($byLanguage as $l): ?>
          <tr><td><?= e($l['name']) ?></td><td class="text-end"><?= (int)$l['total'] ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <h5 class="fw-bold mb-2">3. Top 5 Phòng hoạt động nổi bật</h5>
    <table class="table table-bordered table-sm">
      <thead class="table-light">
        <tr><th>Mã phòng</th><th>Tên phòng</th><th>Ngôn ngữ</th><th>Chủ phòng</th><th>Thành viên</th><th>Snapshots</th></tr>
      </thead>
      <tbody>
        <?php foreach ($topRooms as $r): ?>
          <tr>
            <td><code><?= e($r['room_code']) ?></code></td>
            <td><?= e($r['title']) ?></td>
            <td><?= e($r['language_name']) ?></td>
            <td><?= e($r['owner_name']) ?></td>
            <td class="text-center"><?= (int)$r['member_count'] ?></td>
            <td class="text-center"><?= (int)$r['snapshot_count'] ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</body>
</html>
