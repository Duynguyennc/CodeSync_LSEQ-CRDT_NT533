<?php
/**
 * DashboardController: Khong gian lam viec ca nhan cua nguoi dung
 */
class DashboardController extends Controller
{
    public function index(): void
    {
        Auth::requireLogin();
        $user = Auth::user();

        $roomModel = new Room();
        $langModel = new Language();
        $invModel = new Invitation();

        $keyword = trim($_GET['q'] ?? '');
        $langId = isset($_GET['language_id']) ? (int)$_GET['language_id'] : null;
        $scope = $_GET['scope'] ?? 'all';
        if (!in_array($scope, ['all', 'owned', 'shared'], true)) {
            $scope = 'all';
        }

        $rooms = $roomModel->listByUser((int)$user['id'], $keyword, $langId ?: null, $scope);
        $languages = $langModel->all();
        $pendingInvitations = $invModel->listPendingForEmail($user['email'] ?? '');

        $this->view('dashboard/index', [
            'pageTitle' => 'Không gian làm việc — CodeSync',
            'rooms' => $rooms,
            'languages' => $languages,
            'pendingInvitations' => $pendingInvitations,
            'keyword' => $keyword,
            'selectedLanguageId' => $langId,
            'scope' => $scope,
        ]);
    }
}
