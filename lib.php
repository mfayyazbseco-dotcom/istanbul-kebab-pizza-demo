<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Rome');

function config_candidates(): array
{
    return [
        dirname(__DIR__) . '/istanbul-config.php',
        __DIR__ . '/config.php',
    ];
}

function existing_config_path(): ?string
{
    foreach (config_candidates() as $path) {
        if (is_file($path)) {
            return $path;
        }
    }
    return null;
}

function load_config(): ?array
{
    $path = existing_config_path();
    if ($path === null) {
        return null;
    }
    $config = require $path;
    return is_array($config) ? $config : null;
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
}

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('IKPSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    start_secure_session();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function require_csrf(): void
{
    start_secure_session();
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($sent) || empty($_SESSION['csrf_token']) || !hash_equals((string) $_SESSION['csrf_token'], $sent)) {
        json_response(['ok' => false, 'error' => 'Token di sicurezza scaduto. Aggiorna la pagina e riprova.'], 419);
    }
}

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function request_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    if (strlen($raw) > 600000) {
        json_response(['ok' => false, 'error' => 'La richiesta è troppo grande.'], 413);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        json_response(['ok' => false, 'error' => 'Dati della richiesta non validi.'], 400);
    }
    return $data;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $config = load_config();
    if ($config === null) {
        json_response([
            'ok' => false,
            'error' => 'La configurazione del sito non è ancora completa.',
            'code' => 'not_installed',
        ], 503);
    }
    foreach (['db_host', 'db_name', 'db_user', 'db_pass'] as $key) {
        if (!isset($config[$key]) || !is_string($config[$key])) {
            json_response(['ok' => false, 'error' => 'La configurazione del sito è incompleta.'], 500);
        }
    }
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=utf8mb4',
        $config['db_host'],
        $config['db_name']
    );
    try {
        $pdo = new PDO($dsn, $config['db_user'], $config['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (Throwable $e) {
        error_log('Istanbul site database connection failed: ' . $e->getMessage());
        json_response(['ok' => false, 'error' => 'Database non disponibile. Riprova più tardi.'], 503);
    }
    return $pdo;
}

function current_admin(): ?array
{
    start_secure_session();
    if (empty($_SESSION['admin_id']) || empty($_SESSION['admin_username'])) {
        return null;
    }
    return [
        'id' => (int) $_SESSION['admin_id'],
        'username' => (string) $_SESSION['admin_username'],
    ];
}

function require_admin(): array
{
    $admin = current_admin();
    if ($admin === null) {
        json_response(['ok' => false, 'error' => 'Accedi prima come admin.'], 401);
    }
    return $admin;
}

function clean_string($value, int $maxLength): string
{
    if (!is_string($value) && !is_numeric($value)) {
        return '';
    }
    $value = trim((string) $value);
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $maxLength);
    }
    return substr($value, 0, $maxLength);
}

function valid_time(string $value): bool
{
    return (bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value);
}
