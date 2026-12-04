<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStockException;
use App\Http\Middleware\SetAppLocale;
use App\Http\Requests\CheckoutRequest;
use App\Services\PosCheckoutService;
use App\Services\PosSandboxService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PosController extends Controller
{
    public function __construct(
        private readonly PosSandboxService $sandboxService,
        private readonly PosCheckoutService $checkoutService,
    ) {}

    /**
     * Switch application locale, set shared mukrim_lang cookie, and redirect back without ?lang=.
     */
    public function switchLocale(Request $request, string $locale): RedirectResponse
    {
        $locale = in_array($locale, SetAppLocale::SUPPORTED_LOCALES, true) ? $locale : 'id';

        SetAppLocale::queueLocaleCookie($request, $locale);

        $previous = url()->previous();
        $parsed = parse_url($previous);
        $target = route('pos.index');

        if (! empty($parsed['path']) && ! str_starts_with($parsed['path'], '/lang/')) {
            $queryParams = [];
            if (! empty($parsed['query'])) {
                parse_str($parsed['query'], $queryParams);
                unset($queryParams['lang']);
            }

            $base = (! empty($parsed['scheme']) && ! empty($parsed['host']))
                ? $parsed['scheme'].'://'.$parsed['host'].(! empty($parsed['port']) ? ':'.$parsed['port'] : '')
                : '';

            $queryString = http_build_query($queryParams);
            $target = $base.$parsed['path'].($queryString !== '' ? '?'.$queryString : '');
        }

        return redirect()->to($target);
    }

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
                    'detail' => __('pos.api.sandbox_ready_detail', [
                        'token' => $sandboxToken,
                        'driver' => $initialState['db_driver'],
                        'total' => $initialState['stock_counts']['total'],
                    ]),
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

        $i18nPayload = array_merge(__('pos.js'), [
            'locale' => app()->getLocale(),
            'categories' => __('pos.catalog.categories'),
            'paymentMethods' => __('pos.receipt.methods'),
            'stockLabels' => __('pos.stock'),
        ]);

        return view('pos.index', [
            'initialState' => $initialState,
            'initialTrace' => $initialTrace,
            'initialSeeded' => $seedMeta['seeded'],
            'initialDurationMs' => $seedMeta['duration_ms'],
            'endpoints' => $endpoints,
            'bootstrapPayload' => $bootstrapPayload,
            'i18nPayload' => $i18nPayload,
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
            'message' => __('pos.api.state_loaded'),
            'data' => $state,
            'meta' => [
                'action' => $seedMeta['seeded'] ? 'AUTO-SEED' : 'SYNC-STATE',
                'auto_seeded' => $seedMeta['seeded'],
                'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'trace' => $seedMeta['seeded'] ? $seedMeta['trace'] : [
                    [
                        'step' => 'SYNC STATE',
                        'status' => 'ok',
                        'detail' => __('pos.api.sync_state_detail', [
                            'count' => $state['summary']['today_transactions'],
                        ]),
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
                'message' => __('pos.api.quota_exceeded_msg', ['max' => $maxTx]),
                'meta' => [
                    'action' => 'QUOTA-GUARD',
                    'duration_ms' => 0.2,
                    'trace' => [
                        [
                            'step' => 'SANDBOX QUOTA GUARD (HTTP 429)',
                            'status' => 'error',
                            'detail' => __('pos.api.quota_exceeded_detail', [
                                'token' => $sandboxToken,
                                'max' => $maxTx,
                            ]),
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
                'message' => __('pos.api.checkout_success', [
                    'invoice' => $result['transaction']['invoice_no'],
                ]),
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
                'message' => __('pos.api.cooldown_msg', ['seconds' => $remainingCooldown]),
                'retry_after' => $remainingCooldown,
                'meta' => [
                    'action' => 'COOLDOWN-429',
                    'duration_ms' => 0.1,
                    'trace' => [
                        [
                            'step' => 'RESET COOLDOWN GUARD (HTTP 429)',
                            'status' => 'error',
                            'detail' => __('pos.api.cooldown_detail', [
                                'token' => $sandboxToken,
                                'seconds' => $remainingCooldown,
                            ]),
                        ],
                    ],
                ],
            ], 429, ['Retry-After' => (string) $remainingCooldown]);
        }

        $resetMeta = $this->sandboxService->resetSandbox($sandboxToken);
        $freshState = $this->sandboxService->getState($sandboxToken);

        return response()->json([
            'success' => true,
            'message' => __('pos.api.reset_success'),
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
                'message' => __('pos.api.sim_rollback_prefix', ['reason' => $e->getMessage()]),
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
            'message' => __('pos.api.sim_done'),
        ]);
    }
}
