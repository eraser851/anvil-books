<?php

namespace Tests\Feature\Release;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The shape of the workflows under .github: what runs when, and what a release
 * build holds. CI costs minutes, so a push to main runs the checks job only (it
 * runs the tests on SQLite with the newest PHP); the other test legs run on a
 * pull request (once), by hand, nightly when main changed, and before every
 * release build. The browser job runs its sample on a pull request and by hand,
 * and the whole matrix instead when the box is ticked and before a release; never
 * for a push or at night. The release build holds the two formats the
 * first public release offers (the Windows installer and the Linux tarball) and
 * the update packages they take; the other formats stay in the tree and in the
 * desktop trial. The files are read as text: there is no YAML reader here.
 */
class WorkflowShapeTest extends TestCase
{
    private function file(string $relative): string
    {
        $text = file_get_contents(base_path($relative));
        $this->assertIsString($text, $relative);

        return str_replace("\r\n", "\n", $text);
    }

    /** The lines of one top-level section ("on", "jobs") or one job, up to the next line indented as little or less. */
    private function block(string $text, string $key, int $indent): string
    {
        $lines = explode("\n", $text);
        $start = null;
        $out = [];

        foreach ($lines as $number => $line) {
            if ($start === null) {
                if ($line === str_repeat(' ', $indent).$key.':' || str_starts_with($line, str_repeat(' ', $indent).$key.': ')) {
                    $start = $number;
                    $out[] = $line;
                }

                continue;
            }

            $trimmed = ltrim($line);

            if ($trimmed !== '' && ! str_starts_with($trimmed, '#') && strlen($line) - strlen($trimmed) <= $indent) {
                break;
            }

            $out[] = $line;
        }

        $this->assertNotNull($start, "No \"{$key}:\" at indent {$indent}.");

        return implode("\n", $out);
    }

    private function ci(): string
    {
        return $this->file('.github/workflows/ci.yml');
    }

    private function release(): string
    {
        return $this->file('.github/workflows/release.yml');
    }

    public function test_ci_runs_on_a_push_to_main_only_on_pull_requests_by_hand_nightly_and_when_a_release_calls_it(): void
    {
        $on = $this->block($this->ci(), 'on', 0);

        $this->assertMatchesRegularExpression('/\n  push:\n    branches: \[main\]\n/', $on);
        $this->assertStringContainsString("\n  pull_request:", $on);
        $this->assertStringContainsString("\n  workflow_dispatch:", $on);
        $this->assertStringContainsString("\n  workflow_call:", $on);
        $this->assertMatchesRegularExpression("/\n  schedule:\n    - cron: '[0-9]+ [0-9]+ \* \* \*'/", $on);
    }

    public function test_nightly_runs_only_when_main_changed_that_day(): void
    {
        $changes = $this->block($this->ci(), 'changes', 2);

        $this->assertStringContainsString("if: github.event_name == 'schedule'", $changes);
        $this->assertStringContainsString('changed:', $changes);

        foreach (['checks', 'tests'] as $job) {
            $block = $this->block($this->ci(), $job, 2);
            $this->assertStringContainsString('needs: changes', $block, $job);
            $this->assertStringContainsString("needs.changes.outputs.changed == 'true'", $block, $job);
        }
    }

    public function test_the_browser_job_never_runs_for_a_push_or_at_night_and_runs_the_whole_matrix_when_asked(): void
    {
        $browser = $this->block($this->ci(), 'browser', 2);

        $this->assertStringContainsString("if: \${{ !cancelled() && github.event_name != 'push' && github.event_name != 'schedule' }}", $browser);
        $this->assertStringNotContainsString('needs: changes', $browser);

        // The same description as Anvil Keep's box.
        $this->assertSame(2, substr_count($this->ci(), "description: 'Also run the whole browser matrix (slow; normally run locally and before a release)'"));

        // Asked for by hand with a box that starts unticked; asked for by default when called, and the release asks.
        $on = $this->block($this->ci(), 'on', 0);
        $dispatch = $this->block($on, 'workflow_dispatch', 2);
        $call = $this->block($on, 'workflow_call', 2);
        $this->assertMatchesRegularExpression('/whole_browser_matrix:\n\s+description: [^\n]+\n\s+type: boolean\n\s+default: false/', $dispatch);
        $this->assertMatchesRegularExpression('/whole_browser_matrix:\n\s+description: [^\n]+\n\s+type: boolean\n\s+default: true/', $call);
        $this->assertMatchesRegularExpression('/with:\n\s+whole_browser_matrix: true/', $this->block($this->release(), 'ci', 2));
        $this->assertStringNotContainsString('whole_browser_test', $this->ci().$this->release());
    }

    public function test_a_push_runs_the_checks_job_only_and_the_other_legs_wait_for_a_fuller_run(): void
    {
        $checks = $this->block($this->ci(), 'checks', 2);
        $this->assertStringNotContainsString("github.event_name != 'push'", $checks);
        $this->assertStringContainsString('ANVIL_TEST_DB: sqlite', $checks);
        $this->assertStringContainsString("php-version: '8.4'", $checks);

        $this->assertStringContainsString("github.event_name != 'push'", $this->block($this->ci(), 'tests', 2));
        $this->assertStringContainsString("github.event_name != 'push'", $this->block($this->ci(), 'browser', 2));

        // The checks job already runs the suite on SQLite with PHP 8.4, so the matrix leaves that leg out.
        $tests = $this->block($this->ci(), 'tests', 2);
        $this->assertMatchesRegularExpression("/exclude:\n\s+- php: '8\.4'\n\s+database: sqlite/", $tests);
    }

    public function test_the_browser_job_runs_its_sample_unless_the_whole_matrix_is_asked_for(): void
    {
        $browser = $this->block($this->ci(), 'browser', 2);

        $this->assertMatchesRegularExpression('/if: \$\{\{ !inputs\.whole_browser_matrix \}\}\n\s+env:\n\s+ANVIL_PHP: php\n\s+run: npm run test:browser -- --sample /', $browser);
        $this->assertStringContainsString('run: npm run test:behaviours', $browser);
        $this->assertStringContainsString('timeout-minutes: 45', $browser);
        $this->assertStringNotContainsString('npm run test:browser -- --shard', $browser);
    }

    public function test_the_whole_browser_matrix_runs_in_six_parts_and_one_job_checks_they_add_up(): void
    {
        $whole = $this->block($this->ci(), 'browser-whole', 2);

        $this->assertStringContainsString('if: ${{ !cancelled() && inputs.whole_browser_matrix }}', $whole);
        $this->assertStringContainsString("fail-fast: false\n      matrix:\n        shard: [1, 2, 3, 4, 5, 6]", $whole);
        $this->assertStringContainsString('npm run test:browser -- --shard="$SHARD/6"', $whole);
        $this->assertStringContainsString('name: browser-report-whole-${{ matrix.shard }}-of-6', $whole);
        $this->assertStringContainsString('timeout-minutes: 120', $whole);

        $result = $this->block($this->ci(), 'browser-whole-result', 2);
        $this->assertStringContainsString('needs: browser-whole', $result);
        $this->assertStringContainsString('if: ${{ !cancelled() && inputs.whole_browser_matrix }}', $result);
        $this->assertStringContainsString('pattern: browser-report-whole-*', $result);
        $this->assertStringContainsString('node tests/browser/shards.cjs "$RUNNER_TEMP/browser-reports" --of=6', $result);
    }

    public function test_a_superseded_run_of_the_same_ref_is_cancelled(): void
    {
        foreach (['ci' => $this->ci(), 'release' => $this->release()] as $name => $text) {
            $concurrency = $this->block($text, 'concurrency', 0);
            $this->assertStringContainsString('${{ github.ref }}', $concurrency, $name);
            $this->assertStringContainsString('cancel-in-progress: true', $concurrency, $name);
        }

        // A called workflow sees its caller's name, so the two groups must not be able to meet.
        $this->assertStringContainsString('group: ci-', $this->block($this->ci(), 'concurrency', 0));
        $this->assertStringContainsString('group: release-', $this->block($this->release(), 'concurrency', 0));
    }

    public function test_pull_requests_check_every_commit_is_signed_off(): void
    {
        $signoff = $this->block($this->ci(), 'signoff', 2);

        $this->assertStringContainsString("if: github.event_name == 'pull_request'", $signoff);
        $this->assertStringContainsString('fetch-depth: 0', $signoff);
        $this->assertStringContainsString('php scripts/check-signoff.php "$BASE_SHA" "$HEAD_SHA"', $signoff);
    }

    public function test_the_checks_job_runs_the_docs_check(): void
    {
        $this->assertStringContainsString('run: php scripts/check-docs.php', $this->block($this->ci(), 'checks', 2));
    }

    public function test_the_actions_check_stays_in_report_mode(): void
    {
        $this->assertStringContainsString('php scripts/check-actions.php --report', $this->ci());
    }

    public function test_a_release_build_waits_for_the_whole_ci(): void
    {
        $release = $this->release();

        $ci = $this->block($release, 'ci', 2);
        $this->assertStringContainsString('uses: ./.github/workflows/ci.yml', $ci);

        $this->assertStringContainsString('needs: ci', $this->block($release, 'build', 2));
    }

    public function test_a_release_build_holds_the_installer_the_tarball_and_their_update_packages_only(): void
    {
        $release = $this->release();

        $this->assertDoesNotMatchRegularExpression('/^  aur:/m', $release);
        $this->assertStringNotContainsString('build/docker/build-image.sh', $release);
        $this->assertStringNotContainsString('aur.sh', $release);
        $this->assertStringNotContainsString('docker_base_image', $release);

        $collect = $this->block($release, 'collect', 2);
        $this->assertStringContainsString('needs: [ci, build, installer]', $collect);
        $this->assertStringContainsString('cp parts/build-output/* parts/windows-installer/* release/', $collect);
        $this->assertStringNotContainsString('aur-package', $collect);
    }

    public function test_a_public_release_build_fails_while_the_contact_placeholder_is_there(): void
    {
        $build = $this->block($this->release(), 'build', 2);

        $this->assertStringContainsString('php scripts/check-docs.php --public-release', $build);
    }

    /** @return array<string, array{0: string}> */
    public static function ecosystems(): array
    {
        return ['composer' => ['composer'], 'npm' => ['npm'], 'github-actions' => ['github-actions']];
    }

    #[DataProvider('ecosystems')]
    public function test_dependabot_opens_one_grouped_pull_request_a_month_per_ecosystem(string $ecosystem): void
    {
        $text = $this->file('.github/dependabot.yml');

        $this->assertSame(3, substr_count($text, '- package-ecosystem:'));

        $start = strpos($text, '- package-ecosystem: '.$ecosystem."\n");
        $this->assertNotFalse($start, $ecosystem);
        $next = strpos($text, '- package-ecosystem:', $start + 1);
        $entry = $next === false ? substr($text, $start) : substr($text, $start, $next - $start);

        $this->assertStringContainsString('interval: monthly', $entry);
        $this->assertMatchesRegularExpression('/open-pull-requests-limit: [12]\n/', $entry);
        $this->assertMatchesRegularExpression("/groups:\n\s+[a-z-]+:\n\s+patterns:\n\s+- '\*'/", $entry);
        // Security updates are a repository setting, kept on; a version update group must not swallow them.
        $this->assertStringNotContainsString('applies-to: security-updates', $entry);
    }
}
