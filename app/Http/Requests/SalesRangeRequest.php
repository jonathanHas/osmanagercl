<?php

namespace App\Http\Requests;

use App\Services\SalesRangeService;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * The dates picked on the "Date range" control of the order charts.
 */
class SalesRangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The route groups already apply the order permissions.
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $weeks = app(SalesRangeService::class)->weeksBetween($this->from(), $this->to());
                if (count($weeks) > SalesRangeService::MAX_WEEKS) {
                    $validator->errors()->add('to', 'Pick a range of '.SalesRangeService::MAX_WEEKS.' weeks or less.');
                }
            },
        ];
    }

    public function from(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $this->input('from'))->startOfDay();
    }

    public function to(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $this->input('to'))->startOfDay();
    }
}
