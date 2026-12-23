<?php

namespace Anvil\Platform\Statements\Ofx;

/**
 * One group of an OFX file, such as LEDGERBAL: the groups in it, and the first
 * value it gives under each name.
 *
 * @internal
 */
final class OfxElement
{
    /** @var list<OfxElement> */
    public array $children = [];

    /** @var array<string, string> */
    public array $values = [];

    /**
     * For a statement (STMTRS or CCSTMTRS): its lines, each the values the
     * reader uses by name, with where it stands under OfxParser::NUMBER and
     * OfxParser::FILE_LINE.
     *
     * @var list<array<string, string|int>>
     */
    public array $transactions = [];

    /** For a statement: how many pending lines it lists. */
    public int $pending = 0;

    public function __construct(
        public readonly string $name,
        public readonly int $fileLine,
    ) {}

    public function child(string $name): ?self
    {
        foreach ($this->children as $child) {
            if ($child->name === $name) {
                return $child;
            }
        }

        return null;
    }

    /** The value under a name, or under a path such as "LEDGERBAL/BALAMT"; null when it is not there or is empty. */
    public function get(string $path): ?string
    {
        $names = explode('/', $path);
        $value = array_pop($names);
        $element = $this;

        foreach ($names as $name) {
            $element = $element->child($name);

            if ($element === null) {
                return null;
            }
        }

        return ($element->values[$value] ?? '') === '' ? null : $element->values[$value];
    }

    /**
     * Every group with one of these names below this one, in the file's order.
     *
     * @return list<OfxElement>
     */
    public function all(string ...$names): array
    {
        $found = [];

        foreach ($this->children as $child) {
            if (in_array($child->name, $names, true)) {
                $found[] = $child;
            }

            array_push($found, ...$child->all(...$names));
        }

        return $found;
    }
}
