<?php

namespace Tests\Feature\Release;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * scripts/check-clock.php: product and package code may not ask the system clock
 * what "today" is. It asks Anvil\Core\Clock, which knows the install's time zone.
 * Each test writes a small application folder in the test's own data folder and
 * runs the script on it as a separate PHP process, as CI does.
 */
class CheckClockScriptTest extends TestCase
{
    /** @param  list<string>  $arguments */
    private function script(array $arguments = []): ProcessResult
    {
        return Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-clock.php', '--root', $this->dataDirectory(), ...$arguments]);
    }

    private function file(string $path, string $contents): void
    {
        $full = $this->dataDirectory().'/'.$path;

        if (! is_dir(dirname($full))) {
            mkdir(dirname($full), 0700, true);
        }

        file_put_contents($full, $contents);
    }

    private function phpFile(string $path, string $body): void
    {
        $this->file($path, "<?php\n\nnamespace App;\n\nclass Example\n{\n    public function run(): mixed\n    {\n{$body}\n    }\n}\n");
    }

    /** @return array<string, array{string, string}> */
    public static function directCalls(): array
    {
        return [
            'the now() helper' => ['        return now()->format(\'Y-m-d\');', 'now()'],
            'the today() helper' => ['        return today();', 'today()'],
            'Carbon::now()' => ['        return \Carbon\Carbon::now();', 'Carbon::now()'],
            'CarbonImmutable::now() with a time zone' => ['        return CarbonImmutable::now(\'UTC\')->startOfDay();', 'CarbonImmutable::now('],
            'Carbon::today()' => ['        return Carbon::today();', 'Carbon::today()'],
            'the Date facade' => ['        return Date::now();', 'Date::now()'],
            'date() with a format' => ['        return date(\'Y-m-d\');', 'date('],
            'a new DateTime with nothing in it' => ['        return new \DateTimeImmutable();', 'new \DateTimeImmutable()'],
            'a new DateTime that says today' => ['        return new DateTime(\'today\');', 'new DateTime('],
            'parsing the word today' => ['        return CarbonImmutable::parse(\'today\');', '::parse('],
            'asking a date whether it is today' => ['        return $invoice->due_on->isToday();', '->isToday()'],
        ];
    }

    #[DataProvider('directCalls')]
    public function test_a_direct_clock_call_in_product_code_fails_and_the_line_is_named(string $line, string $shown): void
    {
        $this->phpFile('app/Example.php', $line);

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('app/Example.php:9: ', $result->output());
        $this->assertStringContainsString($shown, $result->output());
        $this->assertStringContainsString('FAIL: 1 direct clock call', $result->output());
    }

    public function test_package_code_views_and_routes_are_read_too(): void
    {
        $this->phpFile('packages/platform/src/Thing.php', '        return now();');
        $this->file('packages/ui/resources/views/page.blade.php', "<p>Today</p>\n<p>{{ now()->format('F j') }}</p>\n");
        $this->file('resources/views/home.blade.php', "@php(\$due = today())\n");
        $this->file('routes/web.php', "<?php\n\nRoute::get('/', fn () => date('Y'));\n");

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('packages/platform/src/Thing.php:9: ', $result->output());
        $this->assertStringContainsString('packages/ui/resources/views/page.blade.php:2: ', $result->output());
        $this->assertStringContainsString('resources/views/home.blade.php:1: ', $result->output());
        $this->assertStringContainsString('routes/web.php:3: ', $result->output());
        $this->assertStringContainsString('FAIL: 4 direct clock calls', $result->output());
    }

    public function test_the_clock_itself_and_code_that_asks_it_pass(): void
    {
        $this->file('packages/core/src/Clock.php', "<?php\n\nnamespace Anvil\\Core;\n\nfinal class Clock\n{\n    public static function now()\n    {\n        return \\Carbon\\CarbonImmutable::now('UTC');\n    }\n}\n");
        $this->phpFile('app/Example.php', "        \$a = Clock::today();\n        \$b = Clock::now();\n        \$c = \$this->now();\n        \$d = self::now();\n        \$e = UpdateState::now();\n        \$f = gmdate('Y-m-d', \$stamp);\n        \$g = time();\n        \$h = new DateTimeImmutable('@'.\$stamp);\n        \$i = CarbonImmutable::parse(\$row->at, 'UTC');\n        \$candidate = \$update(\$value);\n\n        return [\$a, \$b, \$c, \$d, \$e, \$f, \$g, \$h, \$i, \$candidate];");
        $this->file('app/Other.php', "<?php\n\nclass Other\n{\n    private static function now(): string\n    {\n        return 'a method of its own, named now';\n    }\n}\n");

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: 2 files checked', $result->output());
    }

    public function test_a_call_in_a_comment_is_not_a_call(): void
    {
        $this->phpFile('app/Example.php', "        // now() would say it is tomorrow here.\n        /* Carbon::now() too. */\n        return 1;");
        $this->file('resources/views/home.blade.php', "{{-- today() is not used here --}}\n<p>Hello</p>\n");

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
    }

    public function test_a_stored_timestamp_can_be_allowed_with_a_reason_and_is_listed(): void
    {
        $this->phpFile('app/Example.php', "        // clock-ok: a timestamp that is stored, in UTC\n        \$stamp = now();\n\n        return [\$stamp, date('c')]; // clock-ok: written to a log file, in UTC");
        $this->file('resources/views/home.blade.php', "{{-- clock-ok: the year in the footer, which nothing depends on --}}\n<p>{{ date('Y') }}</p>\n");

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('NOTE: app/Example.php:10: allowed: a timestamp that is stored, in UTC', $result->output());
        $this->assertStringContainsString('NOTE: app/Example.php:12: allowed: written to a log file, in UTC', $result->output());
        $this->assertStringContainsString('NOTE: resources/views/home.blade.php:2: allowed: the year in the footer, which nothing depends on', $result->output());
        $this->assertStringContainsString('3 allowed with a reason', $result->output());
    }

    public function test_an_allowance_needs_a_reason_and_must_be_used(): void
    {
        $this->phpFile('app/Example.php', "        \$stamp = now(); // clock-ok:\n\n        // clock-ok: nothing on the next line asks the clock\n        return \$stamp;");

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('app/Example.php:9: ', $result->output());
        $this->assertStringContainsString('"clock-ok:" needs a reason after it', $result->output());
        $this->assertStringContainsString('app/Example.php:11: "clock-ok:" allows nothing', $result->output());
    }

    public function test_tests_and_vendor_code_are_not_read(): void
    {
        $this->phpFile('tests/Feature/ExampleTest.php', '        return now();');
        $this->phpFile('vendor/someone/thing/src/Thing.php', '        return now();');
        $this->phpFile('app/Example.php', '        return 1;');

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: 1 files checked', $result->output());
    }

    public function test_a_folder_with_nothing_to_check_and_an_unknown_option_are_usage_errors(): void
    {
        $this->assertSame(2, $this->script()->exitCode());
        $this->assertSame(2, $this->script(['--nope'])->exitCode());
    }

    public function test_this_repository_passes(): void
    {
        $result = Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-clock.php']);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: ', $result->output());
    }

    public function test_ci_and_the_local_scripts_run_it(): void
    {
        foreach (['.github/workflows/ci.yml', 'scripts/ci-local.sh', 'scripts/ci-local.ps1'] as $file) {
            $this->assertStringContainsString('scripts/check-clock.php', (string) file_get_contents(base_path($file)), $file.' does not run the clock check');
        }
    }
}
