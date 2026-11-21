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
            'items.required' => 'Keranjang belanja masih kosong. Pilih minimal 1 produk.',
            'items.min' => 'Keranjang belanja masih kosong. Pilih minimal 1 produk.',
            'items.*.product_id.required' => 'ID produk tidak valid.',
            'items.*.qty.min' => 'Kuantitas produk minimal 1.',
            'payment_method.in' => 'Metode pembayaran harus Tunai, QRIS, atau Transfer.',
        ];
    }
}
