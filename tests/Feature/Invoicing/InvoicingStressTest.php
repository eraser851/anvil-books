<?php

namespace Tests\Feature\Invoicing;

use App\Ledger\Lock;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesRandomInvoicing;
use Tests\TestCase;

/**
 * The generated set of random documents (the invoicing plan's order step 13
 * and its "Done when"): for each seed, random books are made and worked
 * through the invoicing services step by step (see
 * Tests\Support\MakesRandomInvoicing), each step checking its own outcome,
 * and after every batch of steps every invariant of
 * Tests\Support\ChecksInvoicingInvariants is checked, the ledger's own
 * included. At the end `php artisan anvil:ledger:check` and
 * `php artisan anvil:documents:check` pass.
 *
 * Most documents' PDFs are a counted stand-in (their stored files and kept
 * SHA-256 are still real and checked); every REAL_EVERY-th is rendered for
 * real.
 *
 * A failure names the seed and the last steps. The default run is short
 * enough for the normal suite; a longer one, for a nightly run or by hand:
 *
 *     ANVIL_INVOICING_STEPS=1500 ANVIL_INVOICING_SEEDS=1,2,3,4 php vendor/bin/phpunit --filter InvoicingStressTest
 *
 * (ANVIL_INVOICING_SEEDS replaces the fixed list; ANVIL_INVOICING_STEPS the
 * number of steps for each seed.)
 */
class InvoicingStressTest extends TestCase
{
    use MakesRandomInvoicing;
    use RunsOnEngines;

    /** The fixed seeds of the normal suite. */
    private const SEEDS = [3, 11, 404, 2027, 8191, 77777];

    private const STEPS = 120;

    private const BATCH = 20;

    private const REAL_EVERY = 25;

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        $listed = trim((string) getenv('ANVIL_INVOICING_SEEDS'));
        $seeds = $listed === '' ? self::SEEDS : array_map('intval', array_filter(array_map('trim', explode(',', $listed)), static fn (string $seed): bool => $seed !== ''));
        $cases = [];

        foreach ($seeds as $seed) {
            $cases["seed {$seed}"] = [$seed];
        }

        return $cases;
    }

    #[DataProvider('seeds')]
    public function test_random_invoicing_keeps_every_invariant_after_every_batch_of_steps(int $seed): void
    {
        $steps = max(1, (int) (getenv('ANVIL_INVOICING_STEPS') ?: self::STEPS));
        $batch = max(self::BATCH, intdiv($steps, 40));

        try {
            $this->startRandomInvoicing($seed, self::REAL_EVERY);
            $this->assertTheInvoicingInvariantsHold($this->invoicingContext('after the setup'));

            // The aging and the tax summary on a month end dated on or before the lock date cannot change (nothing
            // can be dated there), so a batch compares them only on the month ends after the lock date of the
            // batch before; the last check compares them on every month end.
            $checkedThrough = null;

            for ($step = 1; $step <= $steps; $step++) {
                $this->randomInvoicingStep();

                if ($step === $steps) {
                    $this->assertTheInvoicingInvariantsHold($this->invoicingContext("after the last step, {$step}"));
                } elseif ($step % $batch === 0) {
                    $this->assertTheInvoicingInvariantsHold($this->invoicingContext("after step {$step}"), [], $checkedThrough);
                    $checkedThrough = app(Lock::class)->closedThrough();
                }
            }
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (\Throwable $error) {
            $this->fail($this->invoicingContext($error::class.': '.$error->getMessage()."\n".$error->getTraceAsString()));
        }

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $command) {
            [$exit, $output] = $this->artisanRun($command);
            $this->assertSame(0, $exit, $this->invoicingContext("{$command}: {$output}"));
        }

        // The run did what it is for: it issued, settled, voided, and tried things that must be refused.
        $did = fn (string $prefix): int => array_sum(array_filter($this->genTally, static fn (string $outcome): bool => str_starts_with($outcome, $prefix), ARRAY_FILTER_USE_KEY));

        foreach (['issued', 'payment', 'voided', 'refused'] as $outcome) {
            $this->assertGreaterThan(0, $did($outcome), $this->invoicingContext("the run did \"{$outcome}\" at least once: ".json_encode($this->genTally)));
        }

        $this->assertGreaterThan(0, $this->genPdfs->real, $this->invoicingContext('a sample of the documents was rendered for real'));

        if (getenv('ANVIL_INVOICING_REPORT') !== false && getenv('ANVIL_INVOICING_REPORT') !== '') {
            fwrite(STDERR, sprintf(
                "\nseed %d: %d steps; %d invoices, %d credit notes, %d payments, %d refunds, %d write-offs, %d voids, %d applications, %d entries; %d stand-in renders (%.2fs), %d real (%.2fs)\n  %s\n",
                $seed, $steps, DB::table('invoices')->count(), DB::table('credit_notes')->count(), DB::table('customer_payments')->count(), DB::table('customer_refunds')->count(),
                DB::table('write_offs')->count(), DB::table('voids')->count(), DB::table('applications')->count(), DB::table('ledger_entries')->count(),
                $this->genPdfs->renders, $this->genPdfs->fakeSeconds, $this->genPdfs->real, $this->genPdfs->realSeconds, json_encode($this->genTally),
            ));
        }
    }

    public function test_the_same_seed_makes_the_same_books(): void
    {
        $this->startRandomInvoicing(5150);

        for ($step = 0; $step < 40; $step++) {
            $this->randomInvoicingStep();
        }

        $first = [$this->genTally, $this->documentRowsForComparison()];

        $this->migrateFreshOnTheSelectedEngine();
        $this->startRandomInvoicing(5150);

        for ($step = 0; $step < 40; $step++) {
            $this->randomInvoicingStep();
        }

        $this->assertSame($first, [$this->genTally, $this->documentRowsForComparison()], 'a seed replays exactly, so a failure can be run again');
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function documentRowsForComparison(): array
    {
        return [
            'entries' => DB::table('ledger_entries')->orderBy('id')->get(['number', 'entry_date', 'source_type', 'source_id', 'fingerprint'])->map(static fn (object $row): array => (array) $row)->all(),
            'invoices' => DB::table('invoices')->orderBy('id')->get(['number', 'issue_date', 'total_minor', 'pdf_sha256'])->map(static fn (object $row): array => (array) $row)->all(),
            'applications' => DB::table('applications')->orderBy('id')->get(['invoice_id', 'from_type', 'from_id', 'amount_minor', 'applied_date'])->map(static fn (object $row): array => (array) $row)->all(),
        ];
    }
}
