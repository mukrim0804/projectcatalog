<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $rateLimitResponse = static function (string $actionLabel, string $messageKey): \Closure {
            return static function (Request $request, array $headers) use ($actionLabel, $messageKey): Response {
                $retryAfter = (int) ($headers['Retry-After'] ?? 15);
                $translatedMessage = __($messageKey);

                return response()->json([
                    'success' => false,
                    'message' => __('pos.api.rate_limit_retry', [
                        'message' => $translatedMessage,
                        'seconds' => $retryAfter,
                    ]),
                    'retry_after' => $retryAfter,
                    'meta' => [
                        'action' => 'RATE-LIMITED',
                        'duration_ms' => 0.1,
                        'trace' => [
                            [
                                'step' => 'ANTI-SPAM GUARD (HTTP 429)',
                                'status' => 'error',
                                'detail' => __('pos.api.rate_limit_trace', [
                                    'action' => $actionLabel,
                                    'ip' => $request->ip(),
                                    'seconds' => $retryAfter,
                                ]),
                            ],
                        ],
                    ],
                ], 429, $headers);
            };
        };

        RateLimiter::for('pos-checkout', function (Request $request) use ($rateLimitResponse): array {
            $ip = (string) $request->ip();

            return [
                Limit::perMinute((int) config('pos.rate_limits.checkout_per_minute', 15))
                    ->by("pos:checkout:min:{$ip}")
                    ->response($rateLimitResponse('CHECKOUT', 'pos.api.rate_limit_checkout_min')),
                Limit::perHour((int) config('pos.rate_limits.checkout_per_hour', 80))
                    ->by("pos:checkout:hr:{$ip}")
                    ->response($rateLimitResponse('CHECKOUT', 'pos.api.rate_limit_checkout_hr')),
            ];
        });

        RateLimiter::for('pos-reset', function (Request $request) use ($rateLimitResponse): array {
            $ip = (string) $request->ip();

            return [
                Limit::perMinute((int) config('pos.rate_limits.reset_per_minute', 4))
                    ->by("pos:reset:min:{$ip}")
                    ->response($rateLimitResponse('RESET-DEMO', 'pos.api.rate_limit_reset_min')),
                Limit::perHour((int) config('pos.rate_limits.reset_per_hour', 20))
                    ->by("pos:reset:hr:{$ip}")
                    ->response($rateLimitResponse('RESET-DEMO', 'pos.api.rate_limit_reset_hr')),
            ];
        });

        RateLimiter::for('pos-rollback', function (Request $request) use ($rateLimitResponse): Limit {
            return Limit::perMinute((int) config('pos.rate_limits.rollback_per_minute', 10))
                ->by('pos:rollback:min:'.(string) $request->ip())
                ->response($rateLimitResponse('SIMULATE-ROLLBACK', 'pos.api.rate_limit_rollback_min'));
        });

        RateLimiter::for('pos-state', function (Request $request) use ($rateLimitResponse): Limit {
            return Limit::perMinute((int) config('pos.rate_limits.state_per_minute', 45))
                ->by('pos:state:min:'.(string) $request->ip())
                ->response($rateLimitResponse('SYNC-STATE', 'pos.api.rate_limit_state_min'));
        });

        RateLimiter::for('pos-api-write', function (Request $request) use ($rateLimitResponse): Limit {
            return Limit::perMinute((int) config('pos.rate_limits.api_write_per_minute', 10))
                ->by('pos:api-write:min:'.(string) $request->ip())
                ->response($rateLimitResponse('API-WRITE', 'pos.api.rate_limit_api_write_min'));
        });
    }
}
