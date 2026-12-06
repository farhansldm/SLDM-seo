$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$name = 'SLDM-SEO-Architecture-and-User-Handbook'
$inputFile = Join-Path $root "output/docx/$name.docx"
$outputDir = Join-Path $root 'output/pdf'
New-Item -ItemType Directory -Force -Path $outputDir | Out-Null
$pdf = Join-Path $outputDir "$name.pdf"
$word = New-Object -ComObject Word.Application
try {
    $word.Visible = $false
    $word.DisplayAlerts = 0
    $doc = $word.Documents.Open($inputFile, $false, $true)
    try {
        $doc.Repaginate()
        # PDF bookmarks come from native heading styles (wdExportCreateHeadingBookmarks = 1).
        $doc.ExportAsFixedFormat($pdf, 17, $false, 0, 0, 1, 1, 0, $true, $true, 1, $true, $true, $false)
        Write-Output "Pages: $($doc.ComputeStatistics(2)); PDF: $pdf"
    } finally {
        $doc.Close(0)
    }
} finally {
    $word.Quit(0)
}
