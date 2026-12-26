<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\SalesTaxSummary;
use Tests\TestCase;

/**
 * The sales tax wording gate (the invoicing plan's section F, V23): the words
 * that would promise more than Anvil does never appear in what a person or a
 * customer reads about invoicing and tax. Every file under a listed folder,
 * and every listed file that exists, is read; a later step adds its views or
 * docs/sales-tax.md by adding a path here. "Tax advice" is allowed only in
 * the sentence "Nothing here is tax advice".
 */
class SalesTaxWordingTest extends TestCase
{
    /** Folders read in full, and single files read when they exist. */
    public const PATHS = [
        'resources/views/invoicing',
        'resources/pdf',
        'docs/sales-tax.md',
        'docs/invoicing.md',
        'docs/expenses.md',
        'app/Invoicing/SalesTaxSummary.php',
        // The screens (order step 12): the customer's page, receivables, the statement and the
        // sales tax summary are under resources/views/invoicing; these are the rest.
        'app/Http/Sales/SalesTaxCsv.php',
        'app/Http/Controllers/Sales/SalesTaxController.php',
        'resources/views/home-figures.blade.php',
        'resources/views/books/contacts/retire-refused.blade.php',
        // The sales tax payment (the expenses plan's section F): the sentences its form gives back. Its page is
        // read with the rest once it exists, under resources/views/invoicing or here.
        'app/Expenses',
        'resources/views/expenses',
    ];

    public const FORBIDDEN = [
        'compliant',
        'compliance',
        'ready to file',
        'file your return',
        'filing-ready',
        'you owe the state',
        'correct rate',
        'tax advice',
    ];

    public const ALLOWED_SENTENCE = 'Nothing here is tax advice';

    public function test_no_invoicing_or_tax_wording_promises_what_anvil_does_not_do(): void
    {
        $files = $this->files();
        $this->assertNotSame([], $files, 'the gate reads something');
        $this->assertContains('resources/views/invoicing/pdf/invoice.blade.php', $files, 'the invoice PDF template is read');
        $this->assertContains('resources/views/invoicing/pdf/credit-note.blade.php', $files, 'the credit note PDF template is read');

        foreach (['resources/views/invoicing/tax/index.blade.php', 'resources/views/invoicing/receivables/index.blade.php', 'resources/views/invoicing/statements/show.blade.php', 'resources/views/invoicing/customers/show.blade.php', 'resources/views/home-figures.blade.php', 'app/Http/Sales/SalesTaxCsv.php'] as $screen) {
            $this->assertContains($screen, $files, "{$screen} is read");
        }

        foreach ($files as $file) {
            $found = self::forbiddenIn((string) file_get_contents(base_path($file)));
            $this->assertSame([], $found, "{$file} says ".implode(', ', array_map(static fn (string $phrase): string => "\"{$phrase}\"", $found)));
        }
    }

    public function test_paying_the_tax_over_is_said_the_same_way_everywhere(): void
    {
        $sentence = 'Paying the tax over is recorded with Record a payment; Anvil Books does not prepare, file or check a return.';
        $this->assertStringContainsString($sentence, SalesTaxSummary::WHAT_ANVIL_DOES_NOT_DO);
        $this->assertStringContainsString($sentence, (string) file_get_contents(base_path('docs/sales-tax.md')));
        $this->assertContains('app/Expenses/SalesTaxPayments.php', $this->files(), 'the payment\'s own sentences are read');

        foreach ([...$this->files(), 'docs/accounting.md'] as $file) {
            $this->assertStringNotContainsStringIgnoringCase('Paying the tax over is a journal entry', (string) file_get_contents(base_path($file)), $file);
        }
    }

    public function test_the_gate_catches_each_phrase_whatever_its_case_and_lets_the_one_sentence_pass(): void
    {
        foreach (self::FORBIDDEN as $phrase) {
            $this->assertSame([$phrase], self::forbiddenIn('This invoice is '.strtoupper($phrase).'.'), $phrase);
        }

        $this->assertSame(['ready to file'], self::forbiddenIn("Ready\nto  file."), 'across a line break');
        $this->assertSame([], self::forbiddenIn('Nothing here is tax advice. Amount due $370.34'));
        $this->assertSame(['tax advice'], self::forbiddenIn('Nothing here is tax advice, but this is tax advice.'));
    }

    /** @return list<string> the forbidden phrases the text holds, outside the one allowed sentence */
    public static function forbiddenIn(string $text): array
    {
        $text = (string) preg_replace('/\s+/u', ' ', mb_strtolower($text));
        $text = str_replace(mb_strtolower(self::ALLOWED_SENTENCE), ' ', $text);

        return array_values(array_filter(self::FORBIDDEN, static fn (string $phrase): bool => str_contains($text, $phrase)));
    }

    /** @return list<string> the files read, relative to the repository */
    private function files(): array
    {
        $files = [];

        foreach (self::PATHS as $path) {
            $full = base_path($path);

            if (is_file($full)) {
                $files[] = $path;
            } elseif (is_dir($full)) {
                $found = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS));

                foreach ($found as $file) {
                    if ($file->isFile()) {
                        $files[] = $path.'/'.str_replace('\\', '/', substr($file->getPathname(), strlen($full) + 1));
                    }
                }
            }
        }

        sort($files);

        return $files;
    }
}
