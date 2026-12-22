<?php

namespace Tests\Support;

use App\Models\Contact;
use App\Models\Expense;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * The expense pages' forms as a browser sends them: the fixture's documents
 * (events and attempts) as typed text, the fields of a page read back, and a
 * form sent, asked about and recorded, with its files.
 */
trait SendsExpenseForms
{
    /**
     * An expense as the fixture writes it, as the form's fields.
     *
     * @param  array<string, mixed>  $expense
     * @return array<string, mixed>
     */
    protected function typedExpense(array $expense, string $key): array
    {
        $lines = [];

        foreach ($expense['lines'] as $index => $line) {
            $lines[$index + 1] = ['account' => (string) $this->accountId($line['account']), 'amount' => self::typedCents($line['amount']), 'memo' => (string) $line['memo']];
        }

        $vendor = $expense['vendor'] === null ? '' : (string) ($this->customerIds[$expense['vendor']] ?? Contact::query()->where('name', $expense['vendor'])->value('id'));

        return [
            'key' => md5($key), 'date' => $expense['date'], 'account' => (string) $this->accountId($expense['paid_from'] ?? $expense['paid_into']), 'vendor' => $vendor, 'vendor_shown' => $vendor, 'filled' => '',
            'method' => (string) $expense['method'], 'reference' => (string) $expense['reference'], 'amount' => self::typedCents($expense['amount']), 'memo' => (string) $expense['memo'], 'lines' => $lines,
        ];
    }

    /**
     * A refund as the fixture writes it, as its form's fields.
     *
     * @param  array<string, mixed>  $refund
     * @return array<string, mixed>
     */
    protected function typedRefund(array $refund, string $key): array
    {
        return array_diff_key($this->typedExpense($refund, $key), ['filled' => true]) + ['refunds' => $refund['refunds'] === null ? '' : (string) $this->replayedExpenses[$refund['refunds']]];
    }

    /**
     * A sales tax payment as the fixture writes it, as its form's fields: its total is worked out.
     *
     * @param  array<string, mixed>  $payment
     * @return array<string, mixed>
     */
    protected function typedTaxPayment(array $payment, string $key): array
    {
        return array_diff_key($this->typedExpense($payment + ['amount' => 0], $key), ['amount' => true, 'filled' => true, 'vendor_shown' => true])
            + ['tax_from' => $payment['tax_from'], 'tax_to' => $payment['tax_to'], 'tax_paid_over' => self::typedCents($payment['tax_paid_over'])];
    }

    /**
     * A transfer as the fixture writes it, as its form's fields.
     *
     * @param  array<string, mixed>  $transfer
     * @return array<string, string>
     */
    protected function typedTransfer(array $transfer, string $key): array
    {
        return [
            'key' => md5($key), 'date' => $transfer['date'], 'from' => (string) $this->accountId($transfer['from']), 'to' => (string) $this->accountId($transfer['to']),
            'amount' => self::typedCents($transfer['amount']), 'reference' => (string) $transfer['reference'], 'memo' => (string) $transfer['memo'],
        ];
    }

    protected static function typedCents(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed> the fields a page's POST form (the one sent to an address, or all) would send as it is drawn, its buttons and files left out */
    protected function formFields(string $html, ?string $action = null): array
    {
        $xpath = new \DOMXPath($this->loadHtml($html));
        $pairs = [];

        foreach ($xpath->query('//main//form[@method="post"'.($action === null ? '' : " and @action=\"{$action}\"").']//*[@name][self::textarea or self::select or (self::input and not(@type="file") and (not(@type="checkbox") or @checked))]') as $field) {
            /** @var \DOMElement $field */
            $value = match ($field->tagName) {
                'textarea' => $field->textContent,
                'select' => (string) ($xpath->query('.//option[@selected]', $field)->item(0)?->getAttribute('value') ?? $xpath->query('.//option', $field)->item(0)?->getAttribute('value')),
                default => $field->getAttribute('value'),
            };
            $pairs[] = rawurlencode($field->getAttribute('name')).'='.rawurlencode($value);
        }

        parse_str(implode('&', $pairs), $fields);
        unset($fields['_token']);

        return $fields;
    }

    /** @param array<string, mixed> $form */
    protected function askToRecord(array $form, string $route = 'expenses.store'): TestResponse
    {
        return $this->post(route($route), $form + ['action' => 'record']);
    }

    /**
     * Send the form, then say yes to the question with the fields its page holds, and any files chosen there.
     *
     * @param  array<string, mixed>  $form
     * @param  list<UploadedFile>  $receipts
     */
    protected function recordThroughThePages(array $form, string $route = 'expenses.store', array $receipts = []): TestResponse
    {
        $asks = ['expenses.store' => 'Record this expense?', 'expenses.refunds.store' => 'Record this refund?', 'sales.tax.payments.store' => 'Record this payment?', 'expenses.transfers.store' => 'Record this transfer?'];
        $question = (string) $this->askToRecord($form, $route)->assertOk()->assertSee($asks[$route])->getContent();

        return $this->post(route($route), $this->formFields($question) + ['step' => 'confirm'] + ($receipts === [] ? [] : ['receipts' => $receipts]));
    }

    /** @param array{name: string, bytes: string} $file */
    protected static function upload(array $file): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($file['name'], $file['bytes']);
    }

    /** Record one of the fixture's documents through its own form. @param array<string, mixed> $document @param list<UploadedFile> $receipts */
    protected function recordDocumentThroughThePages(string $kind, array $document, string $key, array $receipts = []): TestResponse
    {
        return match ($kind) {
            Expense::KIND_VENDOR_REFUND => $this->recordThroughThePages($this->typedRefund($document, $key), 'expenses.refunds.store'),
            Expense::KIND_SALES_TAX_PAYMENT => $this->recordThroughThePages($this->typedTaxPayment($document, $key), 'sales.tax.payments.store'),
            default => $this->recordThroughThePages($this->typedExpense($document, $key), 'expenses.store', $receipts),
        };
    }

    /**
     * A form is refused: 422, each problem linked to its field, the words said, and what was typed kept.
     *
     * @param  array<string, string>  $links  field id => the summary's words
     * @param  list<string>  $says
     * @param  array<string, mixed>  $form
     */
    protected function assertRefused(TestResponse $response, array $links, array $says, array $form, string $what): string
    {
        $html = (string) $response->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, $what);
        $xpath = new \DOMXPath($this->loadHtml($html));
        $summary = [];

        foreach ($xpath->query('//div[contains(@class, "error-summary")]//li/a') as $link) {
            /** @var \DOMElement $link */
            $field = substr($link->getAttribute('href'), 1);
            $summary[$field] = trim($link->textContent);
            $this->assertSame('true', $xpath->query("//*[@id='{$field}']")->item(0)?->attributes?->getNamedItem('aria-invalid')?->nodeValue, "{$what}: {$field} is marked");
        }

        $this->assertSame($links, $summary, $what);
        $this->assertPageSays($html, ...$says);
        $kept = $this->formFields($html);

        foreach ($form as $name => $value) {
            $this->assertEquals($value, $kept[$name] ?? null, "{$what}: {$name} is kept");
        }

        return $html;
    }
}
