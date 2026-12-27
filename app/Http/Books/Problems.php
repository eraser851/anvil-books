<?php

namespace App\Http\Books;

/**
 * What a ledger page says when something was refused (mockups/books-0.6,
 * NOTES.md section 3): a summary above the form, each item a link to its
 * field, and the field's own message beside it. A message may end with a
 * link of its own ("Reopen the year"), drawn after its words. A problem that
 * belongs to no field may begin with a link to what stands in the way
 * ("Refund 7").
 *
 * Summary items: text, the id of the field it belongs to (or null), and the
 * field's own wording. The views read summary() and field().
 */
final class Problems
{
    /** @var list<array{text: string, field: string|null, anchor: string|null, lead: array{text: string, href: string}|null, documents: bool}> */
    private array $summary = [];

    /** @var array<string, array{text: string, link: array{text: string, href: string, after: string}|null}> */
    private array $fields = [];

    /** @var array<int, true> the lines (from 1) that have a problem */
    private array $lines = [];

    /**
     * @param  string|null  $field  the id of the field it belongs to
     * @param  string|null  $fieldText  the field's own wording (the summary's, when null)
     * @param  array{text: string, href: string, after: string}|null  $link  a link at the end of the field's message, then the words after it
     * @param  string|null  $anchor  where the summary links, when not the field itself (the first box of a group)
     * @param  array{text: string, href: string}|null  $lead  the words a problem on no field begins with, as a link
     * @param  bool  $documents  whether a problem on no field names bills, payments or credits, each to be a link (App\Http\Bills\BillLinks)
     */
    public function add(string $text, ?string $field = null, ?string $fieldText = null, ?array $link = null, ?int $line = null, ?string $anchor = null, ?array $lead = null, bool $documents = false): self
    {
        $this->summary[] = ['text' => $text, 'field' => $field, 'anchor' => $anchor ?? $field, 'lead' => $lead, 'documents' => $documents];

        if ($field !== null && ! isset($this->fields[$field])) {
            $this->fields[$field] = ['text' => $fieldText ?? $text, 'link' => $link];
        }

        if ($line !== null) {
            $this->lines[$line] = true;
        }

        return $this;
    }

    /**
     * Mark a field (and its line) with its own wording only, when one item of
     * the summary already names it with others ("Lines 1 and 2 are taxable").
     */
    public function mark(string $field, string $fieldText, ?int $line = null): self
    {
        if (! isset($this->fields[$field])) {
            $this->fields[$field] = ['text' => $fieldText, 'link' => null];
        }

        if ($line !== null) {
            $this->lines[$line] = true;
        }

        return $this;
    }

    public function any(): bool
    {
        return $this->summary !== [];
    }

    /** @return list<array{text: string, field: string|null, anchor: string|null, lead: array{text: string, href: string}|null, documents: bool}> */
    public function summary(): array
    {
        return $this->summary;
    }

    /** @return array{text: string, link: array{text: string, href: string, after: string}|null}|null */
    public function field(string $id): ?array
    {
        return $this->fields[$id] ?? null;
    }

    public function lineIsBad(int $line): bool
    {
        return isset($this->lines[$line]);
    }

    /** The attributes of an input with a problem: aria-invalid and aria-describedby, or nothing. */
    public function attributes(string $id): string
    {
        return isset($this->fields[$id]) ? 'aria-invalid="true" aria-describedby="'.e($id).'-error"' : '';
    }

    /** The attributes of an input with a help line ("<id>-help"): the help, and the problem when it has one. */
    public function attributesWithHelp(string $id): string
    {
        return isset($this->fields[$id])
            ? 'aria-invalid="true" aria-describedby="'.e($id).'-help '.e($id).'-error"'
            : 'aria-describedby="'.e($id).'-help"';
    }
}
