<?php

namespace Tests\Feature\Expenses;

use Anvil\Platform\Files\FileKind;
use Anvil\Platform\Http\Middleware\SecureResponseHeaders;
use App\Expenses\Expenses;
use App\Expenses\Receipts;
use App\Expenses\ReceiptStore;
use App\Http\Books\Figures;
use App\Models\Expense;
use App\Models\Receipt;
use App\Models\Transfer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * Receipts on the pages (the expenses plan's section H; mockups/books-0.8,
 * BM159 to BM163): chosen on an expense's last step, added on a document's
 * page, opened, saved, taken off, and kept by a copy. What a file is comes from
 * its bytes, never from what the upload says; and a file opens only for the
 * document its address names, while it is kept with it.
 */
class ReceiptPagesTest extends TestCase
{
    use MakesReceiptFiles;
    use ReadsBookPages;
    use RecordsExpenses;
    use RunsOnEngines;
    use SendsExpenseForms;

    private function pdf(string $words): UploadedFile
    {
        return self::upload(['name' => "{$words}.pdf", 'bytes' => $this->receiptPdf($words)]);
    }

    /** @return array<string, mixed> $50.00 of parts on the card */
    private function parts(string $key = 'parts'): array
    {
        return $this->typedExpense(['date' => '2027-05-10', 'vendor' => 'Keyline Parts Supply', 'paid_from' => '2010', 'method' => 'card', 'reference' => null, 'memo' => 'Parts', 'amount' => 5000, 'lines' => [['account' => '5010', 'amount' => 5000, 'memo' => 'Felts']]], $key);
    }

    private function add(Expense|Transfer $document, UploadedFile $file, string $key): TestResponse
    {
        return $this->post(route($document instanceof Transfer ? 'expenses.transfers.receipts.store' : 'expenses.receipts.store', $document->id), ['key' => md5($key), 'file' => $file]);
    }

    public function test_receipts_are_chosen_on_the_last_step_and_recorded_with_the_expense_once(): void
    {
        $this->startExpenseBooks();
        $this->assertPageSays((string) $this->get(route('expenses.create'))->getContent(), 'Its receipts are chosen there, on the last step.');
        $question = (string) $this->askToRecord($this->parts())->assertOk()->getContent();
        $this->assertStrictMarkup($question, 'the question');
        $this->assertPageSays($question, 'Receipts to keep with it', 'Optional: PDF, JPEG, PNG or WebP files, up to 10 receipts and 10 MB in all; more can be added on its page.');
        $this->assertStringContainsString('enctype="multipart/form-data"', $question);

        foreach ([1, 2] as $time) {
            $this->recordThroughThePages($this->parts(), receipts: [$this->pdf('invoice'), self::upload(['name' => 'photo.jpg', 'bytes' => $this->receiptPhoto()])])->assertRedirect(route('expenses.show', 1));
            $this->assertSame([1, 2], [Expense::query()->count(), Receipt::query()->count()], "sent {$time} times");
        }

        $photo = Receipt::query()->where('name', 'photo.jpg')->sole();
        $html = (string) $this->get(route('expenses.show', 1))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'an expense with receipts');
        $this->assertPageSays($html, 'invoice.pdf', 'PDF, '.Figures::fileSize(strlen($this->receiptPdf('invoice'))).', added May 10, 2027 by Owner', 'JPEG, drawn again when added, '.Figures::fileSize($photo->size_bytes),
            'Each file is kept as it was added, named by its fingerprint', 'Receipts are not encrypted by Anvil Books: the data folder\'s protection is the host\'s.');
        // A refund's question and a transfer's take no file.
        $this->assertStringNotContainsString('type="file"', (string) $this->askToRecord($this->typedTransfer(['date' => '2027-05-10', 'from' => '1010', 'to' => '2010', 'amount' => 100, 'reference' => null, 'memo' => null], 'none'), 'expenses.transfers.store')->assertOk()->getContent());
    }

    public function test_one_refused_file_refuses_the_whole_expense_and_everything_typed_is_kept(): void
    {
        $this->startExpenseBooks();
        $form = $this->parts();
        $hidden = $this->formFields((string) $this->askToRecord($form)->getContent());
        $before = $this->rowsWritten();
        $big = self::upload(['name' => 'scan.pdf', 'bytes' => $this->receiptPdf('scan', 12 * 1024 * 1024)]);
        $refused = [
            'a text file' => [[$this->pdf('good'), self::upload(['name' => 'receipt.pdf', 'bytes' => 'Paid, thank you.'])], ['receipt.pdf is named as a PDF, but its contents are plain text. A receipt is a PDF, JPEG, PNG or WebP file.'], 'Not a PDF, JPEG, PNG or WebP file by its contents.'],
            'a big one' => [[$big], ['scan.pdf is 12.0 MB. A receipt is at most 10 MB.'], 'Over 10 MB.'],
            'too many' => [array_map(fn (int $n): UploadedFile => $this->pdf("page {$n}"), range(1, 11)), null, 'More than 10 receipts.'],
            'one that did not arrive' => [[new UploadedFile(__FILE__, 'cut.pdf', null, UPLOAD_ERR_PARTIAL, true)], ['cut.pdf did not arrive whole. Choose it again.'], 'cut.pdf did not arrive whole. Choose it again.'],
            'one over PHP\'s limit' => [[new UploadedFile(__FILE__, 'huge.pdf', null, UPLOAD_ERR_INI_SIZE, true)], null, 'huge.pdf is larger than this server takes'],
        ];

        foreach ($refused as $what => [$files, $summary, $field]) {
            $html = (string) $this->post(route('expenses.store'), $hidden + ['step' => 'confirm', 'receipts' => $files])->assertStatus(422)->getContent();
            $this->assertStrictMarkup($html, $what);
            $this->assertPageSays($html, 'The expense wasn\'t recorded.', 'Record this expense?', $field, 'Choose the files again: a browser can\'t keep them after a refusal. Everything else is as you typed it.', ...($summary ?? []));
            $this->assertStringContainsString('href="#x-files"', $html, $what);
            $this->assertEquals($hidden, $this->formFields($html), "{$what}: everything typed is kept");
            $this->assertSame($before, $this->rowsWritten(), "{$what}: nothing is recorded and no file is kept");
        }

        // With the wrong file left out, the same question records it.
        $this->post(route('expenses.store'), $this->formFields($html) + ['step' => 'confirm', 'receipts' => [$this->pdf('good')]])->assertRedirect(route('expenses.show', 1));
        $this->assertSame(['good.pdf'], Receipt::query()->pluck('name')->all());
        // Something else wrong by then goes back to the form, not to the question.
        $this->assertPageSays((string) $this->post(route('expenses.store'), ['key' => md5('later'), 'date' => '2026-12-31', 'step' => 'confirm', 'receipts' => [$this->pdf('good')]] + $hidden)->assertStatus(422)->getContent(), 'Where it goes', 'The books are closed through December 31, 2026');
    }

    public function test_a_receipt_is_added_on_a_documents_page_and_refused_there(): void
    {
        $this->startExpenseBooks();
        $expense = $this->recordExpense($this->expenseForm(), 'an expense');
        $this->assertPageSays((string) $this->get(route('expenses.show', $expense))->getContent(), 'Receipts', 'No receipt yet.', 'Add a receipt', 'A PDF, JPEG, PNG or WebP file, up to 10 MB; up to 10 receipts a document.');
        $says = function (TestResponse $sent, string ...$words) use ($expense): void {
            $this->assertPageSays((string) $this->get((string) $sent->assertRedirect(route('expenses.show', $expense))->headers->get('Location'))->getContent(), ...$words);
        };

        // BM159, the same form twice, the same file again, and BM162, a picture.
        $says($this->add($expense, $this->pdf('may'), 'may'), 'Receipt added: may.pdf. It is kept with Expense 1. Adding the same file again returns this one.');
        $says($this->add($expense, $this->pdf('may'), 'may'), 'This file is kept already: may.pdf. Nothing new was added.');
        $says($this->add($expense, $this->pdf('may'), 'a new form'), 'This file is kept already: may.pdf.');
        $says($this->add($expense, self::upload(['name' => 'photo.jpg', 'bytes' => $this->receiptPhoto()]), 'photo'), 'Receipt added: photo.jpg. The picture was drawn again before it was kept: the place it was taken and the camera\'s details are not in the copy kept. What it shows is unchanged.');
        $this->assertSame(2, Receipt::query()->count());

        // BM160 and BM161: the same page again, the reason on the field.
        $before = $this->rowsWritten();

        foreach ([
            [self::upload(['name' => 'receipt.pdf', 'bytes' => 'Paid, thank you.']), 'receipt.pdf is named as a PDF, but its contents are plain text.', 'Not a PDF, JPEG, PNG or WebP file by its contents.'],
            [self::upload(['name' => 'scan.pdf', 'bytes' => $this->receiptPdf('scan', 12 * 1024 * 1024)]), 'scan.pdf is 12.0 MB. A receipt is at most 10 MB.', 'Over 10 MB.'],
            [self::upload(['name' => 'photo.png', 'bytes' => $this->receiptPhoto()]), 'photo.png', 'Its name says it is another kind of file.'],
            [null, 'Choose a file to add.', 'Choose a file to add.'],
        ] as $n => [$file, $summary, $field]) {
            $html = (string) $this->post(route('expenses.receipts.store', $expense), ['key' => md5("refused {$n}")] + ($file === null ? [] : ['file' => $file]))->assertStatus(422)->getContent();
            $this->assertStrictMarkup($html, $field);
            $this->assertPageSays($html, 'The receipt wasn\'t added.', $summary, $field, 'Expense 1');
            $this->assertStringContainsString('href="#rc-file"', $html);
            $this->assertStringContainsString('aria-invalid="true"', $html);
        }

        $this->assertSame($before, $this->rowsWritten());

        foreach (range(3, 10) as $n) {
            $this->add($expense, $this->pdf("page {$n}"), "page {$n}")->assertRedirect();
        }

        $this->assertPageSays((string) $this->add($expense, $this->pdf('eleventh'), 'eleventh')->assertStatus(422)->getContent(), 'Expense 1 has 10 receipts, the most a document keeps. Remove one first.', 'More than 10 receipts.');
    }

    public function test_a_file_is_sent_as_what_it_was_stored_as_with_its_headers(): void
    {
        $this->startExpenseBooks();
        $expense = $this->recordExpense($this->expenseForm(), 'an expense');
        $path = tempnam(sys_get_temp_dir(), 'receipt');
        file_put_contents($path, $this->receiptPdf('claims to be a page'));
        // The browser's own word for the file is not believed, or kept.
        $this->add($expense, new UploadedFile($path, 'claims.pdf', 'text/html', null, true), 'claims')->assertRedirect();
        unlink($path);
        $this->add($expense, self::upload(['name' => 'photo.jpg', 'bytes' => $this->receiptPhoto()]), 'photo')->assertRedirect();

        foreach (Receipt::query()->orderBy('id')->get() as $index => $receipt) {
            $url = route('expenses.receipt', [$expense->id, $receipt->id]);
            $sent = $this->get($url)->assertOk();
            $this->assertSame([FileKind::PDF, FileKind::JPEG][$index], $sent->headers->get('Content-Type'));
            $this->assertSame('inline; filename='.$receipt->name, $sent->headers->get('Content-Disposition'));
            $this->assertSame('nosniff', $sent->headers->get('X-Content-Type-Options'));
            $this->assertSame('DENY', $sent->headers->get('X-Frame-Options'));
            $this->assertStringContainsString("default-src 'self'", (string) $sent->headers->get('Content-Security-Policy'));
            $this->assertStringContainsString("frame-ancestors 'none'", (string) $sent->headers->get('Content-Security-Policy'));
            $this->assertStringContainsString('no-store', (string) $sent->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $sent->headers->get('Cache-Control'));
            $this->assertSame($receipt->sha256, hash('sha256', (string) $sent->getContent()));
            $this->assertStringNotContainsString(self::PLACE, (string) $sent->getContent(), 'the place a photo was taken is not in what is kept');
            $this->assertSame('attachment; filename='.$receipt->name, $this->get("{$url}?download=1")->assertOk()->headers->get('Content-Disposition'));
        }

        // The file's own response says nosniff too, whatever the platform puts on every page.
        $this->assertSame('nosniff', $this->withoutMiddleware(SecureResponseHeaders::class)->get($url)->assertOk()->headers->get('X-Content-Type-Options'));
    }

    public function test_a_receipt_opens_only_for_its_own_document_and_only_while_it_is_kept(): void
    {
        $this->startExpenseBooks();
        [$one, $two] = [$this->recordExpense($this->expenseForm(), 'one'), $this->recordExpense($this->expenseForm(['amount_minor' => 100]), 'two')];
        $transfer = $this->recordTransfer($this->transferForm(), 'a transfer');
        $this->assertSame($one->id, $transfer->id, 'an expense and a transfer of one number');

        foreach ([[$one, 'of one'], [$two, 'of two'], [$transfer, 'of the transfer']] as [$document, $words]) {
            $this->add($document, $this->pdf($words), $words)->assertRedirect();
        }

        $opens = [];

        foreach (['expenses.receipt', 'expenses.transfers.receipt', 'expenses.receipt.remove', 'expenses.transfers.receipt.remove'] as $name) {
            foreach ([1, 2] as $document) {
                foreach ([1, 2, 3] as $receipt) {
                    if ($this->get(route($name, [$document, $receipt]))->getStatusCode() === 200) {
                        $opens[$name][] = [$document, $receipt];
                    }
                }
            }
        }

        $this->assertSame([
            'expenses.receipt' => [[1, 1], [2, 2]], 'expenses.transfers.receipt' => [[1, 3]],
            'expenses.receipt.remove' => [[1, 1], [2, 2]], 'expenses.transfers.receipt.remove' => [[1, 3]],
        ], $opens);

        // Nor is one taken off through another document's address.
        $this->post(route('expenses.receipt.remove.store', [2, 1]), ['key' => md5('wrong'), 'step' => 'confirm'])->assertNotFound();
        $this->post(route('expenses.transfers.receipt.remove.store', [1, 1]), ['key' => md5('wrong'), 'step' => 'confirm'])->assertNotFound();
        $this->assertSame(0, DB::table('receipt_removals')->count());
    }

    public function test_a_receipt_is_taken_off_with_its_reason_after_one_question_and_no_longer_opens(): void
    {
        $this->startExpenseBooks();
        $expense = $this->recordExpense($this->expenseForm(), 'an expense');
        $this->add($expense, $this->pdf('wrong file'), 'wrong')->assertRedirect();
        $url = route('expenses.receipt.remove', [1, 1]);
        $question = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($question, 'the question');
        $this->assertPageSays($question, 'Remove wrong file.pdf?', 'Expense 1 itself does not change.', 'Nothing is erased: its file stays in the data folder and in every backup.');
        $form = ['reason' => 'Another <b>vendor</b>\'s'] + $this->formFields($question);
        $before = $this->rowsWritten();
        $long = (string) $this->post(route('expenses.receipt.remove.store', [1, 1]), ['reason' => str_repeat('r', 201), 'step' => 'confirm'] + $form)->assertStatus(422)->getContent();
        $this->assertPageSays($long, 'The receipt wasn\'t removed.', 'The reason is at most 200 characters.');
        $this->assertSame(str_repeat('r', 201), $this->formFields($long)['reason']);
        $this->assertSame($before, $this->rowsWritten());

        $sent = $this->post(route('expenses.receipt.remove.store', [1, 1]), $form + ['step' => 'confirm'])->assertRedirect(route('expenses.show', 1));
        $html = (string) $this->get((string) $sent->headers->get('Location'))->getContent();
        $this->assertStrictMarkup($html, 'a receipt taken off');
        $this->assertPageSays($html, 'Receipt removed: wrong file.pdf.', 'No receipt yet.', 'Taken off', 'wrong file.pdf was taken off on May 10, 2027 by Owner: Another <b>vendor</b>\'s');
        $this->assertStringContainsString(e('Another <b>vendor</b>\'s'), $html, 'a reason is text');
        $this->assertStringNotContainsString('/receipts/1', $html, 'nothing opens it');
        $this->get(route('expenses.receipt', [1, 1]))->assertNotFound();
        $this->get(route('expenses.receipt', [1, 1]).'?download=1')->assertNotFound();
        $this->assertCount(1, ReceiptStore::store()->hashes(), 'its file stays');

        // Asked again: by its own form, by another, and by its address.
        $this->get($url)->assertRedirect();

        foreach ([$form, ['key' => md5('another'), 'reason' => 'No']] as $again) {
            $sent = $this->post(route('expenses.receipt.remove.store', [1, 1]), $again + ['step' => 'confirm'])->assertRedirect(route('expenses.show', 1));
            $this->assertPageSays((string) $this->get((string) $sent->headers->get('Location'))->getContent(), 'wrong file.pdf was removed already.');
        }

        $this->assertSame(1, DB::table('receipt_removals')->count());
    }

    public function test_a_missing_or_changed_file_is_said_on_the_page_and_never_sent(): void
    {
        $this->startExpenseBooks();
        $expense = $this->recordExpense($this->expenseForm(), 'an expense');
        $this->add($expense, $this->pdf('may'), 'may')->assertRedirect();
        $this->add($expense, $this->pdf('june'), 'june')->assertRedirect();
        $file = ReceiptStore::store()->path(Receipt::query()->findOrFail(1)->sha256);
        @chmod($file, 0666);

        foreach (['changed' => static fn () => file_put_contents($file, 'something else'), 'missing' => static fn () => unlink($file)] as $what => $break) {
            $break();
            $this->get(route('expenses.receipt', [1, 1]))->assertRedirect(route('expenses.show', 1).'#receipts');
            $html = (string) $this->get(route('expenses.show', 1))->assertOk()->getContent();
            $this->assertStrictMarkup($html, $what);
            $this->assertPageSays($html, 'The stored file of may.pdf is missing or has changed.', 'put the file back from a backup, then check every stored file with php artisan anvil:documents:check.', 'missing or changed', 'View and Download are off');
            $this->assertStringNotContainsString('"'.route('expenses.receipt', [1, 1]).'"', $html);
            $this->assertStringContainsString('"'.route('expenses.receipt', [1, 2]), $html, 'the other still opens');
        }
    }

    public function test_a_copy_offers_the_voided_expenses_receipts_ticked_and_keeps_those_left_ticked(): void
    {
        $this->startExpenseBooks();
        $this->recordThroughThePages($this->parts(), receipts: [$this->pdf('invoice'), self::upload(['name' => 'photo.jpg', 'bytes' => $this->receiptPhoto()]), $this->pdf('wrong')])->assertRedirect();
        $this->post(route('expenses.receipt.remove.store', [1, 3]), ['key' => md5('off'), 'step' => 'confirm'])->assertRedirect();
        $this->voidOf(Expense::query()->findOrFail(1));
        $html = (string) $this->get(route('expenses.create', ['copy' => 1]))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'the copy');
        $this->assertPageSays($html, 'Receipts of Expense 1 to keep with the copy too', 'invoice.pdf', 'photo.jpg', 'Expense 1 keeps its own receipts either way.');
        $this->assertStringNotContainsString('wrong.pdf', $html, 'one taken off is not offered');
        $form = $this->formFields($html);
        $this->assertSame(['1', '2'], $form['keep'], 'ticked');

        // One unticked stays unticked, through the totals and the question; a file refused there loses nothing.
        unset($form['keep'][0]);
        $form = $this->formFields((string) $this->post(route('expenses.store'), $form + ['action' => 'totals'])->assertOk()->getContent());
        $this->assertSame(['2'], $form['keep']);
        $question = (string) $this->askToRecord($form)->assertOk()->getContent();
        $this->assertPageSays($question, 'It keeps this receipt of Expense 1 too: photo.jpg. The voided expense keeps its own.');
        $refused = (string) $this->post(route('expenses.store'), $this->formFields($question) + ['step' => 'confirm', 'receipts' => [self::upload(['name' => 'a.pdf', 'bytes' => 'text'])]])->assertStatus(422)->getContent();
        $this->post(route('expenses.store'), $this->formFields($refused) + ['step' => 'confirm', 'receipts' => [$this->pdf('new')]])->assertRedirect(route('expenses.show', 2));
        $photo = Receipt::query()->findOrFail(2);
        $this->assertSame([['photo.jpg', $photo->sha256], ['new.pdf', hash('sha256', $this->receiptPdf('new'))]], Receipt::query()->where('document_id', 2)->orderBy('id')->get()->map(static fn (Receipt $receipt): array => [$receipt->name, $receipt->sha256])->all(), 'the photo is kept as stored, not drawn again');
        $this->assertSame(['invoice.pdf', 'photo.jpg'], Receipts::of(Expense::query()->findOrFail(1))->pluck('name')->all());
    }

    public function test_a_copy_keeps_only_a_standing_receipt_of_the_expense_it_corrects(): void
    {
        $this->startExpenseBooks();
        [$voided, $other] = [$this->recordExpense($this->expenseForm(), 'voided'), $this->recordExpense($this->expenseForm(['amount_minor' => 100]), 'other')];

        foreach (['kept', 'off', 'broken'] as $words) {
            $this->add($voided, $this->pdf($words), $words)->assertRedirect();
        }

        $this->add($other, $this->pdf('other'), 'other')->assertRedirect();
        $this->post(route('expenses.receipt.remove.store', [1, 2]), ['key' => md5('off'), 'step' => 'confirm'])->assertRedirect();
        $this->voidOf($voided);
        $file = ReceiptStore::store()->path(Receipt::query()->findOrFail(3)->sha256);
        @chmod($file, 0666);
        file_put_contents($file, 'something else');
        $copy = fn (array $keep, array $files = [], ?int $of = 1): array => $this->expenseForm(['copied_from_expense_id' => $of, 'keep_receipts' => $keep, 'receipts' => $files]);

        foreach ([2 => 'A receipt chosen for the copy is not kept with Expense 1 any more.', 4 => 'A receipt chosen for the copy is not kept with Expense 1 any more.', 99 => 'A receipt chosen for the copy is not kept with Expense 1 any more.', 3 => 'The stored file of broken.pdf is missing or has changed, so the copy can\'t keep it.'] as $id => $sentence) {
            $refused = $this->assertRefusedFor(['receipt_not_available'], fn () => $this->recordExpense($copy([$id]), "copy {$id}"), "receipt {$id}");
            $this->assertStringStartsWith($sentence, $refused->refusals()[0]->sentence);
            $this->assertSame([$refused->refusals()[0]->sentence], array_map(static fn ($refusal): string => $refusal->sentence, app(Expenses::class)->preview($copy([$id]))['refusals']), 'the question is not asked');
        }

        $this->assertRefusedFor(['receipt_not_available'], fn () => $this->recordExpense($copy([1], of: null), 'no copy'), 'an expense that copies nothing');
        $ten = array_map(fn (int $n): array => ['name' => "p{$n}.pdf", 'bytes' => $this->receiptPdf("p{$n}")], range(1, 10));
        $this->assertRefusedFor(['receipt_limit'], fn () => $this->recordExpense($copy([1], $ten), 'eleven'), 'ten files and one kept');
        // The same file given again is one receipt.
        $made = $this->recordExpense($copy([1, 1], [['name' => 'again.pdf', 'bytes' => $this->receiptPdf('kept')]]), 'one file');
        $this->assertSame(['kept.pdf'], Receipt::query()->where('document_id', $made->id)->where('document_type', 'expense')->pluck('name')->all());
        // On the page: the refusal is said, and the rest is kept.
        $form = $this->parts('page') + ['copied_from' => '1', 'keep' => ['3']];
        $this->assertPageSays((string) $this->askToRecord($form)->assertStatus(422)->getContent(), 'The expense wasn\'t recorded.', 'The stored file of broken.pdf is missing or has changed, so the copy can\'t keep it.');
    }

    public function test_someone_who_may_only_read_sees_no_way_to_add_or_remove(): void
    {
        $this->startExpenseBooks();
        $expense = $this->recordExpense($this->expenseForm(), 'an expense');
        $this->add($expense, $this->pdf('may'), 'may')->assertRedirect();
        Gate::define('record-expenses', static fn (): bool => false);
        $html = (string) $this->get(route('expenses.show', $expense))->assertOk()->getContent();
        $this->assertPageSays($html, 'may.pdf', 'View', 'Download');
        $this->assertStringNotContainsString('Add a receipt', $html);
        $this->assertStringNotContainsString('/remove', $html);
        $this->get(route('expenses.receipt', [1, 1]))->assertOk();
        $this->add($expense, $this->pdf('june'), 'june')->assertForbidden();
    }
}
