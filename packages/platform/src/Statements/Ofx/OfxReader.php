<?php

namespace Anvil\Platform\Statements\Ofx;

use Anvil\Core\Currency;
use Anvil\Platform\Statements\AccountStatement;
use Anvil\Platform\Statements\ReadLimits;
use Anvil\Platform\Statements\StatementAccount;
use Anvil\Platform\Statements\StatementAmount;
use Anvil\Platform\Statements\StatementFile;
use Anvil\Platform\Statements\StatementLine;
use Anvil\Platform\Statements\StatementRefusal;
use Anvil\Platform\Statements\StatementRefused;

/**
 * Reads the bank and credit card statements in an OFX or QFX file, one for
 * each account in it.
 *
 * A line's date is the first eight digits of its posted date, the day as the
 * bank wrote it: no time or time zone moves it. Its description is NAME, or
 * the payee's name, or the memo when the bank gives no name.
 *
 * @internal
 */
final class OfxReader
{
    /**
     * @param  string  $text  UTF-8, with LF line ends
     * @param  int  $start  where the first <OFX> tag begins
     *
     * @throws StatementRefused
     */
    public function read(string $text, int $start, string $encoding, ReadLimits $limits, Currency $currency): StatementFile
    {
        $parser = new OfxParser;
        $root = $parser->parse($text, $start, $limits);

        foreach ($root->all('SONRS') as $signOn) {
            if (self::isError($signOn)) {
                throw StatementRefused::because(StatementRefusal::SIGN_ON_ERROR, text: $signOn->get('STATUS/CODE'));
            }
        }

        if (! $parser->isWhole) {
            throw StatementRefused::because(StatementRefusal::CUT_SHORT);
        }

        $leftOut = [
            StatementFile::INVESTMENT_ACCOUNTS => count($root->all('INVSTMTRS')),
            StatementFile::FAILED_STATEMENTS => 0,
            StatementFile::PENDING_LINES => 0,
            StatementFile::BALANCES_NOT_READ => 0,
        ];
        $statements = [];
        $failedCode = null;

        foreach ($this->responses($root) as [$response, $node]) {
            if ($response !== null && self::isError($response)) {
                // An answer that says it failed and still holds lines: one or the other is wrong.
                if ($node !== null && $node->transactions !== []) {
                    throw StatementRefused::because(StatementRefusal::DAMAGED, fileLine: $response->fileLine);
                }

                $leftOut[StatementFile::FAILED_STATEMENTS]++;
                $failedCode ??= $response->get('STATUS/CODE') ?? '';
            } elseif ($node !== null) {
                $leftOut[StatementFile::PENDING_LINES] += $node->pending;
                $statements[] = $this->statement($node, $currency, $leftOut);
            }
        }

        if ($statements === []) {
            throw match (true) {
                $failedCode !== null => StatementRefused::because(StatementRefusal::STATEMENT_FAILED, text: $failedCode),
                $leftOut[StatementFile::INVESTMENT_ACCOUNTS] > 0 => StatementRefused::because(StatementRefusal::INVESTMENT_ONLY),
                default => StatementRefused::because(StatementRefusal::NO_STATEMENT),
            };
        }

        $signOn = $root->all('SONRS')[0] ?? null;

        return new StatementFile(
            $parser->hasIntuitTags ? StatementFile::QFX : StatementFile::OFX,
            $encoding,
            $statements,
            self::version(substr($text, 0, $start)),
            $signOn?->get('FI/ORG'),
            $signOn?->get('FI/FID') ?? $signOn?->get('INTU.BID'),
            array_filter($leftOut),
        );
    }

    /**
     * Each answer the bank gives (STMTTRNRS or CCSTMTTRNRS), with the statement
     * in it if there is one; and each statement a bank wrote without an answer
     * round it.
     *
     * @return list<array{0: OfxElement|null, 1: OfxElement|null}>
     */
    private function responses(OfxElement $root): array
    {
        $found = [];

        foreach ($root->children as $child) {
            if ($child->name === 'STMTRS' || $child->name === 'CCSTMTRS') {
                $found[] = [null, $child];
            } elseif ($child->name === 'STMTTRNRS' || $child->name === 'CCSTMTTRNRS') {
                $statements = $child->all('STMTRS', 'CCSTMTRS');

                foreach ($statements === [] ? [null] : $statements as $statement) {
                    $found[] = [$child, $statement];
                }
            } else {
                array_push($found, ...$this->responses($child));
            }
        }

        return $found;
    }

    /** @param  array<string, int>  $leftOut */
    private function statement(OfxElement $node, Currency $default, array &$leftOut): AccountStatement
    {
        $isCard = $node->name === 'CCSTMTRS';
        $from = $node->child($isCard ? 'CCACCTFROM' : 'BANKACCTFROM');
        $number = $from?->get('ACCTID');

        if ($from === null || $number === null) {
            throw StatementRefused::because(StatementRefusal::NO_ACCOUNT_NUMBER);
        }

        $code = $node->get('CURDEF');
        $currency = $code !== null && Currency::isCode($code) ? Currency::of($code) : $default;
        $lines = [];
        $debits = ['above' => 0, 'below' => 0];

        foreach ($node->transactions as $values) {
            $line = $this->line($values, $currency);
            $lines[] = $line;

            if ($line->type === 'DEBIT' && $line->amountMinor !== 0) {
                $debits[$line->amountMinor > 0 ? 'above' : 'below']++;
            }
        }

        $balance = $node->get('LEDGERBAL/BALAMT');
        $balanceMinor = $balance === null ? null : StatementAmount::inOfx($balance, $currency);
        $balanceDate = self::date($node->get('LEDGERBAL/DTASOF'));

        if ($balance !== null && ($balanceMinor === null || ($balanceDate === null && $node->get('LEDGERBAL/DTASOF') !== null))) {
            [$balanceMinor, $balanceDate] = [null, null];
            $leftOut[StatementFile::BALANCES_NOT_READ]++;
        }

        return new AccountStatement(
            $isCard ? AccountStatement::CARD : AccountStatement::BANK,
            new StatementAccount($number, $from->get('BANKID'), $from->get('BRANCHID'), $isCard || $from->get('ACCTTYPE') === null ? null : strtoupper($from->get('ACCTTYPE'))),
            $code === null ? null : strtoupper($code),
            self::date($node->get('BANKTRANLIST/DTSTART')),
            self::date($node->get('BANKTRANLIST/DTEND')),
            $balanceMinor,
            $balanceMinor === null ? null : $balanceDate,
            $debits['above'] > 0 && $debits['below'] === 0,
            $lines,
        );
    }

    /** @param  array<string, string|int>  $values */
    private function line(array $values, Currency $currency): StatementLine
    {
        $number = (int) $values[OfxParser::NUMBER];
        $fileLine = (int) $values[OfxParser::FILE_LINE];
        $value = static fn (string $name): ?string => isset($values[$name]) ? (string) $values[$name] : null;

        $date = self::date($value('DTPOSTED'));

        if ($date === null) {
            throw StatementRefused::because(StatementRefusal::DATE_NOT_READ, $fileLine, $number, $value('DTPOSTED'));
        }

        // A line may say its amount is in a currency of its own.
        $own = strtoupper((string) $value('CURSYM'));
        $own = $own === '' || $own === $currency->code ? null : $own;
        $amount = StatementAmount::inOfx((string) $value('TRNAMT'), $own !== null && Currency::isCode($own) ? Currency::of($own) : $currency);

        if ($amount === null) {
            throw StatementRefused::because(StatementRefusal::AMOUNT_NOT_READ, $fileLine, $number, $value('TRNAMT'));
        }

        $description = $value('NAME') ?? $value('PAYEE') ?? $value('EXTDNAME');
        $memo = $value('MEMO');

        if ($description === null) {
            [$description, $memo] = [$memo ?? '', null];
        }

        $correction = strtoupper((string) $value('CORRECTACTION'));

        return new StatementLine(
            number: $number,
            fileLine: $fileLine,
            date: $date,
            amountMinor: $amount,
            description: $description,
            memo: $memo,
            checkNumber: $value('CHECKNUM'),
            bankId: $value('FITID'),
            type: $value('TRNTYPE') === null ? null : strtoupper((string) $value('TRNTYPE')),
            currency: $own,
            // An id to correct with no word for how is read as the milder of the two.
            correction: $correction === StatementLine::DELETE ? StatementLine::DELETE : ($correction !== '' || $value('CORRECTFITID') !== null ? StatementLine::REPLACE : null),
            correctsId: $value('CORRECTFITID'),
        );
    }

    /** The day an OFX date begins with, YYYY-MM-DD, or null when its first eight characters are no real day. */
    private static function date(?string $text): ?string
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})/', (string) $text, $match) !== 1) {
            return null;
        }

        [, $year, $month, $day] = $match;

        return $year >= '1900' && $year <= '2199' && checkdate((int) $month, (int) $day, (int) $year) ? "{$year}-{$month}-{$day}" : null;
    }

    private static function isError(OfxElement $answer): bool
    {
        $severity = strtoupper((string) $answer->get('STATUS/SEVERITY'));
        $code = $answer->get('STATUS/CODE');

        return $severity === 'ERROR' || ($code !== null && ! in_array($code, ['0', '1'], true) && ! in_array($severity, ['INFO', 'WARN'], true));
    }

    /** The version in an OFX 1.x header (VERSION:102) or an OFX 2.x instruction (VERSION="220"). */
    private static function version(string $header): ?string
    {
        return preg_match('/<\?OFX\s[^>]*?\bVERSION\s*=\s*["\'](\d{1,6})["\']/i', $header, $match) === 1
            || preg_match('/(?:^|\s)VERSION\s*:\s*(\d{1,6})/i', $header, $match) === 1 ? $match[1] : null;
    }
}
