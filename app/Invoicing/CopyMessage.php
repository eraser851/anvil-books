<?php

namespace App\Invoicing;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\User;
use InvalidArgumentException;

/**
 * The "Copy message" text of an issued invoice (the approved BM64 sheet;
 * the mockup notes' question 12): a subject line and a short message naming
 * the invoice, its total and its due date, then the invoice's own note (the
 * default note it was issued with, or what the owner wrote), signed with the
 * name of the person who issued it and the business name printed on it. Text
 * to paste into the owner's own email beside the PDF; Anvil sends nothing.
 *
 * Read from the invoice's own copies (its number, total, due date, note and
 * seller name as issued), so a later change of name or note leaves an issued
 * invoice's message as it was. An invoice carried in has no PDF in Anvil and
 * so no message.
 *
 * An estimate has one too, forEstimate(): its number, its total, and its last
 * day when it has one.
 */
final class CopyMessage
{
    /**
     * @return array{subject: string, body: string, text: string}
     */
    public function forInvoice(Invoice $invoice): array
    {
        if ($invoice->kind !== Invoice::KIND_INVOICE) {
            throw new InvalidArgumentException("{$invoice->number} was carried in: it has no PDF in Anvil Books, so there is no message to copy.");
        }

        $subject = "Invoice {$invoice->number} from {$invoice->seller_name}";
        $paragraphs = [
            'Hello,',
            sprintf('Here is invoice %s for %s, due %s. The PDF is attached.', $invoice->number, Money::ofMinor($invoice->total_minor)->format(), Dates::words(Dates::plain((string) $invoice->due_date))),
        ];
        $note = $invoice->note === null ? '' : trim(str_replace("\r\n", "\n", $invoice->note));

        if ($note !== '') {
            $paragraphs[] = $note;
        }

        return self::signed($subject, $paragraphs, $invoice->issued_by, $invoice->seller_name);
    }

    /**
     * An estimate's (the approved BM359 sheet), read from its own copies as an invoice's is.
     *
     * @return array{subject: string, body: string, text: string}
     */
    public function forEstimate(Estimate $estimate): array
    {
        $until = $estimate->good_until === null ? '' : ', good until '.Dates::words(Dates::plain((string) $estimate->good_until));

        return self::signed("Estimate {$estimate->number} from {$estimate->seller_name}", [
            'Hello,',
            sprintf('Here is estimate %s for %s%s. The PDF is attached.', $estimate->number, $estimate->total()->format(), $until),
        ], $estimate->issued_by, $estimate->seller_name);
    }

    /**
     * @param  list<string>  $paragraphs
     * @return array{subject: string, body: string, text: string}
     */
    private static function signed(string $subject, array $paragraphs, ?int $issuedBy, string $seller): array
    {
        $signer = $issuedBy === null ? null : User::query()->whereKey($issuedBy)->value('name');
        $paragraphs[] = implode("\n", array_filter([$signer === null || trim((string) $signer) === '' ? null : trim((string) $signer), $seller], static fn (?string $line): bool => $line !== null));
        $body = implode("\n\n", $paragraphs);

        return ['subject' => $subject, 'body' => $body, 'text' => "{$subject}\n\n{$body}"];
    }
}
