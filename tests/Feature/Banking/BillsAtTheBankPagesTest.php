<?php

namespace Tests\Feature\Banking;

use App\Banking\RecordAs;
use App\Http\Bills\BillLinks;
use App\Models\BankMatch;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\VendorCreditRefund;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsBillsFromBankLines;
use Tests\TestCase;

/**
 * What the pages of a payment of bills and of a vendor's refund of a credit
 * say of the bank, and that their voids change nothing the bank has: matched,
 * on a finished statement, and returned (mockups/books-0.11, BM295).
 */
class BillsAtTheBankPagesTest extends TestCase
{
    use ReadsBookPages;
    use RecordsBillsFromBankLines;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillsAtTheBank();
    }

    private function read(BillPayment|VendorCreditRefund $document): string
    {
        $html = (string) $this->get(BillLinks::to($document))->assertOk()->getContent();
        $this->assertStrictMarkup($html, $document->label());

        return $html;
    }

    #[DataProvider('kindsOfBills')]
    public function test_a_void_through_its_page_leaves_what_the_bank_has(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount]]);
        $document = $this->madeOf($this->recordFrom($line, $kind, $this->fieldsOfBills($kind, $amount)));
        $this->assertPageSays($this->read($document), 'Matched', 'Void is not available:', 'Take the match off first.');
        $this->assertTheVoidIsRefused($document, 'Take the match off first.');
        $this->finishStatement('1010', '2027-05-07');
        $this->assertPageSays($this->read($document), 'Reconciled', 'Void is not available:', 'the statement reconciled through May 7, 2027');
        $this->assertTheVoidIsRefused($document, 'the statement reconciled through May 7, 2027');
    }

    private function assertTheVoidIsRefused(BillPayment|VendorCreditRefund $document, string $says): void
    {
        $before = $this->digestOfTheBank();

        foreach ([[], ['copy' => '1'], ['step' => 'confirm'], ['step' => 'confirm', 'copy' => '1']] as $sent) {
            $html = (string) $this->post(BillLinks::to($document).'/void', $sent + ['key' => md5('a void'), 'date' => '2027-05-10', 'reason' => 'Wrong'])->assertStatus(422)->getContent();
            $this->assertStrictMarkup($html, 'a void refused');
            $this->assertPageSays($html, $says);
            $this->assertStringContainsString('<a href="'.route('bank.matches.show', BankMatch::query()->max('id')).'">', $html);
            $this->assertSame($before, $this->digestOfTheBank());
        }
    }

    public function test_a_payment_the_bank_returned_says_so_and_leads_to_the_match(): void
    {
        [$out, $back] = $this->bankLines([['2027-05-05', -5000], ['2027-05-08', 5000]]);
        $payment = $this->madeOf($this->recordFrom($out, RecordAs::BillPayment, $this->fieldsOfBills(RecordAs::BillPayment, -5000)));
        $match = $this->bankReturns($back, $payment);
        $html = $this->read($payment);
        $this->assertPageSays($html, 'Void', 'Returned by the bank May 8, 2027', 'The bank returned this payment.', 'Released by the void');
        $this->assertStringContainsString('<a href="'.route('bank.matches.show', $match).'"><time datetime="2027-05-08">May 8, 2027</time></a>', $html);
        $this->assertSame(1, DocumentVoid::query()->count());
        $this->assertPageSays((string) $this->get(route('expenses.bills.show', 1))->assertOk()->getContent(), 'Owed on May 10, 2027 50.00');
    }
}
