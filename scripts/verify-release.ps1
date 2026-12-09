$ErrorActionPreference = "Stop"

$RepoRoot = Split-Path -Parent $PSScriptRoot
Set-Location $RepoRoot

function Assert-CommandExists {
    param([Parameter(Mandatory = $true)][string]$Name)
    $cmd = Get-Command $Name -ErrorAction SilentlyContinue
    if (-not $cmd) {
        Write-Error "Required command '$Name' was not found on PATH. Install it before running release verification."
        exit 1
    }
}

Write-Host "==> [1/6] Checking PHP syntax (php -l) across app_core/, public_html/, and tests/php/..."
Assert-CommandExists "php"
$phpFiles = Get-ChildItem -Path (Join-Path $RepoRoot "app_core\src"), (Join-Path $RepoRoot "app_core\cron"), (Join-Path $RepoRoot "app_core\config"), (Join-Path $RepoRoot "public_html"), (Join-Path $RepoRoot "tests\php") -Filter *.php -Recurse -File
foreach ($file in $phpFiles) {
    & php -l $file.FullName | Out-Null
    if ($LASTEXITCODE -ne 0) {
        Write-Error "PHP lint failed for $($file.FullName)"
        exit $LASTEXITCODE
    }
}
& php -l (Join-Path $RepoRoot "app_core\bootstrap.php") | Out-Null
if ($LASTEXITCODE -ne 0) {
    Write-Error "PHP lint failed for app_core/bootstrap.php"
    exit $LASTEXITCODE
}
Write-Host "    PHP syntax OK across $($phpFiles.Count + 1) files."

Write-Host "==> [2/6] Running PHPUnit test suite..."
$phpunitBin = Join-Path $RepoRoot "app_core\vendor\bin\phpunit"
if (-not (Test-Path $phpunitBin)) {
    Write-Error "PHPUnit binary not found at $phpunitBin. Run 'composer install' inside app_core/ first."
    exit 1
}
& php $phpunitBin -c (Join-Path $RepoRoot "phpunit.xml") (Join-Path $RepoRoot "tests\php")
if ($LASTEXITCODE -ne 0) {
    Write-Error "PHPUnit failed with exit code $LASTEXITCODE"
    exit $LASTEXITCODE
}

Write-Host "==> [3/6] Running frontend ESLint..."
Push-Location (Join-Path $RepoRoot "frontend")
try {
    npm run lint
    if ($LASTEXITCODE -ne 0) {
        Write-Error "ESLint failed with exit code $LASTEXITCODE"
        exit $LASTEXITCODE
    }

    Write-Host "==> [4/6] Running frontend TypeScript check..."
    npm run typecheck
    if ($LASTEXITCODE -ne 0) {
        Write-Error "TypeScript check failed with exit code $LASTEXITCODE"
        exit $LASTEXITCODE
    }

    Write-Host "==> [5/6] Running Vitest unit & contract tests..."
    npm test
    if ($LASTEXITCODE -ne 0) {
        Write-Error "Vitest suite failed with exit code $LASTEXITCODE"
        exit $LASTEXITCODE
    }

    Write-Host "==> [6/6] Building frontend production bundle -> public_html/..."
    npm run build
    if ($LASTEXITCODE -ne 0) {
        Write-Error "Vite production build failed with exit code $LASTEXITCODE"
        exit $LASTEXITCODE
    }
}
finally {
    Pop-Location
}

Write-Host "==> Verifying entry bundle size budget (< 180 KB gzipped)..."
$entryJs = Get-ChildItem -Path (Join-Path $RepoRoot "public_html\assets") -Filter "index-*.js" -File | Select-Object -First 1
if (-not $entryJs) {
    Write-Error "Compiled entry bundle index-*.js missing from public_html/assets/"
    exit 1
}
$bytes = [System.IO.File]::ReadAllBytes($entryJs.FullName)
$ms = New-Object System.IO.MemoryStream
$gz = New-Object System.IO.Compression.GzipStream($ms, [System.IO.Compression.CompressionMode]::Compress)
$gz.Write($bytes, 0, $bytes.Length)
$gz.Close()
$gzipKb = [Math]::Round($ms.ToArray().Length / 1024.0, 2)
$ms.Dispose()
Write-Host ("    Entry bundle {0}: {1} KB gzipped" -f $entryJs.Name, $gzipKb)
if ($gzipKb -ge 180) {
    Write-Error "Entry bundle exceeded 180 KB gzipped budget ($gzipKb KB)"
    exit 1
}

Write-Host "ALL RELEASE VERIFICATION GATES PASSED." -ForegroundColor Green
exit 0
