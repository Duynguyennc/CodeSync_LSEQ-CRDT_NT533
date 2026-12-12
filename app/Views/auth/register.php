<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
      <div class="card shadow-sm border-0 rounded-4">
        <div class="card-body p-4 p-md-5">
          <div class="text-center mb-4">
            <h3 class="fw-bold">Đăng ký tài khoản</h3>
            <p class="text-muted small">Tạo không gian lập trình cộng tác và quản lý phiên bản của riêng bạn.</p>
          </div>

          <form method="POST" action="<?= e(url('register')) ?>">
            <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />

            <div class="mb-3">
              <label class="form-label fw-semibold">Họ và tên</label>
              <input type="text" name="full_name" class="form-control" value="<?= e(old('full_name')) ?>" required placeholder="Nguyễn Văn A" />
            </div>

            <div class="mb-3">
              <label class="form-label fw-semibold">Email</label>
              <input type="email" name="email" class="form-control" value="<?= e(old('email')) ?>" required placeholder="mssv@gm.uit.edu.vn" />
            </div>

            <div class="mb-3">
              <label class="form-label fw-semibold">Mật khẩu (tối thiểu 6 ký tự)</label>
              <input type="password" name="password" class="form-control" minlength="6" required />
            </div>

            <div class="mb-4">
              <label class="form-label fw-semibold">Xác nhận mật khẩu</label>
              <input type="password" name="password_confirm" class="form-control" minlength="6" required />
            </div>

            <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold">Tạo tài khoản</button>
          </form>

          <p class="text-center small mt-3 mb-0">
            Đã có tài khoản? <a href="<?= e(url('login')) ?>" class="fw-semibold text-decoration-none">Đăng nhập</a>
          </p>
        </div>
      </div>
    </div>
  </div>
</div>
