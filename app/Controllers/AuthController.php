<?php
/**
 * AuthController: Dang nhap, Dang ky, Dang xuat, Quen mat khau (Mailer + Token)
 */
class AuthController extends Controller
{
    public function showLogin(): void
    {
        if (Auth::check()) {
            $this->redirect('dashboard');
        }
        $this->view('auth/login', [
            'pageTitle' => 'Đăng nhập — CodeSync',
            'next' => $_GET['next'] ?? '',
        ]);
    }

    public function login(): void
    {
        $this->requireValidCsrf();

        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $next = trim($_POST['next'] ?? '');
        setOldInput(['email' => $email]);

        if ($email === '' || $password === '') {
            $this->flash('danger', 'Vui lòng nhập đầy đủ email và mật khẩu.');
            $this->redirect('login' . ($next !== '' ? '?next=' . urlencode($next) : ''));
        }

        $userModel = new User();
        $user = $userModel->findByEmail($email);

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $this->flash('danger', 'Email hoặc mật khẩu không chính xác.');
            $this->redirect('login' . ($next !== '' ? '?next=' . urlencode($next) : ''));
        }

        if ($user['status'] === 'locked') {
            $this->flash('danger', 'Tài khoản của bạn đã bị khóa. Vui lòng liên hệ Quản trị viên.');
            $this->redirect('login');
        }

        Auth::login($user);
        clearOldInput();
        $this->flash('success', 'Đăng nhập thành công! Chào mừng ' . $user['full_name'] . '.');

        if (isSafeRelativeRedirect($next)) {
            header('Location: ' . $next);
            exit;
        }

        if (Auth::isAdmin()) {
            $this->redirect('admin');
        }
        $this->redirect('dashboard');
    }

    public function showRegister(): void
    {
        if (Auth::check()) {
            $this->redirect('dashboard');
        }
        $this->view('auth/register', [
            'pageTitle' => 'Đăng ký tài khoản — CodeSync',
        ]);
    }

    public function register(): void
    {
        $this->requireValidCsrf();

        $fullName = trim($_POST['full_name'] ?? '');
        $email = trim(strtolower($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['password_confirm'] ?? '';
        setOldInput(['full_name' => $fullName, 'email' => $email]);

        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->flash('danger', 'Vui lòng nhập họ tên và địa chỉ email hợp lệ.');
            $this->redirect('register');
        }
        if (strlen($password) < 6) {
            $this->flash('danger', 'Mật khẩu phải có ít nhất 6 ký tự.');
            $this->redirect('register');
        }
        if ($password !== $confirm) {
            $this->flash('danger', 'Mật khẩu xác nhận không khớp.');
            $this->redirect('register');
        }

        $userModel = new User();
        if ($userModel->findByEmail($email)) {
            $this->flash('danger', 'Email này đã được sử dụng.');
            $this->redirect('register');
        }

        $newId = $userModel->create($fullName, $email, $password, 2);
        $user = $userModel->findById($newId);

        $welcomeHtml = '
            <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;border:1px solid #e2e8f0;border-radius:10px;">
                <h2 style="color:#0f172a;">Chào mừng đến với CodeSync!</h2>
                <p>Xin chào <strong>' . e($fullName) . '</strong>,</p>
                <p>Tài khoản của bạn đã được kích hoạt thành công trên nền tảng soạn thảo mã nguồn cộng tác <strong>CodeSync (IS207)</strong>.</p>
                <p><a href="' . e(fullUrl('dashboard')) . '" style="display:inline-block;padding:10px 20px;background:#2563eb;color:#fff;text-decoration:none;border-radius:6px;">Vào Không gian làm việc</a></p>
            </div>';
        Mailer::send($email, '[CodeSync] Chào mừng thành viên mới', $welcomeHtml);

        Auth::login($user);
        clearOldInput();
        $this->flash('success', 'Đăng ký thành công! Tài khoản của bạn đã sẵn sàng.');
        $this->redirect('dashboard');
    }

    public function logout(): void
    {
        $this->requireValidCsrf();
        Auth::logout();
        Auth::startSession();
        $this->flash('info', 'Bạn đã đăng xuất an toàn.');
        $this->redirect('');
    }

    public function showForgot(): void
    {
        $this->view('auth/forgot', [
            'pageTitle' => 'Quên mật khẩu — CodeSync',
        ]);
    }

    public function sendReset(): void
    {
        $this->requireValidCsrf();
        $email = trim(strtolower($_POST['email'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->flash('danger', 'Vui lòng nhập email hợp lệ.');
            $this->redirect('forgot-password');
        }

        $userModel = new User();
        $user = $userModel->findByEmail($email);

        if ($user) {
            $token = bin2hex(random_bytes(24));
            $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));
            $userModel->setResetToken((int)$user['id'], $token, $expires);

            $resetLink = fullUrl('reset-password?token=' . urlencode($token));
            $html = '
                <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;border:1px solid #e2e8f0;border-radius:10px;">
                    <h2 style="color:#0f172a;">Yêu cầu đặt lại mật khẩu CodeSync</h2>
                    <p>Xin chào <strong>' . e($user['full_name']) . '</strong>,</p>
                    <p>Nhấn vào nút bên dưới để đặt lại mật khẩu mới (hiệu lực trong 60 phút):</p>
                    <p><a href="' . e($resetLink) . '" style="display:inline-block;padding:10px 20px;background:#2563eb;color:#fff;text-decoration:none;border-radius:6px;">Đặt lại mật khẩu</a></p>
                    <p style="font-size:12px;color:#64748b;">Hoặc sao chép liên kết: ' . e($resetLink) . '</p>
                </div>';
            $mailRes = Mailer::send($email, '[CodeSync] Khôi phục mật khẩu', $html);
            $this->flash('success', 'Đã tạo liên kết khôi phục cho ' . $email . '. ' . $mailRes['message']);
        } else {
            $this->flash('info', 'Nếu email tồn tại trong hệ thống, liên kết khôi phục đã được gửi đi.');
        }

        $this->redirect('forgot-password');
    }

    public function showReset(): void
    {
        $token = trim($_GET['token'] ?? '');
        $userModel = new User();
        $user = $token !== '' ? $userModel->findByResetToken($token) : null;

        if (!$user) {
            $this->flash('danger', 'Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn.');
            $this->redirect('forgot-password');
        }

        $this->view('auth/reset', [
            'pageTitle' => 'Đặt lại mật khẩu — CodeSync',
            'token' => $token,
            'email' => $user['email'],
        ]);
    }

    public function doReset(): void
    {
        $this->requireValidCsrf();
        $token = trim($_POST['token'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['password_confirm'] ?? '';

        $userModel = new User();
        $user = $token !== '' ? $userModel->findByResetToken($token) : null;

        if (!$user) {
            $this->flash('danger', 'Token khôi phục không hợp lệ hoặc đã hết hạn.');
            $this->redirect('forgot-password');
        }
        if (strlen($password) < 6 || $password !== $confirm) {
            $this->flash('danger', 'Mật khẩu mới phải từ 6 ký tự và khớp với xác nhận.');
            $this->redirect('reset-password?token=' . urlencode($token));
        }

        $userModel->resetPassword((int)$user['id'], $password);
        $this->flash('success', 'Đặt lại mật khẩu thành công! Hãy đăng nhập với mật khẩu mới.');
        $this->redirect('login');
    }
}
