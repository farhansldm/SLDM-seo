<?php

declare(strict_types=1);

$uriPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$public = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public_html';
$full = $public . str_replace('/', DIRECTORY_SEPARATOR, $uriPath);

if ($uriPath !== '/' && is_file($full)) {
    return false;
}

if (preg_match('#^/api(?:/v1)?(?:/|$)#', $uriPath) === 1) {
    $route = (string) preg_replace('#^/api(?:/v1)?#', '', $uriPath);
    $_GET['route'] = $route === '' ? '/' : $route;
    require $public . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'index.php';
    return true;
}

if (preg_match('#^/share/audit/([A-Za-z0-9_-]+)$#', $uriPath, $match) === 1) {
    $_GET['token'] = $match[1];
    require $public . DIRECTORY_SEPARATOR . 'share.php';
    return true;
}

require $public . DIRECTORY_SEPARATOR . 'index.html';
return true;
