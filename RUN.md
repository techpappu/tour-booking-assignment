# Run Instructions

## Prerequisites
- Docker Desktop / Docker Engine with Docker Compose v2 (`docker compose`)
- Node.js `>= 20` (optional — only needed to run `tests/*.test.mjs`, `bin/start.mjs`, or `bin/package-submission.mjs`; the runtime stack itself runs completely inside Docker with zero host `npm install` needed)

## Single Command (Clean Start)
From the repository/zip root directory, run:

```bash
docker compose up --build
```

*(Add `-d` if you want detached background mode: `docker compose up -d --build`. Equivalently, `node bin/start.mjs` or `npm start` runs the exact same Docker Compose command.)*

On a clean clone or unzip, this single command automatically:
1. Pulls `mysql:8.0` and `node:22-alpine`, and builds the custom WordPress image (`docker/Dockerfile` on `wordpress:php8.3-apache`) with OPcache, WP-CLI, and WooCommerce (`woocommerce.latest-stable.zip`) pre-installed.
2. Starts MySQL 8.0 (`db`) and the Task 3 Mock Supplier API (`mock-supplier` on `http://127.0.0.1:4000`, reachable inside Docker as `http://mock-supplier:4000`) seeded from `fixtures/tours-data.json`.
3. Installs WordPress core automatically on first boot (`admin` / `password`), configures `/%postname%/` permalinks and Apache `.htaccess`, activates WooCommerce and `code/tour-booking` (including prebuilt Gutenberg block assets under `code/tour-booking/build/tours-grid/`), and injects `TB_SUPPLIER_*` constants from `.env` (or dev defaults).
4. Executes `fixtures/seed.php` idempotently so 7 Bangladesh & regional destinations (`Dhaka`, `Sylhet`, `Sundarbans`, `Cox's Bazar`, `Bandarban`, `Darjeeling`, `Kathmandu`), 14 tours, 43 departures (with deterministic `supplier_departure_id` mappings), WooCommerce HPOS/pages/gateways, test customers (`alice`, `bob`), sample HPOS orders/bookings, `/browse-tours/`, and `/featured-sylhet-tours/` are ready immediately.

To stop containers (`docker compose down`) or reset to a completely clean state (`docker compose down -v`), use standard Docker Compose commands.

## Endpoints & Demo Credentials
- **Site URL:** `http://127.0.0.1:8080`
- **Tour Catalog:** `http://127.0.0.1:8080/browse-tours/`
- **Gutenberg Block Demo Page:** `http://127.0.0.1:8080/featured-sylhet-tours/`
- **My Account Bookings:** `http://127.0.0.1:8080/my-account/tour-bookings/`
- **Admin Dashboard & Supplier Sync:** `http://127.0.0.1:8080/wp-admin/admin.php?page=tour-bookings-sync`
- **Admin Login:** `admin` / `password`
- **Customer Logins:** `alice` / `password123`, `bob` / `password123`
- **Mock Supplier API:** `http://127.0.0.1:4000/health`

## Running the Automated Test Suite
To run all four task suites (42 end-to-end and adversarial checks) against a fresh, isolated Docker Compose stack:

```bash
node tests/run-all.mjs
```

Or target an already-running stack (much faster during development):

```bash
node tests/run-all.mjs --url=http://127.0.0.1:8080 --supplier-url=http://127.0.0.1:4000
```

Or run individual task suites (standalone or with `--url` / `--supplier-url`):

```bash
node tests/task-0.test.mjs
node tests/task-1.test.mjs
node tests/task-2.test.mjs
node tests/task-3.test.mjs
```
