<?php

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PosCheckoutService
{
    /**
     * Execute an atomic checkout inside a single DB transaction with row-level locking.
     *
     * @param  array<int, array{product_id: int, qty: int}>  $rawItems
     * @return array{
     *     transaction: array<string, mixed>,
     *     affected_product_ids: array<int, int>,
     *     trace: array<int, array<string, mixed>>,
     *     duration_ms: float
     * }
     */
    public function processCheckout(
        string $sandboxToken,
        array $rawItems,
        string $paymentMethod,
        ?float $cashReceived = null
    ): array {
        $startedAt = microtime(true);
        $trace = [];
        $driver = strtoupper((string) DB::connection()->getDriverName());

        // Merge duplicate product_id entries so stock guard cannot be bypassed by splitting lines.
        $requestedQtyByProduct = [];
        foreach ($rawItems as $line) {
            $productId = (int) $line['product_id'];
            $qty = (int) $line['qty'];
            if ($qty <= 0) {
                continue;
            }
            $requestedQtyByProduct[$productId] = ($requestedQtyByProduct[$productId] ?? 0) + $qty;
        }

        if ($requestedQtyByProduct === []) {
            throw new InsufficientStockException(
                'Keranjang belanja kosong atau kuantitas tidak valid.',
                [],
                [
                    [
                        'step' => 'VALIDATION',
                        'status' => 'error',
                        'detail' => 'Checkout ditolak: tidak ada item valid pada keranjang.',
                    ],
                ],
                round((microtime(true) - $startedAt) * 1000, 2)
            );
        }

        // Sort product IDs ascending to guarantee deterministic lock acquisition order (deadlock prevention).
        ksort($requestedQtyByProduct);
        $productIds = array_keys($requestedQtyByProduct);

        return DB::transaction(function () use (
            $sandboxToken,
            $requestedQtyByProduct,
            $productIds,
            $paymentMethod,
            $cashReceived,
            $startedAt,
            $driver,
            &$trace
        ): array {
            $trace[] = [
                'step' => 'BEGIN TRANSACTION',
                'status' => 'info',
                'detail' => "DB::transaction dibuka ({$driver}) — menjaga konsistensi 3 tabel secara atomik",
            ];

            // Row-level locking on locked product rows in deterministic ID order.
            $lockedProducts = Product::where('sandbox_token', $sandboxToken)
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $idsCsv = implode(', ', $productIds);
            $lockNote = $driver === 'SQLITE'
                ? 'lockForUpdate() aktif (SQLite serialized write transaction)'
                : 'SELECT ... FOR UPDATE (row-level lock aktif)';
            $trace[] = [
                'step' => 'ROW-LEVEL LOCK',
                'status' => 'info',
                'detail' => "SELECT * FROM products WHERE id IN ({$idsCsv}) ORDER BY id — {$lockNote}",
            ];

            // Guard: validate all items before mutating any row.
            $shortages = [];
            foreach ($requestedQtyByProduct as $productId => $qty) {
                /** @var Product|null $product */
                $product = $lockedProducts->get($productId);

                if ($product === null) {
                    $shortages[] = [
                        'product_id' => $productId,
                        'sku' => 'UNKNOWN',
                        'name' => "Produk #{$productId}",
                        'requested_qty' => $qty,
                        'available_stock' => 0,
                        'reason' => 'Produk tidak ditemukan pada sandbox aktif.',
                    ];

                    continue;
                }

                if ($product->stock < $qty) {
                    $shortages[] = [
                        'product_id' => $product->id,
                        'sku' => $product->sku,
                        'name' => $product->name,
                        'requested_qty' => $qty,
                        'available_stock' => (int) $product->stock,
                        'reason' => $product->stock === 0
                            ? "Stok {$product->name} habis (0)."
                            : "Stok {$product->name} hanya tersisa {$product->stock}, diminta {$qty}.",
                    ];
                }
            }

            if ($shortages !== []) {
                $first = $shortages[0];
                $trace[] = [
                    'step' => 'STOCK GUARD FAILED',
                    'status' => 'error',
                    'detail' => "{$first['sku']} ({$first['name']}): diminta {$first['requested_qty']} > sisa stok {$first['available_stock']}",
                ];
                $trace[] = [
                    'step' => 'ROLLBACK',
                    'status' => 'error',
                    'detail' => 'Transaksi dibatalkan penuh (0 nota dibuat, 0 stok berkurang — integritas data terjaga)',
                ];

                throw new InsufficientStockException(
                    $first['reason'],
                    $shortages,
                    $trace,
                    round((microtime(true) - $startedAt) * 1000, 2)
                );
            }

            $trace[] = [
                'step' => 'STOCK VERIFIED',
                'status' => 'ok',
                'detail' => count($requestedQtyByProduct).' SKU terverifikasi memiliki stok mencukupi',
            ];

            // Build immutable line items with price snapshot (unit_price) from DB.
            $totalAmount = 0.0;
            $preparedLines = [];

            foreach ($requestedQtyByProduct as $productId => $qty) {
                /** @var Product $product */
                $product = $lockedProducts->get($productId);
                $unitPrice = (float) $product->price;
                $subtotal = round($unitPrice * $qty, 2);
                $totalAmount += $subtotal;

                $preparedLines[] = [
                    'product' => $product,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                ];
            }

            $totalAmount = round($totalAmount, 2);
            $effectiveCash = $paymentMethod === 'Tunai' && $cashReceived !== null && $cashReceived >= $totalAmount
                ? round($cashReceived, 2)
                : $totalAmount;
            $changeAmount = round(max(0, $effectiveCash - $totalAmount), 2);

            $invoiceNo = $this->generateInvoiceNumber($sandboxToken);

            $transaction = Transaction::create([
                'sandbox_token' => $sandboxToken,
                'invoice_no' => $invoiceNo,
                'total_amount' => $totalAmount,
                'payment_method' => $paymentMethod,
                'cash_received' => $effectiveCash,
                'change_amount' => $changeAmount,
            ]);

            $trace[] = [
                'step' => 'INSERT TRANSACTION',
                'status' => 'ok',
                'detail' => "Nota {$invoiceNo} tersimpan (Total Rp ".number_format($totalAmount, 0, ',', '.')." · {$paymentMethod})",
            ];

            $decrementNotes = [];
            foreach ($preparedLines as $line) {
                /** @var Product $product */
                $product = $line['product'];
                $beforeStock = (int) $product->stock;

                TransactionItem::create([
                    'transaction_id' => $transaction->id,
                    'product_id' => $product->id,
                    'qty' => $line['qty'],
                    'unit_price' => $line['unit_price'],
                    'subtotal' => $line['subtotal'],
                ]);

                $product->decrement('stock', $line['qty']);
                $afterStock = $beforeStock - $line['qty'];
                $decrementNotes[] = "{$product->sku}: {$beforeStock}→{$afterStock}";
            }

            $trace[] = [
                'step' => 'PRICE SNAPSHOT & ITEMS',
                'status' => 'ok',
                'detail' => count($preparedLines).' baris transaction_items disimpan dengan unit_price snapshot',
            ];

            $trace[] = [
                'step' => 'ATOMIC DECREMENT',
                'status' => 'ok',
                'detail' => 'Stok diperbarui: '.implode(', ', $decrementNotes),
            ];

            $durationMs = round((microtime(true) - $startedAt) * 1000, 2);

            $trace[] = [
                'step' => 'COMMIT',
                'status' => 'ok',
                'detail' => "Transaksi atomik selesai & committed dalam {$durationMs} ms",
            ];

            return [
                'transaction' => $transaction->toReceiptArray(),
                'affected_product_ids' => $productIds,
                'trace' => $trace,
                'duration_ms' => $durationMs,
            ];
        }, 3);
    }

    /**
     * Intentionally attempt a mixed multi-item checkout where one item exceeds stock
     * to demonstrate true all-or-nothing DB::transaction ROLLBACK to recruiters.
     */
    public function simulateAtomicRollback(string $sandboxToken): array
    {
        $safeProduct = Product::where('sandbox_token', $sandboxToken)
            ->where('stock', '>', 2)
            ->orderBy('id')
            ->first();

        $lowOrEmptyProduct = Product::where('sandbox_token', $sandboxToken)
            ->orderBy('stock')
            ->orderBy('id')
            ->first();

        $items = [];
        if ($safeProduct !== null && $lowOrEmptyProduct !== null && $safeProduct->id !== $lowOrEmptyProduct->id) {
            $items[] = ['product_id' => $safeProduct->id, 'qty' => 1];
            $items[] = ['product_id' => $lowOrEmptyProduct->id, 'qty' => $lowOrEmptyProduct->stock + 3];
        } elseif ($lowOrEmptyProduct !== null) {
            $items[] = ['product_id' => $lowOrEmptyProduct->id, 'qty' => $lowOrEmptyProduct->stock + 3];
        }

        // This is guaranteed to throw InsufficientStockException after triggering ROLLBACK.
        return $this->processCheckout($sandboxToken, $items, 'Tunai');
    }

    private function generateInvoiceNumber(string $sandboxToken): string
    {
        $dateCode = now()->format('Ymd');
        $tokenShort = substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($sandboxToken)), -4) ?: 'DEMO';

        $todaySequence = Transaction::where('sandbox_token', $sandboxToken)
            ->whereDate('created_at', now()->toDateString())
            ->count() + 1;

        $candidate = sprintf('INV-%s-%s-%04d', $dateCode, $tokenShort, $todaySequence);

        while (Transaction::where('invoice_no', $candidate)->exists()) {
            $todaySequence++;
            $candidate = sprintf('INV-%s-%s-%04d-%s', $dateCode, $tokenShort, $todaySequence, strtoupper(Str::random(2)));
        }

        return $candidate;
    }
}
