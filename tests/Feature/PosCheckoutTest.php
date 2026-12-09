<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosCheckoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_homepage_renders_and_auto_seeds_zero_auth_sandbox(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Kasir UMKM');
        $response->assertSee('ZERO-AUTH');
        $response->assertSeeText('1. Pilih item ke keranjang');
        $response->assertSee('PROSES BAYAR');
        $response->assertSee('SYSTEM LOG');

        // Auto-seeded 10 products across all 3 stock tiers (safe, low, out-of-stock).
        $this->assertSame(10, Product::count());
        $this->assertSame(2, Transaction::count());
        $this->assertTrue(Product::where('stock', '>', 3)->exists());
        $this->assertTrue(Product::whereBetween('stock', [1, 3])->exists());
        $this->assertTrue(Product::where('stock', 0)->exists());
    }

    public function test_atomic_checkout_decrements_stock_creates_invoice_and_updates_daily_summary(): void
    {
        $headers = ['X-Sandbox-Token' => 'SBX-TEST-HAPPY'];

        // Trigger auto-seed via state endpoint
        $stateRes = $this->getJson('/api/pos/state', $headers)->assertOk();
        $initialRevenue = (float) $stateRes->json('data.summary.today_revenue');
        $initialTxCount = (int) $stateRes->json('data.summary.today_transactions');

        $kopi = Product::where('sandbox_token', 'SBX-TEST-HAPPY')->where('sku', 'SKU-KP01')->firstOrFail();
        $croissant = Product::where('sandbox_token', 'SBX-TEST-HAPPY')->where('sku', 'SKU-RT02')->firstOrFail();

        $kopiInitialStock = $kopi->stock;
        $croissantInitialStock = $croissant->stock;

        $checkoutRes = $this->postJson('/api/pos/checkout', [
            'payment_method' => 'Tunai',
            'cash_received' => 100000,
            'items' => [
                ['product_id' => $kopi->id, 'qty' => 2],
                ['product_id' => $croissant->id, 'qty' => 1],
            ],
        ], $headers);

        $expectedTotal = (2 * (float) $kopi->price) + (1 * (float) $croissant->price);

        $checkoutRes->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.action', 'ATOMIC-COMMIT')
            ->assertJsonPath('data.receipt.payment_method', 'Tunai')
            ->assertJsonPath('data.state.summary.today_transactions', $initialTxCount + 1);

        $this->assertEquals($expectedTotal, (float) $checkoutRes->json('data.receipt.total_amount'));
        $this->assertEquals(100000 - $expectedTotal, (float) $checkoutRes->json('data.receipt.change_amount'));
        $this->assertEquals($initialRevenue + $expectedTotal, (float) $checkoutRes->json('data.state.summary.today_revenue'));

        // Verify stock decremented accurately in DB
        $this->assertSame($kopiInitialStock - 2, $kopi->fresh()->stock);
        $this->assertSame($croissantInitialStock - 1, $croissant->fresh()->stock);

        // Verify Transaction & TransactionItems persisted
        $invoiceNo = $checkoutRes->json('data.receipt.invoice_no');
        $tx = Transaction::where('invoice_no', $invoiceNo)->firstOrFail();
        $this->assertSame(2, $tx->items()->count());
    }

    public function test_price_snapshot_preserves_historical_reports_after_product_price_changes(): void
    {
        $headers = ['X-Sandbox-Token' => 'SBX-TEST-SNAP'];
        $this->getJson('/api/pos/state', $headers)->assertOk();

        $product = Product::where('sandbox_token', 'SBX-TEST-SNAP')->where('sku', 'SKU-KP02')->firstOrFail();
        $originalPrice = (float) $product->price;

        $checkoutRes = $this->postJson('/api/pos/checkout', [
            'payment_method' => 'QRIS',
            'items' => [
                ['product_id' => $product->id, 'qty' => 2],
            ],
        ], $headers)->assertCreated();

        $invoiceNo = $checkoutRes->json('data.receipt.invoice_no');
        $tx = Transaction::where('invoice_no', $invoiceNo)->firstOrFail();
        $revenueBeforePriceChange = (float) $checkoutRes->json('data.state.summary.today_revenue');

        // Mutate product master price in the future
        $product->update(['price' => $originalPrice + 15000]);

        // Verify historical transaction_item still holds original unit_price snapshot
        $item = TransactionItem::where('transaction_id', $tx->id)
            ->where('product_id', $product->id)
            ->firstOrFail();

        $this->assertEquals($originalPrice, (float) $item->unit_price);
        $this->assertEquals($originalPrice * 2, (float) $item->subtotal);

        // Verify daily summary revenue did NOT change retroactively
        $afterState = $this->getJson('/api/pos/state', $headers)->assertOk();
        $this->assertEquals($revenueBeforePriceChange, (float) $afterState->json('data.summary.today_revenue'));
    }

    public function test_overstock_checkout_triggers_atomic_rollback_and_leaves_all_stocks_intact(): void
    {
        $headers = ['X-Sandbox-Token' => 'SBX-TEST-ROLLBACK'];
        $this->getJson('/api/pos/state', $headers)->assertOk();

        $safeProduct = Product::where('sandbox_token', 'SBX-TEST-ROLLBACK')->where('sku', 'SKU-KP01')->firstOrFail();
        $criticalProduct = Product::where('sandbox_token', 'SBX-TEST-ROLLBACK')->where('sku', 'SKU-KP03')->firstOrFail();

        $safeStockBefore = $safeProduct->stock;
        $criticalStockBefore = $criticalProduct->stock;
        $txCountBefore = Transaction::where('sandbox_token', 'SBX-TEST-ROLLBACK')->count();
        $txItemsBefore = TransactionItem::count();

        // Mixed cart: item #1 is valid (qty 2), item #2 exceeds stock (qty 99).
        $response = $this->postJson('/api/pos/checkout', [
            'payment_method' => 'Transfer',
            'items' => [
                ['product_id' => $safeProduct->id, 'qty' => 2],
                ['product_id' => $criticalProduct->id, 'qty' => $criticalStockBefore + 5],
            ],
        ], $headers);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('meta.action', 'ATOMIC-ROLLBACK');

        // All-or-nothing guarantee: item #1 stock MUST NOT have decreased and 0 transactions created.
        $this->assertSame($safeStockBefore, $safeProduct->fresh()->stock);
        $this->assertSame($criticalStockBefore, $criticalProduct->fresh()->stock);
        $this->assertSame($txCountBefore, Transaction::where('sandbox_token', 'SBX-TEST-ROLLBACK')->count());
        $this->assertSame($txItemsBefore, TransactionItem::count());
    }

    public function test_out_of_stock_product_is_rejected_and_simulated_rollback_endpoint_proves_atomicity(): void
    {
        $headers = ['X-Sandbox-Token' => 'SBX-TEST-OUT'];
        $this->getJson('/api/pos/state', $headers)->assertOk();

        $emptyProduct = Product::where('sandbox_token', 'SBX-TEST-OUT')->where('stock', 0)->firstOrFail();

        $this->postJson('/api/pos/checkout', [
            'payment_method' => 'Tunai',
            'items' => [
                ['product_id' => $emptyProduct->id, 'qty' => 1],
            ],
        ], $headers)
            ->assertStatus(422)
            ->assertJsonPath('meta.action', 'ATOMIC-ROLLBACK');

        $this->postJson('/api/pos/simulate-rollback', [], $headers)
            ->assertStatus(422)
            ->assertJsonPath('meta.action', 'SIMULATED-ROLLBACK');
    }

    public function test_reset_demo_restores_initial_stocks_and_isolates_sandboxes(): void
    {
        $headersA = ['X-Sandbox-Token' => 'SBX-ALPHA'];
        $headersB = ['X-Sandbox-Token' => 'SBX-BETA'];

        $this->getJson('/api/pos/state', $headersA)->assertOk();
        $this->getJson('/api/pos/state', $headersB)->assertOk();

        $productA = Product::where('sandbox_token', 'SBX-ALPHA')->where('sku', 'SKU-KP01')->firstOrFail();
        $productB = Product::where('sandbox_token', 'SBX-BETA')->where('sku', 'SKU-KP01')->firstOrFail();
        $initialStockA = $productA->stock;

        // Buy 5 units in Sandbox A only
        $this->postJson('/api/pos/checkout', [
            'payment_method' => 'Tunai',
            'items' => [
                ['product_id' => $productA->id, 'qty' => 5],
            ],
        ], $headersA)->assertCreated();

        $this->assertSame($initialStockA - 5, $productA->fresh()->stock);
        $this->assertSame($initialStockA, $productB->fresh()->stock);

        // Reset Sandbox A -> stock returns to initial value, Sandbox B untouched
        $this->postJson('/api/pos/reset', [], $headersA)
            ->assertOk()
            ->assertJsonPath('meta.action', 'RESET-DEMO');

        $restoredA = Product::where('sandbox_token', 'SBX-ALPHA')->where('sku', 'SKU-KP01')->firstOrFail();
        $this->assertSame($initialStockA, $restoredA->stock);
        $this->assertSame(2, Transaction::where('sandbox_token', 'SBX-ALPHA')->count());
        $this->assertSame(2, Transaction::where('sandbox_token', 'SBX-BETA')->count());
    }

    public function test_duplicate_cart_lines_are_merged_and_locked_in_ascending_id_order(): void
    {
        $headers = ['X-Sandbox-Token' => 'SBX-TEST-LOCKORDER'];
        $this->getJson('/api/pos/state', $headers)->assertOk();

        $lowStockProduct = Product::where('sandbox_token', 'SBX-TEST-LOCKORDER')->where('sku', 'SKU-RT02')->firstOrFail();
        $safeProduct = Product::where('sandbox_token', 'SBX-TEST-LOCKORDER')->where('sku', 'SKU-KP01')->firstOrFail();

        // Attempt to bypass stock guard (stock=2) by splitting qty 2 + qty 1 across two lines in reverse ID order.
        $this->postJson('/api/pos/checkout', [
            'payment_method' => 'QRIS',
            'items' => [
                ['product_id' => $lowStockProduct->id, 'qty' => 2],
                ['product_id' => $safeProduct->id, 'qty' => 1],
                ['product_id' => $lowStockProduct->id, 'qty' => 1],
            ],
        ], $headers)
            ->assertStatus(422)
            ->assertJsonPath('meta.action', 'ATOMIC-ROLLBACK');

        // Both products must remain completely untouched after rollback.
        $this->assertSame(2, $lowStockProduct->fresh()->stock);
        $this->assertSame(24, $safeProduct->fresh()->stock);

        // Valid unsorted multi-item checkout returns affected_product_ids sorted ascending (deadlock-safe lock order).
        $expectedSortedIds = [$safeProduct->id, $lowStockProduct->id];
        sort($expectedSortedIds);

        $this->postJson('/api/pos/checkout', [
            'payment_method' => 'QRIS',
            'items' => [
                ['product_id' => $lowStockProduct->id, 'qty' => 1],
                ['product_id' => $safeProduct->id, 'qty' => 1],
                ['product_id' => $lowStockProduct->id, 'qty' => 1],
            ],
        ], $headers)
            ->assertCreated()
            ->assertJsonPath('meta.action', 'ATOMIC-COMMIT')
            ->assertJsonPath('data.affected_product_ids', $expectedSortedIds);

        $this->assertSame(0, $lowStockProduct->fresh()->stock);
        $this->assertSame(23, $safeProduct->fresh()->stock);
    }
}
