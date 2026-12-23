<?php

namespace Anvil\Platform\Statements\Ofx;

use Anvil\Platform\Statements\ReadLimits;
use Anvil\Platform\Statements\StatementRefusal;
use Anvil\Platform\Statements\StatementRefused;
use Anvil\Platform\Statements\TextEncoding;

/**
 * Reads the tags of an OFX file, of both kinds:
 *
 * - OFX 1.x is SGML: a tag that holds a value is mostly not closed
 *   ("<TRNAMT>-12.50" and then the next tag). Some banks close some of them.
 * - OFX 2.x is XML: every tag is closed.
 *
 * One rule reads both: the groups are a known list, each at its level, and any
 * other tag holds a value that runs to the next tag. It is patient with what
 * real banks' files do wrong, where nothing can be lost by it:
 * - a group left open is closed when one of its own level or above begins;
 * - a closing tag with nothing to close is passed over, but for a line's own;
 * - "&" that begins no known escape ("PG&E" as many write it), and "<" that
 *   begins no tag, are kept as they are;
 * - tag names are read in upper case; comments and instructions are skipped.
 *
 * It is strict where a statement line could go missing or two could be read as
 * one: then the file is refused as damaged.
 *
 * It goes through the text once, and holds only the values the reader uses, so
 * its time and memory grow with the file and no faster.
 *
 * @internal
 */
final class OfxParser
{
    public const NUMBER = '#number';

    public const FILE_LINE = '#line';

    private const TRANSACTION = 'STMTTRN';

    private const STATEMENTS = ['STMTRS', 'CCSTMTRS'];

    /** The groups, and how deep each stands. One that begins closes every open one at its level or below. */
    private const LEVELS = [
        'OFX' => 0,
        'SIGNONMSGSRSV1' => 1, 'BANKMSGSRSV1' => 1, 'CREDITCARDMSGSRSV1' => 1, 'INVSTMTMSGSRSV1' => 1, 'SECLISTMSGSRSV1' => 1, 'SIGNUPMSGSRSV1' => 1, 'LOANMSGSRSV1' => 1,
        'SONRS' => 2, 'STMTTRNRS' => 2, 'CCSTMTTRNRS' => 2, 'INVSTMTTRNRS' => 2, 'STMTENDTRNRS' => 2, 'CCSTMTENDTRNRS' => 2, 'ACCTINFOTRNRS' => 2, 'LOANSTMTTRNRS' => 2,
        'STATUS' => 3, 'FI' => 3, 'STMTRS' => 3, 'CCSTMTRS' => 3, 'INVSTMTRS' => 3, 'STMTENDRS' => 3, 'CCSTMTENDRS' => 3, 'ACCTINFORS' => 3, 'LOANSTMTRS' => 3,
        'BANKACCTFROM' => 4, 'CCACCTFROM' => 4, 'INVACCTFROM' => 4, 'BANKTRANLIST' => 4, 'BANKTRANLISTP' => 4, 'INVTRANLIST' => 4, 'INVPOSLIST' => 4, 'INVBAL' => 4, 'LEDGERBAL' => 4, 'AVAILBAL' => 4, 'BALLIST' => 4,
        'STMTTRN' => 5, 'STMTTRNP' => 5, 'BAL' => 5,
        'PAYEE' => 6, 'CURRENCY' => 6, 'ORIGCURRENCY' => 6, 'BANKACCTTO' => 6, 'CCACCTTO' => 6, 'IMAGEDATA' => 6,
    ];

    /** The values the reader uses. Any other is passed over. */
    private const VALUES = [
        'CODE' => true, 'SEVERITY' => true, 'ORG' => true, 'FID' => true, 'INTU.BID' => true,
        'CURDEF' => true, 'BANKID' => true, 'BRANCHID' => true, 'ACCTID' => true, 'ACCTTYPE' => true,
        'DTSTART' => true, 'DTEND' => true, 'BALAMT' => true, 'DTASOF' => true,
        'TRNTYPE' => true, 'DTPOSTED' => true, 'TRNAMT' => true, 'FITID' => true, 'CHECKNUM' => true, 'NAME' => true,
        'EXTDNAME' => true, 'MEMO' => true, 'CORRECTFITID' => true, 'CORRECTACTION' => true, 'CURSYM' => true, 'PAYEE' => true,
    ];

    /** What a statement line has once. Twice means two lines have run together. */
    private const ONCE = ['TRNTYPE' => true, 'DTPOSTED' => true, 'TRNAMT' => true, 'FITID' => true];

    /** What never runs over two lines. When it does, the tag that began the second is lost. */
    private const ON_ONE_LINE = ['TRNTYPE' => true, 'DTPOSTED' => true, 'TRNAMT' => true, 'FITID' => true, 'CHECKNUM' => true, 'ACCTID' => true, 'BANKID' => true];

    /** More groups than this, lines aside, are no statement. */
    private const MOST_GROUPS = 50000;

    /** The longest a tag can be, in bytes, with whatever attributes it has. */
    private const LONGEST_TAG = 250;

    /** Whether every OFX group that begins also ends: false for a file cut short. */
    public bool $isWhole = true;

    /** Whether the file has one of Intuit's own tags, which make it a QFX file. */
    public bool $hasIntuitTags = false;

    private string $text = '';

    /** @var list<OfxElement> */
    private array $stack = [];

    private ?string $pending = null;

    private bool $payeeJustOpened = false;

    private int $groups = 0;

    private int $number = 0;

    private int $line = 1;

    private int $lineCountedTo = 0;

    /**
     * @param  string  $text  UTF-8, with LF line ends
     * @param  int  $start  where the first <OFX> tag begins
     * @return OfxElement a group without a name that holds every OFX group
     *
     * @throws StatementRefused TOO_MANY_LINES, TOO_COMPLEX or DAMAGED
     */
    public function parse(string $text, int $start, ReadLimits $limits): OfxElement
    {
        $this->text = $text;
        $root = new OfxElement('', 1);
        $this->stack = [$root];
        $length = strlen($text);
        $at = $start;
        $value = '';
        $from = $start;
        $close = 0;
        $lost = [];

        while ($at < $length) {
            $open = strpos($text, '<', $at);

            if ($open === false) {
                break;
            }

            // A comment, an instruction, or text that is not to be read as tags.
            foreach (['<!--' => '-->', '<?' => '?>', '<![CDATA[' => ']]>'] as $begins => $ends) {
                if (isset($lost[$ends]) || substr_compare($text, $begins, $open, strlen($begins)) !== 0) {
                    continue;
                }

                $end = strpos($text, $ends, $open + strlen($begins));

                if ($end === false) {
                    // It never ends, nor does any later one: read what follows as tags.
                    $lost[$ends] = true;

                    break;
                }

                $value .= self::unescape(substr($text, $from, $open - $from));
                $value .= $ends === ']]>' ? substr($text, $open + 9, $end - $open - 9) : '';
                $at = $from = $end + strlen($ends);

                continue 2;
            }

            // The next ">" is kept until it is passed, so no stretch is searched twice.
            if ($close !== false && $close < $open) {
                $close = strpos($text, '>', $open);
            }

            if ($close === false) {
                break;
            }

            $tag = $close - $open - 1 <= self::LONGEST_TAG ? self::tag(substr($text, $open + 1, $close - $open - 1)) : null;

            if ($tag === null) {
                $at = $open + 1;

                continue;
            }

            $this->text($value.self::unescape(substr($text, $from, $open - $from)), $open);
            $value = '';
            [$name, $closes, $isEmpty] = $tag;
            $closes ? $this->ends($name, $open) : $this->begins($name, $isEmpty, $open, $limits);
            $at = $from = $close + 1;
        }

        $this->text($value.self::unescape(substr($text, $from)), $length);
        $this->isWhole = count($this->stack) === 1;
        $this->closeTo(1);
        $this->text = '';

        return $root;
    }

    /**
     * What stands between "<" and ">", or null when it is no tag.
     *
     * @return array{0: string, 1: bool, 2: bool}|null the name in upper case, whether it closes, and whether it closes itself
     */
    private static function tag(string $inside): ?array
    {
        if (preg_match('/^(\/?)\s*([A-Za-z0-9_.]+)(?:\s[^<]*|\/)?$/D', $inside, $match) !== 1) {
            return null;
        }

        return [strtoupper($match[2]), $match[1] === '/', str_ends_with($inside, '/')];
    }

    private function begins(string $name, bool $isEmpty, int $at, ReadLimits $limits): void
    {
        $this->pending = null;
        $this->payeeJustOpened = false;

        if (str_starts_with($name, 'INTU.')) {
            $this->hasIntuitTags = true;
        }

        $level = self::LEVELS[$name] ?? null;

        if ($level === null) {
            if (isset(self::VALUES[$name])) {
                $this->valueBegins($name, $at);
                $this->pending = $isEmpty ? null : $name;
            } elseif (! $isEmpty) {
                // A value nobody reads: its text belongs to it all the same.
                $this->pending = '';
            }

            return;
        }

        if ($isEmpty) {
            return;
        }

        for ($depth = count($this->stack); $depth > 1 && self::LEVELS[$this->stack[$depth - 1]->name] >= $level; $depth--);
        $this->closeTo($depth);

        if ($name === self::TRANSACTION) {
            $this->number++;

            if ($this->number > $limits->maxLines) {
                throw StatementRefused::because(StatementRefusal::TOO_MANY_LINES, limit: $limits->maxLines);
            }

            if ($this->open(self::STATEMENTS) === null && $this->open(['INVSTMTRS', 'INVSTMTMSGSRSV1']) === null) {
                throw $this->damaged($at);
            }
        } elseif (++$this->groups > self::MOST_GROUPS + $limits->maxLines) {
            throw StatementRefused::because(StatementRefusal::TOO_COMPLEX);
        }

        $element = new OfxElement($name, $this->lineAt($at));
        $parent = $this->stack[count($this->stack) - 1];

        // Two accounts in one statement: the tags between two statements are lost.
        if (($name === 'BANKACCTFROM' || $name === 'CCACCTFROM') && in_array($parent->name, self::STATEMENTS, true) && $parent->child($name) !== null) {
            throw $this->damaged($at);
        }

        // A line is taken into its statement when it ends, so its group is not kept as well.
        if ($name !== self::TRANSACTION && $name !== 'STMTTRNP') {
            $parent->children[] = $element;
        }

        $this->stack[] = $element;
        $this->payeeJustOpened = $name === 'PAYEE';
    }

    private function valueBegins(string $name, int $at): void
    {
        $group = $this->stack[count($this->stack) - 1];

        if ($group->name === self::TRANSACTION) {
            if (isset(self::ONCE[$name]) && isset($group->values[$name])) {
                throw $this->damaged($at);
            }
        } elseif ($name === 'TRNAMT' && $this->open([self::TRANSACTION, 'STMTTRNP']) === null && $this->open(self::STATEMENTS) !== null) {
            // An amount outside any line: the tag that began the line is lost.
            throw $this->damaged($at);
        }

        // The first of a name that is not empty counts.
        $group->values[$name] ??= '';
    }

    private function ends(string $name, int $at): void
    {
        $wasPending = $this->pending;
        $this->pending = null;
        $this->payeeJustOpened = false;

        if ($name === $wasPending || ! isset(self::LEVELS[$name])) {
            return;
        }

        for ($depth = count($this->stack) - 1; $depth >= 1; $depth--) {
            if ($this->stack[$depth]->name === $name) {
                $this->closeTo($depth);

                return;
            }
        }

        // The end of a line that never began.
        if ($name === self::TRANSACTION && $this->open(self::STATEMENTS) !== null) {
            throw $this->damaged($at);
        }
    }

    private function text(string $text, int $at): void
    {
        $text = trim($text);

        if ($text === '') {
            return;
        }

        if ($this->payeeJustOpened) {
            // Some banks write "<PAYEE>name", a group used as a value.
            array_pop($this->stack);
            $this->valueBegins('PAYEE', $at);
            $this->pending = 'PAYEE';
            $this->payeeJustOpened = false;
        }

        $group = $this->stack[count($this->stack) - 1];

        if ($this->pending === null) {
            // Text that belongs to no tag, inside a line: a tag of the line is broken.
            if ($group->name === self::TRANSACTION) {
                throw $this->damaged($at);
            }

            return;
        }

        // A value that runs on to a new line and the end of a tag there: the "<" of that tag is lost.
        if (str_contains($text, "\n") && (isset(self::ON_ONE_LINE[$this->pending]) || ($this->open([self::TRANSACTION]) !== null && preg_match('/\n[ \t]*+\/?[A-Za-z0-9_.]++>/', $text) === 1))) {
            throw $this->damaged($at);
        }

        if ($this->pending !== '' && $group->values[$this->pending] === '') {
            $group->values[$this->pending] = $text;
        }
    }

    /** Close every open group from this depth on, the innermost first. */
    private function closeTo(int $depth): void
    {
        while (count($this->stack) > $depth) {
            $element = array_pop($this->stack);

            if ($element->name !== self::TRANSACTION && $element->name !== 'STMTTRNP') {
                continue;
            }

            $statement = $this->open(self::STATEMENTS);

            if ($statement === null) {
                continue;
            }

            if ($element->name === 'STMTTRNP') {
                $statement->pending++;

                continue;
            }

            $values = $element->values;
            $values['PAYEE'] = $element->get('PAYEE/NAME') ?? $values['PAYEE'] ?? '';
            $values['CURSYM'] = $element->get('CURRENCY/CURSYM') ?? '';
            $statement->transactions[] = [self::NUMBER => $this->number, self::FILE_LINE => $element->fileLine] + array_filter($values, static fn (string $value): bool => $value !== '');
        }
    }

    /**
     * The innermost open group with one of these names.
     *
     * @param  list<string>  $names
     */
    private function open(array $names): ?OfxElement
    {
        for ($depth = count($this->stack) - 1; $depth >= 1; $depth--) {
            if (in_array($this->stack[$depth]->name, $names, true)) {
                return $this->stack[$depth];
            }
        }

        return null;
    }

    private function lineAt(int $at): int
    {
        $this->line += substr_count($this->text, "\n", $this->lineCountedTo, $at - $this->lineCountedTo);
        $this->lineCountedTo = $at;

        return $this->line;
    }

    private function damaged(int $at): StatementRefused
    {
        return StatementRefused::because(StatementRefusal::DAMAGED, $this->lineAt($at));
    }

    /** XML's escapes, and SGML's; anything else is left as it is written. */
    private static function unescape(string $text): string
    {
        if (! str_contains($text, '&')) {
            return $text;
        }

        return (string) preg_replace_callback('/&(?:(amp|lt|gt|quot|apos|nbsp)|#(\d{1,7})|#x([0-9A-Fa-f]{1,6}));/', static function (array $match): string {
            $named = ['amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'", 'nbsp' => ' '][$match[1]] ?? null;

            if ($named !== null) {
                return $named;
            }

            $code = isset($match[3]) ? (int) hexdec($match[3]) : (int) $match[2];

            return $code < 32 && $code !== 9 && $code !== 10 ? $match[0] : (TextEncoding::character($code) ?? $match[0]);
        }, $text);
    }
}
