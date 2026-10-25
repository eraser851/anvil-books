<?php

namespace Anvil\Platform\Install;

use InvalidArgumentException;

/**
 * A step of the setup wizard that a product adds, between the owner step and the
 * review (see docs/shared-platform.md, "The setup steps"). The platform has one
 * (OrganizationStep: the name of the business or household); an application can
 * add its own, listed in config('anvil.install.steps').
 *
 * A step's page and form are the application's: the routes install.<name> and
 * install.<name>.store, behind "install.step:<name>", which keep the wizard in
 * order. The form keeps its answers with Wizard::remember(name, answers) and goes
 * on to Wizard::next(name). What the step adds to settings.json, the review page
 * and the welcome page comes from here.
 */
interface SetupStep
{
    /** The step's name: its key in the wizard's session and the last part of its route names. */
    public function name(): string;

    /** The words on the welcome page that say what this step asks, such as "name your business". */
    public function welcomePhrase(): string;

    /** The field of settings.json that this step's answers are saved under. */
    public function settingsKey(): string;

    /**
     * What finishing setup saves under settingsKey(), from the step's answers.
     *
     * @param  array<string, mixed>  $answers
     */
    public function settingsValue(array $answers): mixed;

    /**
     * Check a value for settingsKey() before it is written to settings.json (at the
     * end of setup, by an import or a restore, or from Settings), and give the form
     * to save. The message names the field, never the value.
     *
     * @throws InvalidArgumentException the value is not one this step accepts
     */
    public function checkSetting(mixed $value): mixed;

    /** The view that draws this step's row of the review table; it is given $answers. */
    public function reviewView(): string;

    /** A sentence for "What finishing does" on the review page, or null. */
    public function finishingNote(): ?string;
}
