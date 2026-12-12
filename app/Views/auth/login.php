<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
      <div class="card shadow-sm border-0 rounded-4">
        <div class="card-body p-4 p-md-5">
          <div class="text-center mb-4">
            <i class="bi bi-code-square text-primary fs-1"></i>
            <h3 class="fw-bold mt-2">Đăng nhập CodeSync</h3>
            <p class="text-muted small">Phiên làm việc được bảo vệ bằng Session Cookie (HttpOnly, SameSite=Lax).</p>
          </div>

          <form method="POST" action="<?= e(url('login')) ?>">
            <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
            <input type="hidden" name="next" value="<?= e($next ?? '') ?>" />

            <div class="mb-3">
              <label class="form-label fw-semibold">Địa chỉ Email</label>
              <input type="email" name="email" class="form-control" value="<?= e(old('email')) ?>" required autofocus placeholder="duynd@codesync.uit.edu.vn" />
            </div>

            <div class="mb-3">
              <div class="d-flex justify-content-between">
                <label class="form-label fw-semibold">Mật khẩu</label>
                <a href="<?= e(url('forgot-password')) ?>" class="small text-decoration-none">Quên mật khẩu?</a>
              </div>
              <input type="password" name="password" class="form-control" required placeholder="••••••" />
            </div>

            <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold">Đăng nhập</button>
          </form>

          <hr class="my-4" />
          <div class="bg-light rounded p-3 small">
            <div class="fw-bold mb-1">Tài khoản Demo (Mật khẩu chung: <code>123456</code>)</div>
            <div>• Admin: <code>admin@codesync.uit.edu.vn</code></div>
            <div>• User 1: <code>duynd@codesync.uit.edu.vn</code></div>
            <div>• User 2: <code>duydnt@codesync.uit.edu.vn</code></div>
          </div>

          <p class="text-center small mt-3 mb-0">
            Chưa có tài khoản? <a href="<?= e(url('register')) ?>" class="fw-semibold text-decoration-none">Đăng ký ngay</a>
          </p>
        </div>
      </div>
    </div>
  </div>
</div>
