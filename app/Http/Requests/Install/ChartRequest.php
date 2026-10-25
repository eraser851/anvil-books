<?php

namespace App\Http\Requests\Install;

use App\Install\ChartStep;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The chart-of-accounts step: how to start the chart. Only the choice is kept.
 */
final class ChartRequest extends FormRequest
{
    protected $redirectRoute = 'install.chart';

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
            'chart' => ['required', Rule::in(array_keys(ChartStep::CHOICES))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'chart.required' => 'Choose how to start your chart of accounts.',
            'chart.in' => 'Choose one of the three ways to start your chart of accounts.',
        ];
    }
}
