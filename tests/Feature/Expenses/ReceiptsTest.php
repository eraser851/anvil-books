<?php

namespace Tests\Feature\Expenses;

use Anvil\Platform\Files\FileKind;
use Anvil\Platform\Files\FileRefusedException;
use App\Expenses\ExpenseVoids;
use App\Expenses\ReceiptFault;
use App\Expenses\ReceiptFiles;
use App\Expenses\Receipts;
use App\Expenses\ReceiptStore;
use App\Expenses\StoredReceipts;
use App\History\Action;
use App\Invoicing\DocumentStore;
use App\Models\Expense;
use App\Models\HistoryEntry;
use App\Models\Receipt;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesImages;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * Receipts (App\Expenses\Receipts): added to each kind of document, with its
 * form or later; what is stored of a picture; every refusal; the same form and
 * the same file twice; taken off; read for View and Download; and the
 * receipts' part of anvil:documents:check.
 */
class ReceiptsTest extends TestCase
{
    use MakesImages;
    use MakesReceiptFiles;
    use RecordsExpenses;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    private function attach(Expense|Transfer $document, string $name, string $bytes, string $key): Receipt
    {
        return app(Receipts::class)->attach($document, $name, $bytes, md5($key));
    }

    /** @return array<string, Expense|Transfer> */
    private function oneOfEach(): array
    {
        $this->collectTax(504, '2027-05-03', 1);

        return [
            'an expense' => $this->recordExpense($this->expenseForm(), 'expense'),
            'an expense with no vendor' => $this->recordExpense($this->expenseForm(['contact_id' => null], [['3020', 5000]]), 'draw'),
            'a refund' => $this->recordRefund($this->expenseForm(), 'refund'),
            'a tax payment' => $this->recordTaxPayment($this->taxForm(), 'tax'),
            'a transfer' => $this->recordTransfer($this->transferForm(), 'transfer'),
        ];
    }

    public function test_a_pdf_is_kept_as_it_came_with_any_document_and_nothing_posts(): void
    {
        foreach ($this->oneOfEach() as $what => $document) {
            $bytes = $this->receiptPdf($what);
            $before = $this->rowsWritten();
            $receipt = $this->attach($document, 'C:\\Scans\\Keyline May.pdf', $bytes, $what)->fresh();

            $type = $document instanceof Transfer ? 'transfer' : 'expense';
            $this->assertSame(
                [$type, $document->id, hash('sha256', $bytes), 'Keyline May.pdf', FileKind::PDF, strlen($bytes), md5($what), '2027-05-10 12:00:00', auth()->id()],
                [$receipt->document_type, $receipt->document_id, $receipt->sha256, $receipt->name, $receipt->media_type, $receipt->size_bytes, $receipt->request_key, $receipt->attached_at->format('Y-m-d H:i:s'), $receipt->attached_by],
                $what,
            );
            $this->assertSame($bytes, ReceiptStore::store()->read($receipt->sha256));

            $this->assertSame(['stored receipts', 'receipts', 'activity_history'], array_keys(array_diff_assoc($this->rowsWritten(), $before)), "{$what}: nothing else is written");
            $history = HistoryEntry::query()->where('action', Action::RECEIPT_ATTACHED)->orderByDesc('id')->firstOrFail();
            $this->assertSame([$type, $document->id, $receipt->id, 'Keyline May.pdf', $receipt->sha256], [$history->subject_type, $history->subject_id, $history->new_values['receipt_id'], $history->new_values['name'], $history->new_values['sha256']]);
        }
    }

    public function test_a_photo_is_drawn_again_upright_and_without_where_it_was_taken(): void
    {
        $photo = $this->receiptPhoto();
        $this->assertStringContainsString(self::PLACE, $photo);
        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        $receipt = $this->attach($expense, 'receipt.JPG', $photo, 'photo');
        $stored = (string) ReceiptStore::store()->read($receipt->sha256);

        $this->assertNotSame(hash('sha256', $photo), $receipt->sha256, 'the SHA-256 is of what is stored');
        $this->assertSame([FileKind::JPEG, strlen($stored), 'receipt.JPG'], [$receipt->media_type, $receipt->size_bytes, $receipt->name]);

        foreach ([self::PLACE, 'Exif', 'Anvil Test Camera'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $stored);
        }

        $this->assertSame(['width' => 32, 'height' => 64, 'type' => IMAGETYPE_JPEG], $this->sizeOf($stored), 'turned upright');

        foreach ([['a.png', $this->withPngTextChunk($this->pngImage(), 'Location', self::PLACE), FileKind::PNG], ['a.webp', $this->webpImage(), FileKind::WEBP]] as [$name, $bytes, $kind]) {
            $receipt = $this->attach($expense, $name, $bytes, $name);
            $this->assertSame($kind, $receipt->media_type);
            $this->assertStringNotContainsString(self::PLACE, (string) ReceiptStore::store()->read($receipt->sha256));
        }

        // The same photo again is the same file, though it is drawn again each time.
        $this->assertFalse($this->attach($expense, 'again.jpg', $photo, 'again')->wasRecentlyCreated);
    }

    public function test_every_refusal_of_a_file_writes_and_stores_nothing(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        $limit = ReceiptStore::store()->maxBytes;
        $jpeg = $this->jpegImage();
        $cases = [
            'text named as a PDF' => ['receipt.pdf', 'Paid, thank you', 'receipt_kind', 'receipt.pdf is named as a PDF, but its contents are plain text. A receipt is a PDF, JPEG, PNG or WebP file.'],
            'a web page' => ['receipt.html', '<!doctype html><p>Paid</p>', 'receipt_kind', 'receipt.html is a web page.'],
            'a GIF' => ['receipt.gif', $this->gifImage(), 'receipt_kind', 'receipt.gif is a GIF picture.'],
            'no known bytes named as a picture' => ['receipt.png', "\x00\x01\x02", 'receipt_kind', 'receipt.png is named as a PNG, but its contents are not.'],
            'no known bytes' => ['receipt', "\x00\x01\x02", 'receipt_kind', 'receipt is not a kind of file kept as a receipt.'],
            'an empty file' => ['receipt.pdf', '', 'receipt_kind', 'receipt.pdf is empty.'],
            'a JPEG named as a PNG' => ['receipt.png', $jpeg, 'receipt_name_disagrees', 'receipt.png is named as a PNG, but it is a JPEG. Rename it to end in .jpg, then add it again.'],
            'a PDF named as text' => ['receipt.txt', $this->receiptPdf(), 'receipt_name_disagrees', 'receipt.txt is a PDF, but its name doesn\'t say so. Rename it to end in .pdf, then add it again.'],
            'a byte over 10 MB' => ['scan.pdf', $this->receiptPdf('Scan', $limit + 1), 'receipt_too_large', 'scan.pdf is 10.1 MB. A receipt is at most 10 MB.'],
            '12 MB of nothing known' => ['scan.pdf', str_repeat("\0", 12582912), 'receipt_too_large', 'scan.pdf is 12.0 MB. A receipt is at most 10 MB.'],
            'a picture cut short' => ['receipt.jpg', substr($jpeg, 0, 12), 'receipt_picture_refused', 'receipt.jpg can\'t be read as a JPEG picture.'],
            'a picture of too many pixels' => ['receipt.png', $this->pngClaiming($this->pngImage(), 20000, 20000), 'receipt_picture_refused', 'receipt.png is 20000 by 20000 pixels'],
        ];

        foreach ($cases as $what => [$name, $bytes, $reason, $words]) {
            $refused = $this->assertRefusedFor([$reason], fn () => $this->attach($expense, $name, $bytes, $what), $what);
            $this->assertStringStartsWith($words, $refused->refusals()[0]->sentence, $what);
        }

        // To the byte, 10 MB is taken.
        $this->assertSame($limit, $this->attach($expense, 'scan.pdf', $this->receiptPdf('Scan', $limit), 'ten')->size_bytes);

        $gone = new Transfer;
        $gone->id = 999999;
        $this->assertRefusedFor(['receipt_no_document'], fn () => $this->attach($gone, 'a.pdf', $this->receiptPdf(), 'gone'));
    }

    public function test_without_gd_a_picture_is_refused_and_a_pdf_is_still_taken(): void
    {
        $this->app->instance(ReceiptFiles::class, new ReceiptFiles(static fn (string $bytes, string $kind): string => throw new FileRefusedException(FileRefusedException::NO_IMAGE_SUPPORT, ['kind' => $kind])));
        $expense = $this->recordExpense($this->expenseForm(), 'expense');

        $refused = $this->assertRefusedFor(['receipt_pictures_unavailable'], fn () => $this->attach($expense, 'a.jpg', $this->jpegImage(), 'photo'));
        $this->assertStringContainsString('Its PHP needs the gd extension. A PDF can still be added.', $refused->refusals()[0]->sentence);
        $this->assertTrue($this->attach($expense, 'a.pdf', $this->receiptPdf(), 'pdf')->wasRecentlyCreated);
    }

    public function test_a_picture_that_grows_over_the_limit_when_drawn_again_is_refused(): void
    {
        $this->app->instance(ReceiptFiles::class, new ReceiptFiles(static fn (): string => str_repeat('x', 10485761)));
        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        $refused = $this->assertRefusedFor(['receipt_too_large'], fn () => $this->attach($expense, 'a.png', $this->pngImage(), 'photo'));
        $this->assertSame('a.png is 10.1 MB once it is drawn again to be stored. A receipt is at most 10 MB.', $refused->refusals()[0]->sentence);
    }

    public function test_the_name_is_kept_without_its_folder_and_given_an_ending(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        $long = str_repeat('é', 300);

        foreach (['/tmp/a/b.pdf' => 'b.pdf', 'no ending' => 'no ending.pdf', '' => 'receipt.pdf', '.pdf' => 'receipt.pdf', "in\u{202E}voice\n.pdf" => 'invoice.pdf', "bad\xFFbytes.pdf" => 'bad?bytes.pdf', "{$long}.pdf" => str_repeat('é', 251).'.pdf'] as $given => $kept) {
            $this->assertSame($kept, $this->attach($expense, (string) $given, $this->receiptPdf("named {$given}"), "name {$given}")->fresh()?->name);
        }
    }

    public function test_the_same_form_and_the_same_file_give_one_receipt(): void
    {
        ['an expense' => $expense, 'a refund' => $refund, 'a transfer' => $transfer] = $this->oneOfEach();
        $this->assertSame($expense->id, $transfer->id, 'the kind must be looked at, not only the id');
        $pdf = $this->receiptPdf();
        $first = $this->attach($expense, 'a.pdf', $pdf, 'form');
        $before = $this->rowsWritten();

        foreach (['the same form' => ['a.pdf', $pdf, 'form'], 'the same form with another file' => ['b.pdf', $this->receiptPdf('Another'), 'form'], 'the same form with a file not taken' => ['b.pdf', 'text', 'form'], 'the same file, a new form' => ['b.pdf', $pdf, 'new']] as $what => [$name, $bytes, $key]) {
            $again = $this->attach($expense, $name, $bytes, $key);
            $this->assertSame([$first->id, 'a.pdf', false], [$again->id, $again->name, $again->wasRecentlyCreated], $what);
        }

        $this->assertSame($before, $this->rowsWritten());

        // The same file with other documents: a receipt each, one stored file.
        foreach ([$refund, $transfer] as $document) {
            $this->assertTrue($this->attach($document, 'a.pdf', $pdf, $document->label())->wasRecentlyCreated);
        }

        $this->assertSame([3, 1], [Receipt::query()->count(), count(ReceiptStore::store()->hashes())]);

        foreach ([$refund, $transfer] as $document) {
            try {
                $this->attach($document, 'a.pdf', $pdf, 'form');
                $this->fail('the key of another document\'s receipt was taken');
            } catch (InvalidArgumentException $error) {
                $this->assertSame('That request key was used for a receipt of another document.', $error->getMessage());
            }
        }
    }

    public function test_a_document_keeps_ten_at_most_and_one_taken_off_makes_room(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'expense');

        foreach (range(1, 10) as $number) {
            $last = $this->attach($expense, "{$number}.pdf", $this->receiptPdf("Page {$number}"), "file {$number}");
        }

        $refused = $this->assertRefusedFor(['receipt_limit'], fn () => $this->attach($expense, '11.pdf', $this->receiptPdf('Page 11'), 'file 11'));
        $this->assertSame("Expense {$expense->id} has 10 receipts, the most a document keeps. Remove one first.", $refused->refusals()[0]->sentence);
        $this->assertRefusedFor(['receipt_kind', 'receipt_limit'], fn () => $this->attach($expense, '11.pdf', 'text', 'file 11'));
        $this->assertFalse($this->attach($expense, 'again.pdf', $this->receiptPdf('Page 3'), 'again')->wasRecentlyCreated, 'one it has already is no eleventh');

        app(Receipts::class)->remove($last, null, md5('remove'));
        $this->assertTrue($this->attach($expense, '11.pdf', $this->receiptPdf('Page 11'), 'file 11')->wasRecentlyCreated);
        $this->assertCount(10, Receipts::of($expense));
    }

    public function test_taking_one_off_writes_a_row_and_keeps_the_receipt_and_its_file(): void
    {
        foreach ($this->oneOfEach() as $what => $document) {
            $pdf = $this->receiptPdf($what);
            $receipt = $this->attach($document, 'a.pdf', $pdf, $what);
            $before = $this->rowsWritten();
            $removal = app(Receipts::class)->remove($receipt, ' Another purchase ', md5("remove {$what}"));

            $this->assertSame([$receipt->id, 'Another purchase', '2027-05-10 12:00:00', auth()->id()], [$removal->receipt_id, $removal->reason, $removal->fresh()?->removed_at->format('Y-m-d H:i:s'), $removal->removed_by]);
            $this->assertSame(['receipt_removals', 'activity_history'], array_keys(array_diff_assoc($this->rowsWritten(), $before)), $what);
            $history = HistoryEntry::query()->where('action', Action::RECEIPT_REMOVED)->orderByDesc('id')->firstOrFail();
            $this->assertSame([$document instanceof Transfer ? 'transfer' : 'expense', $document->id, $receipt->id, 'Another purchase'], [$history->subject_type, $history->subject_id, $history->new_values['receipt_id'], $history->new_values['reason']]);
            $this->assertCount(0, Receipts::of($document));
            $this->assertSame($pdf, app(StoredReceipts::class)->read($receipt)->bytes, 'its file can still be read');

            // Added again, it is a new receipt; the form that added the first still answers with the first.
            $this->assertFalse($this->attach($document, 'a.pdf', $pdf, $what)->wasRecentlyCreated);
            $this->assertNotSame($receipt->id, $this->attach($document, 'a.pdf', $pdf, "{$what} again")->id);
        }
    }

    public function test_a_receipt_is_taken_off_once(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        [$receipt, $other] = [$this->attach($expense, 'a.pdf', $this->receiptPdf(), 'a'), $this->attach($expense, 'b.pdf', $this->receiptPdf('Another'), 'b')];
        $remove = fn (Receipt $receipt, ?string $reason, string $key) => app(Receipts::class)->remove($receipt, $reason, md5($key));

        $this->assertRefusedFor(['too_long'], fn () => $remove($receipt, str_repeat('x', 201), 'form'));
        $first = $remove($receipt, str_repeat('x', 200), 'form');
        $before = $this->rowsWritten();

        foreach ([['another reason', 'form'], [str_repeat('x', 200), 'new form']] as [$reason, $key]) {
            $again = $remove($receipt, $reason, $key);
            $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        }

        $refused = $this->assertRefusedFor(['receipt_already_removed'], fn () => $remove($receipt, null, 'other'));
        $this->assertSame('a.pdf was removed already.', $refused->refusals()[0]->sentence);
        $this->assertSame($before, $this->rowsWritten());

        $this->expectException(InvalidArgumentException::class);
        $remove($other, null, 'form');
    }

    public function test_a_void_document_still_takes_and_loses_receipts(): void
    {
        foreach ($this->oneOfEach() as $what => $document) {
            $receipt = $this->attach($document, 'a.pdf', $this->receiptPdf($what), $what);
            $this->voidOf($document);
            $this->assertCount(1, Receipts::of($document), 'a void takes none off');
            $this->assertTrue($this->attach($document, 'b.pdf', $this->receiptPdf("{$what} why"), "{$what} why")->wasRecentlyCreated);
            $this->assertTrue(app(Receipts::class)->remove($receipt, null, md5("remove {$what}"))->wasRecentlyCreated);
        }
    }

    public function test_files_given_with_the_form_are_kept_with_the_document(): void
    {
        $this->collectTax(504, '2027-05-03', 1);
        $files = [['name' => 'a.pdf', 'bytes' => $this->receiptPdf()], ['name' => 'b.jpg', 'bytes' => $this->receiptPhoto()], ['name' => 'the same.pdf', 'bytes' => $this->receiptPdf()]];
        $record = [
            'an expense' => [$this->expenseForm(['receipts' => $files]), $this->recordExpense(...)],
            'a refund' => [$this->expenseForm(['receipts' => $files]), $this->recordRefund(...)],
            'a tax payment' => [$this->taxForm(['receipts' => $files]), $this->recordTaxPayment(...)],
            'a transfer' => [$this->transferForm(['receipts' => $files]), $this->recordTransfer(...)],
        ];

        foreach ($record as $what => [$form, $write]) {
            $document = $write($form, $what);
            $receipts = Receipts::of($document);
            $this->assertSame(['a.pdf', 'b.jpg'], $receipts->pluck('name')->all(), "{$what}: the same file once");
            $this->assertSame(1, HistoryEntry::query()->whereIn('subject_type', ['expense', 'transfer'])->where('subject_type', $document::DOCUMENT_TYPE)->where('subject_id', $document->id)->distinct()->count('batch'), 'one batch for the document and its receipts');

            // Sent again, it is the same document and nothing more.
            $before = $this->rowsWritten();
            $this->assertFalse($write($form, $what)->wasRecentlyCreated);
            $this->assertFalse($write(['receipts' => [['name' => 'c.pdf', 'bytes' => 'text']]] + $form, $what)->wasRecentlyCreated);
            $this->assertSame($before, $this->rowsWritten(), $what);
        }
    }

    public function test_one_file_refused_refuses_the_whole_form_with_its_other_reasons(): void
    {
        $good = ['name' => 'a.pdf', 'bytes' => $this->receiptPdf()];
        $bad = [$good, ['name' => 'b.pdf', 'bytes' => 'text'], ['name' => 'c.png', 'bytes' => $this->jpegImage()]];
        $eleven = array_map(fn (int $number): array => ['name' => "{$number}.pdf", 'bytes' => $this->receiptPdf("Page {$number}")], range(1, 11));

        foreach ([[$this->expenseForm(...), $this->recordExpense(...)], [$this->expenseForm(...), $this->recordRefund(...)], [$this->taxForm(...), $this->recordTaxPayment(...)], [$this->transferForm(...), $this->recordTransfer(...)]] as $index => [$form, $write]) {
            $reference = str_repeat('x', 101);
            $tax = $index === 2 ? ['tax_payment_over_payable'] : [];
            $wrong = $form(['receipts' => $bad, 'reference' => $reference]);
            $this->assertRefusedFor(['too_long', ...$tax, 'receipt_kind', 'receipt_name_disagrees'], fn () => $write($wrong, "form {$index}"));
            $many = $form(['receipts' => $eleven]);
            $refused = $this->assertRefusedFor([...$tax, 'receipt_limit'], fn () => $write($many, "form {$index}"));
            $this->assertStringContainsString('11 files were given. A document keeps at most 10 receipts.', $refused->getMessage());
        }

        // Put right and sent again with the same key, it is recorded.
        $this->assertTrue($this->recordExpense($this->expenseForm(['receipts' => [$good]]), 'form 0')->wasRecentlyCreated);
    }

    public function test_a_document_that_fails_to_record_keeps_no_receipt(): void
    {
        $before = $this->rowsWritten();
        $form = $this->expenseForm(['receipts' => [['name' => 'a.pdf', 'bytes' => $this->receiptPdf()]]]);

        try {
            DB::transaction(function () use ($form): void {
                $this->recordExpense($form, 'form');

                throw new RuntimeException('Stopped half way.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(['stored receipts'], array_keys(array_diff_assoc($this->rowsWritten(), $before)), 'the file may stay behind');
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('NOTE (unused_file): receipts/'.hash('sha256', $this->receiptPdf()).': no receipt uses this file.', $output);
        $this->assertTrue($this->recordExpense($form, 'form')->wasRecentlyCreated);
        $this->assertStringNotContainsString('NOTE', $this->artisanRun('anvil:documents:check')[1]);
    }

    public function test_a_copy_starts_with_none_of_the_voided_expenses_receipts(): void
    {
        $wrong = $this->recordExpense($this->expenseForm(['receipts' => [['name' => 'a.pdf', 'bytes' => $this->receiptPdf()]]]), 'wrong');
        $form = app(ExpenseVoids::class)->voidAndCopy($wrong, null, 'The wrong account', md5('void'))->form;
        $this->assertArrayNotHasKey('receipts', $form);
        $this->assertCount(0, Receipts::of($this->recordExpense($form, 'copy')));
        $this->assertCount(1, Receipts::of($wrong));
    }

    public function test_view_and_download_get_the_checked_bytes_the_stored_type_and_a_safe_name(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        $names = [
            'May parts.pdf' => ['May parts.pdf', 'attachment; filename="May parts.pdf"'],
            'Reçu "mai" 100%.pdf' => ['Reçu -mai- 100-.pdf', 'attachment; filename="Recu -mai- 100-.pdf"; filename*=utf-8\'\'Re%C3%A7u%20-mai-%20100-.pdf'],
            'a; filename=b.exe.pdf' => ['a; filename=b.exe.pdf', 'attachment; filename="a; filename=b.exe.pdf"'],
        ];

        foreach ($names as $given => [$safe, $header]) {
            $bytes = $this->receiptPdf($given);
            $read = app(StoredReceipts::class)->read($this->attach($expense, $given, $bytes, $given));
            $this->assertSame([$bytes, FileKind::PDF, $safe], [$read->bytes, $read->mediaType, $read->fileName]);
            $this->assertSame($header, $read->disposition(true));
            $this->assertStringStartsWith('inline; filename=', $read->disposition(false));
        }
    }

    public function test_a_missing_or_changed_file_is_named_by_the_reader_and_the_check_and_never_replaced(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame([0, 1], [$exit, substr_count(trim($output), "\n") + 1], 'with no receipts, the one line it always was');

        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        $transfer = $this->recordTransfer($this->transferForm(), 'transfer');
        $changed = $this->attach($expense, 'a.pdf', $this->receiptPdf('a'), 'a');
        $missing = $this->attach($transfer, 'b.pdf', $this->receiptPdf('b'), 'b');
        app(Receipts::class)->remove($missing, null, md5('remove'));

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringEndsWith("\nPASS: 2 receipts checked; every stored file is there and matches its SHA-256.", trim($output));

        $store = ReceiptStore::store();
        file_put_contents($store->path($changed->sha256), 'changed');
        unlink($store->path($missing->sha256));

        foreach ([[$changed, ReceiptFault::CHANGED, 'The stored file of the receipt a.pdf has changed since it was added.'], [$missing, ReceiptFault::MISSING, 'The stored file of the receipt b.pdf is missing.']] as [$receipt, $code, $words]) {
            try {
                app(StoredReceipts::class)->read($receipt);
                $this->fail('a file that is not whole was given out');
            } catch (ReceiptFault $fault) {
                $this->assertSame($code, $fault->fault);
                $this->assertStringStartsWith($words, $fault->getMessage());
                $this->assertStringContainsString('anvil:documents:check', $fault->getMessage());
            }
        }

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit);
        $this->assertSame([
            'PASS: 0 invoices and 0 credit notes checked; every stored PDF is there and matches its SHA-256, and every invoice\'s and credit note\'s totals match its lines.',
            "FAULT (receipt_changed): Receipt {$changed->id}, a.pdf, of Expense {$expense->id}: its stored file no longer matches the SHA-256 the receipt keeps.",
            "FAULT (receipt_missing): Receipt {$missing->id}, b.pdf, of Transfer {$transfer->id}: its stored file is missing from the receipts store.",
            'FAIL: 2 faults in 2 receipts.',
        ], preg_split('/\R/', trim($output)));
        $this->assertSame('changed', file_get_contents($store->path($changed->sha256)), 'nothing was put right');
        $this->assertFalse($store->has($missing->sha256));
    }

    public function test_the_check_lists_the_stored_files_nothing_uses_in_either_store_and_deletes_none(): void
    {
        $hashes = ['documents' => DocumentStore::store()->put('no invoice names this'), 'receipts' => ReceiptStore::store()->put('no receipt names this')];
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, 'an unused file is not a fault');
        $this->assertStringContainsString("\nNOTE (unused_file): documents/{$hashes['documents']}: no invoice, credit note or estimate uses this file. It is not a fault, and it is left where it is.", str_replace("\r", '', $output));
        $this->assertStringContainsString("\nNOTE (unused_file): receipts/{$hashes['receipts']}: no receipt uses this file.", str_replace("\r", '', $output));
        $this->assertTrue(DocumentStore::store()->has($hashes['documents']) && ReceiptStore::store()->has($hashes['receipts']));
    }
}
