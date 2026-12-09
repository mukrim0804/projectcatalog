<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Transaction;
use App\Services\PosSandboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_cooldown_blocks_rapid_bot_reset_loops_with_http_429(): void
    {
        config(['pos.reset_cooldown_seconds' => 10]);
        $headers = ['X-Sandbox-Token' => 'SBX-BOT-RESET'];

        // First reset succeeds
        $this->postJson('/api/pos/reset', [], $headers)
            ->assertOk()
            ->assertJsonPath('meta.action', 'RESET-DEMO');

        // Immediate second reset on same sandbox is rejected with 429 cooldown
        $this->postJson('/api/pos/reset', [], $headers)
            ->assertStatus(429)
            ->assertJsonPath('meta.action', 'COOLDOWN-429');
    }

    public function test_checkout_rate_limiter_blocks_bot_floods_with_http_429(): void
    {
        config([
            'pos.rate_limits.checkout_per_minute' => 2,
            'pos.rate_limits.api_write_per_minute' => 10,
        ]);

        $headers = ['X-Sandbox-Token' => 'SBX-BOT-CHECKOUT'];
        $this->getJson('/api/pos/state', $headers)->assertOk();

        $product = Product::where('sandbox_token', 'SBX-BOT-CHECKOUT')->where('sku', 'SKU-MN01')->firstOrFail();
        $payload = [
            'payment_method' => 'QRIS',
            'items' => [
                ['product_id' => $product->id, 'qty' => 1],
            ],
        ];

        $this->postJson('/api/pos/checkout', $payload, $headers)->assertCreated();
        $this->postJson('/api/pos/checkout', $payload, $headers)->assertCreated();

        // 3rd request within 1 minute from same IP is rate-limited
        $this->postJson('/api/pos/checkout', $payload, $headers)
            ->assertStatus(429)
            ->assertJsonPath('meta.action', 'RATE-LIMITED');
    }

    public function test_cookieless_bot_get_flood_is_capped_per_ip_and_does_not_bloat_database(): void
    {
        config(['pos.max_new_sandboxes_per_ip' => 2]);

        // Simulate 5 cookieless bot requests from the same IP (each without session cookie)
        for ($i = 0; $i < 5; $i++) {
            $this->flushSession();
            $this->get('/')->assertOk();
        }

        // Database MUST contain at most 2 distinct sandboxes for this IP (not 5!)
        $distinctSandboxes = Product::distinct('sandbox_token')->count('sandbox_token');
        $this->assertLessThanOrEqual(2, $distinctSandboxes);
    }

    public function test_per_sandbox_transaction_quota_prevents_unbounded_growth(): void
    {
        config([
            'pos.max_transactions_per_sandbox' => 5,
            'pos.rate_limits.checkout_per_minute' => 30,
            'pos.rate_limits.api_write_per_minute' => 30,
        ]);

        $headers = ['X-Sandbox-Token' => 'SBX-BOT-QUOTA'];
        $this->getJson('/api/pos/state', $headers)->assertOk(); // seeds 2 initial tx

        $product = Product::where('sandbox_token', 'SBX-BOT-QUOTA')->where('sku', 'SKU-MN01')->firstOrFail();
        $payload = [
            'payment_method' => 'Tunai',
            'items' => [['product_id' => $product->id, 'qty' => 1]],
        ];

        // 3 more checkouts bring total to 5 (quota limit)
        $this->postJson('/api/pos/checkout', $payload, $headers)->assertCreated();
        $this->postJson('/api/pos/checkout', $payload, $headers)->assertCreated();
        $this->postJson('/api/pos/checkout', $payload, $headers)->assertCreated();

        $this->assertSame(5, Transaction::where('sandbox_token', 'SBX-BOT-QUOTA')->count());

        // 6th transaction is blocked by sandbox quota guard
        $this->postJson('/api/pos/checkout', $payload, $headers)
            ->assertStatus(429)
            ->assertJsonPath('meta.action', 'QUOTA-GUARD');
    }

    public function test_stale_sandbox_pruner_removes_expired_sandboxes_and_keeps_active_ones(): void
    {
        $service = app(PosSandboxService::class);
        $service->resetSandbox('SBX-OLD-01');
        $service->resetSandbox('SBX-FRESH-01');

        // Age SBX-OLD-01 beyond 24h TTL
        Product::where('sandbox_token', 'SBX-OLD-01')->update([
            'updated_at' => now()->subHours(30),
        ]);

        $pruned = $service->pruneStaleSandboxes(force: true, ttlHours: 24);

        $this->assertSame(1, $pruned);
        $this->assertFalse(Product::where('sandbox_token', 'SBX-OLD-01')->exists());
        $this->assertFalse(Transaction::where('sandbox_token', 'SBX-OLD-01')->exists());
        $this->assertTrue(Product::where('sandbox_token', 'SBX-FRESH-01')->exists());
    }

    public function test_sandbox_pruner_evicts_oldest_sandboxes_when_global_cap_exceeded(): void
    {
        config(['pos.max_active_sandboxes' => 5]);

        $service = app(PosSandboxService::class);
        for ($i = 1; $i <= 6; $i++) {
            $token = sprintf('SBX-CAP-%02d', $i);
            $service->resetSandbox($token);

            // Stagger activity timestamps so SBX-CAP-01 is strictly the oldest active sandbox.
            Product::where('sandbox_token', $token)->update([
                'updated_at' => now()->subMinutes(10 * (7 - $i)),
            ]);
        }

        $pruned = $service->pruneStaleSandboxes(force: true, ttlHours: 24);

        $this->assertSame(1, $pruned);
        $this->assertFalse(Product::where('sandbox_token', 'SBX-CAP-01')->exists());
        $this->assertTrue(Product::where('sandbox_token', 'SBX-CAP-06')->exists());
        $this->assertSame(5, Product::distinct('sandbox_token')->count('sandbox_token'));
    }
}
