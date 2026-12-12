<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h4 class="fw-bold mb-1">Nhật ký Email (Mail Outbox)</h4>
    <div class="text-muted small">Hiển thị toàn bộ email mời cộng tác &amp; đặt lại mật khẩu đã gửi từ hệ thống (chế độ hiện tại: <code><?= e(MAIL_MODE) ?></code>).</div>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>Thời gian</th>
          <th>Người nhận</th>
          <th>Tiêu đề</th>
          <th>Chế độ</th>
          <th>Trạng thái</th>
          <th class="text-end">Nội dung</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($logs)): ?>
          <tr><td colspan="6" class="text-center text-muted py-4">Chưa có email nào được gửi. Hãy thử mời cộng tác viên hoặc dùng tính năng Quên mật khẩu.</td></tr>
        <?php else: ?>
          <?php foreach ($logs as $log): ?>
            <tr>
              <td><?= e($log['created_at'] ?? '') ?></td>
              <td><code><?= e($log['to'] ?? '') ?></code></td>
              <td class="fw-semibold"><?= e($log['subject'] ?? '') ?></td>
              <td><span class="badge text-bg-info"><?= e($log['mode'] ?? 'log') ?></span></td>
              <td>
                <span class="badge text-bg-<?= !empty($log['ok']) ? 'success' : 'warning' ?>">
                  <?= !empty($log['ok']) ? 'Đã ghi/gửi' : 'Lưu dự phòng' ?>
                </span>
              </td>
              <td class="text-end">
                <a href="<?= e(url('admin/mail-logs/' . ($log['id'] ?? ''))) ?>" target="_blank" class="btn btn-outline-primary btn-sm">
                  <i class="bi bi-eye me-1"></i>Xem Email
                </a>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="mt-3">
  <?= renderPagination($pagination ?? ['total_pages' => 1, 'page' => 1], 'admin/mail-logs') ?>
</div>
