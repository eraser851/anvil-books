<?php

namespace Tests\Feature\Update;

use Tests\TestCase;

/**
 * What can be said about the launchers' update helpers without running them
 * (they are templates for bash and PowerShell, tried for real by the desktop
 * trial on GitHub). These tests read the templates' text and hold one promise:
 * a helper works out the folders it moves and deletes from its own program
 * folder, and never takes them from update.json. The app's half of the same
 * promise is in UpdateLifecycleTest.
 */
class UpdateHelperFoldersTest extends TestCase
{
    /** The template without its comment lines, so a comment that explains the rule does not break it. */
    private function code(string $path): string
    {
        $text = file_get_contents(base_path('packages/platform/desktop/'.$path));

        $this->assertIsString($text, $path.' cannot be read');

        return implode("\n", array_filter(
            explode("\n", str_replace("\r\n", "\n", $text)),
            static fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
        ));
    }

    public function test_the_windows_update_helper_never_takes_a_folder_from_the_update_record(): void
    {
        $code = $this->code('windows/launcher.ps1.template');

        // The record's two paths are named in exactly one place: where they are compared.
        $this->assertSame(1, preg_match_all('~staging_dir~', $code));
        $this->assertSame(1, preg_match_all('~previous_dir~', $code));
        $this->assertDoesNotMatchRegularExpression('~\$record\.(staging_dir|previous_dir)~i', $code);

        // The folders come from the program folder, and the helper asks before it reads anything from them.
        $this->assertStringContainsString("Staging  = (\$InstallDirectory + '.next')", $code);
        $this->assertStringContainsString("Previous = (\$InstallDirectory + '.previous')", $code);
        $this->assertMatchesRegularExpression('~\$folders = Get-UpdateFolders -InstallDirectory \$Paths\.Install -Record \$record\s+\$staging = \$folders\.Staging\s+\$previous = \$folders\.Previous\s+\$failed = \$folders\.Failed~', $code);
        $this->assertStringContainsString('names a folder that is not this program folder', $code);

        // The check comes before the first thing that is moved or removed.
        $apply = substr($code, (int) strpos($code, 'function Invoke-UpdateApply'));
        $check = strpos($apply, 'Get-UpdateFolders');
        $this->assertNotFalse($check);

        foreach (['Move-FolderWithRetry', 'Remove-FolderWithRetry', 'Stop-InstalledApp', 'Get-AppVersion'] as $later) {
            $this->assertGreaterThan($check, (int) strpos($apply, $later), $later.' comes before the folders are checked');
        }
    }

    public function test_the_linux_update_helper_works_out_its_folders_itself_and_asks_the_app_first(): void
    {
        $code = $this->code('linux/run.sh.template');

        $this->assertStringContainsString('local staging="$here.next" previous="$here.previous" failed="$here.failed"', $code);
        $this->assertStringNotContainsString('staging_dir', $code);
        $this->assertStringNotContainsString('previous_dir', $code);

        // "anvil:update:status --ready" is where the app refuses a record whose paths differ (UpdateService::ready()).
        $apply = substr($code, (int) strpos($code, 'apply_update() {'));
        $this->assertLessThan(strpos($apply, 'stop_app'), strpos($apply, 'anvil:update:status --ready'));
    }
}
