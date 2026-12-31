<?php
/**
 * Built-in PHP dev-server router matching Apache clean-URL behavior.
 * Supports extensionless routes (/safety, /orders, /product?id=1) and static assets.
 */

declare(strict_types=1);

$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');
$query = (string)(parse_url($uri, PHP_URL_QUERY) ?? '');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// Redirect GET/HEAD requests that explicitly include index.php or .php (except /api/) to clean URLs
if (($method === 'GET' || $method === 'HEAD') && !str_starts_with($path, '/api/')) {
    if ($path === '/index.php') {
        header('Location: /' . ($query !== '' ? '?' . $query : ''), true, 301);
        exit;
    }
    if (preg_match('#^/(.+)\.php$#', $path, $m)) {
        header('Location: /' . $m[1] . ($query !== '' ? '?' . $query : ''), true, 301);
        exit;
    }
}

$fullPath = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $path);
if ($path !== '/' && is_file($fullPath)) {
    return false;
}

$trimmed = trim($path, '/');
if ($trimmed === '') {
    require __DIR__ . DIRECTORY_SEPARATOR . 'index.php';
    return true;
}

$candidate = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $trimmed) . '.php';
if (is_file($candidate)) {
    // Set PHP_SELF cleanly so active-nav highlighting matches basename($_SERVER['PHP_SELF'])
    $_SERVER['PHP_SELF'] = '/' . $trimmed . '.php';
    require $candidate;
    return true;
}

return false;
