<?php

namespace Tests\Support;

use App\Models\Schedule;
use Illuminate\Testing\TestResponse;

/**
 * The recurring pages' forms as a browser sends them, over the small books of
 * MakesSchedules, and what the pages say. Every page opened has strict markup.
 */
trait SendsRecurringForms
{
    use MakesSchedules;
    use SendsBillForms;

    /** The page at an address, with strict markup. */
    protected function page(string $url, int $status = 200): string
    {
        $html = (string) $this->get($url)->assertStatus($status)->getContent();
        $this->assertStrictMarkup($html, $url);

        return $html;
    }

    /** A page drawn in answer to a form. */
    protected function drawn(TestResponse $response, int $status = 200): string
    {
        $html = (string) $response->assertStatus($status)->getContent();
        $this->assertStrictMarkup($html, 'the answer');

        return $html;
    }

    protected function at(string $route, Schedule $schedule, string $date = '2027-05-05', int $attempt = 1, mixed ...$more): string
    {
        return route($route, [$schedule, $date, $attempt, ...$more]);
    }

    /** @return list<string> the words of the due list's buttons for each line, hidden words included */
    protected function buttons(string $html): array
    {
        return array_column($this->tableRows($html, 'What is due on'), 3);
    }

    /** Nothing a schedule or a document is kept in changes while this is done. */
    protected function assertWritesNothing(\Closure $does): void
    {
        $before = $this->rowsWritten();
        $does();
        $this->assertSame($before, $this->rowsWritten(), 'it wrote something');
    }
}
