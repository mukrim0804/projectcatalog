<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
            'payment_method' => ['required', 'string', 'in:Tunai,QRIS,Transfer'],
            'cash_received' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => __('pos.validation.items_required'),
            'items.min' => __('pos.validation.items_required'),
            'items.*.product_id.required' => __('pos.validation.product_id_required'),
            'items.*.qty.min' => __('pos.validation.qty_min'),
            'payment_method.in' => __('pos.validation.payment_method_in'),
        ];
    }
}
