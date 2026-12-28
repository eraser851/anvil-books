<?php

namespace Tests\Feature\Recurring;

use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurRecurring;
use Tests\TestCase;

/**
 * The year close page on the day the recurring fixture closes 2027, as
 * mockups/books-0.12, year-close, draws it: the year's net income, and the
 * retained earnings of 2026 and 2027 together, not of 2027 alone.
 */
class LarkspurYearClosePageTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysLarkspurRecurring;
    use RunsOnEngines;

    public function test_the_page_has_the_figures_of_the_day_2027_is_closed(): void
    {
        $close = self::recurringFixture()['lock_changes'][0];
        $this->assertSame(2027, $close['fiscal_year']);
        $html = '';

        $this->replayLarkspurRecurring(null, function (array $event) use ($close, &$html): void {
            if (($event['key'] ?? null) === $close['after_event'] && $event['type'] !== null) {
                $this->travelTo("{$close['changed_on']} 12:00:00");
                $html = (string) $this->get(route('close.year', 2027))->assertOk()->getContent();
            }
        });

        $this->assertPageSays($html, 'Net income of 2027 (6,044.51)', 'Retained earnings from January 1, 2028 3,128.11, worked out', 'Close 2027 through December 31, 2027');
    }
}
