# SME Mini POS (`Kasir UMKM`) — Atomic Checkout & Row-Level Locking

[![CI](https://github.com/mukrim0804/projectcatalog/actions/workflows/ci.yml/badge.svg)](https://github.com/mukrim0804/projectcatalog/actions/workflows/ci.yml)

**Live Zero-Auth Demo:** [https://kasir.mukrim.my.id/?lang=en](https://kasir.mukrim.my.id/?lang=en) · **Interactive API Docs:** [`/docs/api`](https://kasir.mukrim.my.id/docs/api) (OpenAPI 3.1 JSON: [`/docs/openapi.json`](https://kasir.mukrim.my.id/docs/openapi.json) · Health: [`/api/health`](https://kasir.mukrim.my.id/api/health))

A Laravel 13 + Blade + Vanilla JS Point-of-Sale system built to prevent overselling, race-condition stock drift, deadlocks, and retroactive revenue distortion in multi-item retail checkouts. Every checkout runs inside an ACID database transaction with pessimistic row-level locking (`SELECT ... FOR UPDATE`), deterministic ascending product-ID lock ordering, and immutable line-item price snapshots (`unit_price`). Each visitor gets an isolated Zero-Auth sandbox pre-seeded with 10 SKUs across safe, low, and out-of-stock states so reviewers can test real commits and atomic rollbacks immediately without registration.

---

## Technical Highlights

- **ACID Atomic Multi-Table Checkout (`app/Services/PosCheckoutService.php`):** Wraps stock verification, receipt creation (`transactions`), line-item inserts (`transaction_items`), and inventory decrements (`products`) in a single `DB::transaction(..., 3)` block. Any stock shortage aborts the entire transaction (`HTTP 422` + full `ROLLBACK`) with zero partial stock mutations.
- **Pessimistic Row-Level Locking & Deadlock Prevention:** Duplicate `product_id` lines are merged before validation so stock limits cannot be bypassed by splitting quantities. Product IDs are sorted ascending (`ksort()`) and locked via `WHERE sandbox_token = ? AND id IN (...) ORDER BY id ASC FOR UPDATE` (`->lockForUpdate()`), enforcing a deterministic lock acquisition order across concurrent checkouts.
- **Immutable Price Snapshots (`unit_price`):** Each `transaction_items` record captures `unit_price` and `subtotal` at checkout time so future edits to `products.price` never alter historical receipts or daily revenue totals.
- **PostgreSQL 16 & MySQL 8 Compatibility:** All migrations, locking queries, `CASE` ordering, daily aggregations, and sandbox pruning queries (`GROUP BY` + `HAVING MAX(updated_at) < ?` + `ORDER BY MAX(updated_at) DESC`) are ANSI SQL compliant and run identically on PostgreSQL 16, MySQL 8, and SQLite. GitHub Actions runs the full PHPUnit suite and `EXPLAIN ANALYZE` on the `FOR UPDATE` checkout query directly against live PostgreSQL 16.
- **Zero-Auth Sandbox & Abuse Guards (`app/Services/PosSandboxService.php`):** Isolates guest sessions by `sandbox_token` with per-IP sandbox creation caps, per-sandbox transaction quotas (`HTTP 429`), reset cooldowns, IP rate limiters (`AppServiceProvider`), and automatic + Artisan (`php artisan pos:prune-sandboxes`) TTL and global-cap eviction.
- **Live Backend Trace & Rollback Proof:** Every API response returns step-by-step execution traces (`BEGIN TRANSACTION`, `ROW-LEVEL LOCK`, `STOCK VERIFIED / STOCK GUARD FAILED`, `INSERT TRANSACTION`, `PRICE SNAPSHOT & ITEMS`, `ATOMIC DECREMENT`, `COMMIT / ROLLBACK`) rendered in the on-screen **System Log**, alongside a dedicated `/api/pos/simulate-rollback` endpoint.
- **Bilingual EN/ID Cross-Subdomain Sync (`app/Http/Middleware/SetAppLocale.php`):** Synchronizes English and Indonesian locales via `?lang=en|id`, `/lang/{locale}`, session state, and an unencrypted shared `mukrim_lang` cookie scoped to `.mukrim.my.id` in production.
- **Observability, Health & OpenAPI 3.1 Docs:** Exposes a stateless `GET /api/health` readiness probe (`200` healthy / `503` degraded with DB query latency), emits PII-free structured JSON logs (`pos_json` Monolog `JsonFormatter`) for committed checkouts and stock-conflict rollbacks, and serves a zero-dependency OpenAPI 3.1 specification at [`/docs/openapi.json`](/docs/openapi.json) with an interactive Scalar reference at [`/docs/api`](/docs/api).
- **Production Multi-Stage Docker:** Two-stage build (`composer:2` dependency layer + `php:8.3-fpm-alpine` runtime with `pdo_pgsql`, `pdo_mysql`, `mbstring`, `bcmath`, `opcache`, `intl`), running PHP-FPM as non-root `appuser` (UID 1000) behind `nginx:1.27-alpine`.

---

## Architecture & Trade-offs

Every checkout in SME Mini POS optimizes for strict inventory consistency over lock-free throughput. Multi-item purchases run inside a single `DB::transaction(..., 3)` block using pessimistic row-level locking (`SELECT ... FOR UPDATE`) rather than optimistic version checks (`UPDATE ... WHERE version = ?`). For small retail catalogs with contested low-stock SKUs (1–2 remaining units), pessimistic locks serialize overlapping buyers immediately at read time instead of performing full cart calculations only to fail and retry at commit time—eliminating overselling by construction.

Pessimistic locking introduces a classic deadlock risk when two concurrent cashiers lock overlapping items in opposite orders (e.g., Cashier A locks ID `8` then `2`, while Cashier B locks `2` then `8`). To prevent circular waits, `PosCheckoutService` merges duplicate `product_id` entries and sorts all requested IDs ascending (`ksort()` + `ORDER BY id ASC`) before issuing `lockForUpdate()`. Concurrent transactions therefore acquire locks along an identical total order, turning potential deadlocks into short, deterministic waits.

Two deliberate trade-offs keep the system simple and auditable: `transaction_items` denormalizes `unit_price` and `subtotal` at checkout so future price edits never rewrite historical revenue, and Zero-Auth `sandbox_token` isolation with IP rate limits and TTL pruning trades full RBAC authentication for zero-friction evaluation across PostgreSQL 16, MySQL 8, and SQLite.

```mermaid
sequenceDiagram
    autonumber
    participant A as Cashier A
    participant B as Cashier B
    participant S as PosCheckoutService
    participant DB as PostgreSQL / MySQL

    Note over A,B: Overlapping carts in opposite order (SKU #8 has stock = 1)
    A->>S: POST /api/pos/checkout [id: 8 (qty 1), id: 2 (qty 1)]
    B->>S: POST /api/pos/checkout [id: 2 (qty 1), id: 8 (qty 1)]

    S->>S: Merge duplicate IDs & ksort() -> [2, 8] for both requests

    S->>DB: Tx A: BEGIN
    S->>DB: Tx A: SELECT * FROM products WHERE id IN (2, 8) ORDER BY id ASC FOR UPDATE
    DB-->>S: Tx A acquires row locks on #2 then #8 (stock #8 = 1)

    S->>DB: Tx B: BEGIN
    S->>DB: Tx B: SELECT * FROM products WHERE id IN (2, 8) ORDER BY id ASC FOR UPDATE
    Note over DB: Tx B waits deterministically on row #2 (no AB-BA deadlock)

    S->>DB: Tx A: INSERT transaction + unit_price snapshots, UPDATE stock (#8 -> 0)
    S->>DB: Tx A: COMMIT (releases locks on #2, #8)
    S-->>A: 201 Created (ATOMIC-COMMIT)

    DB-->>S: Tx B acquires locks & reads fresh committed stock (#8 = 0)
    S->>DB: Tx B: Stock guard fails (#8 stock 0 < qty 1) -> ROLLBACK
    S-->>B: 422 Unprocessable Entity (ATOMIC-ROLLBACK, zero oversell)
```

---

## Database Schema

| Table | Key Columns | Responsibility |
| :--- | :--- | :--- |
| `products` | `id`, `sandbox_token`, `sku`, `name`, `category`, `price`, `stock`, `initial_stock`, `low_stock_threshold` | Per-sandbox SKU catalog and locked stock inventory (`UNIQUE(sandbox_token, sku)`) |
| `transactions` | `id`, `sandbox_token`, `invoice_no`, `total_amount`, `payment_method`, `cash_received`, `change_amount`, `created_at` | Committed sales headers and daily revenue source (`INDEX(sandbox_token, created_at)`) |
| `transaction_items` | `id`, `transaction_id`, `product_id`, `qty`, `unit_price`, `subtotal` | Receipt line items storing immutable `unit_price` checkout snapshots |

---

## Quick Start with Docker (PostgreSQL 16)

1-command local startup using PostgreSQL 16, PHP 8.3-FPM (non-root), and Nginx on port `8080`:

```bash
cp .env.docker.example .env && docker compose up --build
```

Open [http://localhost:8080](http://localhost:8080) — migrations run automatically on startup and the first page load auto-seeds your isolated sandbox.

To run against the optional **MySQL 8.4** container instead of PostgreSQL, update `DB_CONNECTION=mysql`, `DB_HOST=mysql`, and `DB_PORT=3306` in `.env`, then start the `mysql` profile:

```bash
docker compose --profile mysql up --build
```

---

## Local Development (Without Docker)

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve --port=8002
```

Open [http://127.0.0.1:8002](http://127.0.0.1:8002).

---

## Running Tests & Verification

```bash
# Run full PHPUnit feature & unit test suite
php artisan test

# Syntax-check frontend Vanilla JS
node --check public/js/pos.js
```

To run PHPUnit directly against a local PostgreSQL 16 instance (overriding the default SQLite in-memory fallback in `phpunit.xml`):

```bash
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=projectcatalog_test DB_USERNAME=postgres DB_PASSWORD=postgres php artisan test
```
