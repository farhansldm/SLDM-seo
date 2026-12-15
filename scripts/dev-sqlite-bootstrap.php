<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$dbPath = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'local' . DIRECTORY_SEPARATOR . 'sldm-dev.sqlite';
if (!is_dir(dirname($dbPath))) {
    mkdir(dirname($dbPath), 0775, true);
}
if (is_file($dbPath)) {
    unlink($dbPath);
}

$pdo = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$pdo->exec('PRAGMA foreign_keys = ON');

$files = array_merge(
    glob($root . '/database/migrations/*.sql') ?: [],
    glob($root . '/database/seeds/*.sql') ?: []
);
sort($files);

foreach ($files as $file) {
    $sql = (string) file_get_contents($file);
    $sql = preg_replace('/\/\*.*?\*\//s', '', $sql) ?? $sql;
    $sql = preg_replace('/--.*$/m', '', $sql) ?? $sql;
    $sql = preg_replace_callback('/JSON_ARRAY\((.*?)\)/s', static function (array $match): string {
        preg_match_all("/'([^']*)'/", $match[1], $parts);
        return "'" . str_replace("'", "''", json_encode($parts[1], JSON_UNESCAPED_SLASHES)) . "'";
    }, $sql) ?? $sql;
    $sql = str_replace(['INSERT IGNORE', 'UTC_TIMESTAMP()'], ['INSERT OR IGNORE', "datetime('now')"], $sql);

    foreach (preg_split('/;/', $sql) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement === '' || preg_match('/^(SET|PREPARE|EXECUTE|DEALLOCATE)\b/i', $statement) === 1) {
            continue;
        }
        $statement = preg_replace('/\bUNSIGNED\b/i', '', $statement) ?? $statement;
        $statement = preg_replace('/\b(?:TINY|SMALL|MEDIUM|BIG)?INT\b(?:\s*\(\d+\))?/i', 'INTEGER', $statement) ?? $statement;
        $statement = preg_replace('/\b(VAR)?CHAR\s*\(\d+\)/i', 'TEXT', $statement) ?? $statement;
        $statement = preg_replace('/\b(LONG|MEDIUM|TINY)?TEXT\b/i', 'TEXT', $statement) ?? $statement;
        $statement = preg_replace('/\b(LONG|MEDIUM)BLOB\b/i', 'BLOB', $statement) ?? $statement;
        $statement = preg_replace('/\bJSON\b/i', 'TEXT', $statement) ?? $statement;
        $statement = preg_replace('/\bBOOLEAN\b/i', 'INTEGER', $statement) ?? $statement;
        $statement = preg_replace('/\bDOUBLE\b/i', 'REAL', $statement) ?? $statement;
        $statement = preg_replace('/\bDECIMAL\s*\(\d+\s*,\s*\d+\)/i', 'REAL', $statement) ?? $statement;
        $statement = preg_replace('/\bENUM\s*\([^)]*\)/i', 'TEXT', $statement) ?? $statement;
        $statement = preg_replace('/\s+COLLATE\s+\w+/i', '', $statement) ?? $statement;
        $statement = preg_replace("/\s+COMMENT\s+'[^']*'/", '', $statement) ?? $statement;
        $statement = preg_replace('/\s+ON UPDATE CURRENT_TIMESTAMP/i', '', $statement) ?? $statement;
        $statement = preg_replace('/\)\s*ENGINE\s*=\s*InnoDB.*$/is', ')', $statement) ?? $statement;
        $lines = preg_split('/\R/', $statement) ?: [];
        $lines = array_map(static function (string $line): string {
            return preg_replace('/^\s*UNIQUE KEY\s+\w+\s*(\([^)]*\))\s*,?\s*$/i', 'UNIQUE $1,', $line) ?? $line;
        }, $lines);
        $lines = array_values(array_filter($lines, static function (string $line): bool {
            return preg_match('/^\s*(INDEX|KEY)\b/i', $line) !== 1;
        }));
        $statement = trim(implode("\n", $lines));
        $statement = preg_replace('/,\s*\)/', ')', $statement) ?? $statement;
        try {
            $pdo->exec($statement);
        } catch (Throwable $e) {
            fwrite(STDERR, basename($file) . ': ' . $e->getMessage() . PHP_EOL . $statement . PHP_EOL);
            exit(1);
        }
    }
}

$columns = $pdo->query('PRAGMA table_info(projects)')->fetchAll(PDO::FETCH_ASSOC);
$names = array_column($columns, 'name');
if (!in_array('share_token_expires_at', $names, true)) {
    $pdo->exec('ALTER TABLE projects ADD COLUMN share_token_expires_at TEXT NULL');
}

echo 'sqlite ready ' . $dbPath . PHP_EOL;
