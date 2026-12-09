<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApiDocsController extends Controller
{
    /**
     * Render the interactive Scalar API reference UI.
     */
    public function ui(): View
    {
        return view('docs.api', [
            'specUrl' => route('docs.openapi', [], false),
        ]);
    }

    /**
     * Return the zero-dependency OpenAPI 3.1.0 specification as JSON.
     */
    public function spec(Request $request): JsonResponse
    {
        $serverUrl = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');

        $spec = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'SME Mini POS (Kasir UMKM) API',
                'version' => '1.1.0',
                'summary' => 'Atomic multi-item retail checkout API with pessimistic row-level locking and Zero-Auth sandbox isolation.',
                'description' => 'REST API powering the SME Mini POS demo. Every checkout executes inside an ACID database transaction with ascending product-ID pessimistic row locks (`SELECT ... FOR UPDATE`), immutable `unit_price` line-item snapshots, live SQL execution traces, and stateless health checks.',
            ],
            'servers' => [
                [
                    'url' => $serverUrl !== '' ? $serverUrl : '/',
                    'description' => 'Active application server',
                ],
            ],
            'tags' => [
                [
                    'name' => 'Health',
                    'description' => 'Stateless liveness and database connectivity diagnostics.',
                ],
                [
                    'name' => 'POS State & History',
                    'description' => 'Synchronize sandbox inventory catalog, daily revenue summary, and recent transaction history.',
                ],
                [
                    'name' => 'POS Checkout & Transactions',
                    'description' => 'Execute ACID atomic checkouts, simulate stock-conflict rollbacks, and reset sandbox datasets.',
                ],
            ],
            'paths' => [
                '/api/health' => [
                    'get' => [
                        'tags' => ['Health'],
                        'operationId' => 'getHealth',
                        'summary' => 'Stateless health & database readiness probe',
                        'description' => 'Executes a lightweight read-only `SELECT 1` probe against the active database connection without creating sessions or seeding sandbox rows. Returns `200` when healthy and `503` when degraded.',
                        'responses' => [
                            '200' => [
                                'description' => 'Service and database are healthy.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/HealthResponse'],
                                        'example' => [
                                            'status' => 'healthy',
                                            'timestamp' => '2026-04-12T10:15:30+00:00',
                                            'checks' => [
                                                'database' => [
                                                    'ok' => true,
                                                    'latency_ms' => 1.42,
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            '503' => [
                                'description' => 'Database connectivity check failed; service is degraded.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/HealthResponse'],
                                        'example' => [
                                            'status' => 'degraded',
                                            'timestamp' => '2026-04-12T10:15:30+00:00',
                                            'checks' => [
                                                'database' => [
                                                    'ok' => false,
                                                    'latency_ms' => 12.8,
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '/api/pos/state' => [
                    'get' => [
                        'tags' => ['POS State & History'],
                        'operationId' => 'getPosStateAndHistory',
                        'summary' => 'Fetch POS catalog state, daily summary, and recent transaction history',
                        'description' => 'Returns the full active sandbox state including 10 seeded SKUs sorted by stock health, daily revenue KPIs (`summary`), and the latest 10 committed receipts (`recent_transactions`) with immutable `unit_price` line-item snapshots. Auto-seeds the sandbox on first visit.',
                        'parameters' => [
                            ['$ref' => '#/components/parameters/SandboxTokenHeader'],
                        ],
                        'responses' => [
                            '200' => [
                                'description' => 'Fresh POS catalog state and transaction history returned.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/StateResponse'],
                                    ],
                                ],
                            ],
                            '429' => [
                                'description' => 'Per-IP state polling rate limit exceeded.',
                                'headers' => [
                                    'Retry-After' => [
                                        'description' => 'Seconds to wait before retrying.',
                                        'schema' => ['type' => 'integer'],
                                    ],
                                ],
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/RateLimitErrorResponse'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '/api/pos/checkout' => [
                    'post' => [
                        'tags' => ['POS Checkout & Transactions'],
                        'operationId' => 'processPosCheckout',
                        'summary' => 'Process atomic multi-item checkout',
                        'description' => 'Merges duplicate `product_id` lines, sorts product IDs ascending (`ORDER BY id ASC`), locks rows with `SELECT ... FOR UPDATE`, validates stock across all items before any write, inserts the invoice and immutable `unit_price` line items, and atomically decrements product stock. Any shortage aborts the entire transaction with zero partial mutations.',
                        'parameters' => [
                            ['$ref' => '#/components/parameters/SandboxTokenHeader'],
                        ],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/CheckoutRequest'],
                                    'example' => [
                                        'payment_method' => 'Tunai',
                                        'cash_received' => 100000,
                                        'items' => [
                                            ['product_id' => 1, 'qty' => 2],
                                            ['product_id' => 7, 'qty' => 1],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => [
                                'description' => 'Checkout committed atomically; receipt and refreshed state returned.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/CheckoutSuccessResponse'],
                                    ],
                                ],
                            ],
                            '409' => [
                                'description' => 'Concurrency or stock-state conflict prevented commit.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/ConflictErrorResponse'],
                                    ],
                                ],
                            ],
                            '422' => [
                                'description' => 'Validation error or insufficient stock triggering full atomic `ROLLBACK` (`meta.action = ATOMIC-ROLLBACK`).',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/RollbackErrorResponse'],
                                    ],
                                ],
                            ],
                            '429' => [
                                'description' => 'Per-IP write rate limit or per-sandbox transaction quota exceeded.',
                                'headers' => [
                                    'Retry-After' => [
                                        'description' => 'Seconds to wait before retrying (present on rate-limit responses).',
                                        'schema' => ['type' => 'integer'],
                                    ],
                                ],
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/RateLimitErrorResponse'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '/api/pos/reset' => [
                    'post' => [
                        'tags' => ['POS Checkout & Transactions'],
                        'operationId' => 'resetPosSandbox',
                        'summary' => 'Reset active sandbox dataset',
                        'description' => 'Rebuilds only the active sandbox back to its initial 10-SKU inventory and 2 baseline transactions without affecting other visitors. Protected by a short cooldown and IP rate limiter.',
                        'parameters' => [
                            ['$ref' => '#/components/parameters/SandboxTokenHeader'],
                        ],
                        'responses' => [
                            '200' => [
                                'description' => 'Sandbox reset completed and fresh state returned.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/ResetSuccessResponse'],
                                    ],
                                ],
                            ],
                            '429' => [
                                'description' => 'Reset cooldown active or per-IP reset rate limit exceeded.',
                                'headers' => [
                                    'Retry-After' => [
                                        'description' => 'Seconds remaining before another reset is permitted.',
                                        'schema' => ['type' => 'integer'],
                                    ],
                                ],
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/RateLimitErrorResponse'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '/api/pos/simulate-rollback' => [
                    'post' => [
                        'tags' => ['POS Checkout & Transactions'],
                        'operationId' => 'simulatePosRollback',
                        'summary' => 'Simulate a mixed-cart over-stock atomic rollback',
                        'description' => 'Intentionally executes a real multi-item checkout combining an in-stock SKU and an over-stock SKU to prove live all-or-nothing `DB::transaction` rollback with zero stock drift.',
                        'parameters' => [
                            ['$ref' => '#/components/parameters/SandboxTokenHeader'],
                        ],
                        'responses' => [
                            '409' => [
                                'description' => 'Concurrency conflict while executing rollback simulation.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/ConflictErrorResponse'],
                                    ],
                                ],
                            ],
                            '422' => [
                                'description' => 'Expected atomic rollback proof (`meta.action = SIMULATED-ROLLBACK`) with shortage diagnostics and execution trace.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/RollbackErrorResponse'],
                                    ],
                                ],
                            ],
                            '429' => [
                                'description' => 'Per-IP rollback simulation rate limit exceeded.',
                                'headers' => [
                                    'Retry-After' => [
                                        'description' => 'Seconds to wait before retrying.',
                                        'schema' => ['type' => 'integer'],
                                    ],
                                ],
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/RateLimitErrorResponse'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'components' => [
                'parameters' => [
                    'SandboxTokenHeader' => [
                        'name' => 'X-Sandbox-Token',
                        'in' => 'header',
                        'required' => false,
                        'description' => 'Optional isolated sandbox identifier honored in local/testing environments or when `POS_ALLOW_HEADER_TOKEN=true`.',
                        'schema' => [
                            'type' => 'string',
                            'maxLength' => 32,
                            'example' => 'SBX-DEMO01',
                        ],
                    ],
                ],
                'schemas' => [
                    'HealthResponse' => [
                        'type' => 'object',
                        'required' => ['status', 'timestamp', 'checks'],
                        'properties' => [
                            'status' => ['type' => 'string', 'enum' => ['healthy', 'degraded']],
                            'timestamp' => ['type' => 'string', 'format' => 'date-time'],
                            'checks' => [
                                'type' => 'object',
                                'required' => ['database'],
                                'properties' => [
                                    'database' => [
                                        'type' => 'object',
                                        'required' => ['ok', 'latency_ms'],
                                        'properties' => [
                                            'ok' => ['type' => 'boolean'],
                                            'latency_ms' => ['type' => 'number', 'minimum' => 0],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'TraceStep' => [
                        'type' => 'object',
                        'required' => ['step', 'status', 'detail'],
                        'properties' => [
                            'step' => ['type' => 'string', 'example' => 'ROW-LEVEL LOCK'],
                            'status' => ['type' => 'string', 'enum' => ['info', 'ok', 'error']],
                            'detail' => ['type' => 'string'],
                        ],
                    ],
                    'ResponseMeta' => [
                        'type' => 'object',
                        'required' => ['action', 'duration_ms', 'trace'],
                        'properties' => [
                            'action' => ['type' => 'string', 'example' => 'ATOMIC-COMMIT'],
                            'auto_seeded' => ['type' => 'boolean'],
                            'duration_ms' => ['type' => 'number', 'minimum' => 0],
                            'trace' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/TraceStep'],
                            ],
                        ],
                    ],
                    'Product' => [
                        'type' => 'object',
                        'required' => ['id', 'sku', 'name', 'category', 'price', 'stock', 'initial_stock', 'low_stock_threshold', 'stock_status', 'stock_label'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'sku' => ['type' => 'string', 'example' => 'SKU-KP01'],
                            'name' => ['type' => 'string', 'example' => 'Kopi Susu Gula Aren'],
                            'category' => ['type' => 'string', 'example' => 'Minuman'],
                            'price' => ['type' => 'number', 'example' => 18000],
                            'stock' => ['type' => 'integer', 'example' => 24],
                            'initial_stock' => ['type' => 'integer', 'example' => 24],
                            'low_stock_threshold' => ['type' => 'integer', 'example' => 3],
                            'stock_status' => ['type' => 'string', 'enum' => ['available', 'low', 'out']],
                            'stock_label' => ['type' => 'string'],
                        ],
                    ],
                    'ReceiptItem' => [
                        'type' => 'object',
                        'required' => ['id', 'product_id', 'sku', 'name', 'qty', 'unit_price', 'subtotal'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'product_id' => ['type' => 'integer'],
                            'sku' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'qty' => ['type' => 'integer', 'minimum' => 1],
                            'unit_price' => ['type' => 'number', 'description' => 'Immutable price snapshot captured at checkout time.'],
                            'subtotal' => ['type' => 'number'],
                        ],
                    ],
                    'Receipt' => [
                        'type' => 'object',
                        'required' => ['id', 'invoice_no', 'total_amount', 'payment_method', 'cash_received', 'change_amount', 'item_count', 'created_at_iso', 'created_at_display', 'items'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'invoice_no' => ['type' => 'string', 'example' => 'INV-20260412-DEMO-0003'],
                            'total_amount' => ['type' => 'number'],
                            'payment_method' => ['type' => 'string', 'enum' => ['Tunai', 'QRIS', 'Transfer']],
                            'cash_received' => ['type' => 'number'],
                            'change_amount' => ['type' => 'number'],
                            'item_count' => ['type' => 'integer'],
                            'created_at_iso' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                            'created_at_display' => ['type' => ['string', 'null']],
                            'items' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/ReceiptItem'],
                            ],
                        ],
                    ],
                    'PosState' => [
                        'type' => 'object',
                        'required' => ['sandbox_token', 'db_driver', 'server_time', 'categories', 'stock_counts', 'products', 'summary', 'recent_transactions'],
                        'properties' => [
                            'sandbox_token' => ['type' => 'string'],
                            'db_driver' => ['type' => 'string', 'example' => 'PGSQL'],
                            'server_time' => ['type' => 'string'],
                            'categories' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                            'stock_counts' => [
                                'type' => 'object',
                                'required' => ['available', 'low', 'out', 'total'],
                                'properties' => [
                                    'available' => ['type' => 'integer'],
                                    'low' => ['type' => 'integer'],
                                    'out' => ['type' => 'integer'],
                                    'total' => ['type' => 'integer'],
                                ],
                            ],
                            'products' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/Product'],
                            ],
                            'summary' => [
                                'type' => 'object',
                                'required' => ['today_revenue', 'today_transactions', 'top_product'],
                                'properties' => [
                                    'today_revenue' => ['type' => 'number'],
                                    'today_transactions' => ['type' => 'integer'],
                                    'top_product' => [
                                        'type' => ['object', 'null'],
                                        'properties' => [
                                            'id' => ['type' => 'integer'],
                                            'sku' => ['type' => 'string'],
                                            'name' => ['type' => 'string'],
                                            'total_qty' => ['type' => 'integer'],
                                            'total_revenue' => ['type' => 'number'],
                                        ],
                                    ],
                                ],
                            ],
                            'recent_transactions' => [
                                'type' => 'array',
                                'description' => 'Latest 10 committed transaction receipts (transaction history) for the active sandbox.',
                                'items' => ['$ref' => '#/components/schemas/Receipt'],
                            ],
                        ],
                    ],
                    'StateResponse' => [
                        'type' => 'object',
                        'required' => ['success', 'message', 'data', 'meta'],
                        'properties' => [
                            'success' => ['type' => 'boolean', 'const' => true],
                            'message' => ['type' => 'string'],
                            'data' => ['$ref' => '#/components/schemas/PosState'],
                            'meta' => ['$ref' => '#/components/schemas/ResponseMeta'],
                        ],
                    ],
                    'CheckoutRequest' => [
                        'type' => 'object',
                        'required' => ['items', 'payment_method'],
                        'properties' => [
                            'payment_method' => [
                                'type' => 'string',
                                'enum' => ['Tunai', 'QRIS', 'Transfer'],
                            ],
                            'cash_received' => [
                                'type' => ['number', 'null'],
                                'minimum' => 0,
                                'description' => 'Optional cash tendered for `Tunai` payments used to compute change.',
                            ],
                            'items' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'items' => [
                                    'type' => 'object',
                                    'required' => ['product_id', 'qty'],
                                    'properties' => [
                                        'product_id' => ['type' => 'integer', 'minimum' => 1],
                                        'qty' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 999],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'CheckoutSuccessResponse' => [
                        'type' => 'object',
                        'required' => ['success', 'message', 'data', 'meta'],
                        'properties' => [
                            'success' => ['type' => 'boolean', 'const' => true],
                            'message' => ['type' => 'string'],
                            'data' => [
                                'type' => 'object',
                                'required' => ['receipt', 'affected_product_ids', 'state'],
                                'properties' => [
                                    'receipt' => ['$ref' => '#/components/schemas/Receipt'],
                                    'affected_product_ids' => [
                                        'type' => 'array',
                                        'description' => 'Ascending sorted product IDs locked during the transaction.',
                                        'items' => ['type' => 'integer'],
                                    ],
                                    'state' => ['$ref' => '#/components/schemas/PosState'],
                                ],
                            ],
                            'meta' => ['$ref' => '#/components/schemas/ResponseMeta'],
                        ],
                    ],
                    'StockShortage' => [
                        'type' => 'object',
                        'required' => ['product_id', 'sku', 'name', 'requested_qty', 'available_stock', 'reason'],
                        'properties' => [
                            'product_id' => ['type' => 'integer'],
                            'sku' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'requested_qty' => ['type' => 'integer'],
                            'available_stock' => ['type' => 'integer'],
                            'reason' => ['type' => 'string'],
                        ],
                    ],
                    'RollbackErrorResponse' => [
                        'type' => 'object',
                        'required' => ['message'],
                        'properties' => [
                            'success' => ['type' => 'boolean', 'const' => false],
                            'message' => ['type' => 'string'],
                            'errors' => [
                                'type' => 'object',
                                'properties' => [
                                    'stock' => [
                                        'type' => 'array',
                                        'items' => ['$ref' => '#/components/schemas/StockShortage'],
                                    ],
                                ],
                                'additionalProperties' => [
                                    'type' => 'array',
                                    'items' => ['type' => 'string'],
                                ],
                            ],
                            'data' => [
                                'type' => 'object',
                                'properties' => [
                                    'state' => ['$ref' => '#/components/schemas/PosState'],
                                ],
                            ],
                            'meta' => ['$ref' => '#/components/schemas/ResponseMeta'],
                        ],
                    ],
                    'ConflictErrorResponse' => [
                        'type' => 'object',
                        'required' => ['success', 'message'],
                        'properties' => [
                            'success' => ['type' => 'boolean', 'const' => false],
                            'message' => ['type' => 'string', 'example' => 'Concurrent stock modification conflict; transaction aborted.'],
                            'errors' => [
                                'type' => 'object',
                                'properties' => [
                                    'stock' => [
                                        'type' => 'array',
                                        'items' => ['$ref' => '#/components/schemas/StockShortage'],
                                    ],
                                ],
                            ],
                            'meta' => ['$ref' => '#/components/schemas/ResponseMeta'],
                        ],
                    ],
                    'RateLimitErrorResponse' => [
                        'type' => 'object',
                        'required' => ['success', 'message', 'meta'],
                        'properties' => [
                            'success' => ['type' => 'boolean', 'const' => false],
                            'message' => ['type' => 'string'],
                            'retry_after' => ['type' => 'integer'],
                            'meta' => ['$ref' => '#/components/schemas/ResponseMeta'],
                        ],
                    ],
                    'ResetSuccessResponse' => [
                        'type' => 'object',
                        'required' => ['success', 'message', 'data', 'meta'],
                        'properties' => [
                            'success' => ['type' => 'boolean', 'const' => true],
                            'message' => ['type' => 'string'],
                            'data' => [
                                'type' => 'object',
                                'required' => ['state'],
                                'properties' => [
                                    'state' => ['$ref' => '#/components/schemas/PosState'],
                                ],
                            ],
                            'meta' => ['$ref' => '#/components/schemas/ResponseMeta'],
                        ],
                    ],
                ],
            ],
        ];

        return response()->json($spec, 200, [], JSON_UNESCAPED_SLASHES);
    }
}
