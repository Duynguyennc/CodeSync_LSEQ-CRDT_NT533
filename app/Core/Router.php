<?php
/**
 * Router don gian ho tro tham so {param} cho mo hinh PHP MVC
 */
class Router
{
    private array $routes = [];

    public function get(string $pattern, array $handler): void
    {
        $this->addRoute('GET', $pattern, $handler);
    }

    public function post(string $pattern, array $handler): void
    {
        $this->addRoute('POST', $pattern, $handler);
    }

    private function addRoute(string $method, string $pattern, array $handler): void
    {
        $normalized = '/' . trim($pattern, '/');
        $regex = preg_replace('/\{([a-zA-Z0-9_]+)\}/', '(?P<$1>[^/]+)', $normalized);
        $regex = '#^' . $regex . '$#';

        $this->routes[] = [
            'method' => $method,
            'pattern' => $normalized,
            'regex' => $regex,
            'handler' => $handler,
        ];
    }

    public function dispatch(string $method, string $path): void
    {
        $normalizedPath = '/' . trim($path, '/');

        foreach ($this->routes as $route) {
            if ($route['method'] !== strtoupper($method)) {
                continue;
            }
            if (preg_match($route['regex'], $normalizedPath, $matches)) {
                $params = [];
                foreach ($matches as $key => $val) {
                    if (is_string($key)) {
                        $params[$key] = urldecode($val);
                    }
                }
                [$controllerClass, $action] = $route['handler'];
                $controller = new $controllerClass();
                call_user_func_array([$controller, $action], array_values($params));
                return;
            }
        }

        http_response_code(404);
        echo '<div style="font-family:sans-serif;padding:48px;text-align:center;">'
            . '<h2>404 - Không tìm thấy trang</h2>'
            . '<p>Đường dẫn <code>' . e($normalizedPath) . '</code> không tồn tại.</p>'
            . '<p><a href="' . e(url('')) . '">Quay về trang chủ CodeSync</a></p>'
            . '</div>';
    }
}
