<div class="container py-4">
  <div class="row justify-content-center">
    <div class="col-lg-10">
      <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
          <h2 class="fw-bold mb-1">Hồ sơ cá nhân &amp; Bảo mật</h2>
          <p class="text-muted mb-0">Cập nhật tên hiển thị cộng tác và thay đổi mật khẩu đăng nhập.</p>
        </div>
        <a href="<?= e(url('dashboard')) ?>" class="btn btn-outline-secondary btn-sm">
          <i class="bi bi-arrow-left me-1"></i>Về Không gian làm việc
        </a>
      </div>

      <div class="row g-4">
        <div class="col-md-6">
          <div class="card shadow-sm h-100">
            <div class="card-header bg-white fw-bold">
              <i class="bi bi-person-vcard text-primary me-1"></i>Thông tin tài khoản
            </div>
            <div class="card-body">
              <form method="POST" action="<?= e(url('profile/update')) ?>">
                <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                <div class="mb-3">
                  <label class="form-label fw-semibold">Họ và tên</label>
                  <input type="text" name="full_name" class="form-control" value="<?= e($user['full_name']) ?>" required maxlength="100" />
                </div>
                <div class="mb-3">
                  <label class="form-label fw-semibold">Email</label>
                  <input type="email" class="form-control bg-light" value="<?= e($user['email']) ?>" disabled readonly />
                  <div class="form-text">Email là định danh đăng nhập và lời mời phòng, không thể tự thay đổi.</div>
                </div>
                <div class="row g-2 mb-3 small text-muted">
                  <div class="col-6">
                    Vai trò: <span class="badge text-bg-<?= $user['role_name'] === 'admin' ? 'warning' : 'info' ?>"><?= e($user['role_name']) ?></span>
                  </div>
                  <div class="col-6 text-end">
                    Tham gia: <?= e(formatDate($user['created_at'], 'd/m/Y')) ?>
                  </div>
                </div>
                <button type="submit" class="btn btn-primary fw-semibold">
                  <i class="bi bi-check2-circle me-1"></i>Lưu thông tin
                </button>
              </form>
            </div>
          </div>
        </div>

        <div class="col-md-6">
          <div class="card shadow-sm h-100">
            <div class="card-header bg-white fw-bold">
              <i class="bi bi-shield-lock text-primary me-1"></i>Đổi mật khẩu
            </div>
            <div class="card-body">
              <form method="POST" action="<?= e(url('profile/password')) ?>">
                <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                <div class="mb-3">
                  <label class="form-label fw-semibold">Mật khẩu hiện tại</label>
                  <input type="password" name="current_password" class="form-control" required />
                </div>
                <div class="mb-3">
                  <label class="form-label fw-semibold">Mật khẩu mới (tối thiểu 6 ký tự)</label>
                  <input type="password" name="new_password" class="form-control" minlength="6" required />
                </div>
                <div class="mb-3">
                  <label class="form-label fw-semibold">Xác nhận mật khẩu mới</label>
                  <input type="password" name="new_password_confirm" class="form-control" minlength="6" required />
                </div>
                <button type="submit" class="btn btn-warning fw-semibold">
                  <i class="bi bi-key me-1"></i>Cập nhật mật khẩu
                </button>
              </form>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
