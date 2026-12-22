<?php

namespace App\Domain\Payroll\Services;

use App\Models\{Employee, HrTaxSlab};
use Database\Seeders\HrFoundationSeeder;

class TaxCalculatorService
{
    /**
     * Compute monthly income tax in minor units (paisa/cents) using active progressive tax slabs.
     */
    public function calculateMonthlyTaxMinor(Employee $employee, int $monthlyTaxableMinor, ?string $fiscalYearLabel = null): int
    {
        if ($employee->tax_exempt || $monthlyTaxableMinor <= 0) {
            return 0;
        }

        $slabs = $this->loadActiveSlabs($fiscalYearLabel);
        if ($slabs->isEmpty()) {
            return 0;
        }

        $annualMinor = $monthlyTaxableMinor * 12;

        /** @var HrTaxSlab|null $matched */
        $matched = $slabs->first(function (HrTaxSlab $slab) use ($annualMinor) {
            $aboveMin = $annualMinor >= $slab->annual_from_minor;
            $belowMax = $slab->annual_to_minor === null || $annualMinor <= $slab->annual_to_minor;

            return $aboveMin && $belowMax;
        });

        if (! $matched) {
            return 0;
        }

        // Excess over slab floor (annual_from_minor - 1 for non-zero brackets, e.g. 600,000.01 -> floor 600,000.00)
        $floorMinor = $matched->annual_from_minor > 0 ? max(0, $matched->annual_from_minor - 1) : 0;
        $excessMinor = max(0, $annualMinor - $floorMinor);

        // Use BCMath for exact integer-rounded progressive tax
        $variableAnnual = bcmul((string) $excessMinor, bcdiv((string) $matched->rate_percent, '100', 8), 4);
        $totalAnnual = bcadd((string) $matched->fixed_tax_minor, $variableAnnual, 4);
        $monthly = bcdiv($totalAnnual, '12', 4);

        return max(0, (int) round((float) $monthly));
    }

    private function loadActiveSlabs(?string $fiscalYearLabel = null)
    {
        if (HrTaxSlab::doesntExist()) {
            HrFoundationSeeder::seedForActiveCompany();
        }

        $query = HrTaxSlab::where('is_active', true)->orderBy('annual_from_minor');
        if ($fiscalYearLabel && HrTaxSlab::where('fiscal_year_label', $fiscalYearLabel)->where('is_active', true)->exists()) {
            $query->where('fiscal_year_label', $fiscalYearLabel);
        } else {
            $latestFy = HrTaxSlab::where('is_active', true)->orderByDesc('fiscal_year_label')->value('fiscal_year_label');
            if ($latestFy) {
                $query->where('fiscal_year_label', $latestFy);
            }
        }

        return $query->get();
    }
}
