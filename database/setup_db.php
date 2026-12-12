<?php
/**
 * Script khoi tao CSDL MySQL tu file database/schema.sql
 * Cach chay: php database/setup_db.php
 */

require_once dirname(__DIR__) . '/config/config.php';

$schemaFile = __DIR__ . '/schema.sql';
if (!file_exists($schemaFile)) {
    fwrite(STDERR, "[LOI] Khong tim thay file schema.sql\n");
    exit(1);
}

$sql = file_get_contents($schemaFile);
if ($sql === false) {
    fwrite(STDERR, "[LOI] Khong doc duoc schema.sql\n");
    exit(1);
}

try {
    $dsn = sprintf('mysql:host=%s;port=%d;charset=%s', DB_HOST, DB_PORT, DB_CHARSET);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    // Loai bo comment dong "--" va tach cac cau lenh SQL
    $lines = preg_split("/\r\n|\n|\r/", $sql);
    $cleanLines = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $cleanSql = implode("\n", $cleanLines);
    $statements = array_filter(array_map('trim', explode(";\n", $cleanSql)));

    foreach ($statements as $stmt) {
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }

    echo "[OK] Khoi tao thanh cong CSDL '" . DB_NAME . "' va du lieu mau!\n";

    $pdo->exec("USE `" . DB_NAME . "`");
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    echo "Cac bang da tao (" . count($tables) . "): " . implode(', ', $tables) . "\n";
} catch (PDOException $e) {
    fwrite(STDERR, "[LOI MYSQL] " . $e->getMessage() . "\n");
    fwrite(STDERR, "Hay dam bao dich vu MySQL trong WAMP/XAMPP dang chay tren cong " . DB_PORT . ".\n");
    exit(1);
}
