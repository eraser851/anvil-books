<?php

namespace Tests\Support;

use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use DOMXPath;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * The estimates' forms as a browser sends them, over the invoicing fixture's
 * setup, and what the pages say. Every page opened has strict markup.
 */
trait SendsEstimateForms
{
    use ReadsBookPages;

    /** The form of an estimate for the choir: labor of $340.00 and parts of $20.00, taxable at 8%. @param array<string, mixed> $typed @return array<string, mixed> */
    protected function form(array $typed = []): array
    {
        return $typed + [
            'form_key' => (string) Str::uuid(), 'contact' => (string) $this->customerIds['westbrook'], 'estimate_date' => '2027-02-03', 'good_until' => '2027-02-20',
            'introduction' => 'Work on the hall piano.', 'notes' => 'It takes two days.', 'terms' => 'Invoiced when it is done.',
            'lines' => [
                1 => ['item' => '', 'shown_item' => '', 'description' => 'Action regulation', 'quantity' => '1', 'unit_price' => '340.00', 'account' => (string) $this->accountId('4020')],
                2 => ['item' => (string) $this->itemIds['parts'], 'shown_item' => (string) $this->itemIds['parts'], 'description' => 'Key bushings', 'quantity' => '2', 'unit_price' => '10.00', 'account' => (string) $this->accountId('4030'), 'taxable' => '1'],
            ],
        ];
    }

    /** @param array<string, mixed> $typed */
    protected function draft(array $typed = []): EstimateDraft
    {
        $this->post(route('sales.estimates.drafts.store'), $this->form($typed) + ['action' => 'save'])->assertRedirect();

        return EstimateDraft::query()->orderByDesc('id')->firstOrFail();
    }

    /** @param array<string, mixed> $typed */
    protected function estimate(array $typed = []): Estimate
    {
        return app(Estimates::class)->issue($this->draft($typed));
    }

    protected function answer(Estimate $estimate, string $answer, string $date = '2027-02-03', ?string $note = null): EstimateAnswer
    {
        return app(EstimateAnswers::class)->record($estimate, ['answer' => $answer, 'date' => $date, 'note' => $note], md5((string) Str::uuid()));
    }

    protected function replaced(Estimate $estimate): Estimate
    {
        return app(Estimates::class)->issue(app(EstimateDrafts::class)->replacing($estimate));
    }

    protected function page(string $route, mixed $with = []): string
    {
        $html = (string) $this->get(route($route, $with))->assertOk()->getContent();
        $this->assertStrictMarkup($html, $route);
        $this->assertDoesNotMatchRegularExpression('/@(if|else|end|can|for|php)/', $html, 'no word of the template is left on the page');

        return $html;
    }

    /** @return array<string, string> the summary's links: field => words */
    protected function refusals(TestResponse $response, string $title, int $status = 422): array
    {
        $html = (string) $response->assertStatus($status)->getContent();
        $this->assertStrictMarkup($html, $title);
        $xpath = new DOMXPath($this->loadHtml($html));
        $this->assertSame($title, $xpath->query('//div[contains(@class, "error-summary")]/strong')->item(0)?->textContent);
        $links = [];

        foreach ($xpath->query('//div[contains(@class, "error-summary")]//li/a') as $link) {
            /** @var \DOMElement $link */
            $field = substr($link->getAttribute('href'), 1);
            $links[$field] = $link->textContent;
            $on = $xpath->query("//*[@id='{$field}']")->item(0);
            $this->assertInstanceOf(\DOMElement::class, $on, "{$field} is on the page");
            $this->assertSame('true', $on->getAttribute('aria-invalid'), $field);
            $this->assertStringContainsString("{$field}-error", $on->getAttribute('aria-describedby'));
            $this->assertCount(1, $xpath->query("//*[@id='{$field}-error']"));
        }

        return $links;
    }

    /** What may be done on an estimate's page: the words of its buttons and links there. @return list<string> */
    protected function actions(string $html): array
    {
        $words = [];

        foreach ((new DOMXPath($this->loadHtml($html)))->query('//section[@aria-labelledby="next"]//*[contains(@class, "button") or contains(@class, "action-off")]') as $button) {
            $words[] = trim($button->textContent);
        }

        return $words;
    }

    /** @return array<string, string> a list of facts or figures: name => words */
    protected function facts(string $html, string $class = 'entry-facts', int $which = 0): array
    {
        $facts = [];
        $xpath = new DOMXPath($this->loadHtml($html));

        foreach ($xpath->query("(//dl[contains(@class, '{$class}')])[".($which + 1).']/div') as $row) {
            $facts[trim($xpath->query('dt', $row)->item(0)->textContent)] = trim((string) preg_replace('/\s+/', ' ', $xpath->query('dd', $row)->item(0)->textContent));
        }

        return $facts;
    }
}
