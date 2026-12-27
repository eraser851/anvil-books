<?php

namespace Tests\Support;

use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\VendorCredit;
use App\Models\VendorCreditDraw;
use App\Models\VendorCreditLine;
use App\Models\VendorCreditRefund;
use LogicException;

/**
 * STAND-IN, NOT A REPLAY. The bills fixture's events that no service does yet
 * (the bills plan's order steps 5 to 7): the payment run, a bill payment, a
 * vendor credit, the use of a credit, a credit's refund and the void of a
 * payment. Each is written from what expected.json says it leaves behind: its
 * entry through Posting (or Reversal), its rows straight into their tables. So
 * it proves nothing of those events; it is here so that the bills between them
 * are recorded among the entries, ids and applications the fixture has.
 *
 * When a service does one of these, its event goes to ReplaysLarkspurBills and
 * its part here is deleted; this file goes with the last.
 */
trait WritesLaterBillEvents
{
    /** The events written here, by type. A void is one only when it is a payment's; the bank's typed line writes nothing here. */
    protected const LATER = ['payment_run', 'bill_payment', 'vendor_credit', 'use_credit', 'vendor_credit_refund', 'void', 'typed_lines'];

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $expected  the whole of expected.json
     */
    protected function writeALaterBillEvent(array $event, array $expected): void
    {
        if (! in_array($event['type'], self::LATER, true)) {
            throw new LogicException("An event of type {$event['type']} is neither replayed nor written.");
        }

        $keys = $event['type'] === 'payment_run' ? array_column($event['payments'], 'key') : [$event['key']];

        foreach ($expected['entries'] as $entry) {
            if (in_array($entry['key'], $keys, true)) {
                $this->writeALaterEntry($entry);
            }
        }

        $formKeys = $keys;

        foreach ($expected['vendor_credits'] as $row) {
            if (in_array($row['key'], $keys, true)) {
                VendorCredit::query()->create($this->laterDocument($row) + ['kind' => $row['kind'], 'number' => $row['number'], 'credit_date' => $row['credit_date'], 'vendor_bill_id' => self::laterId($row['bill']), 'total_minor' => $row['total']]);

                foreach ($row['lines'] as $line) {
                    VendorCreditLine::query()->create(['vendor_credit_id' => $row['id'], 'line_no' => $line['line_no'], 'account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'memo' => $line['memo']]);
                }
            }
        }

        foreach ($expected['bill_payments'] as $row) {
            if (in_array($row['key'], $keys, true)) {
                BillPayment::query()->create($this->laterDocument($row) + $this->laterMoney($row) + ['payment_date' => $row['payment_date'], 'copied_from_bill_payment_id' => self::laterId($row['copied_from'])]);
                $formKeys[] = $row['request_key'];
            }
        }

        foreach ($expected['vendor_credit_refunds'] as $row) {
            if (in_array($row['key'], $keys, true)) {
                VendorCreditRefund::query()->create($this->laterDocument($row) + $this->laterMoney($row) + ['refund_date' => $row['refund_date']]);

                foreach ($expected['vendor_credit_draws'] as $draw) {
                    if ($draw['refund'] === $row['label']) {
                        VendorCreditDraw::query()->create(['id' => $draw['id'], 'refund_id' => $row['id'], 'from_type' => $draw['from'], 'from_id' => self::laterId($draw['from_document']), 'amount_minor' => $draw['amount']]);
                    }
                }
            }
        }

        foreach ($expected['voids'] as $row) {
            if (in_array($row['key'], $keys, true)) {
                DocumentVoid::query()->create(['id' => $row['id'], 'document_type' => $row['document_type'], 'document_id' => self::laterId($row['document']), 'void_date' => $row['date'], 'reason' => $row['reason'],
                    'reversal_entry_id' => self::laterEntry($row['reversal_entry']), 'request_key' => md5($row['key']), 'voided_at' => "{$row['date']} 12:00:00", 'voided_by' => 1]);
            }
        }

        $places = [];

        foreach ($expected['bill_applications'] as $row) {
            if (in_array($row['request_key'], $formKeys, true)) {
                BillApplication::query()->create([
                    'id' => $row['id'], 'vendor_bill_id' => self::laterId($row['bill']), 'from_type' => $row['from'], 'from_id' => self::laterId($row['from_document']), 'amount_minor' => $row['amount'], 'applied_date' => $row['date'],
                    'reason' => $row['reason'], 'releases_application_id' => $row['releases'], 'request_key' => self::laterKey($row['request_key']), 'line_no' => $places[$row['request_key']] = ($places[$row['request_key']] ?? 0) + 1,
                    'recorded_at' => "{$row['date']} 12:00:00", 'recorded_by' => 1,
                ]);
            }
        }
    }

    /** @param array<string, mixed> $entry */
    private function writeALaterEntry(array $entry): void
    {
        if ($entry['kind'] === 'reversal') {
            app(Reversal::class)->reverse((int) self::laterEntry($entry['reverses']), $entry['date'], $entry['memo']);

            return;
        }

        app(Posting::class)->post(new EntryInput(new Source($entry['source']['type'], $entry['source']['id'], $entry['source']['event']), $entry['date'], $entry['memo'], $entry['kind'],
            array_map(fn (array $line): LineInput => new LineInput($this->accountId($line['account']), $line['debit'] - $line['credit'], self::laterContact($line['contact']), $line['memo']), $entry['lines'])));
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function laterDocument(array $row): array
    {
        return ['id' => $row['id'], 'contact_id' => self::laterContact($row['vendor']), 'memo' => $row['memo'], 'entry_id' => self::laterEntry($row['entry']), 'request_key' => self::laterKey($row['request_key']), 'recorded_at' => "{$row['recorded_on']} 12:00:00", 'recorded_by' => 1];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function laterMoney(array $row): array
    {
        return ['account_id' => $this->accountId($row['account']), 'amount_minor' => $row['amount'], 'method' => $row['method'], 'reference' => $row['reference']];
    }

    /** "Bill payment 6" => 6 */
    private static function laterId(?string $label): ?int
    {
        return $label === null ? null : (int) preg_replace('/\D/', '', $label);
    }

    private static function laterKey(string $key): string
    {
        return strlen($key) === 32 ? $key : md5($key);
    }

    private static function laterEntry(string $number): int
    {
        return (int) LedgerEntry::query()->where('number', $number)->sole()->id;
    }

    private static function laterContact(?string $name): ?int
    {
        return $name === null ? null : (int) Contact::query()->where('name', $name)->sole()->id;
    }
}
