<?php

namespace Tests\Feature\Release;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * scripts/check-docs.php: the docs say what is true today, for a reader who was not
 * there while it was built. It fails on stale statements ("not yet on GitHub"), on
 * build-diary words (a plan decision's number, a commit named by its hash), on the
 * source address written anywhere but product.json, and, for a public release, on the
 * contact address still being the placeholder. Each test writes a small repository in
 * the test's own data folder and runs the script on it as a separate PHP process.
 */
class CheckDocsScriptTest extends TestCase
{
    private const PLACEHOLDER = 'CONTACT-ADDRESS-NOT-SET';

    private function root(): string
    {
        return $this->dataDirectory().'/repository';
    }

    /** @param  array<string, string>  $files */
    private function repository(array $files = [], ?string $contact = self::PLACEHOLDER): void
    {
        $product = [
            'id' => 'sample-app',
            'source' => ['url' => 'https://github.com/sample-owner/sample-app', 'version_url' => 'https://github.com/sample-owner/sample-app/tree/v{version}'],
        ];

        if ($contact !== null) {
            $product['contact'] = ['email' => $contact];
        }

        $files = [
            'product.json' => json_encode($product, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'README.md' => "# Sample\n\nIt works.\n",
            'CODE_OF_CONDUCT.md' => "# Conduct\n\nEmail `".($contact ?? 'nobody')."` to report.\n",
            ...$files,
        ];

        foreach ($files as $relative => $text) {
            $path = $this->root().'/'.$relative;

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }

            file_put_contents($path, $text);
        }
    }

    /** @param  list<string>  $arguments */
    private function script(array $arguments = []): ProcessResult
    {
        return Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-docs.php', '--root', $this->root(), ...$arguments]);
    }

    public function test_clean_docs_pass_with_a_note_about_the_placeholder(): void
    {
        $this->repository();

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('NOTE: the contact address is still the placeholder', $result->output());
        $this->assertStringContainsString('PASS:', $result->output());
    }

    public function test_each_stale_phrase_fails_with_its_line(): void
    {
        $this->repository([
            'docs/a.md' => "# A\n\nChecked on a developer machine (not yet on GitHub).\n",
            'docs/b.md' => "Pre-release 0.1 of the app.\n\nThe trial: Not run yet.\n",
            'docs/c.md' => "The update trial has not run.\n",
            'docs/d.md' => "A shortcut: planned; not built or tested.\n",
            '.github/workflows/ci.yml' => "# The new step has not run on GitHub.\nname: CI\n",
        ]);

        $result = $this->script();
        $output = $result->output();

        $this->assertSame(1, $result->exitCode(), $output.$result->errorOutput());
        $this->assertStringContainsString('docs/a.md:3: stale statement "not yet on GitHub"', $output);
        $this->assertStringContainsString('docs/b.md:1: stale statement "Pre-release 0.1"', $output);
        $this->assertStringContainsString('docs/b.md:3: stale statement "not run yet"', $output);
        $this->assertStringContainsString('docs/c.md:1: stale statement "has not run"', $output);
        $this->assertStringContainsString('docs/d.md:1: stale statement "planned; not built or tested"', $output);
        $this->assertStringContainsString('.github/workflows/ci.yml:1: stale statement "has not run"', $output);
        $this->assertStringContainsString('FAIL: 6 problems', $output);
    }

    public function test_build_diary_words_fail(): void
    {
        $this->repository([
            'docs/a.md' => "Gathered once per version (plan decision R10).\n",
            'docs/b.md' => "Read by Follow Omarchy (plan scope 5).\n",
            'docs/c.md' => "The trial passed on commit 380773c on GitHub.\n",
            'docs/d.md' => "The standing browser test (plan R8, R9; BM17).\n",
        ]);

        $result = $this->script();
        $output = $result->output();

        $this->assertSame(1, $result->exitCode(), $output.$result->errorOutput());
        $this->assertStringContainsString('docs/a.md:1: build-diary words "plan decision"', $output);
        $this->assertStringContainsString('docs/b.md:1: build-diary words "plan scope"', $output);
        $this->assertStringContainsString('docs/c.md:1: build-diary words "commit 380773c"', $output);
        $this->assertStringContainsString('docs/d.md:1: build-diary words "plan R8"', $output);
    }

    public function test_the_changelog_keeps_its_history(): void
    {
        $this->repository([
            'CHANGELOG.md' => "## 0.1\n\n- Checked on a developer machine (not yet on GitHub), commit 380773c, plan decision R10.\n",
        ]);

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
    }

    public function test_the_source_address_is_written_in_product_json_only(): void
    {
        $this->repository([
            '.github/ISSUE_TEMPLATE/config.yml' => "contact_links:\n  - url: https://github.com/Sample-Owner/sample-app/security/advisories/new\n",
            'app/Thing.php' => "<?php\n// see github.com/sample-owner/sample-app\n",
        ]);

        $result = $this->script();
        $output = $result->output();

        $this->assertSame(1, $result->exitCode(), $output.$result->errorOutput());
        $this->assertStringContainsString('.github/ISSUE_TEMPLATE/config.yml:2: the source address is written here; read it from product.json (source.url)', $output);
        $this->assertStringContainsString('app/Thing.php:2: the source address', $output);
        $this->assertStringNotContainsString('product.json:', $output);
    }

    public function test_a_public_release_fails_while_the_contact_address_is_the_placeholder(): void
    {
        $this->repository();

        $result = $this->script(['--public-release']);

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('product.json: contact.email is still the placeholder', $result->output());
        $this->assertStringContainsString('CODE_OF_CONDUCT.md:3: the contact placeholder is still here', $result->output());
    }

    public function test_a_public_release_fails_without_a_contact_address_or_with_one_the_conduct_page_does_not_give(): void
    {
        $this->repository([], null);
        $result = $this->script(['--public-release']);
        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('product.json: contact.email is missing', $result->output());

        $this->repository(['CODE_OF_CONDUCT.md' => "# Conduct\n\nEmail someone.\n"], 'conduct@example.org');
        $result = $this->script(['--public-release']);
        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('CODE_OF_CONDUCT.md: does not give the contact address in product.json', $result->output());
    }

    public function test_a_public_release_passes_once_the_address_is_set_everywhere(): void
    {
        $this->repository([], 'conduct@example.org');

        $result = $this->script(['--public-release']);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringNotContainsString('NOTE: the contact address', $result->output());
    }

    public function test_the_repositorys_own_docs_pass_and_its_contact_address_is_still_the_placeholder(): void
    {
        $plain = Process::path(base_path())->timeout(120)->run([PHP_BINARY, 'scripts/check-docs.php']);
        $this->assertSame(0, $plain->exitCode(), $plain->output().$plain->errorOutput());

        $public = Process::path(base_path())->timeout(120)->run([PHP_BINARY, 'scripts/check-docs.php', '--public-release']);
        $this->assertSame(1, $public->exitCode(), $public->output().$public->errorOutput());
        $this->assertStringContainsString('product.json: contact.email is still the placeholder', $public->output());
    }

    public function test_a_bad_command_line_is_a_usage_error(): void
    {
        $this->repository();

        $this->assertSame(2, $this->script(['--nonsense'])->exitCode());
    }
}
