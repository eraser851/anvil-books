<?php

namespace App\History;

use App\Models\HistoryEntry;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/** One record as its Kind tells it: its values before and after, the names behind its ids, and links to what it is about. */
final class Record
{
    public readonly Values $was;

    public readonly Values $is;

    public function __construct(public readonly HistoryEntry $entry, public readonly Names $names)
    {
        $this->was = new Values((array) $entry->old_values, $names);
        $this->is = new Values((array) $entry->new_values, $names);
    }

    public function id(): ?int
    {
        return $this->entry->subject_id;
    }

    /** The row of what the record is about, as it is today; null when it is gone. */
    public function subject(string $of): ?object
    {
        return $this->names->get($of, $this->id());
    }

    /** The name of a contact by its id, today's; nothing when there is none. */
    public function contactName(int|string|null $id): string
    {
        return (string) $this->names->get('contact', $id === null ? null : (int) $id)?->name;
    }

    /** The value after the change, or before it where the record holds no later one (something discarded). */
    public function any(): Values
    {
        return $this->entry->new_values === null ? $this->was : $this->is;
    }

    /**
     * What changed of one value, or null when it did not.
     *
     * @param  Closure(Values): string  $say
     */
    public function change(string $label, string $key, Closure $say): ?Row
    {
        $before = $say($this->was);
        $after = $say($this->is);

        if ($this->was->raw($key) === $this->is->raw($key)) {
            $this->was->leave($key);
            $this->is->leave($key);

            return null;
        }

        return $before === $after ? null : Row::change($label, $before, $after);
    }

    /**
     * What changed of several: label => [key, how it is said].
     *
     * @param  array<string, array{string, Closure(Values): string}>  $of
     * @return list<Row|null>
     */
    public function changes(array $of): array
    {
        return array_map(fn (string $label): ?Row => $this->change($label, ...$of[$label]), array_keys($of));
    }

    /**
     * What changed of the lines of a draft or a schedule, by their place: "Line 1, quantity". A line that came or went is told by all it says.
     *
     * @param  array<string, array{string, Closure(Values): string}>  $of  label => [key, how it is said]
     * @return list<Row>
     */
    public function lineChanges(array $of): array
    {
        $before = $this->was->each('lines');
        $after = $this->is->each('lines');
        $rows = [];

        for ($place = 0; $place < max(count($before), count($after)); $place++) {
            $was = $before[$place] ?? null;
            $is = $after[$place] ?? null;

            foreach ($of as $label => [$key, $say]) {
                $said = [$was === null ? '' : $say($was), $is === null ? '' : $say($is)];

                if ($was !== null && $is !== null && $was->raw($key) === $is->raw($key)) {
                    $was->leave($key);
                    $is->leave($key);
                } elseif ($said[0] !== $said[1] && ! (($was === null || $is === null) && in_array('No', $said, true))) {
                    $rows[] = Row::change('Line '.($place + 1).', '.lcfirst($label), ...$said);
                }
            }
        }

        return $rows;
    }

    /**
     * Each line on a row of its own: "Line 1".
     *
     * @param  Closure(Values): string  $say
     * @return list<Row>
     */
    public function lines(Values $of, Closure $say): array
    {
        $rows = [];

        foreach ($of->each('lines') as $place => $line) {
            $rows[] = new Row('Line '.($place + 1), $say($line));
        }

        return $rows;
    }

    /** What the record is about, linked to its page when it has one that whoever reads may open. */
    public function link(string $label, string $text, string $route, int|string|null $id = null): ?Row
    {
        return $text === '' ? null : new Row($label, $text, null, self::page($route, $id ?? $this->id()));
    }

    /** An entry by its number, linked to its page. */
    public function entryNumbered(string $label, Values $of, string $key): Row
    {
        $number = $of->text($key);

        return new Row($label, $number, null, self::page('journal.entry', $this->names->get('entry numbered', $number)?->id));
    }

    /** The address of a page, or null when whoever reads may not open it. */
    private static function page(string $route, int|string|null $id): ?string
    {
        $page = Route::getRoutes()->getByName($route);

        $ofOne = $page?->parameterNames() !== [];

        if ($page === null || ($ofOne && $id === null)) {
            return null;
        }

        foreach ($page->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:') && Gate::denies(substr($middleware, 4))) {
                return null;
            }
        }

        return $ofOne ? route($route, $id) : route($route);
    }
}
