<?php

namespace Tests\Feature\Install;

use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * Every error tied to its field, and the summary above a form linking to the
 * fields (plan R8, BM18): the setup steps, through the field component and the
 * radio groups' own error.
 */
class ErrorSummaryLinksTest extends TestCase
{
    use AssertsStrictMarkup;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    public function test_the_database_steps_choice_has_its_error_tied_to_the_group(): void
    {
        $this->unlockSetup();

        $this->from(route('install.database'))->post(route('install.database.store'), ['driver' => 'oracle'])->assertRedirect(route('install.database'));

        $html = $this->get(route('install.database'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<li><a href="#field-driver-sqlite">[^<]+</a></li>~', $html);
        $this->assertMatchesRegularExpression('~<fieldset class="field" aria-describedby="field-driver-help\s+field-driver-error\s*">~', $html);
        $this->assertStringContainsString('<p class="error" id="field-driver-error">', $html);
        $this->assertStringContainsString('id="field-driver-sqlite"', $html);
        $this->assertStrictMarkup($html, 'database with errors');
    }

    public function test_the_owner_steps_summary_links_each_message_to_its_field(): void
    {
        $this->unlockSetup();
        $this->post(route('install.database.store'), $this->sqliteAnswers())->assertRedirect(route('install.owner'));

        $this->from(route('install.owner'))->post(route('install.owner.store'), ['name' => '', 'email' => 'not an email', 'password' => 'short', 'password_confirmation' => 'other']);

        $html = $this->get(route('install.owner'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<li><a href="#field-name">[^<]+</a></li>~', $html);
        $this->assertMatchesRegularExpression('~<li><a href="#field-email">[^<]+</a></li>~', $html);
        $this->assertMatchesRegularExpression('~<li><a href="#field-password">[^<]+</a></li>~', $html);
        $this->assertMatchesRegularExpression('~<input id="field-email"[^>]*aria-describedby="field-email-error"[^>]*aria-invalid="true"~', $html);
        $this->assertStringContainsString('<p class="split-status">Setup</p>', $html);
        $this->assertSame(1, substr_count(preg_replace('~<title>.*?</title>~s', '', $html), 'tep 2 of'), 'the page counts its step once');
    }
}
