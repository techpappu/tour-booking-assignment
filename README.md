# Tour Booking Engine — WordPress Developer AI Assignment

A layered, single-plugin WordPress solution (`code/tour-booking/`) implementing concurrency-safe tour scheduling and booking, indexed search with a native dynamic Gutenberg block, HPOS-compatible WooCommerce checkout with 15-minute inventory holds, and a three-layer distributed two-way supplier synchronization engine.

For quick launch instructions, demo credentials, and local endpoints, see [RUN.md](./RUN.md).

---

## 1. Architecture & Decisions

All four tasks are built cleanly inside one WordPress plugin (`code/tour-booking/`) backed by custom relational tables alongside a custom post type, plus a standalone pure-Node mock supplier service (`mock-supplier/server.mjs`), Docker Compose runtime (`docker-compose.yml` + `docker/`), and automated end-to-end verification suites (`tests/`).

### Key Architectural Choices

1. **Single-Command Docker Compose Runtime (`docker compose up --build`):**
   - Boots three coordinated services from a clean clone or unzip with zero host PHP/MySQL/npm installation required:
     - `db` (`mysql:8.0` InnoDB)
     - `mock-supplier` (`node:22-alpine` running `mock-supplier/server.mjs` on port `4000`, reachable inside Docker as `http://mock-supplier:4000`)
     - `wordpress` (`docker/Dockerfile` built on `wordpress:php8.3-apache` with PHP OPcache, WP-CLI, and WooCommerce pre-installed)
   - On container boot, `docker/tb-entrypoint.sh` -> `docker/apache2-tb` initializes WordPress (`admin`/`password`), configures `/%postname%/` `.htaccess` rewrite rules, activates WooCommerce and `tour-booking`, and executes `fixtures/seed.php` idempotently (`node bin/start.mjs` / `npm start` wraps the same command).
2. **Bangladesh & Surrounding Regional Tour Fixtures (`fixtures/tours-data.json` + `fixtures/seed.php`):**
   - Seeds 7 destinations across Bangladesh and neighboring South Asian regions around Bangladesh (`Dhaka`, `Sylhet`, `Sundarbans`, `Cox's Bazar`, `Bandarban`, `Darjeeling`, `Kathmandu`), 14 tours, 43 departures (with deterministic `supplier_departure_id` mappings, past departures, low-capacity race departure, and sold-out departure), `/browse-tours/`, and `/featured-sylhet-tours/`.
3. **Hybrid CPT + Custom Relational Schema (`TB_Database` v`1.2.0`):**
   - Marketing content (tour title, description, featured image, destination taxonomy `tour_destination`, base metadata) uses the `tour` custom post type (`TB_Post_Types`) for native WordPress editorial UX and REST/block compatibility.
   - Transactional inventory and sync state use four normalized tables (`TB_Database`):
     - `wp_tb_departures`: departure dates, capacities, booked/held counters, supplier mapping (`supplier_departure_id`, `supplier_version`, `last_synced_at`), indexed by `(tour_id, departure_date, booked_seats, capacity)`.
     - `wp_tb_bookings`: customer bookings, seat counts, pricing, status lifecycle (`pending_payment`, `confirmed`, `cancelled`, `expired`, `sync_conflict`), WooCommerce link (`wc_order_id`), supplier hold/booking references (`supplier_hold_id`, `supplier_booking_id`).
     - `wp_tb_webhook_events`: deduplicated inbound webhook log by unique `event_id` for replay/idempotency protection.
     - `wp_tb_sync_logs`: auditable outbound/inbound/reconciliation operational log for wp-admin visibility.
4. **Atomic Concurrency Control (`MySQL 8.0 InnoDB` + Dual SQLite Support):**
   - `TB_Booking_Service` uses `START TRANSACTION` with `SELECT ... FOR UPDATE` pessimistic row locks on MySQL 8.0 InnoDB (while retaining `WP_MySQL_On_SQLite`-compatible conditional SQL `capacity >= (booked_seats + %d)` and ANSI `CASE WHEN` clamping for seat releases).
5. **HPOS-First WooCommerce Checkout & Server-Side Integrity (`TB_WooCommerce`):**
   - Declares explicit `custom_order_tables` compatibility via `FeaturesUtil::declare_compatibility` and interacts exclusively through `wc_get_order()` / `$order->get_meta()` / `$order->update_meta_data()` (no raw post-meta order access).
   - Uses a single hidden virtual product (`tb-tour-booking-seat`), locks cart item quantity to `1`, calculates authoritative totals server-side from booking records, releases expired 15-minute `pending_payment` holds every 60 seconds via Action Scheduler (with WP-Cron fallback), applies idempotent status transitions on order payment/cancellation/refund, and enforces strict ownership + nonce checks on `/my-account/tour-bookings/` (`403` against IDOR).
6. **Three-Layer Distributed Supplier Sync (`TB_Supplier_Sync` + `mock-supplier/server.mjs`):**
   - **Layer A (Inbound Webhooks):** `POST /wp-json/tour-booking/v1/supplier/webhook` verifies `X-Supplier-Signature` (`HMAC-SHA256`), validates fresh `X-Supplier-Timestamp` against replay windows, deduplicates via `wp_tb_webhook_events` (`event_id`), and ignores stale versions (`version <= supplier_version`).
   - **Layer B (Outbound Holds & Retries):** Confirms/releases supplier bookings with deterministic `Idempotency-Key` headers and bounded retry/backoff on transient `5xx`/timeouts. Handles `409 Conflict` mid-checkout by transitioning the local booking to `sync_conflict` and flagging/refunding the WooCommerce order with an explanatory order note.
   - **Layer C (Reconciliation Pull):** Action Scheduler recurring pull (plus admin "Sync Now" trigger) diffs local departures against `GET /v1/departures`, detects drift, and records discrepancies in `wp_tb_sync_logs`.
7. **Gutenberg Dynamic Block (`tour-booking/tours-grid`):**
   - Native `apiVersion: 3` block compiled with `@wordpress/scripts` (`src/tours-grid/` -> `build/tours-grid/`) sharing the server-side `TB_Search_Service::search()` query helper used by `GET /wp-json/tour-booking/v1/tours/search`.
8. **Separation of Business Logic & Presentation (`TB_Templates` + `templates/`):**
   - Admin views (`templates/admin/*.php`), frontend catalog/booking views (`templates/frontend/*.php`), and My Account views (`templates/myaccount/*.php`) are decoupled from controller/service classes (`TB_Admin`, `TB_Frontend`, `TB_WooCommerce`) via `TB_Templates::render()` with optional `locate_template( 'tour-booking/...' )` theme overrides on public views.

---

## 2. Assumptions, Exclusions & Incomplete Work

- **Runtime Engine:** Runs on Docker Compose (`wordpress:php8.3-apache` with OPcache + `mysql:8.0` InnoDB + `node:22-alpine` mock supplier). SQL patterns (`START TRANSACTION`, `FOR UPDATE`, ANSI `CASE WHEN`, indexed custom tables) remain compatible with both MySQL 8.0 InnoDB and SQLite translation.
- **Payment Gateways in Local Sandbox:** Automated tests verify WooCommerce checkout using core `cod` / `bacs` gateways and programmatic order payment/refund transitions rather than live external card processors (Stripe/PayPal), keeping secrets out of the repo.
- **Browser UI vs. API/SSR Verification:** Automated integration suites (`tests/task-0.test.mjs` through `tests/task-3.test.mjs`, `42/42` passing against the Docker Compose stack) verify REST/Store API checkout flows, true concurrent Apache+MySQL races (`Promise.all`), Gutenberg SSR output, WooCommerce HPOS state, My Account IDOR guards, and supplier HMAC webhooks/drift reconciliation via Node HTTP calls against a clean booted stack. Interactive click-by-click live browser testing on frontend DOM controls was not separately automated with Playwright/Puppeteer.
- **Git Remote:** No public Git remote URL is required (`REPO_URL.txt` is omitted; the full source code lives inside `code/`).
- **Task 0 Transcript (`task-0.jsonl`):** Antigravity generated standalone `.jsonl` files under `.system_generated/logs/` for Tasks `1`, `2`, and `3`, but did not flush a standalone `.jsonl` export for the Task `0` helper session (`e5999ec4-813d-4f79-bd07-9ab448cf287c`). Accordingly, `transcripts/task-0.jsonl` is the unedited raw main session log (`9610307c-996d-4f85-a156-e2decc31729d`), which covers environment setup, Task `0` handoff and code inspection, authoring `fixtures/seed.php`, `php -l` checks, all `14/14` `tests/task-0.test.mjs` execution outputs, and supervision across Tasks `1`–`3`. Zero bytes inside any `.jsonl` file were edited.

---

## 3. External Services & Dependencies

| Service / Package | Provider | Purpose | Task(s) | Auth / Secrets |
| :--- | :--- | :--- | :--- | :--- |
| `Docker Hub Official Images` (`wordpress:php8.3-apache`, `mysql:8.0`, `node:22-alpine`) | Docker Hub | Container runtime for PHP 8.3 + Apache, MySQL 8.0 InnoDB, and Mock Supplier | Tasks 0–3 (runtime) | None |
| `WP-CLI` (`wp-cli/builds`) | WP-CLI / GitHub | Automated WordPress installation, plugin activation, `.htaccess` permalinks, and fixture seeding inside Docker | Tasks 0–3 (container build & boot) | None |
| `WordPress.org Plugin API` | WordPress.org | Downloads `woocommerce.latest-stable.zip` during `docker compose build` | Task 2, Task 3 (image build) | None |
| `WooCommerce` | Automattic / WordPress.org | HPOS checkout, virtual seat product, Store API, Action Scheduler, My Account | Task 2, Task 3 | None (uses core test gateways locally) |
| `@wordpress/scripts` | WordPress / npm | Compiles Gutenberg block JS/CSS assets (`src/tours-grid/` -> `build/tours-grid/`) | Task 1 | None |
| `Local Mock Supplier API` | Included Node service (`mock-supplier/server.mjs`) | Simulates shared multi-agency supplier inventory, holds, chaos errors, and async HMAC-SHA256 webhooks | Task 3 | Dev-only values (`TB_SUPPLIER_API_KEY`, `TB_SUPPLIER_WEBHOOK_SECRET` in gitignored `.env`) |

---

## 4. Self-Timed Engineering Log

Measured across the original build sessions (`+06:00` local time) and subsequent Docker migration + Bangladesh fixture update:

| Phase | Scope | Active Duration | Outcome |
| :--- | :--- | :--- | :--- |
| **Environment & Initial Playground Diagnostics** | Initial WP/WooCommerce bootstrap, PHP `8.3` compatibility | ~1h 30m | Clean initial boot |
| **Task 0 (Foundation)** | CPT, `dbDelta` schema, atomic seat reservation, REST/admin/frontend, 14 tests | ~55m | Complete (`14/14` pass) |
| **Task 1 (Search & Block)** | Indexed `TB_Search_Service`, search REST/JS UI, dynamic `tours-grid` block, 10 tests | ~1h 18m | Complete (`10/10` pass) |
| **Task 2 (WooCommerce HPOS)** | Virtual product checkout, 15m holds, Action Scheduler, My Account + anti-IDOR, 8 tests | ~2h 15m | Complete (`8/8` pass) |
| **Task 3 + Verification & Packaging** | `mock-supplier`, 3-layer sync, unified `42/42` test run, docs & zip | ~1h 05m | Complete (`10/10` pass) |
| **Docker Migration & Bangladesh Tour Localization** | `docker/` + `docker-compose.yml`, OPcache/WP-CLI bootstrap, Bangladesh + regional fixtures (`tours-data.json`, `seed.php`), test updates, clean `42/42` Docker verification | ~45m | Clean `42/42` pass in 2m20s |
| **Template Extraction Refactor** | Decoupled admin, frontend, and My Account HTML into `templates/` via `TB_Templates` across `task-0`–`task-3` commits + full Docker re-verification | ~20m | Clean `42/42` Docker verification |

**Total active engineering time:** ~8h 08m across initial implementation, adversarial test suites, Docker migration, localization, and template separation.

---

## 5. Concrete AI Coding Reflection & Overrides

1. **Playground -> Docker Compose Migration & Entrypoint Shim:**
   - *Initial path:* Earlier development ran on `@wp-playground/cli` (`WP_MySQL_On_SQLite`) because Docker was unavailable on the initial machine, resulting in slow WASM cold boots.
   - *Docker override:* Built a 3-service `docker-compose.yml` (`mysql:8.0`, `node:22-alpine`, `wordpress:php8.3-apache` with OPcache). Because the official WordPress `docker-entrypoint.sh` only copies core files and writes `wp-config.php` when `$1` matches `apache2*`, `docker/tb-entrypoint.sh` delegates to `/usr/local/bin/docker-entrypoint.sh apache2-tb` so WordPress core initialization completes before WP-CLI installs core, activates WooCommerce + `tour-booking`, writes `.htaccess`, and runs `fixtures/seed.php` prior to `apache2-foreground`.
2. **Docker Build DNS Resilience & Container Networking Fixes:**
   - *Initial failures:* Transient DNS resolution errors during `docker build` broke WooCommerce download, `mock-supplier` binding to `127.0.0.1` prevented cross-container communication, and defining `WP_DEBUG` inside `WORDPRESS_CONFIG_EXTRA` emitted duplicate constant warnings.
   - *Interventions:* Added `curl --retry 4 --retry-delay 3` in `docker/Dockerfile`, made `mock-supplier/server.mjs` bind host configurable (`HOST=0.0.0.0` in Docker), wired `WORDPRESS_DEBUG=1` + `if ( ! defined(...) )` guards in `docker-compose.yml`, and set `woocommerce_coming_soon = 'no'` in `fixtures/seed.php`.
3. **`fixtures/seed.php` Stub Catch & Pre-Commit Audit:**
   - *Initial AI output:* The Task 0 subagent generated `fixtures/tours-data.json` yet initially left `fixtures/seed.php` as a 127-byte stub.
   - *Intervention:* Pre-commit file verification caught the stub and replaced it with full idempotent `tb_run_fixture_seed()`, later localized with Bangladesh and neighboring regional tours (`Dhaka`, `Sylhet`, `Sundarbans`, `Cox's Bazar`, `Bandarban`, `Darjeeling`, `Kathmandu`).
4. **Dual MySQL 8.0 & SQLite Concurrency Patterns:**
   - *Intervention:* `TB_Database` and `TB_Booking_Service` use `START TRANSACTION` with conditional `FOR UPDATE` row locking on MySQL 8.0 InnoDB plus ANSI `CASE WHEN` seat-release clamping, verified under `Promise.all` concurrent bursts on real Apache+MySQL (`10` parallel requests -> `3` bookings, `7` `409` conflicts).

---

## 6. AI Transcripts Collection

Per workspace security boundaries, autonomous agent tools are blocked from directly copying files out of `.system_generated/logs/`. To attach the complete, unedited machine-readable transcripts into `transcripts/` and rebuild `submission.zip`, run:

```bash
node bin/collect-transcripts.mjs
node bin/package-submission.mjs
```

(On Windows PowerShell with script execution allowed, `.\bin\collect-transcripts.ps1` followed by `npm.cmd run package` does the same thing.)

Exact session IDs mapped into `transcripts/` (strictly one unedited `.jsonl` file per task):
- `task-0.jsonl` -> main session `9610307c-996d-4f85-a156-e2decc31729d` *(fallback because Antigravity did not flush a standalone `.jsonl` for helper session `e5999ec4-813d-4f79-bd07-9ab448cf287c`; preserves setup, Task 0 handoff/audit, `fixtures/seed.php` authoring, `14/14` `tests/task-0.test.mjs` tool outputs, and supervision of Tasks 1–3 unedited)*
- `task-1.jsonl` -> `5b3819c0-5b09-4a95-9b34-8b5c2e3ec4ae`
- `task-2.jsonl` -> `d3f6a7d4-674d-4e80-8963-d3ff5cda411e`
- `task-3.jsonl` -> `63476a15-9f85-4394-8319-05d271392cb9`
