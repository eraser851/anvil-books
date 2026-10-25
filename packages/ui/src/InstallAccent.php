<?php

namespace Anvil\Ui;

/**
 * Where the install's own accent color comes from, if anywhere: the color the
 * Custom theme starts from before a person picks one. The platform binds its
 * Settings > Branding here (Anvil\Platform\Branding); without a binding the
 * product's accent (config('anvil.accent')) is used.
 */
interface InstallAccent
{
    /** The accent color saved for this install, as #rrggbb, or null when none is saved. */
    public function accent(): ?string;
}
