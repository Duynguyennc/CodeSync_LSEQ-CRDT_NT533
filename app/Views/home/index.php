<section class="hero-gradient py-5">
  <div class="container py-4">
    <div class="row align-items-center g-4">
      <div class="col-lg-7">
        <span class="badge rounded-pill text-bg-info mb-3 px-3 py-2">
          <i class="bi bi-cpu me-1"></i>Sequence CRDT (LSEQ) • PHP MVC • MySQL 3NF
        </span>
        <h1 class="display-5 fw-bold mb-3">
          Soạn thảo mã nguồn cộng tác <span class="text-info">không xung đột</span> theo thời gian thực
        </h1>
        <p class="lead text-light opacity-75 mb-4">
          CodeSync kết hợp nền tảng quản lý dự án PHP MVC + MySQL với thuật toán phân tán LSEQ CRDT chạy ngay trên trình duyệt,
          hỗ trợ chỉnh sửa đồng thời, ngắt mạng cục bộ và lưu lịch sử phiên bản.
        </p>
        <div class="d-flex flex-wrap gap-2">
          <?php if (Auth::check()): ?>
            <a href="<?= e(url('dashboard')) ?>" class="btn btn-info btn-lg fw-semibold">
              <i class="bi bi-folder2-open me-2"></i>Mở Không gian làm việc
            </a>
          <?php else: ?>
            <a href="<?= e(url('login')) ?>" class="btn btn-info btn-lg fw-semibold">
              <i class="bi bi-box-arrow-in-right me-2"></i>Đăng nhập để tạo phòng
            </a>
          <?php endif; ?>
          <a href="<?= e(url('explore')) ?>" class="btn btn-outline-light btn-lg">
            <i class="bi bi-compass me-2"></i>Khám phá phòng công khai
          </a>
        </div>
      </div>

      <div class="col-lg-5">
        <div class="card bg-dark text-light border-secondary shadow-lg">
          <div class="card-header border-secondary d-flex justify-content-between align-items-center">
            <span class="small code-font text-info"><i class="bi bi-terminal me-1"></i>Smart Client – Dumb Relay</span>
            <span class="badge bg-success">Zero Conflict</span>
          </div>
          <div class="card-body code-font small">
            <div class="text-secondary mb-2">// Kiến trúc 2 tầng xác thực (Seminar IS207):</div>
            <div><span class="text-warning">1.</span> PHP Web App: <span class="text-info">Stateful Session</span> (HttpOnly Cookie)</div>
            <div><span class="text-warning">2.</span> WebSocket Relay: <span class="text-info">Stateless JWT</span> (HS256 Bearer)</div>
            <div><span class="text-warning">3.</span> Trình duyệt: <span class="text-info">LSEQ CRDT</span> (Tọa độ bất biến)</div>
            <hr class="border-secondary my-3" />
            <div class="row text-center g-2">
              <div class="col-4">
                <div class="fs-5 fw-bold text-info"><?= (int)($userStats['total_users'] ?? 0) ?>+</div>
                <div class="text-secondary" style="font-size:11px;">Thành viên</div>
              </div>
              <div class="col-4">
                <div class="fs-5 fw-bold text-success"><?= count($publicRooms) ?>+</div>
                <div class="text-secondary" style="font-size:11px;">Phòng công khai</div>
              </div>
              <div class="col-4">
                <div class="fs-5 fw-bold text-warning"><?= count($languages) ?></div>
                <div class="text-secondary" style="font-size:11px;">Ngôn ngữ</div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<section class="py-5">
  <div class="container">
    <div class="d-flex justify-content-between align-items-center mb-4">
      <div>
        <h3 class="fw-bold mb-1">Phòng cộng tác công khai mới nhất</h3>
        <p class="text-muted mb-0">Khách (Guest) có thể mở xem trực tiếp mã nguồn và theo dõi chỉnh sửa thời gian thực.</p>
      </div>
      <a href="<?= e(url('explore')) ?>" class="btn btn-outline-primary btn-sm">Xem tất cả <i class="bi bi-arrow-right ms-1"></i></a>
    </div>

    <div class="row g-4">
      <?php foreach ($publicRooms as $room): ?>
        <div class="col-md-6 col-lg-4">
          <div class="card card-room h-100">
            <div class="card-body d-flex flex-column">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="badge" style="background-color: <?= e($room['badge_color']) ?>;">
                  <?= e($room['language_name']) ?>
                </span>
                <code class="small text-muted"><?= e($room['room_code']) ?></code>
              </div>
              <h5 class="card-title fw-bold"><?= e($room['title']) ?></h5>
              <p class="card-text text-muted small flex-grow-1">
                <?= e($room['description'] ?: 'Không có mô tả.') ?>
              </p>
              <div class="d-flex justify-content-between align-items-center pt-3 border-top small text-muted">
                <span><i class="bi bi-person me-1"></i><?= e($room['owner_name']) ?></span>
                <span><i class="bi bi-clock-history me-1"></i><?= (int)$room['snapshot_count'] ?> bản lưu</span>
              </div>
            </div>
            <div class="card-footer bg-white border-top-0 pb-3">
              <a href="<?= e(url('rooms/' . $room['room_code'])) ?>" class="btn btn-primary btn-sm w-100">
                <i class="bi bi-code-slash me-1"></i>Mở phòng Editor
              </a>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
