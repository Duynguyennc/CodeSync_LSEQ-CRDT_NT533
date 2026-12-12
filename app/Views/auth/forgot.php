<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
      <div class="card shadow-sm border-0 rounded-4">
        <div class="card-body p-4 p-md-5">
          <h3 class="fw-bold mb-2">Quên mật khẩu</h3>
          <p class="text-muted small mb-4">
            Nhập email tài khoản của bạn. Hệ thống sẽ tạo liên kết đặt lại mật khẩu và gửi qua Mailer (có thể xem lại ngay trong Admin &rarr; Nhật ký Email khi chạy cục bộ).
          </p>

          <form method="POST" action="<?= e(url('forgot-password')) ?>">
            <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
            <div class="mb-3">
              <label class="form-label fw-semibold">Địa chỉ Email</label>
              <input type="email" name="email" class="form-control" required placeholder="duynd@codesync.uit.edu.vn" />
            </div>
            <button type="submit" class="btn btn-primary w-100">Gửi liên kết khôi phục</button>
          </form>

          <div class="text-center mt-3">
            <a href="<?= e(url('login')) ?>" class="small text-decoration-none">&larr; Quay lại Đăng nhập</a>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
