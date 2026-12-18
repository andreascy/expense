<?php
/**
 * Shared bootstrap for the accounting and payroll JSON endpoints.
 *
 *  - JSON responses and errors in one shape: {error: "..."}
 *  - session authentication (require_user / require_admin)
 *  - CSRF defence: state-changing requests must carry the X-Requested-With
 *    header that apiFetch() adds. Browsers only let same-origin scripts set
 *    custom headers, so a forged cross-site form or request cannot.
 */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/errors.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function json_error(string $msg, int $code = 422): never
{
    json_out(['error' => $msg], $code);
}

function require_user(): array
{
    if (empty($_SESSION['user'])) json_error('Your session has expired. Please sign in again.', 401);
    return $_SESSION['user'];
}

function require_admin(): array
{
    $u = require_user();
    if (($u['role'] ?? '') !== 'admin') json_error('Administrator access is required for this action.', 403);
    return $u;
}

function req_method(): string
{
    return $_SERVER['REQUEST_METHOD'] ?? 'GET';
}

function req_body(): array
{
    static $body = null;
    if ($body === null) {
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($body)) $body = $_POST ?: [];
    }
    return $body;
}

/** Fetch a trimmed string field from the request body. */
function in_str(array $src, string $key, string $default = ''): string
{
    return trim((string)($src[$key] ?? $default));
}

function in_num(array $src, string $key, float $default = 0.0): float
{
    $v = $src[$key] ?? $default;
    return is_numeric($v) ? (float)$v : $default;
}

function valid_date(string $d): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}

function require_date(string $d, string $label = 'Date'): string
{
    if (!valid_date($d)) throw new UserError("$label must be a valid date (YYYY-MM-DD).");
    return $d;
}

/** Round money to cents, normalising -0.0 to 0.0. */
function r2(float $v): float
{
    $r = round($v, 2);
    return $r == 0.0 ? 0.0 : $r;
}

// CSRF: every non-GET request must come from our own scripts.
if (!in_array(req_method(), ['GET', 'HEAD', 'OPTIONS'], true)
    && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'LumenBooks') {
    json_error('Request rejected: missing application header.', 403);
}

set_exception_handler(function (Throwable $e) {
    if ($e instanceof UserError) json_error($e->getMessage(), 422);
    error_log('[LumenBooks] ' . $e);
    json_error('Unexpected server error: ' . $e->getMessage(), 500);
});
