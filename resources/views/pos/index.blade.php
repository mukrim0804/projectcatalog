<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Kasir UMKM (Mini POS) — Atomic Transaction &amp; Zero-Auth Sandbox</title>
    <meta name="description" content="Live demo Aplikasi Kasir UMKM (Mini POS) berbasis Laravel dengan pola Zero-Auth Sandbox, atomic database transaction, row-level locking, price snapshot, dan laporan omzet harian real-time.">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/pos.css') }}?v=2">
</head>
<body>
    {{-- Top Register Header --}}
    <header class="pos-header">
        <div class="pos-header-inner">
            <div class="brand-group">
                <span class="brand-tag mono">MINI POS · UMKM</span>
                <div class="brand-copy">
                    <h1 class="brand-title">Kasir UMKM</h1>
                    <p class="brand-sub">Atomic Checkout · Row-Level Lock · Price Snapshot</p>
                </div>
            </div>

            <div class="header-actions">
                <span class="sandbox-pill mono" title="Token sesi tamu otomatis tanpa registrasi/login">
                    <span class="pill-dot" aria-hidden="true"></span>
                    <span>ZERO-AUTH</span>
                    <span class="pill-sep">/</span>
                    <strong id="sandboxTokenLabel">{{ $initialState['sandbox_token'] }}</strong>
                </span>

                <div class="header-btn-row">
                    <button type="button" id="btnOpenHistory" class="btn-tactile btn-neutral" title="Lihat riwayat transaksi & price snapshot hari ini">
                        Riwayat (<span id="historyCountBadge" class="mono">{{ count($initialState['recent_transactions']) }}</span>)
                    </button>
                    <button type="button" id="btnSimulateRollback" class="btn-tactile btn-terracotta" title="Kirim transaksi melebihi stok untuk membuktikan DB ROLLBACK atomik">
                        Uji Rollback
                    </button>
                    <button type="button" id="btnResetDemo" class="btn-tactile btn-ink" title="Kembalikan stok dan laporan harian ke data awal">
                        Reset Demo
                    </button>
                </div>
            </div>
        </div>
    </header>

    <main class="pos-shell">
        {{-- Top Daily Summary Metrics (Same Screen — No Page Switching) --}}
        <section class="summary-strip" aria-label="Ringkasan Laporan Harian">
            <article class="metric-card" id="cardRevenue">
                <div class="metric-head">
                    <span class="metric-label">OMZET HARI INI</span>
                    <span class="metric-delta mono" id="revenueDelta" aria-live="polite"></span>
                </div>
                <p class="metric-value mono" id="metricRevenue">
                    Rp {{ number_format($initialState['summary']['today_revenue'], 0, ',', '.') }}
                </p>
                <p class="metric-foot">Akumulasi nota lunas hari ini (price snapshot terjaga)</p>
            </article>

            <article class="metric-card" id="cardTxCount">
                <div class="metric-head">
                    <span class="metric-label">TRANSAKSI BERHASIL</span>
                    <span class="metric-delta mono" id="txCountDelta" aria-live="polite"></span>
                </div>
                <p class="metric-value mono" id="metricTxCount">
                    {{ $initialState['summary']['today_transactions'] }} <span class="metric-unit">nota</span>
                </p>
                <p class="metric-foot">Setiap nota dibungkus <code class="mono">DB::transaction</code></p>
            </article>

            <article class="metric-card metric-card-wide" id="cardTopProduct">
                <div class="metric-head">
                    <span class="metric-label">PRODUK TERLARIS HARI INI</span>
                    <span class="metric-sku mono" id="metricTopSku">
                        {{ $initialState['summary']['top_product']['sku'] ?? '—' }}
                    </span>
                </div>
                <p class="metric-value metric-value-text" id="metricTopName">
                    {{ $initialState['summary']['top_product']['name'] ?? 'Belum ada penjualan' }}
                </p>
                <p class="metric-foot mono" id="metricTopQty">
                    @if ($initialState['summary']['top_product'])
                        {{ $initialState['summary']['top_product']['total_qty'] }} unit terjual · Rp {{ number_format($initialState['summary']['top_product']['total_revenue'], 0, ',', '.') }}
                    @else
                        0 unit terjual hari ini
                    @endif
                </p>
            </article>
        </section>

        {{-- 3-Step HR Guide Banner --}}
        <section class="guide-banner" aria-label="Panduan Uji Singkat">
            <span class="guide-kicker mono">UJI CEPAT 30 DETIK</span>
            <p class="guide-text">
                <span class="guide-step"><strong class="mono">1.</strong> Pilih item ke keranjang</span>
                <span class="guide-arrow" aria-hidden="true">→</span>
                <span class="guide-step"><strong class="mono">2.</strong> Klik Bayar</span>
                <span class="guide-arrow" aria-hidden="true">→</span>
                <span class="guide-step"><strong class="mono">3.</strong> Amati stok otomatis berkurang &amp; omzet harian bertambah</span>
            </p>
        </section>

        {{-- Inline Status / Alert Toast Strip --}}
        <div id="posAlert" class="pos-alert" role="alert" aria-live="assertive" hidden>
            <div class="pos-alert-body">
                <strong id="posAlertTitle" class="pos-alert-title"></strong>
                <span id="posAlertMessage" class="pos-alert-message"></span>
            </div>
            <button type="button" id="posAlertClose" class="pos-alert-close" aria-label="Tutup notifikasi">×</button>
        </div>

        {{-- Single-Screen Split View: Left Catalog Grid | Right Thermal Receipt Paper --}}
        <div class="pos-split">
            {{-- LEFT: Product Catalog --}}
            <section class="catalog-section" aria-label="Katalog Produk">
                <div class="catalog-toolbar">
                    <div class="category-tabs" id="categoryTabs" role="tablist" aria-label="Filter Kategori Produk">
                        <button type="button" role="tab" class="cat-tab active" data-category="ALL">Semua</button>
                        @foreach ($initialState['categories'] as $category)
                            <button type="button" role="tab" class="cat-tab" data-category="{{ $category }}">{{ $category }}</button>
                        @endforeach
                    </div>

                    <div class="catalog-search-wrap">
                        <label for="catalogSearch" class="sr-only">Cari nama produk atau SKU</label>
                        <input
                            type="search"
                            id="catalogSearch"
                            class="catalog-search"
                            placeholder="Cari SKU atau nama produk..."
                            autocomplete="off"
                        >
                    </div>
                </div>

                <div class="stock-legend mono" aria-label="Legenda Status Stok">
                    <span class="legend-item">
                        <span class="status-dot dot-available"></span>
                        Tersedia (<span id="countAvailable">{{ $initialState['stock_counts']['available'] }}</span>)
                    </span>
                    <span class="legend-item">
                        <span class="status-dot dot-low"></span>
                        Menipis 1–3 (<span id="countLow">{{ $initialState['stock_counts']['low'] }}</span>)
                    </span>
                    <span class="legend-item">
                        <span class="status-dot dot-out"></span>
                        Habis 0 (<span id="countOut">{{ $initialState['stock_counts']['out'] }}</span>)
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
                                    STOK {{ $product['stock'] }} · {{ strtoupper($product['stock_label']) }}
                                </span>
                            </div>

                            <div class="product-card-mid">
                                <h2 class="product-name">{{ $product['name'] }}</h2>
                                <span class="product-category">{{ $product['category'] }}</span>
                            </div>

                            <div class="product-card-bottom">
                                <span class="product-price mono">Rp {{ number_format($product['price'], 0, ',', '.') }}</span>
                                <span class="product-cta mono">
                                    {{ $product['stock'] > 0 ? '+ TAMBAH' : 'UJI TOLAK' }}
                                </span>
                            </div>
                        </button>
                    @endforeach
                </div>

                <div id="catalogEmptyState" class="catalog-empty" hidden>
                    <p>Tidak ada produk yang cocok dengan filter pencarian.</p>
                    <button type="button" id="btnClearFilter" class="btn-tactile btn-neutral">Tampilkan Semua</button>
                </div>
            </section>

            {{-- RIGHT: Interactive Thermal Receipt Paper (Desktop Sticky / Mobile Drawer) --}}
            <div id="receiptBackdrop" class="receipt-backdrop" hidden></div>
            <aside id="receiptColumn" class="receipt-column" aria-label="Keranjang Belanja dan Struk Termal">
                <div class="receipt-drawer-bar">
                    <span class="mono">STRUK TERMAL &amp; CHECKOUT</span>
                    <button type="button" id="btnCloseReceiptMobile" class="btn-drawer-close" aria-label="Tutup panel struk">
                        Tutup ×
                    </button>
                </div>

                <div class="receipt-paper-wrap">
                    <div class="receipt-paper" id="receiptPaper">
                        {{-- Thermal Receipt Store Header --}}
                        <div class="receipt-header">
                            <p class="receipt-store">KEDAI &amp; TOKO UMKM NUSANTARA</p>
                            <p class="receipt-meta mono">TERMINAL KASIR #01 · ZERO-AUTH SANDBOX</p>
                            <div class="receipt-dashed" aria-hidden="true"></div>
                            <div class="receipt-info-row mono">
                                <span>NOTA: <strong id="receiptInvoiceLabel">DRAFT-KERANJANG</strong></span>
                                <span id="receiptDateLabel">{{ $initialState['server_time'] }}</span>
                            </div>
                            <div class="receipt-dashed" aria-hidden="true"></div>
                        </div>

                        {{-- MODE 1: ACTIVE CART --}}
                        <div id="cartView" class="receipt-body">
                            <div id="cartEmpty" class="cart-empty">
                                <p class="cart-empty-code mono">[ KERANJANG KOSONG ]</p>
                                <p class="cart-empty-hint">
                                    Klik produk di katalog untuk menambah item ke struk. Coba juga klik produk <strong>Stok Habis (0)</strong> untuk menguji validasi penolakan.
                                </p>
                            </div>

                            <div id="cartItemsList" class="cart-items-list" hidden></div>

                            <div class="receipt-dashed" aria-hidden="true"></div>

                            {{-- Totals --}}
                            <div class="receipt-totals mono">
                                <div class="total-row">
                                    <span>TOTAL ITEM</span>
                                    <span id="cartTotalQty">0 unit</span>
                                </div>
                                <div class="total-row total-grand">
                                    <span>TOTAL BAYAR</span>
                                    <strong id="cartGrandTotal">Rp 0</strong>
                                </div>
                            </div>

                            {{-- Payment Method --}}
                            <div class="payment-block">
                                <span class="payment-label mono">METODE PEMBAYARAN</span>
                                <div class="payment-methods" role="radiogroup" aria-label="Pilih Metode Pembayaran">
                                    <button type="button" class="pay-opt active" data-method="Tunai" aria-checked="true">Tunai</button>
                                    <button type="button" class="pay-opt" data-method="QRIS" aria-checked="false">QRIS</button>
                                    <button type="button" class="pay-opt" data-method="Transfer" aria-checked="false">Transfer</button>
                                </div>

                                <div id="cashQuickWrap" class="cash-quick-wrap">
                                    <div class="cash-input-row">
                                        <label for="cashReceivedInput" class="mono">DITERIMA (RP)</label>
                                        <input
                                            type="number"
                                            id="cashReceivedInput"
                                            class="cash-input mono"
                                            min="0"
                                            step="1000"
                                            placeholder="Uang pas"
                                        >
                                    </div>
                                    <div class="cash-presets mono">
                                        <button type="button" class="cash-preset-btn" data-cash="exact">Uang Pas</button>
                                        <button type="button" class="cash-preset-btn" data-cash="50000">Rp 50rb</button>
                                        <button type="button" class="cash-preset-btn" data-cash="100000">Rp 100rb</button>
                                    </div>
                                    <div class="change-row mono">
                                        <span>KEMBALIAN</span>
                                        <strong id="cashChangeDisplay">Rp 0</strong>
                                    </div>
                                </div>
                            </div>

                            {{-- Primary Pay CTA --}}
                            <div class="checkout-actions">
                                <button type="button" id="btnCheckout" class="btn-pay" disabled>
                                    <span id="btnCheckoutLabel">PROSES BAYAR</span>
                                    <span id="btnCheckoutAmount" class="mono">Rp 0</span>
                                </button>
                                <button type="button" id="btnClearCart" class="btn-clear-cart mono" hidden>
                                    Kosongkan Keranjang
                                </button>
                            </div>
                        </div>

                        {{-- MODE 2: PAID DIGITAL RECEIPT WITH LUNAS STAMP --}}
                        <div id="paidReceiptView" class="receipt-body paid-receipt" hidden>
                            <div class="lunas-stamp-wrap">
                                <div class="lunas-stamp mono" aria-label="Status Pembayaran Lunas">
                                    LUNAS · COMMITTED
                                </div>
                            </div>

                            <div id="paidItemsList" class="paid-items-list mono"></div>

                            <div class="receipt-dashed" aria-hidden="true"></div>

                            <div class="receipt-totals mono">
                                <div class="total-row total-grand">
                                    <span>TOTAL LUNAS</span>
                                    <strong id="paidGrandTotal">Rp 0</strong>
                                </div>
                                <div class="total-row">
                                    <span>METODE</span>
                                    <span id="paidMethod">Tunai</span>
                                </div>
                                <div class="total-row" id="paidCashRow">
                                    <span>DITERIMA / KEMBALI</span>
                                    <span id="paidCashSummary">Rp 0 / Rp 0</span>
                                </div>
                            </div>

                            <div class="snapshot-note mono">
                                ✓ Harga tiap item tersimpan sebagai <strong>unit_price snapshot</strong> di tabel <code>transaction_items</code>.
                            </div>

                            <div class="paid-actions">
                                <button type="button" id="btnNewTransaction" class="btn-tactile btn-emerald btn-block">
                                    + Transaksi Baru
                                </button>
                                <div class="paid-sub-actions">
                                    <button type="button" id="btnCopyReceipt" class="btn-tactile btn-neutral">
                                        Salin Struk
                                    </button>
                                    <button type="button" id="btnPrintReceipt" class="btn-tactile btn-neutral">
                                        Cetak
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="receipt-footer mono">
                            <p>*** TERIMA KASIH TELAH BERBELANJA ***</p>
                            <p>ATOMIC POS · DB::TRANSACTION PROTECTED</p>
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
    <div id="mobileCartBar" class="mobile-cart-bar" aria-label="Ringkasan Keranjang Mobile">
        <div class="mobile-cart-meta">
            <span class="mobile-cart-count mono" id="mobileCartCount">0 ITEM</span>
            <strong class="mobile-cart-total mono" id="mobileCartTotal">Rp 0</strong>
        </div>
        <div class="mobile-cart-actions">
            <button type="button" id="btnToggleLogMobile" class="btn-mobile-log mono" aria-label="Buka System Log">
                LOG
            </button>
            <button type="button" id="btnOpenReceiptMobile" class="btn-mobile-checkout">
                Struk &amp; Bayar
            </button>
        </div>
    </div>

    {{-- Corner Proof Indicator / System Log Panel --}}
    <section id="proofPanel" class="proof-panel is-collapsed" aria-label="System Log dan Proof Indicator Backend">
        <button type="button" id="proofToggle" class="proof-header mono" aria-expanded="false">
            <span class="proof-header-left">
                <span id="proofLed" class="proof-led led-ok" aria-hidden="true"></span>
                <span class="proof-title">SYSTEM LOG</span>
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
                    Simulasi Over-Stock Rollback
                </button>
                <button type="button" id="btnProofClearLog" class="btn-proof-clear mono">
                    Clear
                </button>
            </div>
        </div>
    </section>

    {{-- Recent Transactions & Price Snapshot History Modal --}}
    <div id="historyModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="historyModalTitle" hidden>
        <div class="modal-sheet">
            <div class="modal-header">
                <div>
                    <p class="modal-kicker mono">RELATIONAL DATA &amp; PRICE SNAPSHOT</p>
                    <h2 id="historyModalTitle" class="modal-title">Riwayat Transaksi Hari Ini</h2>
                </div>
                <button type="button" id="btnCloseHistory" class="btn-tactile btn-neutral">Tutup ×</button>
            </div>
            <div id="historyList" class="history-list"></div>
        </div>
    </div>

    <script>
        window.__POS_BOOTSTRAP__ = @json($bootstrapPayload);
    </script>
    <script src="{{ asset('js/pos.js') }}?v=2" defer></script>
</body>
</html>
