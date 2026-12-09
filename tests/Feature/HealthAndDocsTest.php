<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class HealthAndDocsTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_returns_200_healthy_stateless_payload(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonStructure([
                'status',
                'timestamp',
                'checks' => [
                    'database' => ['ok', 'latency_ms'],
                ],
            ])
            ->assertJsonPath('status', 'healthy')
            ->assertJsonPath('checks.database.ok', true);

        $this->assertIsNumeric($response->json('checks.database.latency_ms'));
        $this->assertGreaterThanOrEqual(0, (float) $response->json('checks.database.latency_ms'));
        $this->assertSame(0, Product::count());
    }

    public function test_health_endpoint_returns_503_degraded_when_database_check_fails(): void
    {
        $originalManager = DB::getFacadeRoot();
        $mockDb = Mockery::mock($originalManager)->makePartial();
        $mockDb->shouldReceive('select')
            ->once()
            ->with('SELECT 1')
            ->andThrow(new RuntimeException('Simulated database connection failure'));

        DB::swap($mockDb);

        try {
            $response = $this->getJson('/api/health');
        } finally {
            DB::swap($originalManager);
        }

        $response->assertStatus(503)
            ->assertJsonStructure([
                'status',
                'timestamp',
                'checks' => [
                    'database' => ['ok', 'latency_ms'],
                ],
            ])
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.database.ok', false);

        $this->assertIsNumeric($response->json('checks.database.latency_ms'));
    }

    public function test_openapi_spec_endpoint_returns_valid_openapi_3_1_document(): void
    {
        $response = $this->getJson('/docs/openapi.json');

        $response->assertOk()
            ->assertJsonPath('openapi', '3.1.0')
            ->assertJsonPath('info.title', 'SME Mini POS (Kasir UMKM) API');

        $spec = $response->json();

        $this->assertArrayHasKey('/api/health', $spec['paths']);
        $this->assertArrayHasKey('/api/pos/state', $spec['paths']);
        $this->assertArrayHasKey('/api/pos/checkout', $spec['paths']);
        $this->assertArrayHasKey('/api/pos/reset', $spec['paths']);
        $this->assertArrayHasKey('/api/pos/simulate-rollback', $spec['paths']);

        $this->assertArrayHasKey('200', $spec['paths']['/api/health']['get']['responses']);
        $this->assertArrayHasKey('503', $spec['paths']['/api/health']['get']['responses']);

        $checkoutResponses = $spec['paths']['/api/pos/checkout']['post']['responses'];
        $this->assertArrayHasKey('201', $checkoutResponses);
        $this->assertArrayHasKey('409', $checkoutResponses);
        $this->assertArrayHasKey('422', $checkoutResponses);
        $this->assertArrayHasKey('429', $checkoutResponses);

        $this->assertArrayHasKey('recent_transactions', $spec['components']['schemas']['PosState']['properties']);
    }

    public function test_api_docs_ui_renders_interactive_scalar_reference(): void
    {
        $response = $this->get('/docs/api');

        $response->assertOk();
        $response->assertSee('@scalar/api-reference', false);
        $response->assertSee('data-url="/docs/openapi.json"', false);
    }

    public function test_pos_json_channel_logs_committed_checkout_and_stock_conflict_without_pii(): void
    {
        $logPath = storage_path('logs/pos-events-test-'.uniqid('', true).'.jsonl');
        $originalStream = config('logging.channels.pos_json.handler_with.stream');

        config()->set('logging.channels.pos_json.handler_with.stream', $logPath);
        Log::forgetChannel('pos_json');

        try {
            $headers = ['X-Sandbox-Token' => 'SBX-LOG-TEST'];
            $this->getJson('/api/pos/state', $headers)->assertOk();

            $safeProduct = Product::where('sandbox_token', 'SBX-LOG-TEST')->where('sku', 'SKU-KP01')->firstOrFail();
            $lowProduct = Product::where('sandbox_token', 'SBX-LOG-TEST')->where('sku', 'SKU-KP03')->firstOrFail();

            $checkoutRes = $this->postJson('/api/pos/checkout', [
                'payment_method' => 'Tunai',
                'cash_received' => 50000,
                'items' => [
                    ['product_id' => $safeProduct->id, 'qty' => 2],
                ],
            ], $headers)->assertCreated();

            $this->postJson('/api/pos/checkout', [
                'payment_method' => 'QRIS',
                'items' => [
                    ['product_id' => $lowProduct->id, 'qty' => $lowProduct->stock + 5],
                ],
            ], $headers)->assertStatus(422);

            Log::forgetChannel('pos_json');

            $this->assertFileExists($logPath);
            $rawLines = array_values(array_filter(
                explode("\n", trim((string) file_get_contents($logPath))),
                static fn (string $line): bool => $line !== ''
            ));

            $this->assertCount(2, $rawLines);

            $committed = json_decode($rawLines[0], true, 512, JSON_THROW_ON_ERROR);
            $conflict = json_decode($rawLines[1], true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame('INFO', $committed['level_name']);
            $this->assertSame('pos.checkout.committed', $committed['message']);
            $this->assertSame($checkoutRes->json('data.receipt.invoice_no'), $committed['context']['invoice']);
            $this->assertSame(2, $committed['context']['item_count']);
            $this->assertEquals((float) $checkoutRes->json('data.receipt.total_amount'), (float) $committed['context']['total']);
            $this->assertSame('Tunai', $committed['context']['payment_method']);

            $this->assertSame('WARNING', $conflict['level_name']);
            $this->assertSame('pos.checkout.stock_conflict', $conflict['message']);
            $this->assertSame(1, $conflict['context']['shortage_count']);
            $this->assertSame('SKU-KP03', $conflict['context']['shortages'][0]['sku']);

            // Confirm zero PII or request identity leaked into structured JSON logs.
            foreach ([$committed, $conflict] as $entry) {
                $serialized = json_encode($entry, JSON_THROW_ON_ERROR);
                $this->assertStringNotContainsString('127.0.0.1', $serialized);
                $this->assertStringNotContainsString('SBX-LOG-TEST', $serialized);
                $this->assertArrayNotHasKey('ip', $entry['context']);
                $this->assertArrayNotHasKey('email', $entry['context']);
                $this->assertArrayNotHasKey('user_agent', $entry['context']);
            }
        } finally {
            Log::forgetChannel('pos_json');
            config()->set('logging.channels.pos_json.handler_with.stream', $originalStream);

            if (is_file($logPath)) {
                unlink($logPath);
            }
        }
    }
}
