<?php

namespace App\Http\Controllers;

use Anvil\Platform\Backup\KeyCopy;
use App\Ledger\Lock;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * The first page after signing in: Home, as the approved 0.6 mockups draw it for a
 * new install (mockups/books-0.6, home-new). Three small cards say where the books
 * stand (the entries posted, the accounts in the chart, the date the books are closed
 * through), then the three first steps.
 *
 * A step's button shows only once its page exists, so Home never links to a page
 * that is not built: the ledger's screens give these route names to their pages,
 * "opening" (the opening balances), "contacts" and "journal.create" (a new journal
 * entry). Until then the step is listed without a button, and a notice says the
 * pages are on their way.
 *
 * The owner (and no one else) is reminded here about backups until they are
 * set up: no backup key yet, or a key file whose copy has not been confirmed
 * (see Anvil\Platform\Backup\KeyCopy). The desktop app has no terminal, so this is where a
 * desktop owner is told.
 */
class HomeController extends Controller
{
    /** The first steps, in order: words, and the route and button of its page. */
    private const FIRST_STEPS = [
        [
            'title' => 'Enter your opening balances',
            'text' => 'Your books start on the date of the opening entry, usually the first day of your fiscal year. Every balance you bring from before goes into that one entry.',
            'route' => 'opening',
            'button' => 'Opening balances',
        ],
        [
            'title' => 'Add your customers and vendors',
            'text' => 'A line on receivables or payables names one, so you can see who owes what.',
            'route' => 'contacts',
            'button' => 'Contacts',
        ],
        [
            'title' => 'Post your first journal entry',
            'text' => 'Date, memo, and two or more lines whose debits equal their credits.',
            'route' => 'journal.create',
            'button' => 'New journal entry',
        ],
    ];

    public function __invoke(KeyCopy $copy, Lock $lock): View
    {
        $steps = array_map(static fn (array $step): array => [...$step, 'exists' => Route::has($step['route'])], self::FIRST_STEPS);

        return view('home', [
            'entries' => self::orNothing(static fn (): int => LedgerEntry::query()->count()) ?? 0,
            'accounts' => self::orNothing(static fn (): int => LedgerAccount::query()->count()) ?? 0,
            'closedThrough' => self::orNothing(static fn (): ?string => $lock->closedThrough()),
            'steps' => $steps,
            'stepsWaiting' => in_array(false, array_column($steps, 'exists'), true),
            'backupReminder' => Gate::allows('manage-backups') ? $copy->reminder() : null,
        ]);
    }

    /**
     * A figure for the cards, or null when the ledger's tables cannot be read (a
     * database not yet migrated): Home still opens, and says nothing is there yet.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    private static function orNothing(Closure $read): mixed
    {
        try {
            return $read();
        } catch (QueryException) {
            return null;
        }
    }
}
