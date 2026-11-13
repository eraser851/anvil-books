<?php

namespace Anvil\Platform\Install;

use RuntimeException;

/**
 * The product's setup steps, in order, from config('anvil.install.steps'): a
 * list of classes that implement SetupStep (see docs/shared-platform.md). The
 * wizard runs them after the owner step and before the review.
 */
final class SetupSteps
{
    /**
     * @return list<SetupStep>
     *
     * @throws RuntimeException a listed class is not a setup step, or two have one name or one settings field
     */
    public static function all(): array
    {
        $steps = [];
        $names = [];
        $keys = [];

        foreach ((array) config('anvil.install.steps', []) as $class) {
            $step = is_string($class) && class_exists($class) ? app($class) : null;

            if (! $step instanceof SetupStep) {
                throw new RuntimeException('config(\'anvil.install.steps\') lists something that is not a setup step.');
            }

            $name = $step->name();
            $key = $step->settingsKey();

            if (in_array($name, ['welcome', 'database', 'owner', 'done', ...$names], true) || preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $name) !== 1) {
                throw new RuntimeException('The setup step "'.$name.'" needs a name of its own (lower-case letters, digits and dashes).');
            }

            if (in_array($key, ['database', 'timezone', ...$keys], true)) {
                throw new RuntimeException('The setup step "'.$name.'" needs a settings field of its own.');
            }

            $steps[] = $step;
            $names[] = $name;
            $keys[] = $key;
        }

        return $steps;
    }

    /** The product's step of this name, or null. */
    public static function named(string $name): ?SetupStep
    {
        foreach (self::all() as $step) {
            if ($step->name() === $name) {
                return $step;
            }
        }

        return null;
    }

    /** @return list<string> the steps' names, in order */
    public static function names(): array
    {
        return array_map(static fn (SetupStep $step): string => $step->name(), self::all());
    }

    /**
     * The settings.json fields the steps save, each with its step, in order.
     *
     * @return array<string, SetupStep>
     */
    public static function settingFields(): array
    {
        $fields = [];

        foreach (self::all() as $step) {
            $fields[$step->settingsKey()] = $step;
        }

        return $fields;
    }
}
