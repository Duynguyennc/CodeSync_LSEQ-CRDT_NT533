<?php
/**
 * ProfileController: Quan ly thong tin ca nhan va doi mat khau nguoi dung dang dang nhap
 */
class ProfileController extends Controller
{
    public function index(): void
    {
        Auth::requireLogin();
        $userModel = new User();
        $user = $userModel->findById(Auth::id());

        if (!$user) {
            Auth::logout();
            $this->redirect('login');
        }

        $this->view('profile/index', [
            'pageTitle' => 'Hồ sơ cá nhân & Đổi mật khẩu — CodeSync',
            'user' => $user,
        ]);
    }

    public function updateInfo(): void
    {
        Auth::requireLogin();
        $this->requireValidCsrf();

        $fullName = trim($_POST['full_name'] ?? '');
        if ($fullName === '') {
            $this->flash('danger', 'Họ và tên không được để trống.');
            $this->redirect('profile');
        }

        $userModel = new User();
        $user = $userModel->findById(Auth::id());
        if (!$user) {
            Auth::logout();
            $this->redirect('login');
        }

        $userModel->update(
            (int)$user['id'],
            $fullName,
            $user['email'],
            (int)$user['role_id'],
            $user['status']
        );
        $_SESSION['user']['full_name'] = $fullName;

        $this->flash('success', 'Đã cập nhật thông tin hồ sơ thành công.');
        $this->redirect('profile');
    }

    public function updatePassword(): void
    {
        Auth::requireLogin();
        $this->requireValidCsrf();

        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['new_password_confirm'] ?? '';

        $userModel = new User();
        $user = $userModel->findById(Auth::id());
        if (!$user || !password_verify($currentPassword, $user['password_hash'])) {
            $this->flash('danger', 'Mật khẩu hiện tại không chính xác.');
            $this->redirect('profile');
        }

        if (strlen($newPassword) < 6) {
            $this->flash('danger', 'Mật khẩu mới phải có ít nhất 6 ký tự.');
            $this->redirect('profile');
        }
        if ($newPassword !== $confirmPassword) {
            $this->flash('danger', 'Xác nhận mật khẩu mới không khớp.');
            $this->redirect('profile');
        }

        $userModel->resetPassword((int)$user['id'], $newPassword);
        $this->flash('success', 'Đổi mật khẩu thành công!');
        $this->redirect('profile');
    }
}
