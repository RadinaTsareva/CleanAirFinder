<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompareAirQualityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $todayInBulgaria = today('Europe/Sofia');
        $earliestAllowedDate = $todayInBulgaria->copy()->subMonthsNoOverflow(12)->toDateString();
        $todayInBulgaria = $todayInBulgaria->toDateString();

        return [
            'from' => [
                'required',
                'date',
                'after_or_equal:'.$earliestAllowedDate,
                'before_or_equal:'.$todayInBulgaria,
            ],
            'to' => ['required', 'date', 'after_or_equal:from', 'before_or_equal:'.$todayInBulgaria],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'from.required' => 'Избери начална дата.',
            'from.date' => 'Началната дата не е валидна.',
            'from.after_or_equal' => 'Началната дата трябва да е в рамките на последните 12 месеца.',
            'from.before_or_equal' => 'Избери дата, която не е в бъдещето.',
            'to.required' => 'Избери крайна дата.',
            'to.date' => 'Крайната дата не е валидна.',
            'to.after_or_equal' => 'Крайната дата трябва да е след или на началната дата.',
            'to.before_or_equal' => 'Избери дата, която не е в бъдещето.',
        ];
    }
}
