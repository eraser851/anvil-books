# scan-forbidden.ps1 - forbidden-content scan (Windows PowerShell 5.1 or newer).
#
# Checks every file that git would commit or could add (git ls-files --cached
# --others --exclude-standard, run from the repository root) for:
#   1. forbidden file names (env files, key files, SQLite files, backups);
#   2. forbidden content (private key blocks and common API token formats);
#   3. private terms from a denylist that lives OUTSIDE the repository.
# Terms from the denylist are never printed: a match is reported as
# "path:line: denylist entry #N". If a term appears in a file PATH, the matched
# part of the path is shown as *** so that logs never leak it.
#
# Usage:   powershell -NoProfile -File scripts\scan-forbidden.ps1 [options]
# Options: -RequireDenylist   a missing denylist is an error (exit 2)
#          -IncludeIgnored    also check the NAMES of git-ignored files on disk
#                             (ignored folders are not entered)
#          -Help
# Denylist: env ANVIL_DENYLIST, else <repo root>\..\.private\denylist.txt
# Exit codes: 0 clean, 1 findings, 2 usage or setup error.
# See scripts/README.md for the full description. Behaves like scan-forbidden.sh.
#
# SELF-EXCLUSION: the secret patterns below are written out in the two scan
# scripts (scripts/scan-forbidden.ps1 and .sh), and a sample added to a comment
# there would match them. Those two files are therefore excluded from the
# content-pattern check ONLY. They are still checked against the denylist and
# by file name.

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

$MaxContentBytes = 5MB
$BinaryProbeBytes = 8192
$SelfExcluded = @('scripts/scan-forbidden.ps1', 'scripts/scan-forbidden.sh')

# Content patterns (case-sensitive): label, regular expression.
$SecretPatterns = @(
    @('private key block',  '-----BEGIN ([A-Z0-9]+ )*PRIVATE KEY'),
    @('AWS access key id',  'AKIA[0-9A-Z]{16}'),
    @('live payment key',   '(sk|rk)_live_[A-Za-z0-9]{10,}'),
    @('Anthropic API key',  'sk-ant-[A-Za-z0-9_-]{10,}'),
    @('API secret key',     'sk-[A-Za-z0-9]{32,}'),
    @('GitHub token',       'ghp_[A-Za-z0-9]{36}'),
    @('Slack token',        'xox[baprs]-[A-Za-z0-9-]{8,}')
)

$script:Findings = New-Object 'System.Collections.Generic.List[object]'
$script:Shown = New-Object 'System.Collections.Generic.Dictionary[string,string]' ([System.StringComparer]::Ordinal)

function Write-ErrorLine([string]$Message) {
    [Console]::Error.WriteLine($Message)
}

function Stop-Scan([int]$Code, [string]$Message) {
    if ($Message) { Write-ErrorLine $Message }
    exit $Code
}

function Show-Usage {
    Write-Output 'Usage: scan-forbidden.ps1 [-RequireDenylist] [-IncludeIgnored] [-Help]'
    Write-Output '  -RequireDenylist  treat a missing private denylist as an error (exit 2)'
    Write-Output '  -IncludeIgnored   also check the names of git-ignored files on disk'
    Write-Output 'Denylist path: env ANVIL_DENYLIST, else <repo root>\..\.private\denylist.txt'
    Write-Output 'Exit codes: 0 clean, 1 findings, 2 usage or setup error.'
}

# Path as it may be printed (denylist matches in the path are masked).
function Show-Path([string]$Rel) {
    if ($script:Shown.ContainsKey($Rel)) { return $script:Shown[$Rel] }
    return $Rel
}

function Add-Finding([string]$Path, [int]$Line, [string]$Message) {
    $script:Findings.Add([pscustomobject]@{ Path = (Show-Path $Path); Line = $Line; Message = $Message })
}

function Invoke-GitRaw([string]$WorkDir, [string[]]$GitArgs) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = 'git'
    $quoted = @()
    foreach ($a in $GitArgs) {
        if ($a -match '[\s"]') { $quoted += ('"' + ($a -replace '"', '\"') + '"') } else { $quoted += $a }
    }
    $psi.Arguments = ($quoted -join ' ')
    $psi.WorkingDirectory = $WorkDir
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.StandardOutputEncoding = [System.Text.Encoding]::UTF8
    try {
        $proc = [System.Diagnostics.Process]::Start($psi)
    } catch {
        Stop-Scan 2 'ERROR: git was not found on PATH.'
    }
    $errTask = $proc.StandardError.ReadToEndAsync()
    $out = $proc.StandardOutput.ReadToEnd()
    $proc.WaitForExit()
    $null = $errTask.Result
    return [pscustomobject]@{ ExitCode = $proc.ExitCode; Output = $out }
}

function Split-GitList([string]$Raw) {
    $list = @()
    foreach ($p in $Raw.Split([char]0)) {
        if ($p.Length -gt 0) { $list += $p }
    }
    return $list
}

function Get-SortedUnique([string[]]$Items) {
    $set = New-Object 'System.Collections.Generic.HashSet[string]' ([System.StringComparer]::Ordinal)
    foreach ($i in $Items) { $null = $set.Add($i) }
    $arr = New-Object 'string[]' $set.Count
    $set.CopyTo($arr)
    [System.Array]::Sort($arr, [System.StringComparer]::Ordinal)
    return ,$arr
}

# Forbidden file names (checked on the last path segment, case-insensitive).
function Test-ForbiddenName([string]$Rel) {
    $leaf = [System.IO.Path]::GetFileName($Rel)
    if ($leaf -ieq '.env.example') { return }
    if ($leaf -ieq '.env' -or $leaf -ilike '.env.*') {
        Add-Finding $Rel 0 'forbidden file name'
    } elseif ($leaf -ilike '*.pem' -or $leaf -ilike '*.key' -or $leaf -ilike '*.p12' -or $leaf -ilike '*.pfx' `
             -or $leaf -ilike 'id_rsa*' -or $leaf -ilike 'id_ed25519*' -or $leaf -ilike '*.sqlite' -or $leaf -ilike '*.bak') {
        Add-Finding $Rel 0 'forbidden file name'
    }
}

try {
    # ---- arguments (parsed by hand so that a bad option exits 2, not 1) ----
    $RequireDenylist = $false
    $IncludeIgnored = $false
    foreach ($a in $args) {
        switch (([string]$a).ToLowerInvariant()) {
            '-requiredenylist' { $RequireDenylist = $true }
            '-includeignored'  { $IncludeIgnored = $true }
            '-help'            { Show-Usage; exit 0 }
            '-h'               { Show-Usage; exit 0 }
            '--help'           { Show-Usage; exit 0 }
            default {
                Write-ErrorLine "ERROR: unknown argument: $a"
                Show-Usage
                exit 2
            }
        }
    }

    # ---- repository root and git ----
    $Root = [System.IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
    $probe = Invoke-GitRaw $Root @('rev-parse', '--is-inside-work-tree')
    if ($probe.ExitCode -ne 0 -or $probe.Output.Trim() -ne 'true') {
        Stop-Scan 2 "ERROR: $Root is not inside a git work tree."
    }

    # ---- denylist (outside the repository; terms are never printed) ----
    $denylistPath = $env:ANVIL_DENYLIST
    if ([string]::IsNullOrEmpty($denylistPath)) {
        $denylistPath = [System.IO.Path]::GetFullPath((Join-Path $Root '..\.private\denylist.txt'))
    }
    $Denylist = @()
    if (Test-Path -LiteralPath $denylistPath -PathType Leaf) {
        try {
            $rawLines = [System.IO.File]::ReadAllLines($denylistPath, (New-Object System.Text.UTF8Encoding($false)))
        } catch {
            Stop-Scan 2 "ERROR: cannot read the private denylist at $denylistPath."
        }
        $n = 0
        $first = $true
        foreach ($raw in $rawLines) {
            $line = $raw
            if ($first) { $line = $line.TrimStart([char]0xFEFF); $first = $false }
            $line = $line.Trim()
            if ($line.Length -eq 0 -or $line.StartsWith('#')) { continue }
            $n++
            $opts = [System.Text.RegularExpressions.RegexOptions]'IgnoreCase, CultureInvariant'
            $optsM = [System.Text.RegularExpressions.RegexOptions]'IgnoreCase, CultureInvariant, Multiline'
            if ($line.StartsWith('re:')) {
                $pattern = $line.Substring(3)
                if ($pattern.Length -eq 0) { Stop-Scan 2 "ERROR: denylist entry #$n is an empty regular expression." }
            } else {
                $pattern = [System.Text.RegularExpressions.Regex]::Escape($line)
            }
            try {
                $rx = New-Object System.Text.RegularExpressions.Regex($pattern, $opts)
                $rxm = New-Object System.Text.RegularExpressions.Regex($pattern, $optsM)
            } catch {
                Stop-Scan 2 "ERROR: denylist entry #$n is not a valid regular expression."
            }
            $Denylist += [pscustomobject]@{ Index = $n; Rx = $rx; RxM = $rxm }
        }
        if ($Denylist.Count -eq 0) {
            if ($RequireDenylist) { Stop-Scan 2 "ERROR: the private denylist at $denylistPath has no entries." }
            Write-Output "NOTE: private denylist at $denylistPath has no entries; private-term check skipped."
        } else {
            Write-Output ("NOTE: private denylist loaded ({0} entries) from {1}." -f $Denylist.Count, $denylistPath)
        }
    } else {
        if ($RequireDenylist) {
            Stop-Scan 2 "ERROR: private denylist not found at $denylistPath (-RequireDenylist was given)."
        }
        Write-Output "NOTE: private denylist not found at $denylistPath; private-term check skipped."
    }

    # ---- secret content patterns ----
    $Patterns = @()
    foreach ($sp in $SecretPatterns) {
        $Patterns += [pscustomobject]@{
            Message = 'forbidden content (' + $sp[0] + ')'
            Rx      = New-Object System.Text.RegularExpressions.Regex($sp[1], [System.Text.RegularExpressions.RegexOptions]'CultureInvariant')
            RxM     = New-Object System.Text.RegularExpressions.Regex($sp[1], [System.Text.RegularExpressions.RegexOptions]'CultureInvariant, Multiline')
        }
    }

    # ---- file list ----
    $listing = Invoke-GitRaw $Root @('ls-files', '-z', '--cached', '--others', '--exclude-standard')
    if ($listing.ExitCode -ne 0) { Stop-Scan 2 'ERROR: git ls-files failed.' }
    $tracked = Get-SortedUnique (Split-GitList $listing.Output)

    $ignoredNames = @()
    if ($IncludeIgnored) {
        $ign = Invoke-GitRaw $Root @('ls-files', '-z', '--others', '--ignored', '--exclude-standard', '--directory')
        if ($ign.ExitCode -ne 0) { Stop-Scan 2 'ERROR: git ls-files (ignored) failed.' }
        foreach ($p in (Get-SortedUnique (Split-GitList $ign.Output))) {
            if (-not $p.EndsWith('/')) { $ignoredNames += $p }
        }
    }

    $allPaths = @($tracked) + @($ignoredNames)
    foreach ($p in $allPaths) {
        if ($p.Contains("`n")) { Stop-Scan 2 'ERROR: a file name contains a newline; this scan cannot handle it.' }
    }

    # ---- names and paths of every listed file ----
    foreach ($rel in $allPaths) {
        $masked = $rel
        $hits = @()
        foreach ($e in $Denylist) {
            $ms = $e.Rx.Matches($rel)
            if ($ms.Count -gt 0) {
                $hits += $e.Index
                foreach ($m in $ms) {
                    if ($m.Value.Length -gt 0) { $masked = $masked.Replace($m.Value, '***') }
                }
            }
        }
        if ($hits.Count -gt 0) {
            $script:Shown[$rel] = $masked
            foreach ($ix in $hits) { Add-Finding $rel 0 ("denylist entry #{0} (path)" -f $ix) }
        }
        # The mask is in place before any other line mentions this path.
        Test-ForbiddenName $rel
    }

    # ---- contents of tracked and untracked files ----
    foreach ($rel in $tracked) {
        $full = [System.IO.Path]::Combine($Root, $rel)
        $disp = Show-Path $rel
        if (-not [System.IO.File]::Exists($full)) {
            Write-Output "NOTE: skipped content of missing or non-file entry: $disp"
            continue
        }

        $size = ([System.IO.FileInfo]$full).Length
        if ($size -gt $MaxContentBytes) {
            Write-Output "NOTE: skipped content of large file (over 5 MB): $disp"
            continue
        }
        if ($size -eq 0) { continue }

        try {
            $bytes = [System.IO.File]::ReadAllBytes($full)
        } catch {
            Stop-Scan 2 "ERROR: cannot read $disp."
        }
        $probeLen = [Math]::Min($BinaryProbeBytes, $bytes.Length)
        $isBinary = $false
        for ($i = 0; $i -lt $probeLen; $i++) {
            if ($bytes[$i] -eq 0) { $isBinary = $true; break }
        }
        if ($isBinary) {
            Write-Output "NOTE: skipped content of binary file: $disp"
            continue
        }

        $text = [System.Text.Encoding]::UTF8.GetString($bytes)
        $lines = $null

        $checks = @()
        if ($SelfExcluded -notcontains $rel) { $checks += $Patterns }
        foreach ($e in $Denylist) {
            $checks += [pscustomobject]@{ Message = ("denylist entry #{0}" -f $e.Index); Rx = $e.Rx; RxM = $e.RxM }
        }
        foreach ($c in $checks) {
            if ($c.RxM.IsMatch($text)) {
                if ($null -eq $lines) { $lines = $text.Split([char]10) }
                for ($i = 0; $i -lt $lines.Length; $i++) {
                    if ($c.Rx.IsMatch($lines[$i])) { Add-Finding $rel ($i + 1) $c.Message }
                }
            }
        }
    }

    # ---- report ----
    $seen = New-Object 'System.Collections.Generic.HashSet[string]' ([System.StringComparer]::Ordinal)
    $unique = New-Object 'System.Collections.Generic.List[object]'
    foreach ($f in $script:Findings) {
        if ($seen.Add(('{0}|{1}|{2}' -f $f.Path, $f.Line, $f.Message))) { $unique.Add($f) }
    }
    $unique.Sort([Comparison[object]]{
        param($x, $y)
        $c = [string]::CompareOrdinal($x.Path, $y.Path)
        if ($c -ne 0) { return $c }
        if ($x.Line -ne $y.Line) { return $x.Line.CompareTo($y.Line) }
        return [string]::CompareOrdinal($x.Message, $y.Message)
    })
    foreach ($f in $unique) {
        Write-Output ("{0}:{1}: {2}" -f $f.Path, $f.Line, $f.Message)
    }
    if ($unique.Count -gt 0) {
        Write-Output ("FAIL: {0} findings." -f $unique.Count)
        exit 1
    }
    Write-Output ("PASS: no forbidden files or content in {0} files." -f $allPaths.Count)
    exit 0
} catch {
    Write-ErrorLine ("ERROR: " + $_.Exception.Message)
    exit 2
}
