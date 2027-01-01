<?php

namespace Tests\Feature\Install;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What can be said about how the desktop launchers open setup without running
 * them (they are templates for bash and PowerShell, tried for real by the
 * desktop trial on GitHub). These tests read the templates' text and hold one
 * promise: the setup code is never put in an address or on a command line. It
 * is copied, file to file, into a one-time file that only its owner can read
 * (see Anvil\Platform\Install\SetupOpenFile and DesktopSetupOpenTest).
 */
class DesktopSetupOpenLaunchersTest extends TestCase
{
    private function template(string $path): string
    {
        $text = file_get_contents(base_path('packages/platform/desktop/'.$path));

        $this->assertIsString($text, $path.' cannot be read');

        return str_replace("\r\n", "\n", $text);
    }

    /** The template without its comment lines, so a comment that explains the rule does not break it. */
    private function code(string $path): string
    {
        return implode("\n", array_filter(
            explode("\n", $this->template($path)),
            static fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
        ));
    }

    /** @return array<string, array{string}> */
    public static function launchers(): array
    {
        return [
            'the Linux launcher' => ['linux/launch.sh.template'],
            'the Linux runner' => ['linux/run.sh.template'],
            'the Windows launcher' => ['windows/launcher.ps1.template'],
        ];
    }

    #[DataProvider('launchers')]
    public function test_no_launcher_builds_an_address_with_the_setup_code_in_it(string $path): void
    {
        $code = $this->code($path);

        $this->assertStringNotContainsString('unlock?', $code);
        $this->assertStringNotContainsString('?code', $code);
        $this->assertDoesNotMatchRegularExpression('~[?&]code=~i', $code);

        // Escaping is for the folder names in a local file's address (Get-FileUrl), and for nothing else.
        $this->assertStringNotContainsString('EscapeDataString', str_replace('else { [System.Uri]::EscapeDataString($part) }', '', $code));
    }

    public function test_the_linux_launcher_never_holds_the_setup_code_in_a_variable_or_an_argument(): void
    {
        $code = $this->code('linux/launch.sh.template');

        // The code file is only ever copied, file to file, by a command that is given file names.
        $this->assertMatchesRegularExpression('~^\s*cat "\$data/setup-code\.txt" > "\$data/setup-open\.txt"$~m', $code);
        $this->assertSame(1, substr_count($code, 'setup-code.txt" >'), 'the code file is read in more than one place');
        $this->assertDoesNotMatchRegularExpression('~\$\(\s*(cat|head|tail|sed|tr|awk|grep)\b[^)]*setup-(code|open)\.txt~', $code, 'the code is read into a variable');
        $this->assertDoesNotMatchRegularExpression('~<\s*"?\$data/setup-(code|open)\.txt~', $code, 'the code is read into the shell');

        // The file is made so that only its owner can read it, and a file left before is not written through.
        $this->assertMatchesRegularExpression('~umask 077\s+rm -f "\$data/setup-open\.txt"\s+cat "\$data/setup-code\.txt" > "\$data/setup-open\.txt"~', $code);

        // What the browser is started with is the app's address, its /install page or the local page for
        // a forgotten password, and nothing more.
        preg_match_all('~^\s*open_url=(.+)$~m', $code, $matches);
        $this->assertSame(['"$url"', '"$url/install"'], $matches[1]);
        $this->assertSame(1, substr_count($code, '0) open_url="$(file_url "$pass_file")" ;;'));
        $this->assertSame(3, substr_count($code, 'open_url='));
        $this->assertStringContainsString('exec "$browser" "--app=$open_url"', $code);
        $this->assertStringContainsString('exec xdg-open "$open_url"', $code);
    }

    public function test_the_windows_launcher_opens_install_and_writes_the_one_time_file_privately(): void
    {
        $code = $this->code('windows/launcher.ps1.template');

        $this->assertStringContainsString("return (\$BaseUrl + '/install')", $code);
        $this->assertSame(1, substr_count($code, "'setup-code.txt'"), 'the code file is read in more than one place');

        // Empty file, then the rule that only this person may read it, then the bytes.
        $this->assertMatchesRegularExpression('~New-Item -ItemType File -Path \$openFile \| Out-Null\s+\[void\]\(Set-PrivateFileAcl -Path \$openFile\)\s+\[System\.IO\.File\]::WriteAllBytes\(\$openFile, \[System\.IO\.File\]::ReadAllBytes\(\$codeFile\)\)~', $code);

        // The code is never text in the script: not read as text, not put in a string.
        $this->assertStringNotContainsString('ReadAllText($codeFile)', $code);

        $start = (int) strpos($code, 'function Set-SetupOpenFile');
        $opening = substr($code, $start, (int) strpos($code, 'function Invoke-FirstRun') - $start);
        $this->assertStringContainsString('function Get-OpenUrl', $opening);
        $this->assertDoesNotMatchRegularExpression('~\$code\b~', $opening, 'the code is held in a variable');
    }

    public function test_the_smoke_test_hands_the_code_over_as_a_file_in_a_form(): void
    {
        $code = $this->code('trial/smoke.sh');

        $this->assertStringContainsString('request POST /install/unlock --data-urlencode "_token=$token" --data-urlencode "code@$code_file"', $code);
        $this->assertStringNotContainsString('unlock?', $code);
        $this->assertStringContainsString('rm -f "$data/setup-open.txt"', $code);
    }

    public function test_the_tarball_trial_looks_for_the_code_in_the_address_and_the_process_list(): void
    {
        $code = $this->code('trial/tarball-trial.sh');

        $this->assertStringContainsString('test "$(opened)" = "--app=$base/install"', $code);
        $this->assertStringContainsString('code_not_in "$work/browser-args"', $code);
        $this->assertStringContainsString('ps -eo args', $code);
        $this->assertStringNotContainsString('unlock?code', $code);
    }
}
