<?php

namespace App\Ledger;

use App\Models\LedgerEntry;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * What the journal and an entry's page call an entry's source, and where it
 * links (the invoicing plan's framework ask 12): a later version registers
 * each source type it posts from (from its service provider; one instance
 * lives in the container), so the ledger's pages name "Invoice INV-1045" and
 * link to the invoice without knowing invoices.
 *
 * A source type is registered with:
 *  - names: a function from a list of source ids to each id's words,
 *    ['before' => 'Invoice', 'name' => 'INV-1045'], read in one query;
 *  - route: the name of the route of the source's page, taking the id, or
 *    null when it has none (then the words are drawn without a link);
 *  - kind: what the source is called in a sentence ("invoice");
 *  - correctedBy: how an entry from it is put right ("by a void or a credit
 *    note"), said on the entry's page in place of Reverse;
 *  - reversible: a function from an entry's id to whether the source's own
 *    correction is reversing that entry right now (its void, made by the
 *    source's service). The ledger refuses every other reversal of an entry
 *    a registered source posted, and every reversal of such an entry's
 *    reversal (Checks\EntriesCorrectedFromTheirDocument); with none given,
 *    no reversal of the source's entries is allowed.
 *
 * A reversal of an entry from a registered source is named after it: "Void
 * of INV-1049" (the words a registration gives for its reversal). Journal
 * drafts, the opening entry and the reversal of a journal entry are the
 * ledger's own and are not registered.
 */
final class EntrySources
{
    /** @var array<string, array{names: Closure(list<int>): array<int, array{before: string, name: string}>, route: string|null, kind: string, correctedBy: string, reversed: string, reversible: (Closure(int): bool)|null}> */
    private array $sources = [];

    /**
     * @param  Closure(list<int>): array<int, array{before: string, name: string}>  $names
     * @param  string  $reversed  the words before the name on its reversal ("Void of")
     * @param  (Closure(int): bool)|null  $reversible  whether the source's own correction is reversing the entry now
     */
    public function register(string $type, Closure $names, ?string $route, string $kind, string $correctedBy, string $reversed = 'Void of', ?Closure $reversible = null): void
    {
        $this->sources[$type] = ['names' => $names, 'route' => $route, 'kind' => $kind, 'correctedBy' => $correctedBy, 'reversed' => $reversed, 'reversible' => $reversible];
    }

    /**
     * Whether an entry a registered source posted may be reversed now: only
     * while the source's own correction (its void) reverses that very entry.
     * False for a source that gave no such function.
     */
    public function mayReverse(string $type, int $entryId): bool
    {
        $reversible = $this->sources[$type]['reversible'] ?? null;

        return $reversible !== null && ($reversible)($entryId) === true;
    }

    public function isRegistered(?string $type): bool
    {
        return $type !== null && isset($this->sources[$type]);
    }

    /**
     * What each entry's source is called, for the entries given (read in a
     * few queries whatever their number); an entry whose source is not
     * registered is left out.
     *
     * @param  iterable<LedgerEntry>  $entries
     * @return array<int, array{before: string, name: string, url: string|null, kind: string, correctedBy: string, reversal: bool}> entry id => its source
     */
    public function describe(iterable $entries): array
    {
        $wanted = [];
        $reversals = [];

        foreach ($entries as $entry) {
            if ($entry->source_type === Reversal::SOURCE_TYPE && $entry->reverses_entry_id !== null) {
                $reversals[$entry->id] = (int) $entry->reverses_entry_id;
            } elseif ($this->isRegistered($entry->source_type)) {
                $wanted[$entry->id] = [$entry->source_type, (int) $entry->source_id];
            }
        }

        if ($reversals !== []) {
            $originals = DB::table('ledger_entries')->whereIn('id', array_values(array_unique($reversals)))->orderBy('id')->get(['id', 'source_type', 'source_id'])->keyBy('id');

            foreach ($reversals as $entryId => $originalId) {
                $original = $originals->get($originalId);

                if ($original !== null && $this->isRegistered($original->source_type)) {
                    $wanted[$entryId] = [(string) $original->source_type, (int) $original->source_id, true];
                }
            }
        }

        $ids = [];

        foreach ($wanted as [$type, $id]) {
            $ids[$type][] = $id;
        }

        $names = [];

        foreach ($ids as $type => $list) {
            $names[$type] = ($this->sources[$type]['names'])(array_values(array_unique($list)));
        }

        $described = [];

        foreach ($wanted as $entryId => $source) {
            [$type, $id] = $source;
            $reversal = $source[2] ?? false;
            $name = $names[$type][$id] ?? null;

            if ($name === null) {
                continue;
            }

            $registered = $this->sources[$type];
            $described[$entryId] = [
                'before' => $reversal ? $registered['reversed'] : $name['before'],
                'name' => $name['name'],
                'url' => $registered['route'] !== null && Route::has($registered['route']) ? route($registered['route'], $id) : null,
                'kind' => $registered['kind'],
                'correctedBy' => $registered['correctedBy'],
                'reversal' => $reversal,
            ];
        }

        return $described;
    }
}
