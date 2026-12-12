<?php
/**
 * Base Controller cung cap render view, JSON response, redirect va flash message
 */
class Controller
{
    protected function view(string $viewPath, array $data = [], ?string $layout = 'main'): void
    {
        $viewFile = APP_PATH . DIRECTORY_SEPARATOR . 'Views' . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $viewPath) . '.php';

        if (!file_exists($viewFile)) {
            http_response_code(500);
            echo "Khong tim thay view: " . e($viewPath);
            return;
        }

        $flashes = $this->getFlashes();
        extract($data, EXTR_SKIP);

        ob_start();
        require $viewFile;
        $content = ob_get_clean();

        if ($layout === null) {
            echo $content;
            clearOldInput();
            return;
        }

        $layoutFile = APP_PATH . DIRECTORY_SEPARATOR . 'Views' . DIRECTORY_SEPARATOR
            . 'layouts' . DIRECTORY_SEPARATOR . $layout . '.php';
        if (!file_exists($layoutFile)) {
            echo $content;
            clearOldInput();
            return;
        }

        require $layoutFile;
        clearOldInput();
    }

    protected function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    protected function redirect(string $path): void
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            header('Location: ' . $path);
        } elseif (str_starts_with($path, '/') && BASE_PATH !== '' && str_starts_with($path, BASE_PATH)) {
            header('Location: ' . $path);
        } else {
            header('Location: ' . url($path));
        }
        exit;
    }

    protected function flash(string $type, string $message): void
    {
        $_SESSION['_flashes'][] = [
            'type' => $type,
            'message' => $message,
        ];
    }

    protected function getFlashes(): array
    {
        $flashes = $_SESSION['_flashes'] ?? [];
        unset($_SESSION['_flashes']);
        return $flashes;
    }

    protected function requireValidCsrf(): void
    {
        $token = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        if (!Auth::verifyCsrf($token)) {
            $this->flash('danger', 'Phiên biểu mẫu không hợp lệ hoặc đã hết hạn (CSRF check).');
            $back = $_SERVER['HTTP_REFERER'] ?? url('');
            header('Location: ' . $back);
            exit;
        }
    }
}
