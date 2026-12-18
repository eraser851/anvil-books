# ci-local.ps1 - runs the project's checks on this computer, one after another,
# the same way the planned CI workflow will (Windows PowerShell 5.1 or newer).
#
# Usage:   powershell -NoProfile -File scripts\ci-local.ps1
# Needs:   php, composer, npm and git on PATH. The MySQL and MariaDB legs also need a
#          database server and the ANVIL_CI_* variables described in scripts/README.md.
# Output:  one PASS:, FAIL: or SKIP: line per step, then a summary. The first failing
#          step prints the end of its output and stops the run.
# Exit codes: 0 every step passed or was skipped, 1 a step failed, 2 a tool is missing.
# Behaves like ci-local.sh: same steps, same output.
#
# There are no secrets in this file. Database values come only from the ANVIL_CI_*
# environment variables, and are never printed.

[CmdletBinding()]
param()

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Continue'

$Root = Split-Path -Parent $PSScriptRoot
Set-Location -LiteralPath $Root

$TotalSteps = 13
$LogTailLines = 60

$script:Passed = 0
$script:Failed = 0
$script:Skipped = 0
$script:Broken = $false
$script:Log = New-Object 'System.Collections.Generic.List[string]'
$script:Tools = @{}

# ---- tools --------------------------------------------------------------------

function Find-Tool([string]$Name) {
    # -CommandType Application finds php.exe or npm.cmd, and never npm.ps1, which a
    # restrictive execution policy would refuse to run.
    $found = Get-Command $Name -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($null -eq $found) { return $null }
    return $found.Source
}

$missing = @()
foreach ($tool in @('php', 'composer', 'npm', 'git')) {
    $path = Find-Tool $tool
    if ($null -eq $path) { $missing += $tool } else { $script:Tools[$tool] = $path }
}
if ($missing.Count -gt 0) {
    [Console]::Error.WriteLine('ERROR: not found on PATH: ' + ($missing -join ', ') + '. Install PHP 8.3 or newer, Composer, Node.js with npm, and Git, and put them on PATH.')
    exit 2
}

# ---- helpers ------------------------------------------------------------------

function Add-Log([string]$Line) {
    $script:Log.Add($Line)
}

# Runs one command, adds its output to the step log, and marks the step broken
# if it exits with a non-zero code. After a failure it runs nothing more.
function Invoke-Cmd {
    param([string]$Tool, [string[]]$Arguments = @(), [switch]$Quiet)

    if ($script:Broken) { return }

    $file = $script:Tools[$Tool]
    $lines = @()
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $lines = @(& $file @Arguments 2>&1 | ForEach-Object { $_.ToString() })
        $code = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }

    if ($code -ne 0) { $script:Broken = $true }
    if ($Quiet -and $code -eq 0) { return }

    Add-Log ('$ ' + $Tool + ' ' + ($Arguments -join ' '))
    foreach ($line in $lines) { Add-Log $line }
    if ($code -ne 0) { Add-Log ('(exit code ' + $code + ')') }
}

# Runs a script block with some environment variables set, then puts them back.
# A value of $null removes the variable for the duration.
function Invoke-WithEnv([hashtable]$Variables, [scriptblock]$Body) {
    $saved = @{}
    foreach ($name in $Variables.Keys) {
        $saved[$name] = [Environment]::GetEnvironmentVariable($name)
        [Environment]::SetEnvironmentVariable($name, $Variables[$name])
    }
    try {
        & $Body
    } finally {
        foreach ($name in $saved.Keys) {
            [Environment]::SetEnvironmentVariable($name, $saved[$name])
        }
    }
}

# Runs one step. Returns $true if it passed. A step body calls Invoke-Cmd; any failing
# command, or an error thrown by the body, fails the step.
function Invoke-Step([string]$Name, [scriptblock]$Body) {
    $script:Log.Clear()
    $script:Broken = $false

    try {
        & $Body | Out-Null
    } catch {
        Add-Log ('Script error: ' + $_.Exception.Message)
        $script:Broken = $true
    }

    if (-not $script:Broken) {
        Write-Host ('PASS: ' + $Name)
        $script:Passed++
        return $true
    }

    Write-Host ('FAIL: ' + $Name)
    $script:Failed++
    $start = [Math]::Max(0, $script:Log.Count - $LogTailLines)
    for ($i = $start; $i -lt $script:Log.Count; $i++) {
        Write-Host ('    ' + $script:Log[$i])
    }
    $script:FailedStep = $Name
    return $false
}

function Write-Summary([string]$Result) {
    $notRun = $TotalSteps - ($script:Passed + $script:Failed + $script:Skipped)
    Write-Host ''
    Write-Host ('Summary: {0} passed, {1} failed, {2} skipped, {3} not run ({4} steps).' -f $script:Passed, $script:Failed, $script:Skipped, $notRun, $TotalSteps)
    Write-Host ('Result: ' + $Result)
}

function Stop-Run {
    Write-Summary ('FAIL (stopped at: ' + $script:FailedStep + ')')
    exit 1
}

function Test-Present([string]$Name) {
    return -not [string]::IsNullOrWhiteSpace([Environment]::GetEnvironmentVariable($Name))
}

# Environment for a test run that must use SQLite in memory whatever the caller has set.
function Get-SqliteEnv {
    return @{
        ANVIL_TEST_DB = 'sqlite'; ANVIL_TEST_DB_ALLOW_WIPE = $null
        DB_HOST = $null; DB_PORT = $null; DB_DATABASE = $null; DB_USERNAME = $null
        DB_PASSWORD = $null; DB_SOCKET = $null; DB_URL = ''
    }
}

# The test suite on MySQL or MariaDB, only when its ANVIL_CI_<ENGINE>_* variables are set.
function Invoke-ServerLeg([string]$Label, [string]$Engine, [string]$Prefix) {
    $required = @(($Prefix + '_HOST'), ($Prefix + '_DATABASE'), ($Prefix + '_USERNAME'))
    $ready = $true
    foreach ($name in $required) { if (-not (Test-Present $name)) { $ready = $false } }

    if (-not $ready) {
        Write-Host ('SKIP: ' + $Label + ' leg (set ' + ($required -join ', ') + ')')
        $script:Skipped++
        return $true
    }

    $variables = @{
        ANVIL_TEST_DB = $Engine
        ANVIL_TEST_DB_ALLOW_WIPE = '1'
        DB_HOST = [Environment]::GetEnvironmentVariable($Prefix + '_HOST')
        DB_DATABASE = [Environment]::GetEnvironmentVariable($Prefix + '_DATABASE')
        DB_USERNAME = [Environment]::GetEnvironmentVariable($Prefix + '_USERNAME')
        DB_PORT = $null; DB_PASSWORD = $null; DB_SOCKET = $null; DB_URL = ''
    }
    if (Test-Present ($Prefix + '_PORT')) { $variables['DB_PORT'] = [Environment]::GetEnvironmentVariable($Prefix + '_PORT') }
    if (Test-Present ($Prefix + '_PASSWORD')) { $variables['DB_PASSWORD'] = [Environment]::GetEnvironmentVariable($Prefix + '_PASSWORD') }

    return (Invoke-Step ('tests on ' + $Label) {
        Invoke-WithEnv $variables { Invoke-Cmd 'php' @('artisan', 'test') }
    })
}

Write-Host 'Anvil local CI'
Write-Host ''

# ---- 1. composer.json ---------------------------------------------------------
if (-not (Invoke-Step 'composer validate --strict' {
    Invoke-Cmd 'composer' @('validate', '--strict', '--no-interaction')
})) { Stop-Run }

# ---- 2. PHP syntax ------------------------------------------------------------
if (-not (Invoke-Step 'PHP syntax (php -l)' {
    # Paths relative to the project folder, with forward slashes, in byte order.
    $files = @(foreach ($folder in @('app', 'packages', 'config', 'routes', 'database', 'tests')) {
        if (Test-Path -LiteralPath $folder) {
            Get-ChildItem -LiteralPath $folder -Recurse -File -Filter '*.php' |
                Where-Object { $_.FullName -notmatch '[\\/](vendor|node_modules)[\\/]' } |
                ForEach-Object { $_.FullName.Substring($Root.Length + 1).Replace('\', '/') }
        }
    })
    [Array]::Sort($files, [StringComparer]::Ordinal)
    if ($files.Count -eq 0) { Add-Log 'No PHP files found.'; $script:Broken = $true }
    foreach ($file in $files) { Invoke-Cmd 'php' @('-l', $file) -Quiet }
})) { Stop-Run }

# ---- 3. code style ------------------------------------------------------------
if (-not (Invoke-Step 'code style (pint --test)' {
    Invoke-Cmd 'php' @('vendor/bin/pint', '--test')
})) { Stop-Run }

# ---- 4. compiled views --------------------------------------------------------
if (-not (Invoke-Step 'compiled views (view:cache, view:clear)' {
    Invoke-Cmd 'php' @('artisan', 'view:cache')
    $failed = $script:Broken
    $script:Broken = $false
    Invoke-Cmd 'php' @('artisan', 'view:clear')
    if ($failed) { $script:Broken = $true }
})) { Stop-Run }

# ---- 5. tests on SQLite -------------------------------------------------------
if (-not (Invoke-Step 'tests on SQLite' {
    Invoke-WithEnv (Get-SqliteEnv) { Invoke-Cmd 'php' @('artisan', 'test') }
})) { Stop-Run }

# ---- 6. tests on MySQL (only when configured) ---------------------------------
if (-not (Invoke-ServerLeg 'MySQL' 'mysql' 'ANVIL_CI_MYSQL')) { Stop-Run }

# ---- 7. tests on MariaDB (only when configured) -------------------------------
if (-not (Invoke-ServerLeg 'MariaDB' 'mariadb' 'ANVIL_CI_MARIADB')) { Stop-Run }

# ---- 8. schema fingerprint on a fresh SQLite migrate --------------------------
if (-not (Invoke-Step 'schema fingerprint (fresh SQLite migrate, --check)' {
    $database = Join-Path ([IO.Path]::GetTempPath()) ('anvil-ci-' + [guid]::NewGuid().ToString('N') + '.sqlite')
    New-Item -ItemType File -Path $database | Out-Null
    try {
        $variables = @{
            DB_CONNECTION = 'sqlite'; DB_DATABASE = $database
            DB_HOST = $null; DB_PORT = $null; DB_USERNAME = $null; DB_PASSWORD = $null
            DB_SOCKET = $null; DB_URL = ''
        }
        Invoke-WithEnv $variables {
            Invoke-Cmd 'php' @('artisan', 'migrate', '--force', '--no-interaction')
            Invoke-Cmd 'php' @('artisan', 'anvil:schema:fingerprint', '--check')
        }
    } finally {
        Remove-Item -LiteralPath $database -Force -ErrorAction SilentlyContinue
    }
})) { Stop-Run }

# ---- 9. front-end build -------------------------------------------------------
if (-not (Invoke-Step 'front-end build (npm run build)' {
    Invoke-Cmd 'npm' @('run', 'build')
})) { Stop-Run }

# ---- 10. palette contrast -----------------------------------------------------
if (-not (Invoke-Step 'palette contrast (anvil:contrast)' {
    Invoke-Cmd 'php' @('artisan', 'anvil:contrast')
})) { Stop-Run }

# ---- 11. Markdown links, build templates, notices, workflow actions, the clock, the ledger writes and the docs
if (-not (Invoke-Step 'Markdown links, build templates, notices, workflow actions, the clock, the ledger writes and the docs' {
    Invoke-Cmd 'php' @('scripts/check-links.php')
    Invoke-Cmd 'php' @('scripts/check-templates.php')
    Invoke-Cmd 'php' @('scripts/bill-of-materials.php', 'check-notices')
    Invoke-Cmd 'php' @('scripts/check-actions.php', '--report')
    Invoke-Cmd 'php' @('scripts/check-clock.php')
    Invoke-Cmd 'php' @('scripts/check-ledger-writes.php')
    Invoke-Cmd 'php' @('scripts/check-docs.php')
})) { Stop-Run }

# ---- 12. forbidden-content scan -----------------------------------------------
if (-not (Invoke-Step 'forbidden-content scan' {
    $denylist = $env:ANVIL_DENYLIST
    if ([string]::IsNullOrWhiteSpace($denylist)) {
        $denylist = Join-Path (Join-Path (Split-Path -Parent $Root) '.private') 'denylist.txt'
    }

    $arguments = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $Root 'scripts/scan-forbidden.ps1'))
    if (Test-Path -LiteralPath $denylist -PathType Leaf) {
        $arguments += '-RequireDenylist'
    } else {
        Add-Log ('NOTE: private denylist not found at ' + $denylist + '; the scan ran without -RequireDenylist.')
        Write-Host ('NOTE: private denylist not found at ' + $denylist + '; the scan runs without -RequireDenylist.')
    }

    $script:Tools['powershell'] = (Get-Process -Id $PID).Path
    Invoke-Cmd 'powershell' $arguments
})) { Stop-Run }

# ---- 13. dependency audits ----------------------------------------------------
if (-not (Invoke-Step 'dependency audits (composer audit, npm audit)' {
    Invoke-Cmd 'composer' @('audit', '--no-interaction')
    Invoke-Cmd 'npm' @('audit', '--audit-level=high')
})) { Stop-Run }

Write-Summary 'PASS'
exit 0
