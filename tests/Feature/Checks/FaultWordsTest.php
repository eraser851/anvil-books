<?php

namespace Tests\Feature\Checks;

use App\Bills\BillsCheck;
use App\Checks\FaultWords;
use App\Checks\StoredCheck;
use App\Estimates\EstimatesCheck;
use App\Expenses\ReceiptsCheck;
use App\History\Names;
use App\History\Values;
use App\Invoicing\DocumentsCheck;
use App\Recurring\SchedulesCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * Every fault the check of stored documents and files can find has the owner's
 * words (App\Checks\FaultWords). The codes are read from the checks' own
 * source, so a new one without words fails here.
 */
class FaultWordsTest extends TestCase
{
    private const CHECKS = [DocumentsCheck::class, ReceiptsCheck::class, BillsCheck::class, SchedulesCheck::class, EstimatesCheck::class];

    /** @return list<string> the codes of each "new LedgerFault(" in a check's source */
    private function codesOf(string $check): array
    {
        $class = new ReflectionClass($check);
        $source = (string) file_get_contents((string) $class->getFileName());
        $tokens = token_get_all($source);
        $codes = [];

        foreach ($tokens as $at => $token) {
            if (! is_array($token) || $token[0] !== T_NEW || ($tokens[$at + 2][1] ?? '') !== 'LedgerFault') {
                continue;
            }

            // The first argument, whatever it is made of: 'a code', self::CODE, or one of two.
            $argument = '';

            for ($i = $at + 4; $tokens[$i] !== ','; $i++) {
                $argument .= is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            }

            $found = 0;

            foreach (preg_match_all("/'([a-z_]+)'|(\w+)::([A-Z_]+)/", $argument, $named, PREG_SET_ORDER) ? $named : [] as $name) {
                $of = $name[2] ?? '';
                $imported = preg_match('/^use ([\w\\\\]+\\\\'.preg_quote($of, '/').');/m', $source, $use) === 1 ? $use[1] : $class->getNamespaceName().'\\'.$of;
                $codes[] = $name[1] !== '' ? $name[1] : constant(($of === 'self' ? $check : $imported).'::'.$name[3]);
                $found++;
            }

            $this->assertGreaterThan(0, $found, "{$check}: a fault whose code this test can't read: {$argument}");
        }

        return array_values(array_unique($codes));
    }

    public function test_every_code_a_check_can_find_has_words_and_there_are_none_for_another(): void
    {
        $all = [];

        foreach (self::CHECKS as $check) {
            $codes = $this->codesOf($check);
            $this->assertNotSame([], $codes, $check);

            foreach ($codes as $code) {
                $this->assertTrue(FaultWords::has($code), "{$code} of {$check} has no words: give it some in App\\Checks\\FaultWords");
            }

            array_push($all, ...$codes);
        }

        $this->assertEqualsCanonicalizing(array_values(array_unique($all)), array_keys((new ReflectionClass(FaultWords::class))->getConstant('WORDS')));
    }

    public function test_the_shared_check_runs_these_five_and_no_other(): void
    {
        $types = array_map(static function (\ReflectionParameter $of): string {
            $type = $of->getType();

            return $type instanceof ReflectionNamedType ? $type->getName() : '';
        }, (new ReflectionClass(StoredCheck::class))->getConstructor()?->getParameters() ?? []);

        $this->assertEqualsCanonicalizing(self::CHECKS, $types);
    }

    public function test_every_sentence_is_plain_named_or_not(): void
    {
        foreach (array_keys((new ReflectionClass(FaultWords::class))->getConstant('WORDS')) as $code) {
            foreach (['Bill 3', ''] as $name) {
                foreach (['vendor_bill', 'vendor_credit', 'nothing'] as $type) {
                    $said = FaultWords::sentence(self::fault(['code' => $code, 'type' => $type, 'id' => 987654, 'name' => $name, 'line' => 2, 'date' => '2027-05-05', 'file' => 'parts.pdf']));
                    $this->assertMatchesRegularExpression($name === '' ? '/^[A-Z][^{}]+[a-z]\.$/' : '/^Bill 3: [a-z][^{}]+[a-z]\.$/', $said);
                    $this->assertDoesNotMatchRegularExpression('/SHA|store\b|987654|_|attempt|payables_|row\b/', $said, $code);
                }
            }
        }
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function said(): array
    {
        return [
            'a code of a later version' => [['code' => 'moon_phase', 'name' => 'INV-1062', 'type' => 'invoice', 'id' => 4], 'INV-1062: a problem was found that this version has no words for.'],
            'the same, of nothing' => [['code' => 'moon_phase'], 'A problem was found that this version has no words for.'],
            'a PDF that could not be read' => [['code' => 'pdf_changed', 'name' => 'INV-1062', 'unreadable' => true], 'INV-1062: its stored PDF could not be read, so it was not checked.'],
            'a file that could not be read' => [['code' => 'receipt_changed', 'name' => 'Expense 14', 'file' => 'parts.pdf', 'unreadable' => true], 'Expense 14: its attached file parts.pdf could not be read, so it was not checked.'],
            'a file named by a long number' => [['code' => 'receipt_missing', 'name' => 'Expense 14', 'file' => 'statement 4000123412341234.pdf'], "Expense 14: its attached file statement \u{2026}1234.pdf is missing."],
            'credits for a bill' => [['code' => 'credits_over_bill', 'name' => 'Bill 3', 'type' => 'vendor_bill'], 'Bill 3: the vendor credits for it come to more than the bill.'],
            'a credit for another vendor\'s bill' => [['code' => 'credits_over_bill', 'name' => 'Vendor credit 4', 'type' => 'vendor_credit'], 'Vendor credit 4: it is for a bill of another vendor.'],
            'a date of a schedule' => [['code' => 'document_missing', 'name' => 'Rent', 'type' => 'schedule', 'date' => '2027-05-05'], 'Rent: what was recorded for May 5, 2027 is missing.'],
        ];
    }

    /** @param  array<string, mixed>  $fault */
    #[DataProvider('said')]
    public function test_what_is_said(array $fault, string $sentence): void
    {
        $values = self::fault($fault);
        $this->assertSame($sentence, FaultWords::sentence($values));
        $this->assertSame([], $values->untold());
    }

    /** @param  array<string, mixed>  $fault */
    private static function fault(array $fault): Values
    {
        return new Values($fault, new Names);
    }
}
