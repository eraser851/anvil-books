<?php

namespace Tests\Feature\Release;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * scripts/check-actions.php: every third-party action a workflow uses must be
 * named by a full commit hash, never by a tag someone else can move. Each test
 * writes a small .github folder in the test's own data folder and runs the
 * script on it as a separate PHP process, as CI does.
 */
class CheckActionsScriptTest extends TestCase
{
    private const HASH = '0123456789abcdef0123456789abcdef01234567';

    /** @param  list<string>  $arguments */
    private function script(array $arguments = []): ProcessResult
    {
        return Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-actions.php', '--root', $this->dataDirectory(), ...$arguments]);
    }

    /** @param  list<string>  $uses  the "uses:" lines of one workflow, each as it is written after the dash */
    private function workflow(string $name, array $uses): void
    {
        $folder = $this->dataDirectory().'/.github/workflows';

        if (! is_dir($folder)) {
            mkdir($folder, 0700, true);
        }

        $text = "name: Example\non: push\njobs:\n  build:\n    runs-on: ubuntu-latest\n    steps:\n";

        foreach ($uses as $line) {
            $text .= "      - name: A step\n        ".$line."\n";
        }

        file_put_contents($folder.'/'.$name, $text);
    }

    public function test_a_third_party_action_named_by_tag_fails_and_the_line_is_named(): void
    {
        $this->workflow('release.yml', ['uses: actions/checkout@v7', 'uses: someone/setup-thing@v2']);

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('.github/workflows/release.yml:10: third-party action is named by a tag or branch, not by a full commit hash "someone/setup-thing@v2"', $result->output());
        $this->assertStringContainsString('FAIL: 1 lines need a full commit hash', $result->output());
        $this->assertStringNotContainsString('actions/checkout', $result->output());
    }

    public function test_every_workflow_is_read_not_only_the_release_one(): void
    {
        $this->workflow('ci.yml', ['uses: actions/checkout@v7']);
        $this->workflow('other.yaml', ['uses: "someone/setup-thing@main"']);

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('.github/workflows/other.yaml:8:', $result->output());
    }

    public function test_a_full_commit_hash_with_its_version_in_a_comment_passes(): void
    {
        $this->workflow('ci.yml', [
            'uses: actions/checkout@v7',
            'uses: someone/setup-thing@'.self::HASH.' # v2.31.1',
            'uses: ./.github/actions/local-thing',
            '# uses: someone/commented-out@v1',
        ]);

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: 3 "uses:" lines in 1 workflow files, 1 of them third-party', $result->output());
    }

    public function test_a_short_hash_a_branch_and_a_hash_without_its_version_all_fail(): void
    {
        $this->workflow('ci.yml', [
            'uses: someone/setup-thing@0123456',
            'uses: someone/setup-thing@main',
            'uses: someone/setup-thing@'.self::HASH,
            'uses: someone/setup-thing',
        ]);

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('FAIL: 4 lines need a full commit hash', $result->output());
        $this->assertStringContainsString('no comment that says which version the hash is', $result->output());
        $this->assertStringContainsString('has no version at all', $result->output());
    }

    public function test_a_reusable_workflow_and_a_container_image_from_elsewhere_must_be_pinned_too(): void
    {
        $this->workflow('ci.yml', [
            'uses: someone/workflows/.github/workflows/build.yml@v1',
            'uses: docker://ghcr.io/someone/tool:latest',
            'uses: docker://ghcr.io/someone/tool@sha256:'.str_repeat('ab', 32),
        ]);

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('FAIL: 2 lines need a full commit hash', $result->output());
        $this->assertStringContainsString('container image is named by tag', $result->output());
    }

    public function test_an_action_file_of_the_repository_is_read_too(): void
    {
        $this->workflow('ci.yml', ['uses: ./.github/actions/local-thing']);
        mkdir($this->dataDirectory().'/.github/actions/local-thing', 0700, true);
        file_put_contents($this->dataDirectory().'/.github/actions/local-thing/action.yml', "runs:\n  using: composite\n  steps:\n    - uses: someone/setup-thing@v2\n");

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('.github/actions/local-thing/action.yml:4:', $result->output());
    }

    public function test_report_mode_lists_the_same_lines_and_does_not_fail(): void
    {
        $this->workflow('release.yml', ['uses: someone/setup-thing@v2']);

        $result = $this->script(['--report']);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('.github/workflows/release.yml:8: third-party action is named by a tag or branch', $result->output());
        $this->assertStringContainsString('REPORT: 1 lines need a full commit hash', $result->output());
    }

    public function test_a_folder_without_workflows_and_an_unknown_option_are_usage_errors(): void
    {
        $this->assertSame(2, $this->script()->exitCode());

        $this->workflow('ci.yml', ['uses: actions/checkout@v7']);
        $this->assertSame(2, $this->script(['--strictly'])->exitCode());
    }

    public function test_this_repositorys_own_workflows_can_be_read_and_use_nothing_unexpected(): void
    {
        $result = Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-actions.php', '--report']);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertMatchesRegularExpression('/^(PASS|REPORT): /m', $result->output());

        // Whatever still needs a hash, it is an action, never a container image or a missing version.
        $this->assertStringNotContainsString('container image', $result->output());
        $this->assertStringNotContainsString('no version at all', $result->output());
    }
}
