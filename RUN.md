# Run Instructions

## Prerequisites
- Docker Desktop / Docker Engine with Docker Compose v2 (`docker compose`)
- Node.js `>= 20` (optional — only needed to run `tests/*.test.mjs` or `bin/start.mjs`; the WordPress + MySQL runtime runs inside Docker)

## Single Command (Clean Start)
From the repository root directory, run:

```bash
docker compose up --build
```

*(Add `-d` for detached background mode: `docker compose up -d --build`. Equivalently, `node bin/start.mjs` or `npm start` runs the same Docker Compose command.)*

On a clean clone or unzip, this single command automatically:
1. Starts `mysql:8.0` (`db`) and builds `wordpress:php8.3-apache` (`docker/Dockerfile`) with OPcache, WP-CLI, and WooCommerce pre-installed.
2. Installs WordPress core automatically on first boot (`admin` / `password`), configures `/%postname%/` permalinks and `.htaccess`, and activates `code/tour-booking` (plus WooCommerce).
3. Executes `fixtures/seed.php` idempotently so 7 Bangladesh & regional destinations, 14 tours, 43 departures, `/browse-tours/`, `/featured-sylhet-tours/`, WooCommerce HPOS/pages/gateways, test customers (`alice`, `bob`), and sample HPOS orders are ready immediately.

## Endpoints & Demo Credentials
- **Site URL:** `http://127.0.0.1:8080`
- **Tour Archive:** `http://127.0.0.1:8080/tours/`
- **Tour Catalog Page:** `http://127.0.0.1:8080/browse-tours/`
- **Gutenberg Block Demo Page:** `http://127.0.0.1:8080/featured-sylhet-tours/`
- **My Account Bookings:** `http://127.0.0.1:8080/my-account/tour-bookings/`
- **Admin Bookings:** `http://127.0.0.1:8080/wp-admin/admin.php?page=tour-bookings`
- **Admin Login:** `admin` / `password`
- **Customer Logins:** `alice` / `password123`, `bob` / `password123`

## Running the Automated Test Suites
```bash
node tests/task-0.test.mjs
node tests/task-1.test.mjs
node tests/task-2.test.mjs
```
