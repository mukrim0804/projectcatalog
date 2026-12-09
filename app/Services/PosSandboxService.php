<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PosSandboxService
{
    public const SESSION_KEY = 'pos_sandbox_token';

    /**
     * Resolve Zero-Auth guest sandbox token safely with anti-bot flood protection.
     */
    public function resolveSandboxToken(Request $request): string
    {
        // Only honor arbitrary X-Sandbox-Token headers outside production (tests/local) or if explicitly enabled.
        $allowHeaderToken = ! app()->isProduction() || (bool) config('pos.allow_header_token', false);
        if ($allowHeaderToken) {
            $headerToken = trim((string) $request->header('X-Sandbox-Token', ''));
            if ($headerToken !== '') {
                return preg_replace('/[^A-Za-z0-9_-]/', '', substr($headerToken, 0, 32)) ?: 'default';
            }
        }

        $ipHash = substr(hash('sha256', (string) $request->ip()), 0, 12);

        if ($request->hasSession()) {
            $token = (string) $request->session()->get(self::SESSION_KEY, '');
            if ($token !== '') {
                return $token;
            }

            // Anti-bot guard: stop cookie-less Python/cURL GET floods from minting infinite DB sandboxes.
            $maxPerIp = max(1, (int) config('pos.max_new_sandboxes_per_ip', 3));
            $windowSeconds = max(60, (int) config('pos.ip_sandbox_window_minutes', 30) * 60);
            $countKey = "pos:ip-seed-count:{$ipHash}";
            $lastTokenKey = "pos:ip-last-token:{$ipHash}";

            $issuedCount = (int) Cache::get($countKey, 0);
            $cachedLastToken = (string) Cache::get($lastTokenKey, '');

            if ($issuedCount >= $maxPerIp && $cachedLastToken !== '') {
                $request->session()->put(self::SESSION_KEY, $cachedLastToken);

                return $cachedLastToken;
            }

            $token = 'SBX-'.strtoupper(Str::random(6));
            $request->session()->put(self::SESSION_KEY, $token);

            Cache::put($countKey, $issuedCount + 1, $windowSeconds);
            Cache::put($lastTokenKey, $token, $windowSeconds);

            return $token;
        }

        // Stateless production fallback: bind to IP hash so bots cannot spawn unbounded tokens.
        return 'SBX-IP-'.strtoupper(substr($ipHash, 0, 6));
    }

    /**
     * Auto-seed sandbox data on first access if empty + opportunistic stale sandbox cleanup.
     *
     * @return array{seeded: bool, trace: array<int, array<string, mixed>>, duration_ms: float}
     */
    public function ensureSeeded(string $sandboxToken): array
    {
        $startedAt = microtime(true);

        if (Product::where('sandbox_token', $sandboxToken)->exists()) {
            return [
                'seeded' => false,
                'trace' => [],
                'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
            ];
        }

        $this->pruneStaleSandboxes(force: false);

        return $this->seedFreshDataset($sandboxToken, 'AUTO-SEED');
    }

    /**
     * Reset only the active sandbox back to its initial pre-seeded state.
     *
     * @return array{seeded: bool, trace: array<int, array<string, mixed>>, duration_ms: float}
     */
    public function resetSandbox(string $sandboxToken): array
    {
        return $this->seedFreshDataset($sandboxToken, 'RESET-DEMO');
    }

    /**
     * Enforce a short cooldown between consecutive Reset Demo actions on the same sandbox.
     * Returns remaining seconds if blocked, or null if allowed.
     */
    public function checkResetCooldown(string $sandboxToken): ?int
    {
        $cooldownSeconds = (int) config('pos.reset_cooldown_seconds', 5);
        if ($cooldownSeconds <= 0) {
            return null;
        }

        $cacheKey = 'pos:reset-cooldown:'.sha1($sandboxToken);
        $expiresAt = Cache::get($cacheKey);

        if (is_int($expiresAt) && $expiresAt > time()) {
            return max(1, $expiresAt - time());
        }

        Cache::put($cacheKey, time() + $cooldownSeconds, $cooldownSeconds);

        return null;
    }

    /**
     * Prevent a single sandbox from accumulating unbounded transaction rows.
     */
    public function isTransactionQuotaExceeded(string $sandboxToken): bool
    {
        $maxTx = max(5, (int) config('pos.max_transactions_per_sandbox', 50));

        return Transaction::where('sandbox_token', $sandboxToken)->count() >= $maxTx;
    }

    /**
     * Prune expired sandboxes (> TTL hours) and enforce a hard global cap on active sandboxes.
     * Runs opportunistically (throttled via Cache) so DB storage stays bounded without needing cron.
     */
    public function pruneStaleSandboxes(bool $force = false, ?int $ttlHours = null): int
    {
        if (! $force) {
            // Run at most once every 10 minutes automatically.
            if (! Cache::add('pos:prune-lock', 1, 600)) {
                return 0;
            }
        }

        $effectiveTtl = max(1, $ttlHours ?? (int) config('pos.sandbox_ttl_hours', 24));
        $cutoff = now()->subHours($effectiveTtl)->toDateTimeString();

        // 1) Collect sandboxes whose newest product/transaction activity is older than TTL.
        // Use aggregate expressions in HAVING/ORDER BY for full PostgreSQL 16 & MySQL 8 compatibility.
        $expiredTokens = DB::table('products')
            ->select('sandbox_token')
            ->where('sandbox_token', '!=', 'SBX-PUBLIC')
            ->groupBy('sandbox_token')
            ->havingRaw('MAX(updated_at) < ?', [$cutoff])
            ->pluck('sandbox_token')
            ->all();

        $deletedCount = 0;
        if ($expiredTokens !== []) {
            $deletedCount += $this->deleteSandboxes($expiredTokens);
        }

        // 2) Enforce hard global cap on active sandboxes by evicting the oldest ones first.
        $maxActive = max(5, (int) config('pos.max_active_sandboxes', 60));
        $activeTokens = DB::table('products')
            ->select('sandbox_token')
            ->where('sandbox_token', '!=', 'SBX-PUBLIC')
            ->groupBy('sandbox_token')
            ->orderByRaw('MAX(updated_at) DESC')
            ->pluck('sandbox_token')
            ->all();

        if (count($activeTokens) > $maxActive) {
            $overflowTokens = array_slice($activeTokens, $maxActive);
            $deletedCount += $this->deleteSandboxes($overflowTokens);
        }

        return $deletedCount;
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function deleteSandboxes(array $tokens): int
    {
        if ($tokens === []) {
            return 0;
        }

        DB::transaction(function () use ($tokens): void {
            $txIds = Transaction::whereIn('sandbox_token', $tokens)->pluck('id');
            if ($txIds->isNotEmpty()) {
                TransactionItem::whereIn('transaction_id', $txIds)->delete();
                Transaction::whereIn('id', $txIds)->delete();
            }
            Product::whereIn('sandbox_token', $tokens)->delete();
        });

        return count($tokens);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function initialCatalogDefinition(): array
    {
        return [
            // Stok Aman (Hijau)
            [
                'sku' => 'SKU-KP01',
                'name' => 'Kopi Susu Gula Aren',
                'category' => 'Minuman',
                'price' => 18000,
                'stock' => 24,
                'low_stock_threshold' => 3,
            ],
            [
                'sku' => 'SKU-KP02',
                'name' => 'Americano Dingin',
                'category' => 'Minuman',
                'price' => 15000,
                'stock' => 18,
                'low_stock_threshold' => 3,
            ],
            [
                'sku' => 'SKU-RT01',
                'name' => 'Roti Sourdough Cokelat',
                'category' => 'Bakery',
                'price' => 22000,
                'stock' => 20,
                'low_stock_threshold' => 3,
            ],
            [
                'sku' => 'SKU-TH01',
                'name' => 'Es Teh Tarik Kampung',
                'category' => 'Minuman',
                'price' => 12000,
                'stock' => 22,
                'low_stock_threshold' => 3,
            ],
            [
                'sku' => 'SKU-SN01',
                'name' => 'Keripik Pisang Lumer',
                'category' => 'Snack',
                'price' => 14000,
                'stock' => 15,
                'low_stock_threshold' => 3,
            ],
            [
                'sku' => 'SKU-MN01',
                'name' => 'Air Mineral Botol 600ml',
                'category' => 'Minuman',
                'price' => 5000,
                'stock' => 30,
                'low_stock_threshold' => 5,
            ],
            // Stok Kritis / Menipis (Oranye Terakota — sisa 1–2)
            [
                'sku' => 'SKU-RT02',
                'name' => 'Croissant Butter Premium',
                'category' => 'Bakery',
                'price' => 25000,
                'stock' => 2,
                'low_stock_threshold' => 3,
            ],
            [
                'sku' => 'SKU-KP03',
                'name' => 'Matcha Oat Latte',
                'category' => 'Minuman',
                'price' => 26000,
                'stock' => 1,
                'low_stock_threshold' => 3,
            ],
            // Stok Habis (Merah — 0)
            [
                'sku' => 'SKU-SN02',
                'name' => 'Brownies Fudgy Mini Box',
                'category' => 'Bakery',
                'price' => 32000,
                'stock' => 0,
                'low_stock_threshold' => 3,
            ],
            [
                'sku' => 'SKU-RT03',
                'name' => 'Cinnamon Roll Glaze',
                'category' => 'Bakery',
                'price' => 20000,
                'stock' => 0,
                'low_stock_threshold' => 3,
            ],
        ];
    }

    /**
     * Build complete POS state (catalog, daily summary, recent transactions, metadata).
     *
     * @return array<string, mixed>
     */
    public function getState(string $sandboxToken): array
    {
        $products = Product::where('sandbox_token', $sandboxToken)
            ->orderByRaw('CASE WHEN stock = 0 THEN 2 WHEN stock <= low_stock_threshold THEN 1 ELSE 0 END')
            ->orderBy('id')
            ->get();

        $todayStart = now()->startOfDay();
        $todayEnd = now()->endOfDay();

        $todayTransactionsQuery = Transaction::where('sandbox_token', $sandboxToken)
            ->whereBetween('created_at', [$todayStart, $todayEnd]);

        $todayRevenue = (float) (clone $todayTransactionsQuery)->sum('total_amount');
        $todayCount = (int) (clone $todayTransactionsQuery)->count();

        $topProductRow = DB::table('transaction_items')
            ->join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
            ->join('products', 'products.id', '=', 'transaction_items.product_id')
            ->where('transactions.sandbox_token', $sandboxToken)
            ->whereBetween('transactions.created_at', [$todayStart, $todayEnd])
            ->select(
                'products.id',
                'products.sku',
                'products.name',
                DB::raw('SUM(transaction_items.qty) as total_qty'),
                DB::raw('SUM(transaction_items.subtotal) as total_revenue')
            )
            ->groupBy('products.id', 'products.sku', 'products.name')
            ->orderByDesc('total_qty')
            ->orderByDesc('total_revenue')
            ->first();

        $recentTransactions = Transaction::with(['items.product'])
            ->where('sandbox_token', $sandboxToken)
            ->latest('created_at')
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(static fn (Transaction $tx): array => $tx->toReceiptArray())
            ->values()
            ->all();

        $stockCounts = [
            'available' => $products->where('stock_status', 'available')->count(),
            'low' => $products->where('stock_status', 'low')->count(),
            'out' => $products->where('stock_status', 'out')->count(),
            'total' => $products->count(),
        ];

        $categories = $products->pluck('category')->unique()->values()->all();

        return [
            'sandbox_token' => $sandboxToken,
            'db_driver' => strtoupper((string) DB::connection()->getDriverName()),
            'server_time' => now()->format('d M Y, H:i:s'),
            'categories' => $categories,
            'stock_counts' => $stockCounts,
            'products' => $products->map(static fn (Product $product): array => $product->toPosArray())->values()->all(),
            'summary' => [
                'today_revenue' => $todayRevenue,
                'today_transactions' => $todayCount,
                'top_product' => $topProductRow ? [
                    'id' => (int) $topProductRow->id,
                    'sku' => (string) $topProductRow->sku,
                    'name' => (string) $topProductRow->name,
                    'total_qty' => (int) $topProductRow->total_qty,
                    'total_revenue' => (float) $topProductRow->total_revenue,
                ] : null,
            ],
            'recent_transactions' => $recentTransactions,
        ];
    }

    /**
     * @return array{seeded: bool, trace: array<int, array<string, mixed>>, duration_ms: float}
     */
    private function seedFreshDataset(string $sandboxToken, string $actionLabel): array
    {
        $startedAt = microtime(true);
        $trace = [];

        DB::transaction(function () use ($sandboxToken, $actionLabel, &$trace): void {
            $trace[] = [
                'step' => 'BEGIN',
                'status' => 'info',
                'detail' => __('pos.api.seed_begin_detail', [
                    'action' => $actionLabel,
                    'token' => $sandboxToken,
                ]),
            ];

            // Delete previous sandbox records safely in FK order.
            $existingTxIds = Transaction::where('sandbox_token', $sandboxToken)->pluck('id');
            if ($existingTxIds->isNotEmpty()) {
                TransactionItem::whereIn('transaction_id', $existingTxIds)->delete();
                Transaction::whereIn('id', $existingTxIds)->delete();
            }
            Product::where('sandbox_token', $sandboxToken)->delete();

            $createdProducts = [];
            foreach ($this->initialCatalogDefinition() as $item) {
                $product = Product::create([
                    'sandbox_token' => $sandboxToken,
                    'sku' => $item['sku'],
                    'name' => $item['name'],
                    'category' => $item['category'],
                    'price' => $item['price'],
                    'stock' => $item['stock'],
                    'initial_stock' => $item['stock'],
                    'low_stock_threshold' => $item['low_stock_threshold'],
                ]);
                $createdProducts[$product->sku] = $product;
            }

            $trace[] = [
                'step' => 'SEED PRODUCTS',
                'status' => 'ok',
                'detail' => __('pos.api.seed_products_detail'),
            ];

            // Pre-seed 2 realistic transactions earlier today so Daily Summary is immediately alive.
            $tokenShort = substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($sandboxToken)), -4) ?: 'DEMO';
            $dateCode = now()->format('Ymd');

            $initialSales = [
                [
                    'invoice_no' => "INV-{$dateCode}-{$tokenShort}-0001",
                    'payment_method' => 'QRIS',
                    'minutes_ago' => 42,
                    'lines' => [
                        ['sku' => 'SKU-KP01', 'qty' => 2],
                        ['sku' => 'SKU-RT01', 'qty' => 1],
                    ],
                ],
                [
                    'invoice_no' => "INV-{$dateCode}-{$tokenShort}-0002",
                    'payment_method' => 'Tunai',
                    'minutes_ago' => 16,
                    'lines' => [
                        ['sku' => 'SKU-KP01', 'qty' => 1],
                        ['sku' => 'SKU-KP02', 'qty' => 2],
                        ['sku' => 'SKU-SN01', 'qty' => 1],
                    ],
                ],
            ];

            foreach ($initialSales as $sale) {
                $timestamp = now()->subMinutes($sale['minutes_ago']);
                $total = 0.0;
                $linePayloads = [];

                foreach ($sale['lines'] as $line) {
                    $product = $createdProducts[$line['sku']];
                    $unitPrice = (float) $product->price;
                    $subtotal = round($unitPrice * $line['qty'], 2);
                    $total += $subtotal;

                    $linePayloads[] = [
                        'product_id' => $product->id,
                        'qty' => $line['qty'],
                        'unit_price' => $unitPrice,
                        'subtotal' => $subtotal,
                    ];
                }

                $transaction = Transaction::create([
                    'sandbox_token' => $sandboxToken,
                    'invoice_no' => $sale['invoice_no'],
                    'total_amount' => round($total, 2),
                    'payment_method' => $sale['payment_method'],
                    'cash_received' => round($total, 2),
                    'change_amount' => 0,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);

                foreach ($linePayloads as $payload) {
                    TransactionItem::create([
                        'transaction_id' => $transaction->id,
                        'product_id' => $payload['product_id'],
                        'qty' => $payload['qty'],
                        'unit_price' => $payload['unit_price'],
                        'subtotal' => $payload['subtotal'],
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ]);
                }
            }

            $trace[] = [
                'step' => 'SEED TRANSACTIONS',
                'status' => 'ok',
                'detail' => __('pos.api.seed_transactions_detail'),
            ];

            $trace[] = [
                'step' => 'COMMIT',
                'status' => 'ok',
                'detail' => __('pos.api.seed_commit_detail'),
            ];
        });

        return [
            'seeded' => true,
            'trace' => $trace,
            'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ];
    }
}
