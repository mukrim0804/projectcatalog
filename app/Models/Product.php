<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'sandbox_token',
        'sku',
        'name',
        'category',
        'price',
        'stock',
        'initial_stock',
        'low_stock_threshold',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'stock' => 'integer',
            'initial_stock' => 'integer',
            'low_stock_threshold' => 'integer',
        ];
    }

    public function transactionItems(): HasMany
    {
        return $this->hasMany(TransactionItem::class);
    }

    public function getStockStatusAttribute(): string
    {
        if ($this->stock <= 0) {
            return 'out';
        }

        if ($this->stock <= $this->low_stock_threshold) {
            return 'low';
        }

        return 'available';
    }

    public function getStockLabelAttribute(): string
    {
        return match ($this->stock_status) {
            'out' => __('pos.stock.out'),
            'low' => __('pos.stock.low'),
            default => __('pos.stock.available'),
        };
    }

    public function toPosArray(): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'category' => $this->category,
            'price' => (float) $this->price,
            'stock' => (int) $this->stock,
            'initial_stock' => (int) $this->initial_stock,
            'low_stock_threshold' => (int) $this->low_stock_threshold,
            'stock_status' => $this->stock_status,
            'stock_label' => $this->stock_label,
        ];
    }
}
