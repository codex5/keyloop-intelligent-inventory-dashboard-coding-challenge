<?php

namespace App\Http\Requests;

use App\Enums\ActionStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreActionRequest extends FormRequest
{
    private const ALLOWED = ['status', 'note'];

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(ActionStatus::class)],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** Who logged the action comes from the token; any other field (e.g. created_by) is rejected. */
    public function after(): array
    {
        return [function (Validator $v) {
            foreach (array_diff(array_keys($this->all()), self::ALLOWED) as $field) {
                $v->errors()->add($field, "The {$field} field is not allowed.");
            }
            $key = $this->header('Idempotency-Key');
            if ($key !== null && ($key === '' || mb_strlen($key) > 100)) {
                $v->errors()->add('Idempotency-Key', 'The Idempotency-Key header must be 1 to 100 characters.');
            }
        }];
    }
}
