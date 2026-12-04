@php
    $currentLocale = app()->getLocale();
    $categoryLabels = __('pos.catalog.categories');
@endphp
<!DOCTYPE html>
<html lang="{{ $currentLocale }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('pos.meta.title') }}</title>
    <meta name="description" content="{{ __('pos.meta.description') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/pos.css') }}?v=3">
</head>
<body>
    {{-- Top Register Header --}}
    <header class="pos-header">
        <div class="pos-header-inner">
            <div class="brand-group">
                <span class="brand-tag mono">{{ __('pos.header.brand_tag') }}</span>
                <div class="brand-copy">
                    <h1 class="brand-title">{{ __('pos.header.brand_title') }}</h1>
                    <p class="brand-sub">{{ __('pos.header.brand_sub') }}</p>
                </div>
            </div>

            <div class="header-actions">
                <span class="sandbox-pill mono" title="{{ __('pos.header.sandbox_title') }}">
                    <span class="pill-dot" aria-hidden="true"></span>
                    <span>{{ __('pos.header.sandbox_label') }}</span>
                    <span class="pill-sep">/</span>
                    <strong id="sandboxTokenLabel">{{ $initialState['sandbox_token'] }}</strong>
                </span>

                <nav class="lang-switch mono" aria-label="{{ __('pos.header.language_switcher') }}">
                    <a
                        href="{{ route('locale.switch', ['locale' => 'id']) }}"
                        class="lang-opt {{ $currentLocale === 'id' ? 'is-active' : '' }}"
                        aria-current="{{ $currentLocale === 'id' ? 'true' : 'false' }}"
                        hreflang="id"
                    >ID</a>
                    <a
                        href="{{ route('locale.switch', ['locale' => 'en']) }}"
                        class="lang-opt {{ $currentLocale === 'en' ? 'is-active' : '' }}"
                        aria-current="{{ $currentLocale === 'en' ? 'true' : 'false' }}"
                        hreflang="en"
                    >EN</a>
                </nav>

                <div class="header-btn-row">
                    <button type="button" id="btnOpenHistory" class="btn-tactile btn-neutral" title="{{ __('pos.header.history_title') }}">
                        {{ __('pos.header.history_btn') }} (<span id="historyCountBadge" class="mono">{{ count($initialState['recent_transactions']) }}</span>)
                    </button>
                    <button type="button" id="btnSimulateRollback" class="btn-tactile btn-terracotta" title="{{ __('pos.header.rollback_title') }}">
                        {{ __('pos.header.rollback_btn') }}
                    </button>
                    <button type="button" id="btnResetDemo" class="btn-tactile btn-ink" title="{{ __('pos.header.reset_title') }}">
                        {{ __('pos.header.reset_btn') }}
                    </button>
                </div>
            </div>
        </div>
    </header>

    <main class="pos-shell">
        {{-- Top Daily Summary Metrics (Same Screen — No Page Switching) --}}
        <section class="summary-strip" aria-label="{{ __('pos.summary.aria_label') }}">
            <article class="metric-card" id="cardRevenue">
                <div class="metric-head">
                    <span class="metric-label">{{ __('pos.summary.revenue_label') }}</span>
                    <span class="metric-delta mono" id="revenueDelta" aria-live="polite"></span>
                </div>
                <p class="metric-value mono" id="metricRevenue">
                    Rp {{ number_format($initialState['summary']['today_revenue'], 0, ',', '.') }}
                </p>
                <p class="metric-foot">{{ __('pos.summary.revenue_foot') }}</p>
            </article>

            <article class="metric-card" id="cardTxCount">
                <div class="metric-head">
                    <span class="metric-label">{{ __('pos.summary.tx_label') }}</span>
                    <span class="metric-delta mono" id="txCountDelta" aria-live="polite"></span>
                </div>
                <p class="metric-value mono" id="metricTxCount">
                    {{ $initialState['summary']['today_transactions'] }} <span class="metric-unit">{{ __('pos.summary.tx_unit') }}</span>
                </p>
                <p class="metric-foot">{{ __('pos.summary.tx_foot_prefix') }} <code class="mono">DB::transaction</code></p>
            </article>

            <article class="metric-card metric-card-wide" id="cardTopProduct">
                <div class="metric-head">
                    <span class="metric-label">{{ __('pos.summary.top_label') }}</span>
                    <span class="metric-sku mono" id="metricTopSku">
                        {{ $initialState['summary']['top_product']['sku'] ?? '—' }}
                    </span>
                </div>
                <p class="metric-value metric-value-text" id="metricTopName">
                    {{ $initialState['summary']['top_product']['name'] ?? __('pos.summary.top_empty_name') }}
                </p>
                <p class="metric-foot mono" id="metricTopQty">
                    @if ($initialState['summary']['top_product'])
                        {{ $initialState['summary']['top_product']['total_qty'] }} {{ __('pos.summary.top_sold_unit') }} · Rp {{ number_format($initialState['summary']['top_product']['total_revenue'], 0, ',', '.') }}
                    @else
                        {{ __('pos.summary.top_empty_foot') }}
                    @endif
                </p>
            </article>
        </section>

        {{-- 3-Step HR Guide Banner --}}
        <section class="guide-banner" aria-label="{{ __('pos.guide.aria_label') }}">
            <span class="guide-kicker mono">{{ __('pos.guide.kicker') }}</span>
            <p class="guide-text">
                <span class="guide-step"><strong class="mono">1.</strong> {{ __('pos.guide.step_1') }}</span>
                <span class="guide-arrow" aria-hidden="true">→</span>
                <span class="guide-step"><strong class="mono">2.</strong> {{ __('pos.guide.step_2') }}</span>
                <span class="guide-arrow" aria-hidden="true">→</span>
                <span class="guide-step"><strong class="mono">3.</strong> {{ __('pos.guide.step_3') }}</span>
            </p>
        </section>

        {{-- Inline Status / Alert Toast Strip --}}
        <div id="posAlert" class="pos-alert" role="alert" aria-live="assertive" hidden>
            <div class="pos-alert-body">
                <strong id="posAlertTitle" class="pos-alert-title"></strong>
                <span id="posAlertMessage" class="pos-alert-message"></span>
            </div>
            <button type="button" id="posAlertClose" class="pos-alert-close" aria-label="{{ __('pos.alert.close_aria') }}">×</button>
        </div>

        {{-- Single-Screen Split View: Left Catalog Grid | Right Thermal Receipt Paper --}}
        <div class="pos-split">
            {{-- LEFT: Product Catalog --}}
            <section class="catalog-section" aria-label="{{ __('pos.catalog.aria_label') }}">
                <div class="catalog-toolbar">
                    <div class="category-tabs" id="categoryTabs" role="tablist" aria-label="{{ __('pos.catalog.filter_aria') }}">
                        <button type="button" role="tab" class="cat-tab active" data-category="ALL">{{ __('pos.catalog.all_categories') }}</button>
                        @foreach ($initialState['categories'] as $category)
                            <button type="button" role="tab" class="cat-tab" data-category="{{ $category }}">{{ $categoryLabels[$category] ?? $category }}</button>
                        @endforeach
                    </div>

                    <div class="catalog-search-wrap">
                        <label for="catalogSearch" class="sr-only">{{ __('pos.catalog.search_label') }}</label>
                        <input
                            type="search"
                            id="catalogSearch"
                            class="catalog-search"
                            placeholder="{{ __('pos.catalog.search_placeholder') }}"
                            autocomplete="off"
                        >
                    </div>
                </div>

                <div class="stock-legend mono" aria-label="{{ __('pos.catalog.legend_aria') }}">
                    <span class="legend-item">
                        <span class="status-dot dot-available"></span>
                        {{ __('pos.catalog.legend_available') }} (<span id="countAvailable">{{ $initialState['stock_counts']['available'] }}</span>)
                    </span>
                    <span class="legend-item">
                        <span class="status-dot dot-low"></span>
                        {{ __('pos.catalog.legend_low') }} (<span id="countLow">{{ $initialState['stock_counts']['low'] }}</span>)
                    </span>
                    <span class="legend-item">
                        <span class="status-dot dot-out"></span>
                        {{ __('pos.catalog.legend_out') }} (<span id="countOut">{{ $initialState['stock_counts']['out'] }}</span>)
                    </span>
                </div>

                <div id="productGrid" class="product-grid" aria-live="polite">
                    {{-- Server-side initial render for instant First Paint (hydrated seamlessly by pos.js) --}}
                    @foreach ($initialState['products'] as $product)
                        <button
                            type="button"
                            class="product-card status-{{ $product['stock_status'] }}"
                            data-product-id="{{ $product['id'] }}"
                            data-sku="{{ $product['sku'] }}"
                            data-category="{{ $product['category'] }}"
                        >
                            <div class="product-card-top">
                                <span class="product-sku mono">{{ $product['sku'] }}</span>
                                <span class="stock-badge badge-{{ $product['stock_status'] }} mono">
                                    {{ __('pos.catalog.stock_prefix') }} {{ $product['stock'] }} · {{ strtoupper($product['stock_label']) }}
                                </span>
                            </div>

                            <div class="product-card-mid">
                                <h2 class="product-name">{{ $product['name'] }}</h2>
                                <span class="product-category">{{ $categoryLabels[$product['category']] ?? $product['category'] }}</span>
                            </div>

                            <div class="product-card-bottom">
                                <span class="product-price mono">Rp {{ number_format($product['price'], 0, ',', '.') }}</span>
                                <span class="product-cta mono">
                                    {{ $product['stock'] > 0 ? __('pos.catalog.cta_add') : __('pos.catalog.cta_test_reject') }}
                                </span>
                            </div>
                        </button>
                    @endforeach
                </div>

                <div id="catalogEmptyState" class="catalog-empty" hidden>
                    <p>{{ __('pos.catalog.empty_message') }}</p>
                    <button type="button" id="btnClearFilter" class="btn-tactile btn-neutral">{{ __('pos.catalog.show_all') }}</button>
                </div>
            </section>

            {{-- RIGHT: Interactive Thermal Receipt Paper (Desktop Sticky / Mobile Drawer) --}}
            <div id="receiptBackdrop" class="receipt-backdrop" hidden></div>
            <aside id="receiptColumn" class="receipt-column" aria-label="{{ __('pos.receipt.aria_label') }}">
                <div class="receipt-drawer-bar">
                    <span class="mono">{{ __('pos.receipt.drawer_title') }}</span>
                    <button type="button" id="btnCloseReceiptMobile" class="btn-drawer-close" aria-label="{{ __('pos.receipt.drawer_close_aria') }}">
                        {{ __('pos.receipt.close') }}
                    </button>
                </div>

                <div class="receipt-paper-wrap">
                    <div class="receipt-paper" id="receiptPaper">
                        {{-- Thermal Receipt Store Header --}}
                        <div class="receipt-header">
                            <p class="receipt-store">{{ __('pos.receipt.store_name') }}</p>
                            <p class="receipt-meta mono">{{ __('pos.receipt.store_meta') }}</p>
                            <div class="receipt-dashed" aria-hidden="true"></div>
                            <div class="receipt-info-row mono">
                                <span>{{ __('pos.receipt.invoice_prefix') }} <strong id="receiptInvoiceLabel">{{ __('pos.receipt.draft_invoice') }}</strong></span>
                                <span id="receiptDateLabel">{{ $initialState['server_time'] }}</span>
                            </div>
                            <div class="receipt-dashed" aria-hidden="true"></div>
                        </div>

                        {{-- MODE 1: ACTIVE CART --}}
                        <div id="cartView" class="receipt-body">
                            <div id="cartEmpty" class="cart-empty">
                                <p class="cart-empty-code mono">{{ __('pos.receipt.empty_code') }}</p>
                                <p class="cart-empty-hint">
                                    {{ __('pos.receipt.empty_hint_before') }} <strong>{{ __('pos.receipt.empty_hint_strong') }}</strong> {{ __('pos.receipt.empty_hint_after') }}
                                </p>
                            </div>

                            <div id="cartItemsList" class="cart-items-list" hidden></div>

                            <div class="receipt-dashed" aria-hidden="true"></div>

                            {{-- Totals --}}
                            <div class="receipt-totals mono">
                                <div class="total-row">
                                    <span>{{ __('pos.receipt.total_items') }}</span>
                                    <span id="cartTotalQty">0 {{ __('pos.receipt.unit_label') }}</span>
                                </div>
                                <div class="total-row total-grand">
                                    <span>{{ __('pos.receipt.total_due') }}</span>
                                    <strong id="cartGrandTotal">Rp 0</strong>
                                </div>
                            </div>

                            {{-- Payment Method --}}
                            <div class="payment-block">
                                <span class="payment-label mono">{{ __('pos.receipt.payment_method_label') }}</span>
                                <div class="payment-methods" role="radiogroup" aria-label="{{ __('pos.receipt.payment_method_aria') }}">
                                    <button type="button" class="pay-opt active" data-method="Tunai" aria-checked="true">{{ __('pos.receipt.methods.Tunai') }}</button>
                                    <button type="button" class="pay-opt" data-method="QRIS" aria-checked="false">{{ __('pos.receipt.methods.QRIS') }}</button>
                                    <button type="button" class="pay-opt" data-method="Transfer" aria-checked="false">{{ __('pos.receipt.methods.Transfer') }}</button>
                                </div>

                                <div id="cashQuickWrap" class="cash-quick-wrap">
                                    <div class="cash-input-row">
                                        <label for="cashReceivedInput" class="mono">{{ __('pos.receipt.cash_received_label') }}</label>
                                        <input
                                            type="number"
                                            id="cashReceivedInput"
                                            class="cash-input mono"
                                            min="0"
                                            step="1000"
                                            placeholder="{{ __('pos.receipt.cash_placeholder') }}"
                                        >
                                    </div>
                                    <div class="cash-presets mono">
                                        <button type="button" class="cash-preset-btn" data-cash="exact">{{ __('pos.receipt.cash_exact') }}</button>
                                        <button type="button" class="cash-preset-btn" data-cash="50000">{{ __('pos.receipt.cash_50k') }}</button>
                                        <button type="button" class="cash-preset-btn" data-cash="100000">{{ __('pos.receipt.cash_100k') }}</button>
                                    </div>
                                    <div class="change-row mono">
                                        <span>{{ __('pos.receipt.change_label') }}</span>
                                        <strong id="cashChangeDisplay">Rp 0</strong>
                                    </div>
                                </div>
                            </div>

                            {{-- Primary Pay CTA --}}
                            <div class="checkout-actions">
                                <button type="button" id="btnCheckout" class="btn-pay" disabled>
                                    <span id="btnCheckoutLabel">{{ __('pos.receipt.pay_cta') }}</span>
                                    <span id="btnCheckoutAmount" class="mono">Rp 0</span>
                                </button>
                                <button type="button" id="btnClearCart" class="btn-clear-cart mono" hidden>
                                    {{ __('pos.receipt.clear_cart') }}
                                </button>
                            </div>
                        </div>

                        {{-- MODE 2: PAID DIGITAL RECEIPT WITH LUNAS STAMP --}}
                        <div id="paidReceiptView" class="receipt-body paid-receipt" hidden>
                            <div class="lunas-stamp-wrap">
                                <div class="lunas-stamp mono" aria-label="{{ __('pos.receipt.paid_stamp_aria') }}">
                                    {{ __('pos.receipt.paid_stamp') }}
                                </div>
                            </div>

                            <div id="paidItemsList" class="paid-items-list mono"></div>

                            <div class="receipt-dashed" aria-hidden="true"></div>

                            <div class="receipt-totals mono">
                                <div class="total-row total-grand">
                                    <span>{{ __('pos.receipt.total_paid') }}</span>
                                    <strong id="paidGrandTotal">Rp 0</strong>
                                </div>
                                <div class="total-row">
                                    <span>{{ __('pos.receipt.method_label') }}</span>
                                    <span id="paidMethod">{{ __('pos.receipt.methods.Tunai') }}</span>
                                </div>
                                <div class="total-row" id="paidCashRow">
                                    <span>{{ __('pos.receipt.received_change_label') }}</span>
                                    <span id="paidCashSummary">Rp 0 / Rp 0</span>
                                </div>
                            </div>

                            <div class="snapshot-note mono">
                                {{ __('pos.receipt.snapshot_note_before') }} <strong>unit_price snapshot</strong> {{ __('pos.receipt.snapshot_note_middle') }} <code>transaction_items</code>.
                            </div>

                            <div class="paid-actions">
                                <button type="button" id="btnNewTransaction" class="btn-tactile btn-emerald btn-block">
                                    {{ __('pos.receipt.new_transaction') }}
                                </button>
                                <div class="paid-sub-actions">
                                    <button type="button" id="btnCopyReceipt" class="btn-tactile btn-neutral">
                                        {{ __('pos.receipt.copy_receipt') }}
                                    </button>
                                    <button type="button" id="btnPrintReceipt" class="btn-tactile btn-neutral">
                                        {{ __('pos.receipt.print_receipt') }}
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="receipt-footer mono">
                            <p>{{ __('pos.receipt.footer_thanks') }}</p>
                            <p>{{ __('pos.receipt.footer_tag') }}</p>
                        </div>
                    </div>

                    {{-- Serrated Thermal Paper Bottom Edge (Pure Inline SVG — Zero Gradients) --}}
                    <svg class="receipt-serrated" viewBox="0 0 360 14" preserveAspectRatio="none" aria-hidden="true">
                        <polygon
                            fill="#FFFFFF"
                            points="0,0 360,0 360,1 351,12 342,1 333,12 324,1 315,12 306,1 297,12 288,1 279,12 270,1 261,12 252,1 243,12 234,1 225,12 216,1 207,12 198,1 189,12 180,1 171,12 162,1 153,12 144,1 135,12 126,1 117,12 108,1 99,12 90,1 81,12 72,1 63,12 54,1 45,12 36,1 27,12 18,1 9,12 0,1"
                        />
                        <polyline
                            fill="none"
                            stroke="#141414"
                            stroke-width="1.6"
                            points="0,1 9,12 18,1 27,12 36,1 45,12 54,1 63,12 72,1 81,12 90,1 99,12 108,1 117,12 126,1 135,12 144,1 153,12 162,1 171,12 180,1 189,12 198,1 207,12 216,1 225,12 234,1 243,12 252,1 261,12 270,1 279,12 288,1 297,12 306,1 315,12 324,1 333,12 342,1 351,12 360,1"
                        />
                    </svg>
                </div>
            </aside>
        </div>
    </main>

    {{-- Mobile Docked Checkout Bar (Consistent Retail Strip — No Floating Cart Icon) --}}
    <div id="mobileCartBar" class="mobile-cart-bar" aria-label="{{ __('pos.mobile.cart_aria') }}">
        <div class="mobile-cart-meta">
            <span class="mobile-cart-count mono" id="mobileCartCount">0 {{ __('pos.mobile.item_unit') }}</span>
            <strong class="mobile-cart-total mono" id="mobileCartTotal">Rp 0</strong>
        </div>
        <div class="mobile-cart-actions">
            <button type="button" id="btnToggleLogMobile" class="btn-mobile-log mono" aria-label="{{ __('pos.mobile.log_aria') }}">
                {{ __('pos.mobile.log_btn') }}
            </button>
            <button type="button" id="btnOpenReceiptMobile" class="btn-mobile-checkout">
                {{ __('pos.mobile.receipt_pay_btn') }}
            </button>
        </div>
    </div>

    {{-- Corner Proof Indicator / System Log Panel --}}
    <section id="proofPanel" class="proof-panel is-collapsed" aria-label="{{ __('pos.proof.aria_label') }}">
        <button type="button" id="proofToggle" class="proof-header mono" aria-expanded="false">
            <span class="proof-header-left">
                <span id="proofLed" class="proof-led led-ok" aria-hidden="true"></span>
                <span class="proof-title">{{ __('pos.proof.title') }}</span>
                <span id="proofLastAction" class="proof-badge">{{ $initialSeeded ? 'AUTO-SEED' : 'READY' }}</span>
                <span id="proofLatency" class="proof-latency">{{ number_format($initialDurationMs, 1) }}ms</span>
            </span>
            <span id="proofChevron" class="proof-chevron">▲</span>
        </button>

        <div id="proofBody" class="proof-body" hidden>
            <div class="proof-specs mono">
                <span>DB: <strong id="proofDbDriver">{{ $initialState['db_driver'] }}</strong></span>
                <span>LOCK: <strong>lockForUpdate()</strong></span>
                <span>SANDBOX: <strong id="proofSandboxToken">{{ $initialState['sandbox_token'] }}</strong></span>
            </div>

            <ol id="proofLogList" class="proof-log-list mono"></ol>

            <div class="proof-footer">
                <button type="button" id="btnProofSimulateRollback" class="btn-proof-action mono">
                    {{ __('pos.proof.simulate_rollback_btn') }}
                </button>
                <button type="button" id="btnProofClearLog" class="btn-proof-clear mono">
                    {{ __('pos.proof.clear_btn') }}
                </button>
            </div>
        </div>
    </section>

    {{-- Recent Transactions & Price Snapshot History Modal --}}
    <div id="historyModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="historyModalTitle" hidden>
        <div class="modal-sheet">
            <div class="modal-header">
                <div>
                    <p class="modal-kicker mono">{{ __('pos.history.kicker') }}</p>
                    <h2 id="historyModalTitle" class="modal-title">{{ __('pos.history.title') }}</h2>
                </div>
                <button type="button" id="btnCloseHistory" class="btn-tactile btn-neutral">{{ __('pos.history.close') }}</button>
            </div>
            <div id="historyList" class="history-list"></div>
        </div>
    </div>

    <script>
        window.__POS_BOOTSTRAP__ = @json($bootstrapPayload);
        window.__I18N__ = @json($i18nPayload);
    </script>
    <script src="{{ asset('js/pos.js') }}?v=3" defer></script>
</body>
</html>
