<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'sandbox_token',
        'invoice_no',
        'total_amount',
        'payment_method',
        'cash_received',
        'change_amount',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'cash_received' => 'decimal:2',
            'change_amount' => 'decimal:2',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(TransactionItem::class);
    }

    public function toReceiptArray(): array
    {
        $this->loadMissing('items.product');

        return [
            'id' => $this->id,
            'invoice_no' => $this->invoice_no,
            'total_amount' => (float) $this->total_amount,
            'payment_method' => $this->payment_method,
            'cash_received' => $this->cash_received !== null ? (float) $this->cash_received : (float) $this->total_amount,
            'change_amount' => (float) $this->change_amount,
            'item_count' => (int) $this->items->sum('qty'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'created_at_display' => $this->created_at?->format('d M Y, H:i:s'),
            'items' => $this->items->map(static fn (TransactionItem $item): array => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'sku' => $item->product?->sku ?? 'SKU-N/A',
                'name' => $item->product?->name ?? 'Produk',
                'qty' => (int) $item->qty,
                'unit_price' => (float) $item->unit_price,
                'subtotal' => (float) $item->subtotal,
            ])->values()->all(),
        ];
    }
}
