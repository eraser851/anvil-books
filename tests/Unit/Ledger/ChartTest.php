<?php

namespace Tests\Unit\Ledger;

use App\Ledger\Chart;
use InvalidArgumentException;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The chart's fixed lists (App\Ledger\Chart) are the plan's, and the ledger
 * fixture's chart fits them.
 */
class ChartTest extends TestCase
{
    use WritesTheLarkspurLedger;

    public function test_the_lists_are_the_fixtures_types_and_subtypes(): void
    {
        $year = self::larkspurYear();

        $this->assertSame(array_map(static fn (array $type): string => $type['normal'], $year['account_types']), Chart::TYPES);
        $this->assertSame($year['subtypes'], Chart::SUBTYPES);
    }

    public function test_every_fixture_account_fits_the_lists(): void
    {
        $roles = [];

        foreach (self::larkspurYear()['accounts'] as $account) {
            $this->assertTrue(Chart::isCode($account['code']), $account['code']);
            $this->assertTrue(Chart::subtypeFits($account['type'], $account['subtype']), $account['code']);
            $this->assertLessThanOrEqual(120, strlen($account['name']));

            if ($account['role'] !== null) {
                $this->assertSame(Chart::ROLES[$account['role']], $account['type'], $account['code'].' has the type its role needs');
                $roles[] = $account['role'];
            }
        }

        $this->assertSame(count($roles), count(array_unique($roles)), 'one account per role');
        $this->assertSame(self::larkspurYear()['conventions']['contact_required_on_role_accounts'], Chart::ROLES_THAT_NEED_A_CONTACT);
    }

    public function test_codes_are_three_to_six_digits(): void
    {
        foreach (['100', '1010', '999999'] as $code) {
            $this->assertTrue(Chart::isCode($code), $code);
        }

        foreach (['', '12', '1234567', '10A0', ' 100', '100 ', '-100', '１００'] as $code) {
            $this->assertFalse(Chart::isCode($code), $code);
        }
    }

    public function test_normal_sides(): void
    {
        $this->assertSame('debit', Chart::normalSide('asset'));
        $this->assertSame('credit', Chart::normalSide('asset', true), 'accumulated depreciation');
        $this->assertSame('credit', Chart::normalSide('income'));
        $this->assertSame('debit', Chart::normalSide('equity', true), "owner's draws");

        $this->expectException(InvalidArgumentException::class);
        Chart::normalSide('revenue');
    }
}
