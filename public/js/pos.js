(() => {
    'use strict';

    const bootstrap = window.__POS_BOOTSTRAP__ || {};
    const i18n = window.__I18N__ || {};
    const endpoints = bootstrap.endpoints || {};
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    function t(key, params = {}) {
        let text = typeof i18n[key] === 'string' ? i18n[key] : key;
        Object.keys(params).forEach((paramKey) => {
            text = text.replaceAll(`:${paramKey}`, String(params[paramKey] ?? ''));
        });
        return text;
    }

    function translateCategory(category) {
        return i18n.categories?.[category] || category;
    }

    function translatePaymentMethod(method) {
        return i18n.paymentMethods?.[method] || method;
    }

    function translateStockLabel(product) {
        return i18n.stockLabels?.[product.stock_status] || product.stock_label || '';
    }

    const appState = {
        pos: bootstrap.state || {
            sandbox_token: 'SBX-DEMO',
            db_driver: 'SQLITE',
            server_time: '',
            categories: [],
            stock_counts: { available: 0, low: 0, out: 0, total: 0 },
            products: [],
            summary: { today_revenue: 0, today_transactions: 0, top_product: null },
            recent_transactions: [],
        },
        cart: new Map(), // productId -> qty
        paymentMethod: 'Tunai',
        cashReceived: null,
        selectedCategory: 'ALL',
        searchQuery: '',
        activeReceipt: null, // paid receipt object when showing LUNAS mode
        isBusy: false,
        pendingMobileFlash: null, // { affectedIds, revenueDelta, txDelta }
        logs: [],
    };

    // DOM References
    const dom = {
        sandboxTokenLabel: document.getElementById('sandboxTokenLabel'),
        historyCountBadge: document.getElementById('historyCountBadge'),
        btnOpenHistory: document.getElementById('btnOpenHistory'),
        btnSimulateRollback: document.getElementById('btnSimulateRollback'),
        btnResetDemo: document.getElementById('btnResetDemo'),

        cardRevenue: document.getElementById('cardRevenue'),
        cardTxCount: document.getElementById('cardTxCount'),
        cardTopProduct: document.getElementById('cardTopProduct'),
        metricRevenue: document.getElementById('metricRevenue'),
        revenueDelta: document.getElementById('revenueDelta'),
        metricTxCount: document.getElementById('metricTxCount'),
        txCountDelta: document.getElementById('txCountDelta'),
        metricTopSku: document.getElementById('metricTopSku'),
        metricTopName: document.getElementById('metricTopName'),
        metricTopQty: document.getElementById('metricTopQty'),

        posAlert: document.getElementById('posAlert'),
        posAlertTitle: document.getElementById('posAlertTitle'),
        posAlertMessage: document.getElementById('posAlertMessage'),
        posAlertClose: document.getElementById('posAlertClose'),

        categoryTabs: document.getElementById('categoryTabs'),
        catalogSearch: document.getElementById('catalogSearch'),
        countAvailable: document.getElementById('countAvailable'),
        countLow: document.getElementById('countLow'),
        countOut: document.getElementById('countOut'),
        productGrid: document.getElementById('productGrid'),
        catalogEmptyState: document.getElementById('catalogEmptyState'),
        btnClearFilter: document.getElementById('btnClearFilter'),

        receiptBackdrop: document.getElementById('receiptBackdrop'),
        receiptColumn: document.getElementById('receiptColumn'),
        btnCloseReceiptMobile: document.getElementById('btnCloseReceiptMobile'),
        receiptInvoiceLabel: document.getElementById('receiptInvoiceLabel'),
        receiptDateLabel: document.getElementById('receiptDateLabel'),

        cartView: document.getElementById('cartView'),
        cartEmpty: document.getElementById('cartEmpty'),
        cartItemsList: document.getElementById('cartItemsList'),
        cartTotalQty: document.getElementById('cartTotalQty'),
        cartGrandTotal: document.getElementById('cartGrandTotal'),
        payMethodButtons: Array.from(document.querySelectorAll('.pay-opt')),
        cashQuickWrap: document.getElementById('cashQuickWrap'),
        cashReceivedInput: document.getElementById('cashReceivedInput'),
        cashPresetButtons: Array.from(document.querySelectorAll('.cash-preset-btn')),
        cashChangeDisplay: document.getElementById('cashChangeDisplay'),
        btnCheckout: document.getElementById('btnCheckout'),
        btnCheckoutLabel: document.getElementById('btnCheckoutLabel'),
        btnCheckoutAmount: document.getElementById('btnCheckoutAmount'),
        btnClearCart: document.getElementById('btnClearCart'),

        paidReceiptView: document.getElementById('paidReceiptView'),
        paidItemsList: document.getElementById('paidItemsList'),
        paidGrandTotal: document.getElementById('paidGrandTotal'),
        paidMethod: document.getElementById('paidMethod'),
        paidCashRow: document.getElementById('paidCashRow'),
        paidCashSummary: document.getElementById('paidCashSummary'),
        btnNewTransaction: document.getElementById('btnNewTransaction'),
        btnCopyReceipt: document.getElementById('btnCopyReceipt'),
        btnPrintReceipt: document.getElementById('btnPrintReceipt'),

        mobileCartCount: document.getElementById('mobileCartCount'),
        mobileCartTotal: document.getElementById('mobileCartTotal'),
        btnToggleLogMobile: document.getElementById('btnToggleLogMobile'),
        btnOpenReceiptMobile: document.getElementById('btnOpenReceiptMobile'),

        proofPanel: document.getElementById('proofPanel'),
        proofToggle: document.getElementById('proofToggle'),
        proofBody: document.getElementById('proofBody'),
        proofLed: document.getElementById('proofLed'),
        proofLastAction: document.getElementById('proofLastAction'),
        proofLatency: document.getElementById('proofLatency'),
        proofChevron: document.getElementById('proofChevron'),
        proofDbDriver: document.getElementById('proofDbDriver'),
        proofSandboxToken: document.getElementById('proofSandboxToken'),
        proofLogList: document.getElementById('proofLogList'),
        btnProofSimulateRollback: document.getElementById('btnProofSimulateRollback'),
        btnProofClearLog: document.getElementById('btnProofClearLog'),

        historyModal: document.getElementById('historyModal'),
        historyList: document.getElementById('historyList'),
        btnCloseHistory: document.getElementById('btnCloseHistory'),
    };

    function formatRupiah(amount) {
        const numeric = Math.round(Number(amount) || 0);
        return 'Rp ' + numeric.toLocaleString('id-ID');
    }

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function nowTimeString() {
        return new Date().toLocaleTimeString('id-ID', {
            hour12: false,
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
        });
    }

    function getProductById(productId) {
        return appState.pos.products.find((p) => Number(p.id) === Number(productId)) || null;
    }

    function getCartSummary() {
        let totalQty = 0;
        let grandTotal = 0;
        const lines = [];

        appState.cart.forEach((qty, productId) => {
            const product = getProductById(productId);
            if (!product || qty <= 0) {
                return;
            }
            const subtotal = product.price * qty;
            totalQty += qty;
            grandTotal += subtotal;
            lines.push({ product, qty, subtotal });
        });

        return { totalQty, grandTotal, lines };
    }

    // =========================================================================
    // Alert Strip
    // =========================================================================
    let alertTimer = null;

    function showAlert(type, title, message, durationMs = 5500) {
        dom.posAlert.className = `pos-alert alert-${type}`;
        dom.posAlertTitle.textContent = title;
        dom.posAlertMessage.textContent = message;
        dom.posAlert.hidden = false;

        if (alertTimer) {
            window.clearTimeout(alertTimer);
        }
        if (durationMs > 0) {
            alertTimer = window.setTimeout(() => {
                dom.posAlert.hidden = true;
            }, durationMs);
        }
    }

    // =========================================================================
    // Proof Indicator / System Log
    // =========================================================================
    function appendTraceLogs(actionLabel, durationMs, traceSteps, isError = false) {
        const timestamp = nowTimeString();
        const steps = Array.isArray(traceSteps) ? traceSteps : [];

        steps.forEach((entry) => {
            appState.logs.unshift({
                time: timestamp,
                step: entry.step || actionLabel,
                status: entry.status || (isError ? 'error' : 'ok'),
                detail: entry.detail || '',
            });
        });

        if (appState.logs.length > 35) {
            appState.logs = appState.logs.slice(0, 35);
        }

        dom.proofLastAction.textContent = actionLabel;
        dom.proofLastAction.classList.toggle('badge-err', isError);
        dom.proofLatency.textContent = `${Number(durationMs || 0).toFixed(1)}ms`;
        dom.proofLed.className = `proof-led ${isError ? 'led-error' : 'led-ok'}`;

        renderProofLogs();
    }

    function setProofBusy(busy, label = 'PROCESSING') {
        if (busy) {
            dom.proofLed.className = 'proof-led led-busy';
            dom.proofLastAction.textContent = label;
            dom.proofLastAction.classList.remove('badge-err');
        }
    }

    function renderProofLogs() {
        if (appState.logs.length === 0) {
            dom.proofLogList.innerHTML =
                `<li class="proof-log-item"><div class="proof-step-detail">${escapeHtml(t('empty_log'))}</div></li>`;
            return;
        }

        dom.proofLogList.innerHTML = appState.logs
            .map((entry) => {
                const statusClass =
                    entry.status === 'error'
                        ? 'step-error'
                        : entry.status === 'info'
                            ? 'step-info'
                            : 'step-ok';
                return `
                    <li class="proof-log-item ${statusClass}">
                        <div class="proof-step-head">
                            <span>${escapeHtml(entry.step)}</span>
                            <span class="proof-step-time">${escapeHtml(entry.time)}</span>
                        </div>
                        <div class="proof-step-detail">${escapeHtml(entry.detail)}</div>
                    </li>
                `;
            })
            .join('');
    }

    function setProofExpanded(expanded) {
        dom.proofPanel.classList.toggle('is-collapsed', !expanded);
        dom.proofBody.hidden = !expanded;
        dom.proofToggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        dom.proofChevron.textContent = expanded ? '▼' : '▲';
    }

    // =========================================================================
    // Render Summary, Catalog, Cart & Receipt
    // =========================================================================
    function renderSummary() {
        const { summary, recent_transactions, sandbox_token, db_driver, server_time } = appState.pos;

        dom.sandboxTokenLabel.textContent = sandbox_token;
        dom.proofSandboxToken.textContent = sandbox_token;
        dom.proofDbDriver.textContent = db_driver;
        dom.historyCountBadge.textContent = String(recent_transactions.length);

        dom.metricRevenue.textContent = formatRupiah(summary.today_revenue);
        dom.metricTxCount.innerHTML = `${summary.today_transactions} <span class="metric-unit">${escapeHtml(t('tx_unit'))}</span>`;

        if (summary.top_product) {
            dom.metricTopSku.textContent = summary.top_product.sku;
            dom.metricTopName.textContent = summary.top_product.name;
            dom.metricTopQty.textContent =
                `${summary.top_product.total_qty} ${t('top_sold_unit')} · ${formatRupiah(summary.top_product.total_revenue)}`;
        } else {
            dom.metricTopSku.textContent = '—';
            dom.metricTopName.textContent = t('top_empty_name');
            dom.metricTopQty.textContent = t('top_empty_foot');
        }

        if (!appState.activeReceipt) {
            dom.receiptDateLabel.textContent = server_time || nowTimeString();
        }
    }

    function renderCatalog(stockDeltas = {}) {
        const { products, stock_counts } = appState.pos;

        dom.countAvailable.textContent = String(stock_counts.available);
        dom.countLow.textContent = String(stock_counts.low);
        dom.countOut.textContent = String(stock_counts.out);

        const q = appState.searchQuery.trim().toLowerCase();
        const filtered = products.filter((product) => {
            const matchCategory =
                appState.selectedCategory === 'ALL' || product.category === appState.selectedCategory;
            const translatedCategory = translateCategory(product.category).toLowerCase();
            const matchQuery =
                q === '' ||
                product.name.toLowerCase().includes(q) ||
                product.sku.toLowerCase().includes(q) ||
                product.category.toLowerCase().includes(q) ||
                translatedCategory.includes(q);
            return matchCategory && matchQuery;
        });

        if (filtered.length === 0) {
            dom.productGrid.innerHTML = '';
            dom.catalogEmptyState.hidden = false;
            return;
        }

        dom.catalogEmptyState.hidden = true;

        dom.productGrid.innerHTML = filtered
            .map((product) => {
                const cartQty = appState.cart.get(product.id) || 0;
                const inCartClass = cartQty > 0 ? 'in-cart' : '';
                const deltaQty = stockDeltas[product.id] || 0;
                const flashClass = deltaQty > 0 ? 'flash-emerald' : '';

                const ctaLabel =
                    product.stock === 0
                        ? t('cta_test_reject')
                        : cartQty > 0
                            ? t('cta_in_cart', { qty: cartQty })
                            : t('cta_add');

                const deltaBadge =
                    deltaQty > 0
                        ? `<span class="stock-delta-tag mono">${escapeHtml(t('stock_delta_prefix'))}${deltaQty}</span>`
                        : '';

                const stockBadgeLabel = translateStockLabel(product).toUpperCase();

                return `
                    <button
                        type="button"
                        class="product-card status-${escapeHtml(product.stock_status)} ${inCartClass} ${flashClass}"
                        data-product-id="${product.id}"
                        data-sku="${escapeHtml(product.sku)}"
                        data-category="${escapeHtml(product.category)}"
                    >
                        ${deltaBadge}
                        <div class="product-card-top">
                            <span class="product-sku mono">${escapeHtml(product.sku)}</span>
                            <span class="stock-badge badge-${escapeHtml(product.stock_status)} mono">
                                ${escapeHtml(t('stock_prefix'))} ${product.stock} · ${escapeHtml(stockBadgeLabel)}
                            </span>
                        </div>
                        <div class="product-card-mid">
                            <h2 class="product-name">${escapeHtml(product.name)}</h2>
                            <span class="product-category">${escapeHtml(translateCategory(product.category))}</span>
                        </div>
                        <div class="product-card-bottom">
                            <span class="product-price mono">${formatRupiah(product.price)}</span>
                            <span class="product-cta mono">${escapeHtml(ctaLabel)}</span>
                        </div>
                    </button>
                `;
            })
            .join('');
    }

    function renderReceiptPanel() {
        const { totalQty, grandTotal, lines } = getCartSummary();

        // Sync Mobile Docked Bar
        dom.mobileCartCount.textContent = t('mobile_item_label', { qty: totalQty });
        dom.mobileCartTotal.textContent = formatRupiah(grandTotal);
        dom.btnOpenReceiptMobile.textContent = appState.activeReceipt
            ? t('mobile_view_paid')
            : totalQty > 0
                ? t('mobile_pay_count', { qty: totalQty })
                : t('mobile_receipt_pay');

        if (appState.activeReceipt) {
            renderPaidReceipt(appState.activeReceipt);
            return;
        }

        dom.cartView.hidden = false;
        dom.paidReceiptView.hidden = true;
        dom.receiptInvoiceLabel.textContent = t('draft_invoice');

        dom.cartTotalQty.textContent = t('cart_unit', { qty: totalQty });
        dom.cartGrandTotal.textContent = formatRupiah(grandTotal);
        dom.btnCheckoutAmount.textContent = formatRupiah(grandTotal);
        dom.btnCheckout.disabled = lines.length === 0 || appState.isBusy;
        dom.btnClearCart.hidden = lines.length === 0;

        if (lines.length === 0) {
            dom.cartEmpty.hidden = false;
            dom.cartItemsList.hidden = true;
            dom.cartItemsList.innerHTML = '';
        } else {
            dom.cartEmpty.hidden = true;
            dom.cartItemsList.hidden = false;
            dom.cartItemsList.innerHTML = lines
                .map(({ product, qty, subtotal }) => `
                    <div class="cart-line" data-cart-id="${product.id}">
                        <div class="cart-line-top">
                            <div>
                                <div class="cart-line-name">${escapeHtml(product.name)}</div>
                                <span class="cart-line-sku mono">
                                    ${escapeHtml(product.sku)} · @ ${formatRupiah(product.price)} (${escapeHtml(t('cart_max_stock', { stock: product.stock }))})
                                </span>
                            </div>
                            <button type="button" class="cart-line-remove" data-action="remove" data-id="${product.id}" aria-label="${escapeHtml(t('aria_remove_item', { name: product.name }))}">×</button>
                        </div>
                        <div class="cart-line-bottom">
                            <div class="qty-stepper mono">
                                <button type="button" class="qty-btn" data-action="dec" data-id="${product.id}" aria-label="${escapeHtml(t('aria_dec_qty'))}">−</button>
                                <span class="qty-val">${qty}</span>
                                <button type="button" class="qty-btn" data-action="inc" data-id="${product.id}" aria-label="${escapeHtml(t('aria_inc_qty'))}">+</button>
                            </div>
                            <span class="cart-line-sub mono">${formatRupiah(subtotal)}</span>
                        </div>
                    </div>
                `)
                .join('');
        }

        updateCashChange(grandTotal);
    }

    function renderPaidReceipt(receipt) {
        dom.cartView.hidden = true;
        dom.paidReceiptView.hidden = false;
        dom.receiptInvoiceLabel.textContent = receipt.invoice_no;
        dom.receiptDateLabel.textContent = receipt.created_at_display || nowTimeString();

        dom.paidItemsList.innerHTML = (receipt.items || [])
            .map((item) => `
                <div class="paid-line">
                    <div class="paid-line-name">${escapeHtml(item.name)}</div>
                    <div class="paid-line-calc">
                        <span>${item.qty} × ${formatRupiah(item.unit_price)} (${escapeHtml(item.sku)})</span>
                        <strong>${formatRupiah(item.subtotal)}</strong>
                    </div>
                </div>
            `)
            .join('');

        dom.paidGrandTotal.textContent = formatRupiah(receipt.total_amount);
        dom.paidMethod.textContent = translatePaymentMethod(receipt.payment_method);

        if (receipt.payment_method === 'Tunai') {
            dom.paidCashRow.hidden = false;
            dom.paidCashSummary.textContent =
                `${formatRupiah(receipt.cash_received)} / ${formatRupiah(receipt.change_amount)}`;
        } else {
            dom.paidCashRow.hidden = true;
        }
    }

    function updateCashChange(grandTotal) {
        const isCash = appState.paymentMethod === 'Tunai';
        dom.cashQuickWrap.hidden = !isCash;

        if (!isCash) {
            return;
        }

        const rawVal = dom.cashReceivedInput.value.trim();
        const entered = rawVal === '' ? grandTotal : Number(rawVal);
        const change = Math.max(0, entered - grandTotal);

        if (rawVal !== '' && entered < grandTotal) {
            dom.cashChangeDisplay.textContent = t('cash_short', { amount: formatRupiah(grandTotal - entered) });
            dom.cashChangeDisplay.style.color = 'var(--crimson)';
        } else {
            dom.cashChangeDisplay.textContent = formatRupiah(change);
            dom.cashChangeDisplay.style.color = 'var(--emerald)';
        }
    }

    function triggerSummaryFlash(revenueAdded, txAdded = 1) {
        [dom.cardRevenue, dom.cardTxCount, dom.cardTopProduct].forEach((card) => {
            card.classList.remove('flash-emerald');
            void card.offsetWidth;
            card.classList.add('flash-emerald');
        });

        dom.revenueDelta.textContent = `+${formatRupiah(revenueAdded)}`;
        dom.txCountDelta.textContent = t('delta_tx', { count: txAdded });

        window.setTimeout(() => {
            dom.revenueDelta.textContent = '';
            dom.txCountDelta.textContent = '';
        }, 2800);
    }

    // =========================================================================
    // Cart Interactions + Edge Case Guard
    // =========================================================================
    function addProductToCart(productId, cardEl = null) {
        const product = getProductById(productId);
        if (!product) {
            return;
        }

        // Tactile press feedback
        if (cardEl) {
            cardEl.classList.add('is-pressed');
            window.setTimeout(() => cardEl.classList.remove('is-pressed'), 120);
        }

        // If user clicks an out-of-stock item, demonstrate immediate stock guard + log proof
        if (product.stock <= 0) {
            showAlert(
                'error',
                t('alert_oos_title'),
                t('alert_oos_msg', { name: product.name, sku: product.sku })
            );
            appendTraceLogs(
                'STOCK-GUARD',
                0.4,
                [
                    {
                        step: 'CLIENT & STOCK GUARD',
                        status: 'error',
                        detail: t('trace_oos_detail', { sku: product.sku, name: product.name }),
                    },
                ],
                true
            );
            return;
        }

        // Exit paid receipt view automatically when cashier starts picking next items
        if (appState.activeReceipt) {
            appState.activeReceipt = null;
        }

        const currentQty = appState.cart.get(product.id) || 0;
        if (currentQty + 1 > product.stock) {
            showAlert(
                'warning',
                t('alert_max_title'),
                t('alert_max_msg', { name: product.name, stock: product.stock })
            );
            appendTraceLogs(
                'MAX-STOCK',
                0.3,
                [
                    {
                        step: 'STOCK LIMIT GUARD',
                        status: 'error',
                        detail: t('trace_max_detail', { sku: product.sku, qty: currentQty, stock: product.stock }),
                    },
                ],
                true
            );
            return;
        }

        appState.cart.set(product.id, currentQty + 1);
        renderCatalog();
        renderReceiptPanel();
    }

    function updateCartQty(productId, delta) {
        const product = getProductById(productId);
        if (!product) {
            return;
        }

        const currentQty = appState.cart.get(product.id) || 0;
        const nextQty = currentQty + delta;

        if (nextQty <= 0) {
            appState.cart.delete(product.id);
        } else if (nextQty > product.stock) {
            showAlert(
                'warning',
                t('alert_over_title'),
                t('alert_over_msg', { name: product.name, stock: product.stock })
            );
            return;
        } else {
            appState.cart.set(product.id, nextQty);
        }

        renderCatalog();
        renderReceiptPanel();
    }

    // =========================================================================
    // Backend API Actions (Atomic Checkout, Simulate Rollback, Reset Demo)
    // =========================================================================
    async function postJson(url, payload = {}) {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(payload),
        });

        const data = await response.json().catch(() => ({}));
        return { ok: response.ok, status: response.status, data };
    }

    async function handleCheckout() {
        if (appState.isBusy) {
            return;
        }

        const { lines, grandTotal } = getCartSummary();
        if (lines.length === 0) {
            return;
        }

        const rawCash = dom.cashReceivedInput.value.trim();
        const cashVal = rawCash === '' ? null : Number(rawCash);

        if (appState.paymentMethod === 'Tunai' && cashVal !== null && cashVal < grandTotal) {
            showAlert(
                'warning',
                t('alert_cash_short_title'),
                t('alert_cash_short_msg', {
                    received: formatRupiah(cashVal),
                    total: formatRupiah(grandTotal),
                })
            );
            return;
        }

        // Capture ordered qty per product to show visual "-qty" delta badges right after commit
        const purchasedDeltas = {};
        const itemsPayload = lines.map(({ product, qty }) => {
            purchasedDeltas[product.id] = qty;
            return { product_id: product.id, qty };
        });

        appState.isBusy = true;
        dom.btnCheckout.disabled = true;
        dom.btnCheckoutLabel.textContent = t('pay_processing');
        setProofBusy(true, 'COMMITTING...');

        try {
            const { ok, status, data } = await postJson(endpoints.checkout, {
                items: itemsPayload,
                payment_method: appState.paymentMethod,
                cash_received: appState.paymentMethod === 'Tunai' ? cashVal : null,
            });

            if (data?.data?.state) {
                appState.pos = data.data.state;
            }

            if (ok && data.success) {
                const receipt = data.data.receipt;
                appState.cart.clear();
                dom.cashReceivedInput.value = '';
                appState.activeReceipt = receipt;

                renderSummary();
                renderCatalog(purchasedDeltas);
                renderReceiptPanel();

                // Highlight daily revenue & count immediately
                triggerSummaryFlash(receipt.total_amount, 1);

                // If mobile drawer is open, also re-flash when user closes the drawer so they see catalog & omzet update
                if (dom.receiptColumn.classList.contains('is-open')) {
                    appState.pendingMobileFlash = {
                        deltas: purchasedDeltas,
                        revenue: receipt.total_amount,
                    };
                }

                showAlert(
                    'success',
                    t('alert_paid_title', { invoice: receipt.invoice_no }),
                    t('alert_paid_msg', {
                        ms: data.meta?.duration_ms ?? 0,
                        amount: formatRupiah(receipt.total_amount),
                    })
                );

                appendTraceLogs(
                    data.meta?.action || 'ATOMIC-COMMIT',
                    data.meta?.duration_ms || 0,
                    data.meta?.trace || [],
                    false
                );
            } else if (status === 429) {
                showAlert(
                    'warning',
                    t('alert_rate_limit_title'),
                    data.message || t('alert_rate_limit_fallback')
                );

                appendTraceLogs(
                    data.meta?.action || 'RATE-LIMITED',
                    data.meta?.duration_ms || 0,
                    data.meta?.trace || [
                        { step: 'RATE LIMITER (429)', status: 'error', detail: data.message || 'Too Many Requests' },
                    ],
                    true
                );
                setProofExpanded(true);
            } else {
                // Atomic rollback or validation rejection
                renderSummary();
                renderCatalog();
                renderReceiptPanel();

                showAlert(
                    'error',
                    t('alert_rollback_title'),
                    data.message || t('alert_rollback_fallback')
                );

                appendTraceLogs(
                    data.meta?.action || 'ATOMIC-ROLLBACK',
                    data.meta?.duration_ms || 0,
                    data.meta?.trace || [],
                    true
                );
                setProofExpanded(true);
            }
        } catch (err) {
            showAlert('error', t('alert_network_title'), t('alert_network_msg'));
            appendTraceLogs(
                'NETWORK-ERR',
                0,
                [{ step: 'FETCH ERROR', status: 'error', detail: String(err?.message || err) }],
                true
            );
        } finally {
            appState.isBusy = false;
            dom.btnCheckoutLabel.textContent = t('pay_cta');
            renderReceiptPanel();
        }
    }

    async function handleSimulateRollback() {
        if (appState.isBusy) {
            return;
        }

        appState.isBusy = true;
        dom.btnSimulateRollback.disabled = true;
        setProofBusy(true, 'TESTING ROLLBACK...');

        try {
            const { data } = await postJson(endpoints.simulateRollback, {});

            if (data?.data?.state) {
                appState.pos = data.data.state;
                renderSummary();
                renderCatalog();
                renderReceiptPanel();
            }

            showAlert(
                'warning',
                t('alert_sim_title'),
                data.message || t('alert_sim_fallback'),
                7500
            );

            appendTraceLogs(
                data.meta?.action || 'SIMULATED-ROLLBACK',
                data.meta?.duration_ms || 0,
                data.meta?.trace || [],
                true
            );
            setProofExpanded(true);
        } catch (err) {
            showAlert('error', t('alert_sim_err_title'), t('alert_sim_err_msg'));
        } finally {
            appState.isBusy = false;
            dom.btnSimulateRollback.disabled = false;
        }
    }

    async function handleResetDemo() {
        if (appState.isBusy) {
            return;
        }

        appState.isBusy = true;
        dom.btnResetDemo.disabled = true;
        const originalText = dom.btnResetDemo.textContent;
        dom.btnResetDemo.textContent = t('resetting_btn');
        setProofBusy(true, 'RESETTING...');

        try {
            const { ok, status, data } = await postJson(endpoints.reset, {});
            if (ok && data?.data?.state) {
                appState.pos = data.data.state;
                appState.cart.clear();
                appState.activeReceipt = null;
                appState.selectedCategory = 'ALL';
                appState.searchQuery = '';
                dom.catalogSearch.value = '';
                dom.cashReceivedInput.value = '';

                Array.from(dom.categoryTabs.querySelectorAll('.cat-tab')).forEach((btn) => {
                    btn.classList.toggle('active', btn.dataset.category === 'ALL');
                });

                renderSummary();
                renderCatalog();
                renderReceiptPanel();

                showAlert(
                    'success',
                    t('alert_reset_title'),
                    t('alert_reset_msg')
                );

                appendTraceLogs(
                    data.meta?.action || 'RESET-DEMO',
                    data.meta?.duration_ms || 0,
                    data.meta?.trace || [],
                    false
                );
            } else if (status === 429) {
                showAlert(
                    'warning',
                    t('alert_cooldown_title'),
                    data.message || t('alert_cooldown_fallback')
                );

                appendTraceLogs(
                    data.meta?.action || 'RATE-LIMITED',
                    data.meta?.duration_ms || 0,
                    data.meta?.trace || [
                        { step: 'RESET GUARD (429)', status: 'error', detail: data.message || t('trace_cooldown_fallback') },
                    ],
                    true
                );
                setProofExpanded(true);
            }
        } catch (err) {
            showAlert('error', t('alert_reset_err_title'), t('alert_reset_err_msg'));
        } finally {
            appState.isBusy = false;
            dom.btnResetDemo.disabled = false;
            dom.btnResetDemo.textContent = originalText;
        }
    }

    // =========================================================================
    // History Modal & Receipt Copy/Print
    // =========================================================================
    function renderHistoryModal() {
        const list = appState.pos.recent_transactions || [];
        if (list.length === 0) {
            dom.historyList.innerHTML =
                `<div class="history-card"><p>${escapeHtml(t('history_empty'))}</p></div>`;
            return;
        }

        dom.historyList.innerHTML = list
            .map((tx) => {
                const itemsHtml = (tx.items || [])
                    .map(
                        (item) => `
                        <li class="mono">
                            <span>${escapeHtml(item.name)} (${item.qty} × ${formatRupiah(item.unit_price)})</span>
                            <strong>${formatRupiah(item.subtotal)}</strong>
                        </li>
                    `
                    )
                    .join('');

                return `
                    <article class="history-card">
                        <div class="history-card-top">
                            <span class="history-inv mono">${escapeHtml(tx.invoice_no)}</span>
                            <span class="history-meta mono">${escapeHtml(tx.created_at_display)} · ${escapeHtml(translatePaymentMethod(tx.payment_method))}</span>
                        </div>
                        <ul class="history-items">${itemsHtml}</ul>
                        <div class="history-card-bottom">
                            <strong class="mono">${escapeHtml(t('history_total'))} ${formatRupiah(tx.total_amount)}</strong>
                            <button type="button" class="btn-tactile btn-neutral btn-view-receipt" data-invoice="${escapeHtml(tx.invoice_no)}">
                                ${escapeHtml(t('history_show_receipt'))}
                            </button>
                        </div>
                    </article>
                `;
            })
            .join('');
    }

    function copyReceiptToClipboard() {
        const receipt = appState.activeReceipt;
        if (!receipt) {
            return;
        }

        const lines = [
            t('copy_store_name'),
            t('copy_invoice', { invoice: receipt.invoice_no }),
            t('copy_time', { time: receipt.created_at_display }),
            t('copy_method', { method: translatePaymentMethod(receipt.payment_method) }),
            '--------------------------------',
            ...(receipt.items || []).map(
                (i) => `${i.name}\n  ${i.qty} x ${formatRupiah(i.unit_price)} = ${formatRupiah(i.subtotal)}`
            ),
            '--------------------------------',
            t('copy_total', { total: formatRupiah(receipt.total_amount) }),
            t('copy_status'),
        ];

        const text = lines.join('\n');
        if (navigator.clipboard?.writeText) {
            navigator.clipboard.writeText(text).then(() => {
                showAlert(
                    'success',
                    t('alert_copied_title'),
                    t('alert_copied_msg', { invoice: receipt.invoice_no })
                );
            });
        }
    }

    // =========================================================================
    // Mobile Receipt Drawer Controls
    // =========================================================================
    function openReceiptDrawer() {
        dom.receiptBackdrop.hidden = false;
        dom.receiptColumn.classList.add('is-open');
        document.body.style.overflow = 'hidden';
    }

    function closeReceiptDrawer() {
        dom.receiptColumn.classList.remove('is-open');
        dom.receiptBackdrop.hidden = true;
        document.body.style.overflow = '';

        if (appState.pendingMobileFlash) {
            const { deltas, revenue } = appState.pendingMobileFlash;
            appState.pendingMobileFlash = null;
            renderCatalog(deltas);
            triggerSummaryFlash(revenue, 1);
        }
    }

    // =========================================================================
    // Event Listeners
    // =========================================================================
    function bindEvents() {
        // Catalog product click
        dom.productGrid.addEventListener('click', (event) => {
            const card = event.target.closest('.product-card');
            if (!card) {
                return;
            }
            addProductToCart(Number(card.dataset.productId), card);
        });

        // Category tabs
        dom.categoryTabs.addEventListener('click', (event) => {
            const tab = event.target.closest('.cat-tab');
            if (!tab) {
                return;
            }
            appState.selectedCategory = tab.dataset.category || 'ALL';
            Array.from(dom.categoryTabs.querySelectorAll('.cat-tab')).forEach((btn) => {
                btn.classList.toggle('active', btn === tab);
            });
            renderCatalog();
        });

        // Search filter
        dom.catalogSearch.addEventListener('input', (event) => {
            appState.searchQuery = event.target.value || '';
            renderCatalog();
        });

        dom.btnClearFilter.addEventListener('click', () => {
            appState.selectedCategory = 'ALL';
            appState.searchQuery = '';
            dom.catalogSearch.value = '';
            Array.from(dom.categoryTabs.querySelectorAll('.cat-tab')).forEach((btn) => {
                btn.classList.toggle('active', btn.dataset.category === 'ALL');
            });
            renderCatalog();
        });

        // Cart line item actions
        dom.cartItemsList.addEventListener('click', (event) => {
            const btn = event.target.closest('button[data-action]');
            if (!btn) {
                return;
            }
            const id = Number(btn.dataset.id);
            const action = btn.dataset.action;

            if (action === 'inc') {
                updateCartQty(id, 1);
            } else if (action === 'dec') {
                updateCartQty(id, -1);
            } else if (action === 'remove') {
                appState.cart.delete(id);
                renderCatalog();
                renderReceiptPanel();
            }
        });

        dom.btnClearCart.addEventListener('click', () => {
            appState.cart.clear();
            dom.cashReceivedInput.value = '';
            renderCatalog();
            renderReceiptPanel();
        });

        // Payment method selection
        dom.payMethodButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                appState.paymentMethod = btn.dataset.method || 'Tunai';
                dom.payMethodButtons.forEach((opt) => {
                    const active = opt === btn;
                    opt.classList.toggle('active', active);
                    opt.setAttribute('aria-checked', active ? 'true' : 'false');
                });
                updateCashChange(getCartSummary().grandTotal);
            });
        });

        dom.cashReceivedInput.addEventListener('input', () => {
            updateCashChange(getCartSummary().grandTotal);
        });

        dom.cashPresetButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const preset = btn.dataset.cash;
                const { grandTotal } = getCartSummary();
                dom.cashReceivedInput.value = preset === 'exact' ? String(grandTotal) : preset;
                updateCashChange(grandTotal);
            });
        });

        // Primary actions
        dom.btnCheckout.addEventListener('click', handleCheckout);
        dom.btnSimulateRollback.addEventListener('click', handleSimulateRollback);
        dom.btnProofSimulateRollback.addEventListener('click', handleSimulateRollback);
        dom.btnResetDemo.addEventListener('click', handleResetDemo);

        // Paid receipt actions
        dom.btnNewTransaction.addEventListener('click', () => {
            appState.activeReceipt = null;
            renderReceiptPanel();
            if (dom.receiptColumn.classList.contains('is-open')) {
                closeReceiptDrawer();
            }
        });

        dom.btnCopyReceipt.addEventListener('click', copyReceiptToClipboard);
        dom.btnPrintReceipt.addEventListener('click', () => window.print());

        // Alert close
        dom.posAlertClose.addEventListener('click', () => {
            dom.posAlert.hidden = true;
        });

        // Mobile drawer controls
        dom.btnOpenReceiptMobile.addEventListener('click', openReceiptDrawer);
        dom.btnCloseReceiptMobile.addEventListener('click', closeReceiptDrawer);
        dom.receiptBackdrop.addEventListener('click', closeReceiptDrawer);

        // Proof Indicator toggle
        dom.proofToggle.addEventListener('click', () => {
            const currentlyCollapsed = dom.proofPanel.classList.contains('is-collapsed');
            setProofExpanded(currentlyCollapsed);
        });

        dom.btnToggleLogMobile.addEventListener('click', () => {
            const currentlyCollapsed = dom.proofPanel.classList.contains('is-collapsed');
            setProofExpanded(currentlyCollapsed);
        });

        dom.btnProofClearLog.addEventListener('click', () => {
            appState.logs = [];
            renderProofLogs();
        });

        // History modal
        dom.btnOpenHistory.addEventListener('click', () => {
            renderHistoryModal();
            dom.historyModal.hidden = false;
        });

        dom.btnCloseHistory.addEventListener('click', () => {
            dom.historyModal.hidden = true;
        });

        dom.historyModal.addEventListener('click', (event) => {
            if (event.target === dom.historyModal) {
                dom.historyModal.hidden = true;
                return;
            }
            const viewBtn = event.target.closest('.btn-view-receipt');
            if (viewBtn) {
                const inv = viewBtn.dataset.invoice;
                const found = (appState.pos.recent_transactions || []).find((tx) => tx.invoice_no === inv);
                if (found) {
                    appState.activeReceipt = found;
                    dom.historyModal.hidden = true;
                    renderReceiptPanel();
                    if (window.innerWidth < 1024) {
                        openReceiptDrawer();
                    }
                }
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                if (!dom.historyModal.hidden) {
                    dom.historyModal.hidden = true;
                } else if (dom.receiptColumn.classList.contains('is-open')) {
                    closeReceiptDrawer();
                }
            }
        });
    }

    // =========================================================================
    // Initialize
    // =========================================================================
    function init() {
        appendTraceLogs(
            bootstrap.initialAction || 'READY',
            bootstrap.initialDurationMs || 0,
            bootstrap.initialTrace || [],
            false
        );
        renderSummary();
        renderCatalog();
        renderReceiptPanel();
        bindEvents();
    }

    init();
})();
