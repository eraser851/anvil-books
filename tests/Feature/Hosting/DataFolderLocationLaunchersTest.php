<?php

namespace Tests\Feature\Hosting;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * The launchers warn when the data folder is on a network drive or in a folder a
 * sync program copies, where a SQLite database can be damaged, and tell the app
 * to keep write-ahead logging off there (ANVIL_SQLITE_WAL=false). They can see
 * what the app cannot: on Windows, that a drive letter is a network drive.
 *
 * The launchers are templates for PowerShell and bash, tried for real by the
 * desktop trial on GitHub. These tests read their text; and where Windows
 * PowerShell is on this computer, the Windows check itself is run.
 */
class DataFolderLocationLaunchersTest extends TestCase
{
    private function template(string $path): string
    {
        $text = file_get_contents(base_path('packages/platform/desktop/'.$path));

        $this->assertIsString($text, $path.' cannot be read');

        return str_replace("\r\n", "\n", $text);
    }

    /** One function of the Windows launcher, as text. */
    private function windowsFunction(string $name): string
    {
        $code = $this->template('windows/launcher.ps1.template');
        $start = strpos($code, "\nfunction {$name} {");

        $this->assertNotFalse($start, "the Windows launcher has no {$name}");

        $end = strpos($code, "\n}\n", $start);

        return substr($code, $start + 1, $end - $start + 2);
    }

    public function test_the_windows_launcher_looks_at_the_drive_the_share_and_the_sync_folders(): void
    {
        $check = $this->windowsFunction('Get-DataFolderRisk');

        $this->assertStringContainsString("StartsWith('\\\\')", $check, 'a network share is not looked for');
        $this->assertStringContainsString('[System.IO.DriveType]::Network', $check, 'a network drive with a drive letter is not looked for');
        $this->assertStringContainsString("@('OneDrive', 'OneDriveConsumer', 'OneDriveCommercial')", $check);
        $this->assertStringContainsString('Dropbox', $check);
        $this->assertStringContainsString('Google Drive', $check);

        // It never stops the app: whatever goes wrong while looking, the answer is "nothing found".
        $this->assertMatchesRegularExpression('/\} catch \{[^}]*\}\s+return \'\'\s+\}\s*$/', $check);
    }

    public function test_the_windows_launcher_tells_the_app_and_warns_the_person_once(): void
    {
        $code = $this->template('windows/launcher.ps1.template');
        $environment = $this->windowsFunction('Set-AppEnvironment');
        $warning = $this->windowsFunction('Show-DataFolderWarning');

        // Everything the launcher starts (the server, artisan, the scheduler) gets the setting.
        $this->assertMatchesRegularExpression('/\$risk = Get-DataFolderRisk -Folder \$DataDirectory\s+if \(\$risk -ne \'\'\) \{\s+\$env:ANVIL_SQLITE_WAL = \'false\'/', $environment);

        // Every start is logged; the box is shown once for each reason, and never while a command or an update runs.
        $this->assertStringContainsString('Write-LauncherLog -Message $message', $warning);
        $this->assertStringContainsString("'location-warning.txt'", $warning);
        $this->assertStringContainsString("'OK', 'Warning'", $warning);
        $this->assertMatchesRegularExpression('/if \(\$NoOpen -or \$Artisan -or \$ApplyUpdate -or \$Update -ne \'\' -or \$seen -eq \$risk\) \{\s+return\s+\}/', $warning);
        $this->assertStringContainsString('network drive', $warning);
        $this->assertStringContainsString('sync', $warning);

        // It is asked when the app starts, before the first-run steps touch the database.
        $start = $this->windowsFunction('Start-App');
        $this->assertLessThan(strpos($start, 'Invoke-FirstRun'), strpos($start, 'Show-DataFolderWarning -DataDirectory $DataDirectory'));
        $this->assertSame(2, substr_count($code, 'Show-DataFolderWarning'), 'the warning is asked for in more than one place');
    }

    public function test_the_linux_runner_looks_at_the_file_system_and_the_sync_folders_and_tells_the_app(): void
    {
        $code = $this->template('linux/run.sh.template');

        $this->assertStringContainsString('findmnt -n -o FSTYPE -T "$data"', $code);
        $this->assertStringContainsString('stat -f -c %T "$data"', $code);
        $this->assertMatchesRegularExpression('/nfs\* \| cifs \| smb\*/', $code);
        $this->assertMatchesRegularExpression('~\*/Dropbox/\* \| \*/OneDrive/\* \| \*/Nextcloud/\*~', $code);
        $this->assertMatchesRegularExpression('/if \[ -n "\$data_risk" \]; then\s+export ANVIL_SQLITE_WAL=false\s+log "Warning: /', $code);
        $this->assertStringContainsString('>&2', substr($code, (int) strpos($code, 'if [ -n "$data_risk" ]; then'), 900));

        // The check comes before anything is started with the environment: the migrations, artisan, the server.
        $this->assertLessThan(strpos($code, 'export DB_DATABASE='), strpos($code, 'data_risk='));
        $this->assertGreaterThan(strpos($code, 'data_risk='), strpos($code, '"$program" php-cli artisan.php migrate --force'));
    }

    public function test_the_linux_launcher_shows_the_runners_warning_once(): void
    {
        $code = $this->template('linux/launch.sh.template');

        $this->assertStringContainsString('"$data/location-warning.txt"', $code);
        $this->assertStringContainsString('notify-send', $code);
        $this->assertStringContainsString('location-warning.shown', $code);
    }

    public function test_the_windows_check_really_tells_the_folders_apart(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows PowerShell runs this check; the desktop trial runs the launcher itself.');
        }

        $function = $this->windowsFunction('Get-DataFolderRisk');
        $local = (string) getenv('LOCALAPPDATA');

        if ($local === '') {
            $this->markTestSkipped('This computer does not say where its local application data is.');
        }

        $script = $function."\n".implode("\n", [
            '$env:OneDrive = "D:\Cloud\Files"',
            '$env:OneDriveConsumer = ""',
            '$env:OneDriveCommercial = ""',
            'Write-Output ("local=" + (Get-DataFolderRisk -Folder (Join-Path $env:LOCALAPPDATA "anvil-example")))',
            'Write-Output ("share=" + (Get-DataFolderRisk -Folder "\\\\nas\share\anvil-example"))',
            'Write-Output ("onedrive=" + (Get-DataFolderRisk -Folder "C:\Users\Robin\OneDrive\Documents\anvil-example"))',
            'Write-Output ("named=" + (Get-DataFolderRisk -Folder "D:\Cloud\Files\anvil-example"))',
            'Write-Output ("dropbox=" + (Get-DataFolderRisk -Folder "C:\Users\Robin\Dropbox (Juniper Lane)\anvil-example"))',
            'Write-Output ("plain=" + (Get-DataFolderRisk -Folder "C:\Users\Robin\Boxes\Dropbox-old\anvil-example"))',
        ]);

        $file = $this->dataDirectory().DIRECTORY_SEPARATOR.'check.ps1';
        file_put_contents($file, $script);

        $result = Process::timeout(120)->run(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $file]);

        if ($result->exitCode() !== 0 && str_contains(strtolower($result->errorOutput().$result->output()), 'not recognized')) {
            $this->markTestSkipped('Windows PowerShell is not on this computer.');
        }

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());

        $answers = [];

        foreach (preg_split('/\R/', trim($result->output())) as $line) {
            [$name, $answer] = explode('=', $line, 2);
            $answers[$name] = $answer;
        }

        $this->assertSame('', $answers['local'], 'the data folder on this computer\'s own disk');
        $this->assertSame('it is on a network share', $answers['share']);
        $this->assertStringContainsString('OneDrive', $answers['onedrive']);
        $this->assertStringContainsString('OneDrive', $answers['named'], 'the folder OneDrive names in the environment');
        $this->assertSame('it is in a folder a sync program copies (Dropbox (Juniper Lane))', $answers['dropbox']);
        $this->assertSame('', $answers['plain']);
    }
}
