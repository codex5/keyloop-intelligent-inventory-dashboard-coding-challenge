<?php

namespace App\Http\Requests;

use App\Enums\ActionStatus;
use App\Enums\SortOrder;
use App\Enums\VehicleStatus;
use App\Services\VehicleFilter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VehicleIndexRequest extends FormRequest
{
    public function rules(): array
    {
        $bool = ['nullable', 'in:true,false,1,0'];
        $actionValues = array_merge(array_column(ActionStatus::cases(), 'value'), [VehicleFilter::NO_ACTION]);

        return [
            'make' => ['nullable', 'string', 'max:60'],
            'model' => ['nullable', 'string', 'max:60'],
            'min_age_days' => ['nullable', 'integer', 'min:0'],
            'max_age_days' => ['nullable', 'integer', 'min:0'],
            'aging' => $bool,
            'include_sold' => $bool,
            'action_status' => ['nullable', Rule::in($actionValues)],
            'vehicle_status' => ['nullable', Rule::enum(VehicleStatus::class)],
            'sort' => ['nullable', Rule::enum(SortOrder::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'page_size' => ['nullable', 'integer', 'min:1', 'max:'.config('inventory.max_page_size')],
        ];
    }

    public function filter(bool $agingOnly = false): VehicleFilter
    {
        return new VehicleFilter(
            make: $this->query('make'),
            model: $this->query('model'),
            minAgeDays: $this->filled('min_age_days') ? (int) $this->query('min_age_days') : null,
            maxAgeDays: $this->filled('max_age_days') ? (int) $this->query('max_age_days') : null,
            agingOnly: $agingOnly || $this->boolean('aging'),
            actionStatus: $this->query('action_status'),
            status: $this->filled('vehicle_status') ? VehicleStatus::from($this->query('vehicle_status')) : null,
            includeSold: $this->boolean('include_sold'),
            sort: SortOrder::from($this->query('sort', SortOrder::AgeDesc->value)),
        );
    }

    public function page(): int
    {
        return (int) $this->query('page', 1);
    }

    public function pageSize(): int
    {
        return (int) $this->query('page_size', config('inventory.default_page_size'));
    }
}
