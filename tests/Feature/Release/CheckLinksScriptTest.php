<?php

namespace Tests\Feature\Release;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * scripts/check-links.php: every relative link and picture in the Markdown files points at
 * something that is there, with the same upper and lower case, also when it is written as
 * HTML (<a href>, <img src>, and each picture of a <source srcset>). Each test writes a
 * small repository in the test's own data folder and runs the script on it as a separate
 * PHP process. The pictures are empty files: only their names are looked at.
 */
class CheckLinksScriptTest extends TestCase
{
    private function root(): string
    {
        return $this->dataDirectory().'/repository';
    }

    /** @param  array<string, string>  $files */
    private function script(array $files): ProcessResult
    {
        foreach ($files as $relative => $text) {
            $path = $this->root().'/'.$relative;

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }

            file_put_contents($path, $text);
        }

        return Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-links.php', '--root', $this->root()]);
    }

    public function test_links_and_pictures_that_are_there_pass(): void
    {
        $result = $this->script([
            'README.md' => "# Sample\n\n[Guide](docs/guide.md#first-steps) ![Mark](images/mark.png)\n\n".
                "<picture>\n  <source media=\"(prefers-color-scheme: dark)\" srcset=\"images/dark.png\">\n  <img src=\"images/light.png\" alt=\"Light\">\n</picture>\n",
            'docs/guide.md' => "# Guide\n\n## First steps\n\n<a href=\"../README.md#sample\">Back</a>\n",
            'images/mark.png' => '', 'images/dark.png' => '', 'images/light.png' => '',
        ]);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: 5 relative links and images checked in 2 Markdown files; none broken.', $result->output());
    }

    public function test_a_missing_picture_written_as_html_fails_with_its_line(): void
    {
        $result = $this->script([
            'README.md' => "# Sample\n\n<picture>\n  <source srcset=\"images/gone-dark.png\">\n  <img src='images/gone-light.png' alt=\"Light\">\n</picture>\n".
                "<img\n  alt=\"over several lines\"\n  src=\"images/gone-below.png\">\n<img src=images/gone-bare.png>\n<img src=\"images/Here.png\">\n",
            'images/here.png' => '',
        ]);
        $output = $result->output();

        $this->assertSame(1, $result->exitCode(), $output.$result->errorOutput());
        $this->assertStringContainsString('README.md:4: broken link "images/gone-dark.png": no such file or folder', $output);
        $this->assertStringContainsString('README.md:5: broken link "images/gone-light.png": no such file or folder', $output);
        $this->assertStringContainsString('README.md:9: broken link "images/gone-below.png": no such file or folder', $output);
        $this->assertStringContainsString('README.md:10: broken link "images/gone-bare.png": no such file or folder', $output);
        $this->assertStringContainsString('README.md:11: broken link "images/Here.png": upper and lower case differ from the real name (images/here.png)', $output);
        $this->assertStringContainsString('FAIL: 5 broken links', $output);
    }

    public function test_every_picture_of_a_srcset_is_checked_without_its_width_or_density(): void
    {
        $result = $this->script([
            'README.md' => "<img src=\"a.png\" srcset=\"a.png 1x, gone-2x.png 2x\">\n".
                "<source srcset=\"a.png 480w,\n    gone-wide.png 1280w\">\n<source srcset=\"a.png, gone-last.png\">\n",
            'a.png' => '',
        ]);
        $output = $result->output();

        $this->assertSame(1, $result->exitCode(), $output.$result->errorOutput());

        foreach (['gone-2x.png', 'gone-wide.png', 'gone-last.png'] as $gone) {
            $this->assertStringContainsString("broken link \"{$gone}\": no such file or folder", $output);
        }

        $this->assertStringContainsString('FAIL: 3 broken links (7 relative links checked in 1 Markdown files).', $output);
    }

    public function test_web_addresses_data_code_and_comments_are_left_alone(): void
    {
        $result = $this->script([
            'README.md' => "[Real](README.md)\n\n<img src=\"https://example.test/a.png\" srcset=\"https://example.test/a.png 1x, data:text/plain,hello 2x\">\n".
                "<img src=\"data:text/plain,hello\">\n<source srcset=\"http://example.test/b.png\">\n".
                "`<img src=\"in-code.png\">`\n\n```\n<source srcset=\"in-a-block.png\">\n```\n\n<!-- <img src=\"in-a-comment.png\"> -->\n".
                "<a href=\"README.md\" title=\"write src='not-a-picture.png' > here\">Again</a>\n",
        ]);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: 2 relative links and images checked', $result->output());
    }
}
