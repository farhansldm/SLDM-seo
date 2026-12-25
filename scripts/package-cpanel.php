<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

chdir(dirname(__DIR__));
set_error_handler(static function (int $severity, string $message): never {
    throw new RuntimeException($message);
});
$origin = $argv[1] ?? '';
if (!preg_match('~^https://[a-z0-9.-]+$~iD', $origin) || !filter_var($origin, FILTER_VALIDATE_URL)) {
    throw new InvalidArgumentException('Pass the HTTPS origin without a trailing slash.');
}
$target = 'output/cpanel-' . gmdate('Ymd-His');
mkdir($target, 0700, true);
copy('docs/CPANEL_UPLOAD.txt', "$target/START-HERE.txt");

function archive(string $path, array $files): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Cannot create archive.');
    }
    foreach ($files as $name => $contents) {
        if (!$zip->addFromString($name, $contents)) {
            throw new RuntimeException("Failed to package $name");
        }
    }
    if (!$zip->close()) {
        throw new RuntimeException("Failed to write $path");
    }
}

function tree(string $dir): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (!$file->isLink() && $file->getExtension() === 'php') {
            $files[str_replace('\\', '/', $file->getPathname())] = file_get_contents($file->getPathname());
        }
    }
    return $files;
}

$public = [];
foreach (['index.html', '.htaccess', 'favicon.svg', 'share.php', 'api/index.php'] as $name) {
    $public[$name] = file_get_contents("public_html/$name");
}
foreach (glob('public_html/assets/*.{js,css}', GLOB_BRACE) as $asset) {
    $public['assets/' . basename($asset)] = file_get_contents($asset);
}
if (!preg_match_all('~(?:src|href)="/(assets/[^"]+)"~', $public['index.html'], $links)
    || array_diff($links[1], array_keys($public))) {
    throw new RuntimeException('Build the frontend before packaging.');
}
archive("$target/public.zip", $public);

// Bundle only the locked production PSR-4 dependency, never the developer vendor tree.
$packages = json_decode(file_get_contents('app_core/composer.lock'), true, flags: JSON_THROW_ON_ERROR)['packages'];
$installed = require 'app_core/vendor/composer/installed.php';
if (array_column($packages, 'name') !== ['firebase/php-jwt']
    || $packages[0]['source']['reference'] !== $installed['versions']['firebase/php-jwt']['reference']) {
    throw new RuntimeException('Production dependencies changed. Review release allowlist.');
}
$core = tree('app_core/src') + tree('app_core/cron') + tree('app_core/vendor/firebase/php-jwt/src');
foreach (['bootstrap.php', 'config/constants.php', 'config/cacert.pem', 'vendor/composer/ClassLoader.php',
    'vendor/composer/LICENSE', 'vendor/firebase/php-jwt/LICENSE'] as $name) {
    $core["app_core/$name"] = file_get_contents("app_core/$name");
}
$core['app_core/vendor/autoload.php'] = <<<'PHP'
<?php
require_once __DIR__ . '/composer/ClassLoader.php';
$loader = new Composer\Autoload\ClassLoader(__DIR__);
$loader->addPsr4('App\\', dirname(__DIR__) . '/src');
$loader->addPsr4('Firebase\\JWT\\', __DIR__ . '/firebase/php-jwt/src');
$loader->register();
return $loader;
PHP;
$denyHtaccess = <<<'HTACCESS'
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>
HTACCESS . "\n";
foreach (['app_core', 'storage', 'storage/logs', 'storage/exports'] as $folder) {
    $core["$folder/.htaccess"] = $denyHtaccess;
}
archive("$target/private.zip", $core);
// Single-folder bundle for cPanel subdomains whose document root is the domain folder itself
// (public files + blocked app_core/ & storage/ all in one extractable archive).
archive("$target/single-folder.zip", $public + $core);

$config = require 'app_core/config/env.example.php';
$config['app']['url'] = $config['app']['cors_origin'] = $origin;
$config['app']['master_key'] = base64_encode(random_bytes(32));
$config['auth']['jwt_secret'] = bin2hex(random_bytes(48));
file_put_contents("$target/env.php", "<?php\nreturn " . var_export($config, true) . ";\n");

$sql = '';
foreach (glob('database/migrations/*.sql') as $file) {
    $sql .= file_get_contents($file) . "\n";
}
file_put_contents("$target/upgrade.sql", $sql);
$password = bin2hex(random_bytes(16));
$hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
$workspace = '00000000-0000-4000-8000-000000000001';
$admin = '00000000-0000-4000-8000-000000000002';
$sql .= <<<SQL
START TRANSACTION;
INSERT INTO workspaces (id,name,created_at) VALUES ('$workspace','LemonBoard',UTC_TIMESTAMP());
INSERT INTO users (id,email,password_hash,full_name,created_at)
VALUES ('$admin','admin@lemonboard.local','$hash','LemonBoard Admin',UTC_TIMESTAMP());
INSERT INTO workspace_members (workspace_id,user_id,role,created_at)
VALUES ('$workspace','$admin','admin',UTC_TIMESTAMP());

SQL;
$sql .= file_get_contents('database/seeds/002_default_seo_weights.sql') . "\nCOMMIT;\n";
file_put_contents("$target/fresh.sql", $sql);
file_put_contents("$target/KEEP-LOCAL.txt", "Fresh install only. Store in your password manager. Never upload this file.\nadmin@lemonboard.local\n$password\n");
echo "Release: $target\n";
