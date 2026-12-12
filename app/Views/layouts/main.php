<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= e($pageTitle ?? APP_NAME) ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />
  <link href="<?= e(asset('css/app.css')) ?>" rel="stylesheet" />
  <?php if (!empty($extraHeadHtml)) echo $extraHeadHtml; ?>
</head>
<body>
  <nav class="navbar navbar-expand-lg navbar-dark navbar-codesync sticky-top">
    <div class="container">
      <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="<?= e(url('')) ?>">
        <i class="bi bi-code-square text-info"></i>
        <span>CodeSync</span>
      </a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNavbar">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="mainNavbar">
        <ul class="navbar-nav me-auto mb-2 mb-lg-0">
          <li class="nav-item">
            <a class="nav-link <?= currentPath() === '/' ? 'active' : '' ?>" href="<?= e(url('')) ?>">Trang chủ</a>
          </li>
          <li class="nav-item">
            <a class="nav-link <?= currentPath() === '/explore' ? 'active' : '' ?>" href="<?= e(url('explore')) ?>">Khám phá</a>
          </li>
          <?php if (Auth::check()): ?>
            <li class="nav-item">
              <a class="nav-link <?= currentPath() === '/dashboard' ? 'active' : '' ?>" href="<?= e(url('dashboard')) ?>">Không gian làm việc</a>
            </li>
          <?php endif; ?>
          <?php if (Auth::isAdmin()): ?>
            <li class="nav-item">
              <a class="nav-link text-warning fw-semibold" href="<?= e(url('admin')) ?>">
                <i class="bi bi-shield-lock me-1"></i>Quản trị
              </a>
            </li>
          <?php endif; ?>
        </ul>

        <form class="d-flex me-lg-3 my-2 my-lg-0" method="POST" action="<?= e(url('rooms/join')) ?>">
          <div class="input-group input-group-sm">
            <input type="text" name="room_code" class="form-control bg-dark text-light border-secondary code-font" placeholder="Nhập mã phòng (vd: lseq-crdt-01)" />
            <button class="btn btn-outline-info" type="submit">Vào phòng</button>
          </div>
        </form>

        <ul class="navbar-nav">
          <?php if (Auth::check()): $u = Auth::user(); ?>
            <li class="nav-item dropdown">
              <a class="nav-link dropdown-toggle d-flex align-items-center gap-1" href="#" role="button" data-bs-toggle="dropdown">
                <i class="bi bi-person-circle text-info"></i>
                <span><?= e($u['full_name']) ?></span>
              </a>
              <ul class="dropdown-menu dropdown-menu-end shadow">
                <li><span class="dropdown-item-text small text-muted"><?= e($u['email']) ?></span></li>
                <li><hr class="dropdown-divider" /></li>
                <li><a class="dropdown-item" href="<?= e(url('dashboard')) ?>"><i class="bi bi-folder2-open me-2"></i>Phòng của tôi</a></li>
                <li><a class="dropdown-item" href="<?= e(url('profile')) ?>"><i class="bi bi-person-gear me-2"></i>Hồ sơ &amp; Đổi mật khẩu</a></li>
                <?php if (Auth::isAdmin()): ?>
                  <li><a class="dropdown-item" href="<?= e(url('admin')) ?>"><i class="bi bi-speedometer2 me-2"></i>Trang Quản trị</a></li>
                <?php endif; ?>
                <li><hr class="dropdown-divider" /></li>
                <li>
                  <form method="POST" action="<?= e(url('logout')) ?>">
                    <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                    <button type="submit" class="dropdown-item text-danger"><i class="bi bi-box-arrow-right me-2"></i>Đăng xuất</button>
                  </form>
                </li>
              </ul>
            </li>
          <?php else: ?>
            <li class="nav-item me-2">
              <a class="btn btn-outline-light btn-sm mt-1 mt-lg-0" href="<?= e(url('login')) ?>">Đăng nhập</a>
            </li>
            <li class="nav-item">
              <a class="btn btn-info btn-sm fw-semibold mt-1 mt-lg-0" href="<?= e(url('register')) ?>">Đăng ký</a>
            </li>
          <?php endif; ?>
        </ul>
      </div>
    </div>
  </nav>

  <?php if (!empty($flashes)): ?>
    <div class="container mt-3">
      <?php foreach ($flashes as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show shadow-sm" role="alert">
          <?= e($f['message']) ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <main><?= $content ?></main>

  <footer class="bg-dark text-secondary py-4 mt-5 border-top border-secondary-subtle">
    <div class="container d-flex flex-column flex-md-row justify-content-between align-items-center gap-2 small">
      <div>
        <strong class="text-light">CodeSync</strong> — Nền tảng Soạn thảo Mã nguồn Cộng tác Thời gian thực (LSEQ CRDT + PHP MVC + MySQL 3NF)
      </div>
      <div>
        Đồ án IS207 &amp; NT533 — UIT (Nguyễn Đức Duy • Đinh Nguyễn Tường Duy)
      </div>
    </div>
  </footer>

  <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <?php if (!empty($extraScriptsHtml)) echo $extraScriptsHtml; ?>
</body>
</html>
