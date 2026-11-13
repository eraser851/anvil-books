<?php

namespace Tests\Feature\Release;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * scripts/check-signoff.php: CONTRIBUTING.md asks for a Signed-off-by line in every
 * commit (the Developer Certificate of Origin), and CI checks each commit a pull
 * request adds. Each test makes a small git repository in the test's own data folder
 * and runs the script on it as a separate PHP process, as CI does.
 */
class CheckSignoffScriptTest extends TestCase
{
    private string $repository;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = $this->dataDirectory().'/repository';
        mkdir($this->repository, 0700, true);

        $this->git(['init', '--quiet']);
        $this->git(['config', 'user.name', 'Sample Person']);
        $this->git(['config', 'user.email', 'sample@example.com']);
        $this->git(['config', 'commit.gpgsign', 'false']);
        $this->base = $this->commit('The start', "Signed-off-by: Sample Person <sample@example.com>\n");
    }

    /** @param  list<string>  $arguments */
    private function git(array $arguments): string
    {
        $result = Process::path($this->repository)->timeout(60)->run(['git', ...$arguments]);
        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());

        return trim($result->output());
    }

    private function commit(string $subject, string $trailer = '', string $file = 'file.txt'): string
    {
        file_put_contents($this->repository.'/'.$file, $subject."\n", FILE_APPEND);
        $this->git(['add', $file]);
        $this->git(['commit', '--quiet', '-m', $subject.($trailer === '' ? '' : "\n\n".$trailer)]);

        return $this->git(['rev-parse', 'HEAD']);
    }

    /** @param  list<string>  $arguments */
    private function script(array $arguments): ProcessResult
    {
        return Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-signoff.php', '--root', $this->repository, ...$arguments]);
    }

    public function test_every_commit_signed_off_passes(): void
    {
        $this->commit('Add a thing', "Signed-off-by: Sample Person <sample@example.com>\n");
        $head = $this->commit('Add another thing', "Co-authored-by: Someone <someone@example.com>\nSigned-off-by: Sample Person <sample@example.com>\n");

        $result = $this->script([$this->base, $head]);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: 2 commits, each signed off.', $result->output());
    }

    public function test_a_commit_without_a_sign_off_fails_and_says_how_to_fix_it(): void
    {
        $this->commit('Add a thing', "Signed-off-by: Sample Person <sample@example.com>\n");
        $unsigned = $this->commit('Forget the sign-off');

        $result = $this->script([$this->base, $unsigned]);

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString(substr($unsigned, 0, 12).' "Forget the sign-off": no Signed-off-by line', $result->output());
        $this->assertStringContainsString('git commit --amend -s --no-edit', $result->output());
        $this->assertStringContainsString('git rebase --signoff', $result->output());
        $this->assertStringContainsString('CONTRIBUTING.md', $result->output());
        $this->assertStringContainsString('FAIL: 1 of 2 commits', $result->output());
    }

    public function test_a_sign_off_only_in_the_body_or_without_an_address_does_not_count(): void
    {
        $head = $this->commit('Sign off in passing', "I have Signed-off-by: myself in this sentence.\n\nSigned-off-by: Sample Person\n");

        $result = $this->script([$this->base, $head]);

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('no Signed-off-by line', $result->output());
    }

    public function test_merge_commits_are_left_out(): void
    {
        $this->git(['checkout', '--quiet', '-b', 'side']);
        $this->commit('On the side', "Signed-off-by: Sample Person <sample@example.com>\n", 'side.txt');
        $this->git(['checkout', '--quiet', '-']);
        $this->commit('On the main line', "Signed-off-by: Sample Person <sample@example.com>\n");
        $this->git(['merge', '--quiet', '--no-ff', '--no-edit', 'side']);
        $head = $this->git(['rev-parse', 'HEAD']);

        $result = $this->script([$this->base, $head]);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: 2 commits, each signed off.', $result->output());
    }

    public function test_no_commits_and_bad_arguments(): void
    {
        $result = $this->script([$this->base, $this->base]);
        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: no commits to check.', $result->output());

        $this->assertSame(2, $this->script([$this->base])->exitCode());
        $this->assertSame(2, $this->script([$this->base, 'not-a-commit'])->exitCode());
        $this->assertSame(2, $this->script(['--base=$(id)', $this->base])->exitCode());
    }
}
