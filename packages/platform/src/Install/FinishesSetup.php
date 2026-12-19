<?php

namespace Anvil\Platform\Install;

/**
 * A product's setup step that does something in the database when setup
 * finishes, besides saving its answer to settings.json (Books' chart step
 * starts the chart of accounts the owner chose). Optional: a step that only
 * saves its answer does not implement it.
 *
 * FinishInstall calls finishSetup() of each such step, in the steps' order,
 * inside the one transaction that creates the owner, after the owner and
 * before settings.json is written. While it runs, the default database
 * connection is the one setup is finishing on (the environment's, or the one
 * chosen in the wizard), so the step's own code can use the models and DB as
 * it always does. If it throws, the transaction is rolled back and nothing of
 * setup is kept: an InstallException's message is shown on the review page as
 * it is; any other exception is logged, and a plain sentence is shown instead.
 */
interface FinishesSetup
{
    /**
     * @param  mixed  $value  what the step saves to settings.json (its settingsValue())
     *
     * @throws InstallException setup must not finish, with a message to show
     */
    public function finishSetup(mixed $value): void;
}
