<?php

namespace App\Http\Requests\Install;

use App\Install\FiscalYearStep;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The fiscal-year step: the month the fiscal year starts in, 1 to 12.
 */
final class FiscalYearRequest extends FormRequest
{
    protected $redirectRoute = 'install.fiscal-year';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'fiscal_year_start_month' => ['required', 'string', Rule::in(array_map('strval', array_keys(FiscalYearStep::MONTHS)))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fiscal_year_start_month.required' => 'Choose the month your fiscal year starts in.',
            'fiscal_year_start_month.string' => 'Choose one of the twelve months.',
            'fiscal_year_start_month.in' => 'Choose one of the twelve months.',
        ];
    }
}
