<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStockException;
use App\Http\Requests\CheckoutRequest;
use App\Services\PosCheckoutService;
use App\Services\PosSandboxService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PosController extends Controller
{
    public function __construct(
        private readonly PosSandboxService $sandboxService,
        private readonly PosCheckoutService $checkoutService,
    ) {}

    /**
     * Render the single-screen tactile Mini POS interface (Zero-Auth Sandbox).
     */
    public function index(Request $request): View
    {
        $sandboxToken = $this->sandboxService->resolveSandboxToken($request);
        $seedMeta = $this->sandboxService->ensureSeeded($sandboxToken);
        $initialState = $this->sandboxService->getState($sandboxToken);

        $initialTrace = $seedMeta['seeded']
            ? $seedMeta['trace']
            : [
                [
                    'step' => 'SANDBOX READY',
                    'status' => 'ok',
                    'detail' => "Sesi Zero-Auth aktif ({$sandboxToken}) · DB {$initialState['db_driver']} · {$initialState['stock_counts']['total']} SKU dimuat",
                ],
            ];

        $endpoints = [
            'state' => route('pos.state', [], false),
            'checkout' => route('pos.checkout', [], false),
            'reset' => route('pos.reset', [], false),
            'simulateRollback' => route('pos.simulate-rollback', [], false),
        ];

        $bootstrapPayload = [
            'state' => $initialState,
            'initialTrace' => $initialTrace,
            'initialAction' => $seedMeta['seeded'] ? 'AUTO-SEED' : 'SANDBOX-READY',
            'initialDurationMs' => $seedMeta['duration_ms'],
            'endpoints' => $endpoints,
        ];

        return view('pos.index', [
            'initialState' => $initialState,
            'initialTrace' => $initialTrace,
            'initialSeeded' => $seedMeta['seeded'],
            'initialDurationMs' => $seedMeta['duration_ms'],
            'endpoints' => $endpoints,
            'bootstrapPayload' => $bootstrapPayload,
        ]);
    }

    /**
     * Return fresh POS state as JSON (auto-seeds sandbox if needed).
     */
    public function state(Request $request): JsonResponse
    {
        $startedAt = microtime(true);
        $sandboxToken = $this->sandboxService->resolveSandboxToken($request);
        $seedMeta = $this->sandboxService->ensureSeeded($sandboxToken);
        $state = $this->sandboxService->getState($sandboxToken);

        return response()->json([
            'success' => true,
            'message' => 'State POS berhasil dimuat.',
            'data' => $state,
            'meta' => [
                'action' => $seedMeta['seeded'] ? 'AUTO-SEED' : 'SYNC-STATE',
                'auto_seeded' => $seedMeta['seeded'],
                'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'trace' => $seedMeta['seeded'] ? $seedMeta['trace'] : [
                    [
                        'step' => 'SYNC STATE',
                        'status' => 'ok',
                        'detail' => "Katalog & ringkasan harian disinkronkan ({$state['summary']['today_transactions']} transaksi hari ini)",
                    ],
                ],
            ],
        ]);
    }

    /**
     * Process atomic checkout (create invoice, snapshot unit_price, decrement stock, refresh summary).
     */
    public function checkout(CheckoutRequest $request): JsonResponse
    {
        $sandboxToken = $this->sandboxService->resolveSandboxToken($request);
        $this->sandboxService->ensureSeeded($sandboxToken);

        if ($this->sandboxService->isTransactionQuotaExceeded($sandboxToken)) {
            $maxTx = (int) config('pos.max_transactions_per_sandbox', 50);

            return response()->json([
                'success' => false,
                'message' => "Batas maksimal {$maxTx} transaksi pada sesi sandbox ini tercapai. Klik Reset Demo untuk mulai sesi bersih.",
                'meta' => [
                    'action' => 'QUOTA-GUARD',
                    'duration_ms' => 0.2,
                    'trace' => [
                        [
                            'step' => 'SANDBOX QUOTA GUARD (HTTP 429)',
                            'status' => 'error',
                            'detail' => "Sesi {$sandboxToken} mencapai batas {$maxTx} transaksi — klik Reset Demo untuk membersihkan DB",
                        ],
                    ],
                ],
            ], 429);
        }

        $validated = $request->validated();

        try {
            $result = $this->checkoutService->processCheckout(
                sandboxToken: $sandboxToken,
                rawItems: $validated['items'],
                paymentMethod: (string) $validated['payment_method'],
                cashReceived: isset($validated['cash_received']) ? (float) $validated['cash_received'] : null,
            );

            $freshState = $this->sandboxService->getState($sandboxToken);

            return response()->json([
                'success' => true,
                'message' => "Transaksi {$result['transaction']['invoice_no']} berhasil diproses secara atomik.",
                'data' => [
                    'receipt' => $result['transaction'],
                    'affected_product_ids' => $result['affected_product_ids'],
                    'state' => $freshState,
                ],
                'meta' => [
                    'action' => 'ATOMIC-COMMIT',
                    'duration_ms' => $result['duration_ms'],
                    'trace' => $result['trace'],
                ],
            ], 201);
        } catch (InsufficientStockException $e) {
            $freshState = $this->sandboxService->getState($sandboxToken);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => [
                    'stock' => $e->getShortages(),
                ],
                'data' => [
                    'state' => $freshState,
                ],
                'meta' => [
                    'action' => 'ATOMIC-ROLLBACK',
                    'duration_ms' => $e->getDurationMs(),
                    'trace' => $e->getTraceSteps(),
                ],
            ], 422);
        }
    }

    /**
     * Reset the active sandbox back to its initial pre-seeded state.
     */
    public function reset(Request $request): JsonResponse
    {
        $sandboxToken = $this->sandboxService->resolveSandboxToken($request);

        $remainingCooldown = $this->sandboxService->checkResetCooldown($sandboxToken);
        if ($remainingCooldown !== null) {
            return response()->json([
                'success' => false,
                'message' => "Cooldown anti-spam aktif. Tunggu {$remainingCooldown} detik sebelum menekan Reset Demo lagi.",
                'retry_after' => $remainingCooldown,
                'meta' => [
                    'action' => 'COOLDOWN-429',
                    'duration_ms' => 0.1,
                    'trace' => [
                        [
                            'step' => 'RESET COOLDOWN GUARD (HTTP 429)',
                            'status' => 'error',
                            'detail' => "Reset berulang terlalu cepat pada {$sandboxToken} — tunggu {$remainingCooldown} detik",
                        ],
                    ],
                ],
            ], 429, ['Retry-After' => (string) $remainingCooldown]);
        }

        $resetMeta = $this->sandboxService->resetSandbox($sandboxToken);
        $freshState = $this->sandboxService->getState($sandboxToken);

        return response()->json([
            'success' => true,
            'message' => 'Data demo berhasil di-reset ke kondisi awal.',
            'data' => [
                'state' => $freshState,
            ],
            'meta' => [
                'action' => 'RESET-DEMO',
                'duration_ms' => $resetMeta['duration_ms'],
                'trace' => $resetMeta['trace'],
            ],
        ]);
    }

    /**
     * Trigger a real over-stock multi-item checkout to prove atomic DB ROLLBACK live.
     */
    public function simulateRollback(Request $request): JsonResponse
    {
        $sandboxToken = $this->sandboxService->resolveSandboxToken($request);
        $this->sandboxService->ensureSeeded($sandboxToken);

        try {
            $this->checkoutService->simulateAtomicRollback($sandboxToken);
        } catch (InsufficientStockException $e) {
            $freshState = $this->sandboxService->getState($sandboxToken);

            return response()->json([
                'success' => false,
                'message' => 'Simulasi Rollback Berhasil: '.$e->getMessage().' Seluruh perubahan dibatalkan (ROLLBACK).',
                'errors' => [
                    'stock' => $e->getShortages(),
                ],
                'data' => [
                    'state' => $freshState,
                ],
                'meta' => [
                    'action' => 'SIMULATED-ROLLBACK',
                    'duration_ms' => $e->getDurationMs(),
                    'trace' => $e->getTraceSteps(),
                ],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Simulasi selesai.',
        ]);
    }
}
