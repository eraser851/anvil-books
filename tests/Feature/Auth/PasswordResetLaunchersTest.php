<?php

namespace Tests\Feature\Auth;

use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The menu item for a forgotten password, and the launcher's switch behind it.
 * The launchers, the installer and the packages are templates, tried for real
 * by the desktop trials on GitHub. These tests read their text and hold two
 * promises: the one-time pass is never in an address, on a command line or in
 * a log, and what an installer adds, its uninstaller takes away. Where Windows
 * PowerShell or bash is on this computer, the steps themselves are run, with
 * stand-ins for the command and the log.
 */
class PasswordResetLaunchersTest extends TestCase
{
    private function template(string $path): string
    {
        $text = file_get_contents(base_path('packages/platform/desktop/'.$path));

        $this->assertIsString($text, $path.' cannot be read');

        return str_replace("\r\n", "\n", $text);
    }

    /** The template without its comment lines (";" is a comment in the installer, "#" everywhere else). */
    private function code(string $path): string
    {
        $mark = str_ends_with($path, '.iss.template') ? ';' : '#';

        return implode("\n", array_filter(
            explode("\n", $this->template($path)),
            static fn (string $line): bool => ! str_starts_with(ltrim($line), $mark),
        ));
    }

    /** One function of the Windows launcher, as text. */
    private function windowsFunction(string $name): string
    {
        $code = $this->template('windows/launcher.ps1.template');
        $start = strpos($code, "\nfunction {$name} {");

        $this->assertNotFalse($start, "the Windows launcher has no {$name}");

        return substr($code, $start + 1, strpos($code, "\n}\n", $start) - $start + 2);
    }

    /** One function of the Linux launcher, as text. */
    private function linuxFunction(string $name): string
    {
        $code = $this->template('linux/launch.sh.template');
        $start = strpos($code, "\n{$name}() {");

        $this->assertNotFalse($start, "the Linux launcher has no {$name}");

        return substr($code, $start + 1, strpos($code, "\n}\n", $start) - $start + 2);
    }

    /** Runs a few lines of bash, and gives back what they print. */
    private function bash(string $script): string
    {
        $bash = PHP_OS_FAMILY === 'Windows' ? 'C:\\Program Files\\Git\\bin\\bash.exe' : '/bin/bash';

        if (! is_file($bash)) {
            $this->markTestSkipped('bash is not on this computer.');
        }

        $file = $this->dataDirectory().DIRECTORY_SEPARATOR.'check.sh';
        file_put_contents($file, "set -euo pipefail\n".$script);
        $result = Process::timeout(120)->run([$bash, $file]);
        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());

        return $result->output();
    }

    /** Runs a few lines of Windows PowerShell, and gives back what they print. */
    private function powershell(string $script): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows PowerShell runs on Windows only.');
        }

        // With a byte order mark, so that Windows PowerShell reads the letters as they are.
        $file = $this->dataDirectory().DIRECTORY_SEPARATOR.'check.ps1';
        file_put_contents($file, "\u{FEFF}\$ErrorActionPreference = 'Stop'\n".$script);
        $result = Process::timeout(120)->run(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $file]);
        $output = $result->output().$result->errorOutput();

        if ($result->exitCode() !== 0 && str_contains(strtolower($output), 'not recognized')) {
            $this->markTestSkipped('Windows PowerShell is not on this computer.');
        }

        $this->assertSame(0, $result->exitCode(), $output);

        return $output;
    }

    // The launchers.

    public function test_the_linux_launcher_makes_the_pass_and_opens_the_local_page(): void
    {
        $code = $this->code('linux/launch.sh.template');

        $this->assertStringContainsString('--reset-password) reset_password=yes ;;', $code);
        $this->assertStringContainsString(
            'ANVIL_DATA_DIR="$data" ANVIL_PORT="$port" "$here/{{APP_ID}}-run" --artisan anvil:password:reset --launcher > /dev/null 2>&1 || code=$?',
            $code,
        );
        $this->assertStringContainsString('0) open_url="$(file_url "$pass_file")" ;;', $code);
        $this->assertMatchesRegularExpression('/\n\s+3\) ;;\n\s+\*\)\n\s+rm -f "\$pass_file"\n\s+fail "/', $code);

        // The app answers first, then the pass is made, then the window opens.
        $ready = (int) strpos($code, 'if [ "$ready" != yes ]; then');
        $pass = (int) strpos($code, '--artisan anvil:password:reset --launcher');
        $this->assertGreaterThan(0, $ready);
        $this->assertGreaterThan($ready, $pass);
        $this->assertGreaterThan($pass, (int) strpos($code, 'exec "$browser"'));

        // The launcher itself never reads the file with the pass: it names it, opens it and removes it.
        preg_match_all('/^.*\$pass_file.*$/m', $code, $uses);
        $this->assertSame([
            'find "$pass_file" -maxdepth 0 -mmin +15 -exec rm -f {} + 2> /dev/null || true',
            '0) open_url="$(file_url "$pass_file")" ;;',
            'rm -f "$pass_file"',
            'rm -f "$pass_file"',
        ], array_map(trim(...), $uses[0]));
        $this->assertSame(1, substr_count($code, 'password-reset.html'));
    }

    public function test_the_linux_launcher_refuses_before_anything_runs(): void
    {
        $code = $this->code('linux/launch.sh.template');
        $start = (int) strpos($code, "if [ \"\$reset_password\" = yes ]; then\n    if [ -n");
        $check = substr($code, $start, strpos($code, "\nfi\n", $start) - $start + 4);
        $this->assertGreaterThan(0, $start);
        $this->assertLessThan((int) strpos($code, 'systemctl --user start'), $start);
        $this->assertLessThan((int) strpos($code, '--artisan anvil:password:reset --launcher'), $start);

        $printed = $this->bash(implode("\n", [
            'cd "$(dirname "$0")"; data="$PWD"; here=/opt/the-app; mkdir -p update; : > install.json',
            'fail() { echo "says: $1"; exit 1; }',
            'boxed=no; boxed_browser() { [ "$boxed" = yes ]; }',
            'try() { echo "$1"; reset_password=$2; ( '.$check."\n".'echo goes on ) || true; }',
            'try "nothing in the way" yes',
            'boxed=yes; try "a boxed browser" yes; try "a boxed browser, another start" no',
            'rm install.json; try "a boxed browser, no password yet" yes',
            ': > update/applying; boxed=no; try "an update" yes; try "an update, another start" no',
            'touch -d "31 minutes ago" update/applying; try "an update that broke off" yes',
        ]));

        $this->assertSame([
            'nothing in the way', 'goes on',
            'a boxed browser', 'says: your browser is a snap or Flatpak package, which cannot open the page that resets your password. Run this in a terminal instead: "/opt/the-app/{{APP_ID}}-run" --artisan anvil:password:reset',
            'a boxed browser, another start', 'goes on',
            'a boxed browser, no password yet', 'goes on',
            'an update', 'says: an update is being installed right now. Try again in a minute.',
            'an update, another start', 'goes on',
            'an update that broke off', 'goes on',
        ], explode("\n", trim($printed)));
    }

    public function test_the_linux_launcher_knows_a_browser_from_a_snap_or_flatpak(): void
    {
        $files = [
            'plain' => "#!/bin/sh\n# not /snap/bin/browser\nexec /usr/lib/browser/browser \"\$@\"\n",
            'wrapper' => "#!/bin/sh\n".str_repeat("# a long comment\n", 2000)."exec /snap/bin/browser \"\$@\"\n".str_repeat("true\n", 4000),
            'snaprun' => "#!/bin/bash\nexec snap run browser\n",
            'flat' => "#!/bin/sh\nexec /usr/bin/flatpak --user run --branch=stable org.example.Browser \"\$@\"\n",
            'program' => "\x7fELF /snap/bin/browser",
            'plain.desktop' => "[Desktop Entry]\nExec=/usr/bin/browser %U\n",
            'flat.desktop' => "[Desktop Entry]\nExec=/usr/bin/flatpak run --branch=stable org.example.Browser @@u %U @@\n",
            'snap.desktop' => "[Desktop Entry]\nExec=env BAMF=x /snap/bin/browser %u\n",
        ];
        @mkdir($this->dataDirectory().'/share/applications', recursive: true);

        foreach ($files as $name => $text) {
            file_put_contents($this->dataDirectory().'/share/applications/'.$name, $text);
        }

        $printed = $this->bash(implode("\n", [
            'cd "$(dirname "$0")"',
            $this->linuxFunction('is_boxed'),
            $this->linuxFunction('boxed_browser'),
            'for at in share/applications/* /snap/bin/browser /var/lib/snapd/desktop/applications/b_b.desktop /var/lib/flatpak/exports/bin/b /nowhere; do',
            '    if is_boxed "$at"; then echo "${at##*/} boxed"; else echo "${at##*/} free"; fi',
            'done',
            'chmod 755 share/applications/wrapper; browser="$PWD/share/applications/wrapper"',
            'if boxed_browser; then echo "named boxed"; else echo "named free"; fi',
            'browser=no-such-browser; export XDG_DATA_HOME="$PWD/none" XDG_DATA_DIRS="/nowhere:$PWD/share"',
            'for set in flat.desktop snap.desktop plain.desktop unknown.desktop ""; do',
            '    xdg-mime() { printf "%s\n" "$set"; }',
            '    if boxed_browser; then echo "default $set boxed"; else echo "default $set free"; fi',
            'done',
        ]));

        $this->assertSame([
            'flat boxed', 'flat.desktop boxed', 'plain free', 'plain.desktop free', 'program free', 'snap.desktop boxed', 'snaprun boxed', 'wrapper boxed',
            'browser boxed', 'b_b.desktop boxed', 'b boxed', 'nowhere free',
            'named boxed', 'default flat.desktop boxed', 'default snap.desktop boxed', 'default plain.desktop free', 'default unknown.desktop free', 'default  free',
        ], explode("\n", trim($printed)));
    }

    /** Both launchers give the browser the same address PHP would make of the path. */
    private const NAME = "Zo\u{EB} #1 50% a&b;c'd+e=\u{65E5}";

    public function test_the_linux_launcher_escapes_the_address_of_the_local_page(): void
    {
        $path = '/home/'.self::NAME.'/.local/share/x/password-reset.html';

        $printed = trim($this->bash($this->linuxFunction('file_url')."\nfile_url ".escapeshellarg('/plain/~a_b-c.d/x').PHP_EOL.'file_url "$(cat <<\'P\''."\n{$path}\nP\n)\""));

        $this->assertSame('file:///plain/~a_b-c.d/x'."\n".'file://'.implode('/', array_map(rawurlencode(...), explode('/', $path))), $printed);
    }

    public function test_the_windows_launcher_escapes_the_address_of_the_local_page(): void
    {
        $folder = str_replace("'", "''", self::NAME);
        $printed = $this->powershell($this->windowsFunction('Get-FileUrl')."\nGet-FileUrl -Path 'C:\\Users\\{$folder}\\password-reset.html'\nGet-FileUrl -Path '\\\\server\\a share\\x.html'");

        // Windows PowerShell leaves a few plain marks as they are; a browser reads them the same way.
        $this->assertSame([self::NAME, 'a share'], [rawurldecode(explode('/', $printed)[5]), rawurldecode(explode('/', $printed)[9] ?? '')], $printed);
        $this->assertStringStartsWith('file:///C:/Users/Zo%C3%AB%20%231%2050%25%20a%26b%3Bc', $printed);
        $this->assertStringContainsString('file://server/a%20share/x.html', $printed);
        $this->assertDoesNotMatchRegularExpression('/[ "#]/', str_replace(["\r", "\n"], '', $printed));
    }

    public function test_the_windows_launcher_removes_a_local_page_from_more_than_15_minutes_ago(): void
    {
        $file = $this->dataDirectory().DIRECTORY_SEPARATOR.'password-reset.html';
        $step = $this->windowsFunction('Remove-OldResetFile')."\nRemove-OldResetFile -DataDirectory '".$this->dataDirectory()."'";

        file_put_contents($file, 'x');
        $this->powershell($step);
        $this->assertFileExists($file);
        touch($file, time() - 901);
        $this->powershell($step);
        clearstatcache();
        $this->assertFileDoesNotExist($file);
        $this->powershell($step);

        $code = $this->template('windows/launcher.ps1.template');
        $this->assertSame(1, substr_count($code, "\n    Remove-OldResetFile -DataDirectory \$dataDirectory\n"));
    }

    public function test_the_windows_launcher_opens_a_local_page_in_a_browser_not_in_whatever_opens_html_files(): void
    {
        $printed = $this->powershell(implode("\n", [
            'function Start-Process { param($FilePath, $ArgumentList) Write-Output ("starts=" + $FilePath + " " + ($ArgumentList -join " ")) }',
            'function Find-Edge { return $script:edge }',
            'function Find-DefaultBrowser { return $script:default }',
            $this->windowsFunction('Open-AppWindow'),
            "foreach (\$case in @(@('edge.exe', 'b.exe'), @(\$null, 'b.exe'), @(\$null, \$null))) { \$edge = \$case[0]; \$default = \$case[1]",
            "Open-AppWindow -Url 'file:///C:/x%20y/p.html'; Open-AppWindow -Url 'http://127.0.0.1:9' }",
        ]));

        $this->assertSame([
            'starts=edge.exe --app=file:///C:/x%20y/p.html', 'starts=edge.exe --app=http://127.0.0.1:9',
            'starts=b.exe file:///C:/x%20y/p.html', 'starts=http://127.0.0.1:9',
            'starts=file:///C:/x%20y/p.html', 'starts=http://127.0.0.1:9',
        ], array_map(trim(...), explode("\n", trim($printed))));
    }

    public function test_the_linux_launcher_refuses_an_option_it_does_not_know(): void
    {
        $this->assertMatchesRegularExpression('/\*\)\s+echo "unknown option: \$1[^"]*" >&2\s+exit 2/', $this->code('linux/launch.sh.template'));
    }

    public function test_the_windows_launcher_makes_the_file_private_before_the_pass_is_in_it(): void
    {
        $step = $this->windowsFunction('Get-ResetUrl');

        $this->assertMatchesRegularExpression(
            '~New-Item -ItemType File -Path \$passFile \| Out-Null\s+\[void\]\(Set-PrivateFileAcl -Path \$passFile\)\s+\$portIsOurs = Test-PortIsOurs -PortNumber \$PortNumber -Server \$Paths\.Server\s+if \(\$portIsOurs\) \{\s+\$result = Invoke-ProcessCapture -FilePath \$Paths\.Php -Arguments \'artisan anvil:password:reset --launcher\'~',
            $step,
        );
        $this->assertStringContainsString('return (Get-FileUrl -Path $passFile)', $step);

        // What the command printed is not used at all, only how it ended; and the file is never read.
        $this->assertSame(1, substr_count($step, '$result.'));
        $this->assertStringContainsString('$exitCode = $result.ExitCode', $step);
        $this->assertDoesNotMatchRegularExpression('/Get-Content|ReadAll/', $step);
    }

    public function test_the_windows_launcher_starts_the_app_first_and_not_during_an_update(): void
    {
        $code = $this->template('windows/launcher.ps1.template');

        $this->assertStringContainsString('[switch]$ResetPassword,', $code);
        $this->assertStringContainsString('.PARAMETER ResetPassword', $code);
        $this->assertMatchesRegularExpression(
            '/\} elseif \(\$ResetPassword\) \{\s+#[^\n]*\s+if \(Test-UpdateAtWork -DataDirectory \$dataDirectory\) \{\s+throw [^\n]+\s+\}\s+Invoke-FirstRun /',
            $code,
        );

        $main = substr($code, (int) strpos($code, '} elseif ($ResetPassword) {'));
        $this->assertStringContainsString('$resetUrl = Get-ResetUrl -Paths $paths -BaseUrl $baseUrl -DataDirectory $dataDirectory -PortNumber $portNumber', $main);
        $this->assertStringNotContainsString('Test-PortIsOurs', $main, 'only a reset looks at who has the port');
        $this->assertSame(1, substr_count($code, 'Get-ResetUrl -Paths'));
    }

    /** @return array<string, array{0: int, 1: string, 2?: bool}> */
    public static function endings(): array
    {
        return [
            'a pass was made' => [0, 'file:///'],
            'there is no password yet' => [3, 'usual'],
            'the command refused' => [1, 'stopped'],
            'the command broke' => [255, 'stopped'],
            'the port is another program\'s' => [0, 'stopped', false],
        ];
    }

    #[DataProvider('endings')]
    public function test_the_windows_step_when_it_is_run(int $exitCode, string $expected, bool $portIsOurs = true): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows PowerShell runs on Windows only.');
        }

        $folder = $this->dataDirectory();
        $pass = $folder.DIRECTORY_SEPARATOR.'password-reset.html';
        file_put_contents($pass, 'an older pass');

        // Stand-ins: the command writes a pass and prints it, which must go nowhere.
        $script = implode("\n", [
            "\$ErrorActionPreference = 'Stop'",
            'function Write-LauncherLog { param([string]$Message) Write-Output ("log=" + $Message) | Out-Host }',
            'function Set-PrivateFileAcl { param($Path) Write-Output ("private=" + (Get-Item -LiteralPath $Path).Length) | Out-Host; return $true }',
            'function Test-PortIsOurs { param($PortNumber, $Server) Write-Output ("port=" + $PortNumber + " " + $Server) | Out-Host; return '.($portIsOurs ? '$true' : '$false').' }',
            "function Get-OpenUrl { param(\$BaseUrl, \$DataDirectory) return 'usual' }",
            'function Invoke-ProcessCapture { param($FilePath, $Arguments, $WorkingDirectory, $LimitSeconds)',
            '    Write-Output "the command ran" | Out-Host',
            "    [System.IO.File]::WriteAllText('".$pass."', 'PASS-IN-THE-FILE')",
            "    return [pscustomobject]@{ ExitCode = {$exitCode}; Output = 'PASS-IN-THE-FILE'; Error = '' }",
            '}',
            $this->windowsFunction('Get-FileUrl'),
            $this->windowsFunction('Get-ResetUrl'),
            "\$paths = [pscustomobject]@{ Php = 'php.exe'; App = '.'; Server = 'server.exe' }",
            'try {',
            "    Write-Output ('opens=' + (Get-ResetUrl -Paths \$paths -BaseUrl 'http://127.0.0.1:9' -DataDirectory '".$folder."' -PortNumber 9))",
            '} catch {',
            "    Write-Output 'opens=stopped'",
            "    Write-Output ('says=' + \$_.Exception.Message)",
            '}',
        ]);

        $file = $folder.DIRECTORY_SEPARATOR.'check.ps1';
        file_put_contents($file, $script);

        $result = Process::timeout(120)->run(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $file]);
        $output = $result->output().$result->errorOutput();

        if ($result->exitCode() !== 0 && str_contains(strtolower($output), 'not recognized')) {
            $this->markTestSkipped('Windows PowerShell is not on this computer.');
        }

        $this->assertSame(0, $result->exitCode(), $output);
        $this->assertStringContainsString('private=0', $output, 'the file is not empty when it is made private');
        $this->assertStringContainsString('opens='.$expected, $output);
        $this->assertStringNotContainsString('PASS-IN-THE-FILE', $output);

        // Only a pass the page can use stays behind.
        $this->assertSame($expected === 'file:///', file_exists($pass));
        $this->assertStringContainsString('port=9 server.exe', $output);
        $this->assertSame($portIsOurs, str_contains($output, 'the command ran'));
        $this->assertSame(! $portIsOurs, str_contains($output, "says=Another program is using the app's port (9)"));

        if ($expected === 'stopped') {
            $this->assertStringContainsString('Nothing was changed.', $output);
        }
    }

    // Who has the app's port.

    public function test_the_linux_launcher_looks_at_the_port_right_before_the_pass(): void
    {
        $code = $this->code('linux/launch.sh.template');

        $this->assertMatchesRegularExpression(
            '~if \[ "\$reset_password" = yes \]; then\n    if ! port_is_ours "\$port" /proc/net/tcp /proc/net/tcp6; then\n        fail "another program is using the app\'s port \(\$port\)[^"]*Nothing was changed\.[^"]*"\n    fi\n    code=0\n    ANVIL_DATA_DIR=~',
            $code,
        );
        $this->assertSame(2, substr_count($code, 'port_is_ours'), 'only a reset looks at who has the port');
    }

    public function test_the_linux_launcher_knows_whose_program_has_the_port(): void
    {
        $head = '  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode';
        $line = static fn (string $at, string $state, int $user): string => "   0: {$at} 00000000:0000 {$state} 00000000:00000000 00:00000000 00000000  {$user}        0 20231 1 0000000000000000 100 0 0 10 0";
        $six = str_repeat('0', 32);
        $lists = [
            // Port 48123 is BBFB, 80 is 0050.
            'ours' => [[$line('0100007F:BBFB', '0A', 1000), $line('0100007F:0035', '0A', 0)], []],
            'another' => [[$line('0100007F:BBFB', '0A', 1001)], []],
            'root' => [[$line('00000000:BBFB', '0A', 0)], []],
            'both' => [[$line('0100007F:BBFB', '0A', 1000), $line('0200007F:BBFB', '0A', 1001)], []],
            'another-on-six' => [[$line('0100007F:BBFB', '0A', 1000)], [$line($six.':BBFB', '0A', 1001)]],
            'ours-on-six' => [[], [$line($six.':BBFB', '0A', 1000)]],
            'nobody' => [[$line('0100007F:BBFC', '0A', 1000)], []],
            // A connection to the app, or from it, is not a listener.
            'connections' => [[$line('0100007F:BBFB', '0A', 1000), $line('0100007F:BBFB', '01', 1001), $line('0100007F:BBFB', '06', 0)], []],
            'only-a-connection' => [[$line('0100007F:BBFB', '01', 1000)], []],
        ];

        foreach ($lists as $name => [$four, $sixes]) {
            file_put_contents($this->dataDirectory()."/{$name}.tcp", implode("\n", [$head, ...$four])."\n");
            file_put_contents($this->dataDirectory()."/{$name}.tcp6", implode("\n", [$head, ...$sixes])."\n");
        }

        $printed = $this->bash(implode("\n", [
            'cd "$(dirname "$0")"; id() { echo 1000; }',
            $this->linuxFunction('port_is_ours'),
            'for name in '.implode(' ', array_keys($lists)).'; do',
            '    if port_is_ours 48123 "$name.tcp" "$name.tcp6"; then echo "$name yes"; else echo "$name no"; fi',
            'done',
            'if port_is_ours 48123 ours.tcp no-such-file; then echo "no IPv6 yes"; fi',
            'if ! port_is_ours 48123 no-such-file ours-on-six.tcp6; then echo "no list no"; fi',
            'cat() { return 1; }; if ! port_is_ours 48123 ours.tcp ours.tcp6; then echo "unreadable no"; fi; unset -f cat',
            'id() { return 1; }; if ! port_is_ours 48123 ours.tcp ours.tcp6; then echo "no number no"; fi',
        ]));

        $this->assertSame([
            'ours yes', 'another no', 'root no', 'both no', 'another-on-six no', 'ours-on-six yes', 'nobody no', 'connections yes', 'only-a-connection no',
            'no IPv6 yes', 'no list no', 'unreadable no', 'no number no',
        ], explode("\n", trim($printed)));
    }

    /** With a real listener: Windows PowerShell itself, which is "the server" in the first try and a stranger in the second. */
    public function test_the_windows_launcher_knows_whose_program_has_the_port(): void
    {
        $printed = $this->powershell(implode("\n", [
            'function Write-LauncherLog { param([string]$Message) Write-Output ("log=" + $Message) | Out-Host }',
            $this->windowsFunction('Test-SamePath'),
            $this->windowsFunction('Test-PortIsOurs'),
            '$own = (Get-Process -Id $PID).Path',
            '$listener = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0)',
            '$listener.Start(); $port = $listener.LocalEndpoint.Port',
            'Write-Output ("own=" + (Test-PortIsOurs -PortNumber $port -Server $own.ToUpper()))',
            'Write-Output ("other=" + (Test-PortIsOurs -PortNumber $port -Server "C:\\somewhere\\else\\server.exe"))',
            'function Get-Process { param($Id, $ErrorAction) return [pscustomobject]@{ Path = $null } }',
            'Write-Output ("hidden=" + (Test-PortIsOurs -PortNumber $port -Server $own))',
            'Remove-Item Function:\\Get-Process',
            'function Get-NetTCPConnection { param($State, $LocalPort, $ErrorAction) foreach ($id in $PID, 4) { [pscustomobject]@{ OwningProcess = $id } } }',
            'Write-Output ("both=" + (Test-PortIsOurs -PortNumber $port -Server $own))',
            'Remove-Item Function:\\Get-NetTCPConnection',
            '$listener.Stop()',
            'Write-Output ("nobody=" + (Test-PortIsOurs -PortNumber $port -Server $own))',
        ]));

        preg_match_all('/^(own|other|hidden|both|nobody)=(\w+)/m', $printed, $answers);
        $this->assertSame(['own' => 'True', 'other' => 'False', 'hidden' => 'False', 'both' => 'False', 'nobody' => 'False'], array_combine($answers[1], $answers[2]), $printed);
        $this->assertStringContainsString("which is not this app's server.", $printed);
        $this->assertStringContainsString('cannot tell which program holds port', $printed);
    }

    // The menu items.

    public function test_the_windows_installer_adds_the_menu_item_beside_the_apps_own(): void
    {
        preg_match_all('/^Name: "\{autoprograms\}\\\\([^"]+)"; (.+)$/m', $this->code('windows/installer.iss.template'), $items, PREG_SET_ORDER);

        $this->assertCount(2, $items);
        $this->assertSame('{{APP_NAME}}', $items[0][1]);
        $this->assertSame('{{APP_NAME}} - reset my password', $items[1][1]);

        // The name becomes a file's name; Windows takes none of these in one.
        $this->assertDoesNotMatchRegularExpression('~[:*?"<>|/\\\\]~', str_replace('{{APP_NAME}}', '', $items[1][1]));

        // The same program, launcher and icon, and the switch.
        preg_match('/Parameters: "((?:[^"]|"")*)"/', $items[0][2], $own);
        preg_match('/Parameters: "((?:[^"]|"")*)"/', $items[1][2], $reset);
        $this->assertSame($own[1].' -ResetPassword', $reset[1]);
        $this->assertStringContainsString('IconFilename: "{app}\{{APP_ID}}.ico"', $items[0][2]);
        $this->assertStringContainsString('IconFilename: "{app}\{{APP_ID}}.ico"', $items[1][2]);

        // Inno Setup's uninstaller removes every [Icons] entry, unless an entry says not to.
        $this->assertStringNotContainsString('uninsneveruninstall', $items[1][2]);
    }

    public function test_the_linux_menu_entry_runs_the_launcher_with_the_switch(): void
    {
        $entry = $this->code('linux/app-reset.desktop.template');
        $own = $this->code('linux/app.desktop.template');

        $this->assertStringStartsWith("[Desktop Entry]\n", $entry);
        $this->assertStringContainsString("\nName={{APP_NAME}}: reset my password\n", $entry);
        $this->assertStringContainsString("\nExec={{APP_ID}}-launch --reset-password\n", $entry);
        $this->assertStringContainsString("\nTerminal=false\n", $entry);

        foreach (['Icon', 'Categories', 'Type'] as $key) {
            preg_match("/^{$key}=.*$/m", $own, $there);
            preg_match("/^{$key}=.*$/m", $entry, $here);
            $this->assertSame($there, $here, $key.' differs from the app\'s own entry');
        }
    }

    public function test_every_linux_package_holds_the_entry_and_every_uninstall_removes_it(): void
    {
        $this->assertStringContainsString(
            'render_menu_entry "$desktop/linux/app-reset.desktop.template" "$folder/$app_id-reset-password.desktop"',
            $this->code('package/package.sh'),
        );

        // The tarball (Omarchy's install runs it, or finds the AUR package).
        $install = $this->code('linux/install.sh.template');
        $this->assertStringContainsString('"$app_id/$app_id-reset-password.desktop"', $install);
        $this->assertStringContainsString('for entry in "$app_id.desktop" "$app_id-reset-password.desktop"; do', $install);

        $uninstall = $this->code('linux/uninstall.sh.template');
        $this->assertStringContainsString('reset_entry="$data_home/applications/$app_id-reset-password.desktop"', $uninstall);
        $this->assertStringContainsString('rm -f "$menu_entry" "$reset_entry"', $uninstall);

        // The AUR package: pacman removes every file the package put there.
        $this->assertStringContainsString(
            '"$pkgdir/usr/share/applications/{{APP_ID}}-reset-password.desktop"',
            $this->code('linux/PKGBUILD.template'),
        );
    }

    public function test_the_trials_try_the_menu_item_and_look_for_it_after_the_uninstall(): void
    {
        $tarball = $this->code('trial/tarball-trial.sh');
        $this->assertStringContainsString('"--app=file://$data/password-reset.html"', $tarball);
        $this->assertStringContainsString('reset_pass_not_in "$work/browser-args"', $tarball);
        $this->assertSame(2, substr_count($tarball, 'reset_refuses_during_an_update'));
        $this->assertSame(2, substr_count($tarball, 'reset_refuses_a_boxed_browser'));
        $this->assertSame(2, substr_count($tarball, '! -e "$reset_menu"'));

        $installer = $this->code('trial/installer-trial.sh');
        $this->assertStringContainsString('-ResetPassword -NoOpen', $installer);
        $this->assertSame(2, substr_count($installer, '$(shortcut Programs "$product_name - reset my password")'));

        $aur = $this->code('trial/aur-trial.sh');
        $this->assertStringContainsString('[ ! -e "/usr/share/applications/$app_id-reset-password.desktop" ]', $aur);
    }
}
