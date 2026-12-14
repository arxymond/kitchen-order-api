<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class StoreOrderRequest extends FormRequest
{
    /** Strict ISO-8601: "2025-09-26T12:30:00Z", "...+02:00", optional milliseconds. */
    private const ISO_8601_FORMATS = 'Y-m-d\TH:i:s\Z,Y-m-d\TH:i:sP,Y-m-d\TH:i:s.v\Z,Y-m-d\TH:i:s.vP';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * The spec uses an upper-case "VIP" key; accept the conventional
     * lower-case "vip" as an alias.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->has('VIP') && $this->has('vip')) {
            $this->merge(['VIP' => $this->input('vip')]);
        }
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'items.*' => ['required', 'string', 'filled', 'max:100'],
            'pickup_time' => ['required', 'string', 'date_format:'.self::ISO_8601_FORMATS],
            'VIP' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'pickup_time.date_format' => 'The pickup time must be an ISO-8601 date-time, e.g. 2025-09-26T12:30:00Z.',
        ];
    }

    public function attributes(): array
    {
        return ['VIP' => 'VIP', 'items.*' => 'item'];
    }

    /** @return list<string> */
    public function orderItems(): array
    {
        return array_map(trim(...), $this->validated('items'));
    }

    public function pickupTime(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->validated('pickup_time'))->utc();
    }

    public function isVip(): bool
    {
        return $this->boolean('VIP');
    }
}
