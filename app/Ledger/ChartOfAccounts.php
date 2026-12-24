<?php

namespace App\Ledger;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Banking\BankStartReading;
use App\Banking\UndepositedFunds;
use App\Expenses\ExpenseAccounts;
use App\History\Action;
use App\History\History;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The chart of accounts (the framework plan's section D, F13): adding an
 * account, changing it, retiring it and bringing it back. There is no
 * deleting: an account with lines is kept by the lines' foreign key, and one
 * without is retired like any other.
 *
 * The rules, each refused with a named reason and nothing written:
 * - a code of 3 to 6 digits, used once (code_invalid, code_used);
 * - a name of 1 to 120 characters (name_required, too_long);
 * - a type from the five and a subtype of that type (unknown_type,
 *   unknown_subtype, subtype_mismatch);
 * - the type, and whether the account counts down (contra), fixed once the
 *   account has a line (type_fixed); the name, code, subtype, description
 *   and role change at any time, and the history keeps each change;
 * - a role from the fixed list on an account of its type (unknown_role,
 *   role_type_mismatch). Giving an account a role another account holds
 *   moves the role: one account holds each role. A role is moved, never
 *   just taken away (role_cannot_be_dropped). Receivables and payables move
 *   only to an account with no lines yet, so every line on them names a
 *   contact (role_needs_unused_account);
 * - retiring refused while the account holds a role (retire_role_held) or has
 *   a balance (retire_with_balance): its balance on the later of today and
 *   its last line's date, income and expense counted from that date's fiscal
 *   year start, as the trial balance counts them.
 *
 * A field is given as ['code' => '6070', 'name' => ..., 'type' => 'expense',
 * 'subtype' => 'expense', 'contra' => false, 'role' => null, 'description' =>
 * null]; for a change only the fields that change. Contra defaults to the
 * subtype's usual (accumulated depreciation and owner's draws count down).
 *
 * Each write is one history line (two in one batch when a role moves: the
 * account that gave it up and the one that took it). Each method joins the
 * caller's database transaction when one is open; the ones that read lines
 * (a type change, a role move, retiring) hold the ledger's writer lock, so a
 * posting cannot slip in between the check and the change.
 */
final class ChartOfAccounts
{
    public const NAME_MAX = 120;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly FiscalYear $fiscalYear,
        private readonly BankStartReading $bankStarts,
        private readonly UndepositedFunds $undeposited,
    ) {}

    /**
     * Add an account.
     *
     * @param  array{code: string, name: string, type: string, subtype: string, contra?: bool|null, role?: string|null, description?: string|null}  $fields
     *
     * @throws Refused nothing was written
     */
    public function create(array $fields, ?string $batch = null): LedgerAccount
    {
        // An account made with a role takes it from its holder: that is a change to the holder, under the ledger's lock as change() is.
        return $this->guarded(trim((string) ($fields['role'] ?? '')) !== '', function () use ($fields, $batch): LedgerAccount {
            $values = $this->normalised($fields, null);
            $refusals = $this->refusals($values, null);

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $batch ??= $values['role'] !== null ? History::batch() : null;
            $this->releaseRole($values['role'], null, $batch);

            $account = LedgerAccount::query()->create($values + ['retired_at' => null]);
            History::record(Action::ACCOUNT_CREATED, Action::SUBJECT_ACCOUNT, $account->id, null, self::describe($account), $batch);

            return $account;
        });
    }

    /**
     * Change an account: any of its code, name, type, subtype, contra,
     * role and description. Nothing changed, nothing written.
     *
     * @param  array{code?: string, name?: string, type?: string, subtype?: string, contra?: bool, role?: string|null, description?: string|null}  $fields
     *
     * @throws Refused nothing was written
     */
    public function change(LedgerAccount|int $account, array $fields): LedgerAccount
    {
        return $this->guarded(true, function () use ($account, $fields): LedgerAccount {
            $account = $this->find($account, lock: true);
            $values = $this->normalised($fields, $account);
            $changed = array_filter($values, static fn (mixed $value, string $key): bool => $account->getAttribute($key) !== $value, ARRAY_FILTER_USE_BOTH);

            if ($changed === []) {
                return $account;
            }

            $refusals = $this->refusals($values, $account);

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $before = array_intersect_key(self::describe($account), $changed);
            $batch = isset($changed['role']) ? History::batch() : null;
            $this->releaseRole($changed['role'] ?? null, $account, $batch);

            $account->fill($changed)->save();
            History::record(Action::ACCOUNT_CHANGED, Action::SUBJECT_ACCOUNT, $account->id, $before, array_intersect_key(self::describe($account), $changed), $batch);

            return $account;
        });
    }

    /**
     * Retire an account: it takes no new lines from today and stays on every
     * report for the dates it had lines. Retiring a retired account changes nothing.
     * Refused while it holds a role, has a balance, or has a bank start that stands.
     *
     * @throws Refused nothing was written
     */
    public function retire(LedgerAccount|int $account): LedgerAccount
    {
        return DB::transaction(function () use ($account): LedgerAccount {
            $this->numbering->holdLedger();
            $account = $this->find($account, lock: true);

            if ($account->isRetired()) {
                return $account;
            }

            $refusals = [];

            if ($account->role !== null) {
                $refusals[] = Refusal::of(Reasons::RETIRE_ROLE_HELD, sprintf(
                    '%s %s holds the role %s. Move the role to another account first, then retire it.',
                    $account->code,
                    $account->name,
                    Chart::ROLE_LABELS[$account->role],
                ));
            }

            $start = $this->bankStarts->standing($account->id);

            if ($start !== null) {
                $refusals[] = Refusal::of(Reasons::RETIRE_BANK_START_STANDS, sprintf(
                    '%s %s has a bank start, dated %s. Take the bank start off first, then retire it.',
                    $account->code,
                    $account->name,
                    Dates::words(Dates::plain($start->start_date)),
                ));
            }

            [$balance, $on] = $this->retiringBalance($account);

            if (! $balance->isZero()) {
                $refusals[] = Refusal::of(Reasons::RETIRE_WITH_BALANCE, sprintf(
                    '%s wasn\'t retired. It has a balance of %s on %s. Move the balance to another account with a journal entry, then retire it.',
                    $account->name,
                    $balance->formatUnsigned(),
                    Dates::words($on),
                ));
            }

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $account->forceFill(['retired_at' => Clock::utc()])->save();
            History::record(Action::ACCOUNT_RETIRED, Action::SUBJECT_ACCOUNT, $account->id, ['retired_at' => null], ['retired_at' => $account->retired_at?->format('Y-m-d H:i:s')]);

            return $account;
        });
    }

    /** Bring a retired account back: it takes lines again. One that is not retired is left as it is. */
    public function restore(LedgerAccount|int $account): LedgerAccount
    {
        return DB::transaction(function () use ($account): LedgerAccount {
            $account = $this->find($account, lock: true);

            if (! $account->isRetired()) {
                return $account;
            }

            $before = ['retired_at' => $account->retired_at?->format('Y-m-d H:i:s')];
            $account->forceFill(['retired_at' => null])->save();
            History::record(Action::ACCOUNT_RESTORED, Action::SUBJECT_ACCOUNT, $account->id, $before, ['retired_at' => null]);

            return $account;
        });
    }

    /** Whether any line, of any entry, names the account. */
    public function hasLines(LedgerAccount|int $account): bool
    {
        return LedgerLine::query()->where('account_id', $account instanceof LedgerAccount ? $account->id : $account)->exists();
    }

    /**
     * Every refusal adding or changing an account to these values would meet
     * (CSV import previews ask the same). $values are normalised fields: every
     * key present.
     *
     * @param  array{code: string, name: string, type: string, subtype: string, contra: bool, role: string|null, description: string|null}  $values
     * @return list<Refusal>
     */
    public function refusals(array $values, ?LedgerAccount $existing): array
    {
        $refusals = [];

        if (! Chart::isCode($values['code'])) {
            $refusals[] = Refusal::of(Reasons::CODE_INVALID, sprintf('A code is 3 to 6 digits; "%s" is not.', $values['code']));
        } else {
            $holder = LedgerAccount::query()->where('code', $values['code'])->when($existing !== null, static fn ($query) => $query->whereKeyNot($existing->id))->first();

            if ($holder !== null) {
                $refusals[] = Refusal::of(Reasons::CODE_USED, "Code {$values['code']} is already {$holder->code} {$holder->name}. Each code is used once.");
            }
        }

        if ($values['name'] === '') {
            $refusals[] = Refusal::of(Reasons::NAME_REQUIRED, 'Give the account a name.');
        } elseif (mb_strlen($values['name']) > self::NAME_MAX) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'An account\'s name is at most '.self::NAME_MAX.' characters.');
        }

        $typeKnown = isset(Chart::TYPES[$values['type']]);

        if (! $typeKnown) {
            $refusals[] = Refusal::of(Reasons::UNKNOWN_TYPE, sprintf('"%s" is not a type: the type is asset, liability, equity, income or expense.', $values['type']));
        }

        if (! isset(Chart::SUBTYPES[$values['subtype']])) {
            $refusals[] = Refusal::of(Reasons::UNKNOWN_SUBTYPE, sprintf('"%s" is not one of the subtypes.', $values['subtype']));
        } elseif ($typeKnown && ! Chart::subtypeFits($values['type'], $values['subtype'])) {
            $refusals[] = Refusal::of(Reasons::SUBTYPE_MISMATCH, sprintf(
                '%s is %s subtype; %s can\'t take it.',
                Chart::SUBTYPE_LABELS[$values['subtype']],
                Chart::aType(Chart::SUBTYPES[$values['subtype']]),
                Chart::aType($values['type']),
            ));
        }

        if ($existing !== null && ($existing->type !== $values['type'] || $existing->contra !== $values['contra']) && $this->hasLines($existing)) {
            $refusals[] = Refusal::of(Reasons::TYPE_FIXED, $existing->type !== $values['type']
                ? 'The type can\'t change: entries are posted to this account.'
                : 'Whether the account counts down can\'t change: entries are posted to this account.');
        }

        // A bank start says what the bank's balance was: it stands only on a bank or card account (the bank
        // import plan, Tony's decision of December 23, 2026). Bank to card, or back, keeps it.
        if ($existing !== null && $existing->subtype !== $values['subtype'] && ! in_array($values['subtype'], ExpenseAccounts::MONEY_SUBTYPES, true)) {
            $start = $this->bankStarts->standing($existing->id);

            if ($start !== null) {
                $refusals[] = Refusal::of(Reasons::KIND_BANK_START_STANDS, sprintf(
                    '%s %s has a bank start, dated %s, so it stays a bank or card account. Take the bank start off first.',
                    $existing->code,
                    $existing->name,
                    Dates::words(Dates::plain($start->start_date)),
                ));
            }
        }

        $refusals = [...$refusals, ...$this->roleRefusals($values, $existing), ...$this->waitingRefusals($values, $existing)];

        return $refusals;
    }

    /**
     * The fields as they will be stored: trimmed, with the account's own
     * values for those not given, and contra from the subtype when a new
     * account gives none.
     *
     * @param  array<string, mixed>  $fields
     * @return array{code: string, name: string, type: string, subtype: string, contra: bool, role: string|null, description: string|null}
     */
    public function normalised(array $fields, ?LedgerAccount $existing): array
    {
        $text = static fn (mixed $value): string => trim((string) $value);
        $optional = static fn (mixed $value): ?string => $value === null || trim((string) $value) === '' ? null : trim((string) $value);

        $subtype = array_key_exists('subtype', $fields) ? $text($fields['subtype']) : (string) $existing?->subtype;

        return [
            'code' => array_key_exists('code', $fields) ? $text($fields['code']) : (string) $existing?->code,
            'name' => array_key_exists('name', $fields) ? $text($fields['name']) : (string) $existing?->name,
            'type' => array_key_exists('type', $fields) ? $text($fields['type']) : (string) $existing?->type,
            'subtype' => $subtype,
            'contra' => array_key_exists('contra', $fields) && $fields['contra'] !== null
                ? (bool) $fields['contra']
                : ($existing !== null ? $existing->contra : in_array($subtype, Chart::CONTRA_SUBTYPES, true)),
            'role' => array_key_exists('role', $fields) ? $optional($fields['role']) : $existing?->role,
            'description' => array_key_exists('description', $fields) ? $optional($fields['description']) : $existing?->description,
        ];
    }

    /**
     * What the history keeps of an account.
     *
     * @return array<string, mixed>
     */
    public static function describe(LedgerAccount $account): array
    {
        return [
            'code' => $account->code,
            'name' => $account->name,
            'type' => $account->type,
            'subtype' => $account->subtype,
            'contra' => $account->contra,
            'role' => $account->role,
            'description' => $account->description,
        ];
    }

    /**
     * @param  array{code: string, name: string, type: string, subtype: string, contra: bool, role: string|null, description: string|null}  $values
     * @return list<Refusal>
     */
    private function roleRefusals(array $values, ?LedgerAccount $existing): array
    {
        $role = $values['role'];

        if ($existing?->role !== null && $role !== $existing->role) {
            return [Refusal::of(Reasons::ROLE_CANNOT_BE_DROPPED, sprintf(
                '%s %s holds the role %s. A role moves to another account; give it to that account instead of taking it away here.',
                $existing->code,
                $existing->name,
                Chart::ROLE_LABELS[$existing->role],
            ))];
        }

        if ($role === null || $role === $existing?->role) {
            if ($role !== null && isset(Chart::TYPES[$values['type']]) && Chart::ROLES[$role] !== $values['type']) {
                return [Refusal::of(Reasons::ROLE_TYPE_MISMATCH, sprintf('The role %s needs %s account.', Chart::ROLE_LABELS[$role], Chart::aType(Chart::ROLES[$role])))];
            }

            return [];
        }

        if (! isset(Chart::ROLES[$role])) {
            return [Refusal::of(Reasons::UNKNOWN_ROLE, sprintf('"%s" is not one of the roles.', $role))];
        }

        $refusals = [];

        if (isset(Chart::TYPES[$values['type']]) && Chart::ROLES[$role] !== $values['type']) {
            $refusals[] = Refusal::of(Reasons::ROLE_TYPE_MISMATCH, sprintf('The role %s needs %s account.', Chart::ROLE_LABELS[$role], Chart::aType(Chart::ROLES[$role])));
        }

        if ($existing !== null && in_array($role, Chart::ROLES_THAT_NEED_A_CONTACT, true) && $this->hasLines($existing)) {
            $refusals[] = Refusal::of(Reasons::ROLE_NEEDS_UNUSED_ACCOUNT, sprintf(
                '%s moves only to an account with no lines yet, so that every line on it names a contact; %s %s has lines.',
                Chart::ROLE_LABELS[$role],
                $existing->code,
                $existing->name,
            ));
        }

        return $refusals;
    }

    /** Take a role from the account that holds it (not $taker), with its own history line. */
    /**
     * Customers' payments that wait in undeposited funds stay where a deposit can find them (the bank import plan's
     * ruling R29): while any waits, the role does not move to another account, and its account does not become a
     * bank or card account. Both would leave the payments in an account no deposit takes them from.
     *
     * @param  array{code: string, name: string, type: string, subtype: string, contra: bool, role: string|null, description: string|null}  $values
     * @return list<Refusal>
     */
    private function waitingRefusals(array $values, ?LedgerAccount $existing): array
    {
        $role = 'undeposited_funds';
        $holds = $existing?->role === $role;

        if ($values['role'] === $role && ! $holds) {
            $holder = LedgerAccount::query()->where('role', $role)->when($existing !== null, static fn ($query) => $query->whereKeyNot($existing->id))->first();
            // A holder that is itself a bank or card account has nothing waiting: money in it is in the bank already.
            $account = $holder !== null && ! in_array($holder->subtype, ExpenseAccounts::MONEY_SUBTYPES, true) ? $holder : null;
            $what = 'so the role stays with it';
        } elseif ($holds && $existing->subtype !== $values['subtype'] && in_array($values['subtype'], ExpenseAccounts::MONEY_SUBTYPES, true)) {
            $account = $existing;
            $what = 'so it can\'t become a bank or card account';
        } else {
            return [];
        }

        $waiting = $account === null ? 0 : $this->undeposited->waitingIn($account);

        return $waiting === 0 ? [] : [Refusal::of(Reasons::PAYMENTS_WAIT_IN_ACCOUNT, sprintf(
            '%s in %s %s, %s. Deposit %s, or void %s, first.',
            $waiting === 1 ? '1 customer\'s payment is waiting' : "{$waiting} customers' payments are waiting",
            $account->code,
            $account->name,
            $what,
            $waiting === 1 ? 'it' : 'them',
            $waiting === 1 ? 'it' : 'them',
        ))];
    }

    private function releaseRole(?string $role, ?LedgerAccount $taker, ?string $batch): void
    {
        if ($role === null) {
            return;
        }

        $holder = LedgerAccount::query()->where('role', $role)->when($taker !== null, static fn ($query) => $query->whereKeyNot($taker->id))->lockForUpdate()->first();

        if ($holder === null) {
            return;
        }

        $holder->forceFill(['role' => null])->save();
        History::record(Action::ACCOUNT_CHANGED, Action::SUBJECT_ACCOUNT, $holder->id, ['role' => $role], ['role' => null], $batch);
    }

    /**
     * The balance retiring looks at, and its date: the later of today and the
     * account's last line, income and expense from that date's fiscal year
     * start. A plain amount on the account's own side, or the other side's
     * shown as it is (the sign does not matter here, only zero).
     *
     * @return array{0: Money, 1: string}
     */
    private function retiringBalance(LedgerAccount $account): array
    {
        $today = Clock::date();
        $last = LedgerLine::query()->where('account_id', $account->id)->max('entry_date');
        $on = $last !== null && Dates::plain((string) $last) > $today ? Dates::plain((string) $last) : $today;

        $query = LedgerLine::query()->where('account_id', $account->id)->where('entry_date', '<=', $on);

        if (in_array($account->type, ['income', 'expense'], true)) {
            $query->where('entry_date', '>=', $this->fiscalYear->start($this->fiscalYear->of($on)));
        }

        $sum = Money::ofMinor((string) ($query->sum('amount_minor') ?? 0));

        return [$account->normalSide() === Chart::DEBIT ? $sum : $sum->negated(), $on];
    }

    private function find(LedgerAccount|int $account, bool $lock = false): LedgerAccount
    {
        $id = $account instanceof LedgerAccount ? $account->id : $account;

        return LedgerAccount::query()->whereKey($id)->when($lock, static fn ($query) => $query->lockForUpdate())->firstOrFail();
    }

    /**
     * Run a write in a transaction (a change under the ledger's writer lock,
     * since it may read the account's lines), turning a code or role taken by
     * someone else in the meantime into a refusal.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function guarded(bool $holdLedger, callable $write): mixed
    {
        try {
            return DB::transaction(function () use ($holdLedger, $write): mixed {
                if ($holdLedger) {
                    $this->numbering->holdLedger();
                }

                return $write();
            });
        } catch (UniqueConstraintViolationException) {
            throw Refused::because(Reasons::CODE_USED, 'Another account took that code or role a moment ago. Try again.');
        }
    }
}
