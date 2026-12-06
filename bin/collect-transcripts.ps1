<#
.SYNOPSIS
    Collect raw, unedited machine-readable Antigravity AI session transcripts
    for submission in transcripts/ without relying on sandboxed agent access.
#>

$ErrorActionPreference = 'Stop'

$repoRoot = Split-Path -Parent $PSScriptRoot
$brainRoot = Join-Path $env:USERPROFILE '.gemini\antigravity\brain'
$outDir = Join-Path $repoRoot 'transcripts'

New-Item -ItemType Directory -Force -Path $outDir | Out-Null

$sessions = [ordered]@{
    'task-0.jsonl' = @('e5999ec4-813d-4f79-bd07-9ab448cf287c', '9610307c-996d-4f85-a156-e2decc31729d')
    'task-1.jsonl' = @('5b3819c0-5b09-4a95-9b34-8b5c2e3ec4ae')
    'task-2.jsonl' = @('d3f6a7d4-674d-4e80-8963-d3ff5cda411e')
    'task-3.jsonl' = @('63476a15-9f85-4394-8319-05d271392cb9')
}

$secretPatterns = @(
    'AIza[0-9A-Za-z\-_]{35}',
    'sk-[0-9A-Za-z]{20,}',
    'ghp_[0-9A-Za-z]{36}',
    'AKIA[0-9A-Z]{16}',
    'BEGIN [A-Z ]*PRIVATE KEY'
)

foreach ($legacy in @('browser-research.jsonl', 'coordinator.jsonl')) {
    $legacyPath = Join-Path $outDir $legacy
    if (Test-Path -LiteralPath $legacyPath) {
        Remove-Item -LiteralPath $legacyPath -Force
    }
}

$copied = 0
foreach ($entry in $sessions.GetEnumerator()) {
    $dest = Join-Path $outDir $entry.Key
    $source = $null
    $matchedId = $null

    foreach ($sessionId in $entry.Value) {
        $logDir = Join-Path (Join-Path $brainRoot $sessionId) '.system_generated\logs'
        $fullLog = Join-Path $logDir 'transcript_full.jsonl'
        $compactLog = Join-Path $logDir 'transcript.jsonl'
        if (Test-Path -LiteralPath $fullLog) {
            $source = $fullLog
            $matchedId = $sessionId
            break
        } elseif (Test-Path -LiteralPath $compactLog) {
            $source = $compactLog
            $matchedId = $sessionId
            break
        }
    }

    if (-not $source) {
        Write-Warning "Missing log for $($entry.Key) (tried: $($entry.Value -join ', '))"
        continue
    }

    Copy-Item -LiteralPath $source -Destination $dest -Force
    $bytes = (Get-Item -LiteralPath $dest).Length
    Write-Host ("[OK] {0} <- {1} ({2}) ({3:N0} bytes)" -f $entry.Key, (Split-Path -Leaf $source), $matchedId, $bytes)
    $copied++

    foreach ($pat in $secretPatterns) {
        $hits = Select-String -LiteralPath $dest -Pattern $pat -AllMatches
        if ($hits) {
            Write-Warning "Potential secret pattern '$pat' matched in $($entry.Key) ($($hits.Count) hit(s)). Inspect before uploading!"
        }
    }
}

Write-Host ""
Write-Host ("Collected {0}/{1} transcript file(s) into {2}" -f $copied, $sessions.Count, $outDir)
Write-Host "Next step: run 'npm.cmd run package' (or 'node bin/package-submission.mjs') to update submission.zip."
