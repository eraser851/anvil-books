<?php

namespace Tests\Support;

use App\Models\Contact;
use Illuminate\Testing\TestResponse;

/**
 * The expense form as a browser sends it: the fixture's expenses (events and
 * attempts) as typed text, the hidden fields of a page read back, and a form
 * sent, asked about and recorded.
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
            'key' => md5($key), 'date' => $expense['date'], 'account' => (string) $this->accountId($expense['paid_from']), 'vendor' => $vendor, 'vendor_shown' => $vendor, 'filled' => '',
            'method' => (string) $expense['method'], 'reference' => (string) $expense['reference'], 'amount' => self::typedCents($expense['amount']), 'memo' => (string) $expense['memo'], 'lines' => $lines,
        ];
    }

    protected static function typedCents(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed> the fields a page's POST form would send as it is drawn, its buttons left out */
    protected function formFields(string $html): array
    {
        $xpath = new \DOMXPath($this->loadHtml($html));
        $pairs = [];

        foreach ($xpath->query('//main//form[@method="post"]//*[@name][self::input or self::textarea or self::select]') as $field) {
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
    protected function askToRecord(array $form): TestResponse
    {
        return $this->post(route('expenses.store'), $form + ['action' => 'record']);
    }

    /** Send the form, then say yes to the question with the fields its page holds. */
    protected function recordThroughThePages(array $form): TestResponse
    {
        $question = (string) $this->askToRecord($form)->assertOk()->assertSee('Record this expense?')->getContent();

        return $this->post(route('expenses.store'), $this->formFields($question) + ['step' => 'confirm']);
    }
}
