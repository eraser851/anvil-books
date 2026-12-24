<?php

namespace Tests\Support;

use App\Models\BankImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * The bank pages' forms as a browser sends them: a file chosen and taken
 * through its steps with the fields each page holds, a line typed, a bank
 * start given. The small books are RecordsExpenses' (May 10, 2027).
 */
trait SendsBankForms
{
    use MatchesBankLines;
    use ReadsBookPages;
    use SendsExpenseForms;

    protected function chooseFile(string $code, string $bytes, string $name = 'statement.csv'): TestResponse
    {
        return $this->post(route('bank.import.offer'), ['account' => (string) $this->accountId($code), 'file' => UploadedFile::fake()->createWithContent($name, $bytes)]);
    }

    /** The address of a file that waits now, after it was chosen. */
    protected function waitingAt(string $code, string $bytes, string $name = 'statement.csv'): string
    {
        $address = (string) $this->chooseFile($code, $bytes, $name)->assertRedirect()->headers->get('Location');
        $this->assertMatchesRegularExpression('~/bank/import/[0-9a-f]{40}$~', $address);

        return $address;
    }

    /**
     * Press a button of a step's page: its form's fields as drawn, some changed or left out (null).
     *
     * @param  array<string, mixed>  $change
     */
    protected function press(string $address, string $html, string $action, array $change = []): TestResponse
    {
        // The page may hold two forms to one address: the one with the lines is the last.
        $fields = $this->formFields($html, $address);

        // A browser sends no choice that was not made; formFields() reads every radio button.
        foreach ((new \DOMXPath($this->loadHtml($html)))->query('//main//input[@type="radio" and not(@checked)]/@name') as $name) {
            unset($fields[$name->nodeValue]);
        }

        $fields = array_replace($fields, $change);

        return $this->post($address, array_filter($fields, static fn (mixed $value): bool => $value !== null) + ['action' => $action]);
    }

    /** A CSV file taken to its check page, its columns as guessed. */
    protected function checkPage(string $code, string $bytes, string $name = 'statement.csv'): array
    {
        $address = $this->waitingAt($code, $bytes, $name);
        $html = (string) $this->get($address)->assertOk()->assertSee('Which column is which?')->getContent();
        $html = (string) $this->press($address, $html, 'columns')->assertOk()->getContent();

        return [$address, $html];
    }

    /** Bring a CSV file in through the pages, every box as it is drawn unless changed. @param array<string, mixed> $change */
    protected function importThroughThePages(string $code, string $bytes, string $name = 'statement.csv', array $change = []): BankImport
    {
        [$address, $html] = $this->checkPage($code, $bytes, $name);
        $this->press($address, $html, 'import', $change)->assertRedirect();

        return BankImport::query()->orderByDesc('id')->firstOrFail();
    }

    /** @param array<string, string> $fields @return array<string, string> a typed line's form */
    protected function typedLine(array $fields = [], string $code = '1010'): array
    {
        return $fields + ['key' => md5('a typed line'), 'account' => (string) $this->accountId($code), 'date' => '2027-05-04', 'way' => 'out', 'amount' => '7.50', 'check' => '', 'words' => 'NORTHGATE PARKING'];
    }
}
