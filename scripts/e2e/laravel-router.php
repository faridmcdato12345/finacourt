<?php

declare(strict_types=1);

// Router for PHP's built-in server used only by the browser E2E runner.
// Let the server deliver compiled Vite assets itself; forward application
// routes to Laravel's front controller.
$publicPath = dirname(__DIR__, 2).'/public';
$requestPath = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$requestedFile = $publicPath.$requestPath;

if ($requestPath !== '/' && is_file($requestedFile)) {
    return false;
}

require $publicPath.'/index.php';
