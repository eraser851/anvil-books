<?php

namespace App\Invoicing;

use App\Ledger\Numbering;
use App\Ledger\Refused;
use App\Ledger\Sequences;
use App\Models\Sequence;

/**
 * Invoicing's numbering (the invoicing plan's section C and V6): invoices
 * from "INV-" and credit notes from "CN-", four digits, never restarting,
 * each number given when the document is issued (never to a draft), and
 * carried-in credits from their own short sequence, "CI-" (approved December
 * 19, 2026), given when one is entered (CarriedIn), and estimates from
 * "EST-" (App\Estimates\Estimates), given when one is issued, all through
 * the ledger's public numbering service, so the rule is the same gapless,
 * locked one. The prefixes are fixed (section K: numbers are a fixed prefix
 * and digits, so a unique key never meets a case-insensitive comparison).
 *
 * The documents' entries are numbered from the ledger's own "J-" sequence
 * (the plan's framework ask 5), so no entry kind is mapped here.
 */
final class DocumentNumbers
{
    public const INVOICE = 'invoice';

    public const CREDIT_NOTE = 'credit_note';

    public const CARRIED_IN_CREDIT = 'carried_in_credit';

    public const ESTIMATE = 'estimate';

    /** Each document sequence: key => [prefix, padding]. */
    public const SEQUENCES = [
        self::INVOICE => ['INV-', 4],
        self::CREDIT_NOTE => ['CN-', 4],
        self::CARRIED_IN_CREDIT => ['CI-', 4],
        self::ESTIMATE => ['EST-', 4],
    ];

    public function __construct(private readonly Numbering $numbering) {}

    /** Add the four sequences to the install's list (from the service provider). */
    public static function define(Sequences $sequences): void
    {
        foreach (self::SEQUENCES as $key => [$prefix, $padding]) {
            $sequences->define($key, $prefix, $padding, false);
        }
    }

    /**
     * Take the next number of a document sequence ("INV-1045"), inside the
     * caller's transaction: the sequence's row stays locked until it ends, and
     * the number goes back if it is rolled back. Only issuing a document or an estimate and
     * entering a carried-in credit call this.
     */
    public function next(string $key): string
    {
        return $this->numbering->next(self::known($key));
    }

    /**
     * Lock a document sequence's row without taking a number, for a writer
     * that will also hold the ledger: every sequence comes before the ledger
     * in the lock order. Inside the caller's transaction.
     */
    public function hold(string $key): void
    {
        $this->numbering->holdSequence(self::known($key));
    }

    /** The number the next invoice, credit note, carried-in credit or estimate would take, without taking it (for a screen). */
    public function peek(string $key): string
    {
        return $this->numbering->peek(self::known($key));
    }

    /**
     * Set the next number forward (Settings › Invoicing): "set the next
     * invoice number to 1045" makes the next invoice INV-1045. Forward only;
     * one history line.
     *
     * @throws Refused nothing was written
     */
    public function setNext(string $key, int $next): Sequence
    {
        return $this->numbering->setNext(self::known($key), $next);
    }

    private static function known(string $key): string
    {
        if (! isset(self::SEQUENCES[$key])) {
            throw new \InvalidArgumentException("\"{$key}\" is not a document sequence.");
        }

        return $key;
    }
}
