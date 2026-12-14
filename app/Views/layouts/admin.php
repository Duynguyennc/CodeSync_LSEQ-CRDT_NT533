<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= e($pageTitle ?? 'Admin — CodeSync') ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />
  <link href="<?= e(asset('css/app.css')) ?>" rel="stylesheet" />
</head>
<body>
  <div class="admin-wrapper">
    <aside class="admin-sidebar p-3 d-flex flex-column">
      <a href="<?= e(url('admin')) ?>" class="d-flex align-items-center gap-2 text-white text-decoration-none fs-5 fw-bold mb-4 px-2">
        <i class="bi bi-code-square text-info"></i>
        <span>CodeSync Admin</span>
      </a>
      <?php $path = currentPath(); ?>
      <ul class="nav flex-column mb-auto">
        <li class="nav-item">
          <a href="<?= e(url('admin')) ?>" class="nav-link <?= $path === '/admin' ? 'active' : '' ?>">
            <i class="bi bi-speedometer2 me-2"></i>Tổng quan &amp; Thống kê
          </a>
        </li>
	<li class="nav-item">
          <a href="<?= e(url('admin/benchmarks')) ?>" class="nav-link <?= $path === '/admin/benchmarks' ? 'active' : '' ?>">
            <i class="bi bi-bar-chart-line me-2"></i>Kiểm thử hiệu năng
	  </a>
	</li>
        <li class="nav-item">
          <a href="<?= e(url('admin/users')) ?>" class="nav-link <?= str_starts_with($path, '/admin/users') ? 'active' : '' ?>">
            <i class="bi bi-people me-2"></i>Người dùng
          </a>
        </li>
        <li class="nav-item">
          <a href="<?= e(url('admin/rooms')) ?>" class="nav-link <?= str_starts_with($path, '/admin/rooms') ? 'active' : '' ?>">
            <i class="bi bi-window-stack me-2"></i>Phòng cộng tác
          </a>
        </li>
        <li class="nav-item">
          <a href="<?= e(url('admin/languages')) ?>" class="nav-link <?= str_starts_with($path, '/admin/languages') ? 'active' : '' ?>">
            <i class="bi bi-braces me-2"></i>Ngôn ngữ lập trình
          </a>
        </li>
        <li class="nav-item">
          <a href="<?= e(url('admin/mail-logs')) ?>" class="nav-link <?= str_starts_with($path, '/admin/mail-logs') ? 'active' : '' ?>">
            <i class="bi bi-envelope-paper me-2"></i>Nhật ký Email
          </a>
        </li>
        <li class="nav-item">
          <a href="<?= e(url('admin/print-report')) ?>" target="_blank" class="nav-link">
            <i class="bi bi-printer me-2"></i>In báo cáo tổng hợp
          </a>
        </li>
      </ul>

      <hr class="border-secondary" />
      <div class="d-grid gap-2">
        <a href="<?= e(url('dashboard')) ?>" class="btn btn-outline-info btn-sm">
          <i class="bi bi-arrow-left me-1"></i>Về Không gian làm việc
        </a>
        <form method="POST" action="<?= e(url('logout')) ?>">
          <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
          <button type="submit" class="btn btn-outline-danger btn-sm w-100">
            <i class="bi bi-box-arrow-right me-1"></i>Đăng xuất
          </button>
        </form>
      </div>
    </aside>

    <div class="admin-content">
      <header class="bg-white border-bottom px-4 py-3 d-flex justify-content-between align-items-center shadow-sm">
        <h5 class="mb-0 fw-bold text-dark"><?= e($pageTitle ?? 'Quản trị Hệ thống') ?></h5>
        <div class="small text-muted">
          <i class="bi bi-person-badge me-1 text-primary"></i>
          <?= e(Auth::user()['full_name'] ?? 'Admin') ?>
        </div>
      </header>

      <div class="p-4">
        <?php if (!empty($flashes)): ?>
          <?php foreach ($flashes as $f): ?>
            <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show" role="alert">
              <?= e($f['message']) ?>
              <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>

        <?= $content ?>
      </div>
    </div>
  </div>

  <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <?php if (!empty($extraScriptsHtml)) echo $extraScriptsHtml; ?>
</body>
</html>
