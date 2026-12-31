<?php

namespace Tests\Unit;

use App\Services\ProfitLossService;
use Tests\TestCase;

/** Lines under operating expenditure on the Profit & Loss statement. */
class ProfitLossOpexLinesTest extends TestCase
{
    private const NAMES = [
        1 => 'Salaires', 2 => 'Charges sociales', 3 => 'Avantages en nature',
        10 => 'Loyers', 11 => 'Entretien', 12 => 'Assurances', 13 => 'Honoraires',
        14 => 'Missions', 15 => 'Télécoms', 16 => 'Frais bancaires', 17 => 'Impôts',
    ];

    private function lines(array $totals, array $people = [1, 2, 3]): array
    {
        return ProfitLossService::groupOpex($totals, array_keys(self::NAMES), $people, self::NAMES);
    }

    public function test_people_costs_are_one_item_and_the_largest_others_follow(): void
    {
        $totals = [1 => 50.0, 2 => 30.0, 3 => 5.0, 10 => 90.0, 11 => 40.0, 12 => 20.0, 13 => 15.0, 14 => 12.0, 15 => 8.0, 16 => 2.0];
        $lines  = $this->lines($totals);

        // People costs (85) rank below Loyers (90) and above Entretien (40).
        $this->assertSame(
            ['Loyers', 'People costs', 'Entretien', 'Assurances', 'Honoraires', 'Missions', 'Other operating expenses'],
            array_column($lines, 'label')
        );
        $this->assertSame([1, 2, 3], $lines[1]['accounts']);
        $this->assertSame([15, 16, 17], $lines[6]['accounts']);
    }

    public function test_every_account_appears_once_so_the_total_is_unchanged(): void
    {
        $totals = [1 => 50.0, 2 => -3.0, 10 => 90.0, 11 => 40.0, 12 => 20.0, 13 => -15.0, 14 => 12.0, 15 => 8.0, 16 => 2.0, 17 => 1.0];
        $ids    = array_merge(...array_column($this->lines($totals), 'accounts'));

        $this->assertEqualsCanonicalizing(array_keys(self::NAMES), $ids);
        $this->assertEqualsWithDelta(array_sum($totals), array_sum(array_map(fn ($i) => $totals[$i] ?? 0, $ids)), 0.001);
    }

    public function test_small_people_costs_keep_their_own_line(): void
    {
        $totals = [1 => 1.0, 10 => 90.0, 11 => 40.0, 12 => 20.0, 13 => 15.0, 14 => 12.0, 15 => 8.0];

        $this->assertSame('People costs', $this->lines($totals)[5]['label']);
    }

    public function test_without_people_costs_the_six_largest_accounts_show(): void
    {
        $totals = [10 => 90.0, 11 => 40.0, 12 => 20.0, 13 => 15.0, 14 => 12.0, 15 => 8.0, 16 => 2.0];
        $labels = array_column($this->lines($totals), 'label');

        $this->assertNotContains('People costs', $labels);
        $this->assertCount(7, $labels);
    }
}
