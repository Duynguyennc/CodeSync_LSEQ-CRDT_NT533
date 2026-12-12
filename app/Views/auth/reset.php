<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
      <div class="card shadow-sm border-0 rounded-4">
        <div class="card-body p-4 p-md-5">
          <h3 class="fw-bold mb-2">Đặt lại mật khẩu mới</h3>
          <p class="text-muted small mb-4">Tài khoản: <strong><?= e($email) ?></strong></p>

          <form method="POST" action="<?= e(url('reset-password')) ?>">
            <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
            <input type="hidden" name="token" value="<?= e($token) ?>" />

            <div class="mb-3">
              <label class="form-label fw-semibold">Mật khẩu mới</label>
              <input type="password" name="password" class="form-control" minlength="6" required />
            </div>

            <div class="mb-4">
              <label class="form-label fw-semibold">Xác nhận mật khẩu mới</label>
              <input type="password" name="password_confirm" class="form-control" minlength="6" required />
            </div>

            <button type="submit" class="btn btn-primary w-100">Cập nhật mật khẩu</button>
          </form>
        </div>
      </div>
    </div>
  </div>
</div>
