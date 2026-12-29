<?php

namespace Tests\Feature\Estimates;

use Anvil\Platform\Branding;
use App\Contacts\Contacts;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Estimates\EstimatesCheck;
use App\Invoicing\DocumentStore;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Invoices;
use App\Models\Estimate;
use App\Models\EstimateDraft;
use App\Models\InvoiceDraft;
use Carbon\CarbonInterface;
use Closure;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsEstimateForms;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * "The stored PDF is never made again": an estimate's PDF is made once, when it
 * is issued. After that everything there is to do with the estimate is done
 * with a renderer that fails when it is called, and with every stored file's
 * name, bytes and time of last change compared. A file changed or lost by hand
 * is named by the check and by the estimate's page, and never put right.
 */
class EstimatePdfKeptTest extends TestCase
{
    use RunsOnEngines;
    use SendsEstimateForms;
    use SetsUpLarkspurInvoicing;

    /** @var InvoicePdfs&object{sealed: bool, sheets: list<string>} */
    private InvoicePdfs $pdfs;

    private Estimate $estimate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLarkspurInvoicing();
        $this->travelTo('2027-02-03 12:00:00');
        $this->pdfs = new class(app(Branding::class)) extends InvoicePdfs
        {
            public bool $sealed = false;

            /** @var list<string> */
            public array $sheets = [];

            protected function render(string $html, string $css, CarbonInterface $at): string
            {
                if ($this->sealed) {
                    throw new \LogicException('A PDF was made when none may be.');
                }

                return $this->sheets[] = 'A stand-in for '.preg_replace('/\s+/', ' ', strip_tags($html));
            }
        };
        $this->app->instance(InvoicePdfs::class, $this->pdfs);
        $this->withoutExceptionHandling();
        $this->estimate = $this->estimate();
        $this->assertCount(1, $this->pdfs->sheets, 'issuing makes one');
        $this->setTheFilesBack();
    }

    /** Every stored file last changed a day ago, so that a file written again shows, even with the same bytes. */
    private function setTheFilesBack(): void
    {
        foreach (array_keys($this->files()) as $file) {
            touch($file, 1800000000);
        }
    }

    /** @return array<string, array{string, int, int}> each stored file: its hash, its size and when it was last changed */
    private function files(): array
    {
        clearstatcache();
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dataDirectory(), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && ! str_ends_with($file->getFilename(), '.log')) {
                $files[$file->getPathname()] = [(string) hash_file('sha256', $file->getPathname()), $file->getSize(), $file->getMTime()];
            }
        }

        ksort($files);

        return $files;
    }

    /** @param Closure(): mixed $does */
    private function makesNoPdf(string $what, Closure $does): mixed
    {
        $before = $this->files();
        $this->assertNotSame([], $before);
        $this->pdfs->sealed = true;
        $done = $does();
        $this->pdfs->sealed = false;
        $this->assertSame($before, $this->files(), "{$what}: the documents store is as it was");

        return $done;
    }

    public function test_the_pdf_is_made_when_it_is_issued_and_never_again(): void
    {
        $bytes = DocumentStore::store()->read($this->estimate->pdf_sha256);
        $read = function () use ($bytes): void {
            $this->page('sales.estimates.show', $this->estimate);

            foreach ([[], ['download' => 1], []] as $how) {
                $this->assertSame($bytes, $this->get(route('sales.estimates.pdf', ['estimate' => $this->estimate] + $how))->assertOk()->getContent());
            }
        };
        $this->makesNoPdf('opened, downloaded and printed', $read);
        $this->makesNoPdf('issued again', fn () => $this->post(route('sales.estimates.drafts.issue', EstimateDraft::query()->sole()), ['version' => '1'])->assertRedirect());
        $this->makesNoPdf('answered', function (): void {
            $this->page('sales.estimates.answer', $this->estimate);
            $this->post(route('sales.estimates.answer.store', $this->estimate), ['key' => md5('answer'), 'answer' => 'accepted', 'date' => '2027-02-03', 'note' => ''])->assertRedirect();
        });
        $this->makesNoPdf('read once answered', $read);

        $draft = $this->makesNoPdf('copied to an invoice draft', function (): InvoiceDraft {
            $this->page('sales.estimates.copy', $this->estimate);
            $this->post(route('sales.estimates.copy.store', $this->estimate), ['key' => md5('copy'), 'lines' => ['1']])->assertRedirect();

            return InvoiceDraft::query()->sole();
        });

        // The invoice has a PDF of its own; the estimate's stays the one it was.
        $before = $this->files();
        $invoice = app(Invoices::class)->issue($draft);
        $this->assertCount(2, $this->pdfs->sheets);
        $this->assertCount(1, array_diff_key($this->files(), $before));
        $this->assertSame($before, array_intersect_key($this->files(), $before));
        $this->makesNoPdf('read once invoiced', $read);
        app(DocumentVoids::class)->voidInvoice($invoice, '2027-02-03', 'Not done', md5('void'));

        // Replaced: the draft makes none, and the new estimate one, which is its own.
        $replacing = $this->makesNoPdf('a changed offer started', fn (): EstimateDraft => app(EstimateDrafts::class)->replacing($this->estimate));
        $before = $this->files();
        $new = app(Estimates::class)->issue($replacing);
        $this->assertCount(3, $this->pdfs->sheets);
        $this->assertSame($before, array_intersect_key($this->files(), $before));
        $this->assertNotSame($this->estimate->pdf_sha256, $new->pdf_sha256);
        $this->makesNoPdf('read once replaced', $read);

        // Nor when what it was made from changes: the names, the address, the terms.
        app(Contacts::class)->change($this->customerIds['westbrook'], ['name' => 'Westbrook Singers', 'address' => '1 New Street']);
        $this->makesNoPdf('read once the contact has another name', $read);
        $this->makesNoPdf('the list and the check', function (): void {
            $this->page('sales.estimates');
            $this->assertSame([], app(EstimatesCheck::class)->run());
        });
    }

    public function test_a_file_changed_by_hand_is_named_by_the_check_and_the_page_and_never_put_right(): void
    {
        $file = array_keys(array_filter($this->files(), fn (array $file): bool => $file[0] === $this->estimate->pdf_sha256))[0];

        foreach (['changed' => static fn () => file_put_contents($file, 'one word more', FILE_APPEND), 'emptied' => static fn () => file_put_contents($file, ''), 'missing' => static fn () => unlink($file)] as $what => $does) {
            $does();
            $this->pdfs->sealed = true;
            $before = $this->files();
            $faults = app(EstimatesCheck::class)->run();
            $this->assertCount(1, $faults, $what);
            $this->assertStringContainsString('EST-0001', json_encode($faults, JSON_THROW_ON_ERROR));
            $this->assertPageSays($this->page('sales.estimates.show', $this->estimate), 'The stored PDF of EST-0001 is missing or has changed.', 'Download and Print are off until the stored file is put back.');
            $this->get(route('sales.estimates.pdf', $this->estimate))->assertRedirect(route('sales.estimates.show', $this->estimate));
            $this->get(route('sales.estimates.pdf', ['estimate' => $this->estimate, 'download' => 1]))->assertRedirect(route('sales.estimates.show', $this->estimate));

            // It can still be answered and invoiced: only its file is at fault.
            $this->post(route('sales.estimates.answer.store', $this->estimate), ['key' => md5($what), 'answer' => 'accepted', 'date' => '2027-02-03', 'note' => ''])->assertRedirect();
            $this->page('sales.estimates.copy', $this->estimate);
            $this->assertSame($before, $this->files(), "{$what}: left as it is");
        }
    }
}
