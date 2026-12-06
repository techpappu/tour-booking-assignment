import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import { CookieJar, createHttpClient, startHarness } from './lib/harness.mjs';

const WEBHOOK_SECRET = process.env.TB_SUPPLIER_WEBHOOK_SECRET || 'tb-dev-webhook-secret';
const results = [];

async function test(name, fn) {
	const start = Date.now();
	try {
		await fn();
		const ms = Date.now() - start;
		results.push({ name, ok: true, ms });
		console.log(`[PASS] ${name} (${ms}ms)`);
	} catch (err) {
		const ms = Date.now() - start;
		results.push({ name, ok: false, ms, err });
		console.error(`[FAIL] ${name} (${ms}ms): ${err.stack || err.message}`);
	}
}

async function loginAsCustomer(baseUrl, username, password) {
	const jar = new CookieJar();
	const anon = createHttpClient(baseUrl, jar);

	await anon.request('/wp-login.php', { method: 'GET' });
	const loginRes = await anon.request('/wp-login.php', {
		method: 'POST',
		form: {
			log: username,
			pwd: password,
			'wp-submit': 'Log In',
			redirect_to: `${baseUrl}/my-account/`,
			testcookie: '1'
		},
		redirect: 'manual'
	});

	const hasLoggedInCookie = Array.from(jar.cookies.keys()).some((name) =>
		name.startsWith('wordpress_logged_in_')
	);
	if (!hasLoggedInCookie) {
		throw new Error(`Customer login failed for ${username} (status=${loginRes.status})`);
	}

	const nonceRes = await anon.request('/wp-admin/admin-ajax.php?action=rest-nonce', {
		method: 'GET',
		redirect: 'manual'
	});
	const restNonce = (nonceRes.text || '').trim();
	if (nonceRes.status !== 200 || !/^[a-f0-9]{6,32}$/i.test(restNonce)) {
		throw new Error(`Failed to fetch REST nonce for ${username} (status=${nonceRes.status})`);
	}

	return createHttpClient(baseUrl, jar, restNonce);
}

async function storeApiCheckout(client, paymentMethod, billingOverrides = {}) {
	const cartRes = await client.request('/wp-json/wc/store/v1/cart', {
		method: 'GET',
		includeNonce: false
	});
	assert.equal(cartRes.status, 200, `GET store cart failed: ${cartRes.status} ${cartRes.text}`);
	const storeNonce = cartRes.headers.get('nonce') || cartRes.headers.get('x-wc-store-api-nonce') || '';
	assert.ok(storeNonce, 'Store API Nonce header missing');

	const payload = {
		billing_address: {
			first_name: 'Alice',
			last_name: 'Morgan',
			company: '',
			address_1: '100 Market St',
			address_2: '',
			city: 'San Francisco',
			state: 'CA',
			postcode: '94105',
			country: 'US',
			email: 'alice@example.com',
			phone: '555-0201',
			...billingOverrides
		},
		shipping_address: {
			first_name: 'Alice',
			last_name: 'Morgan',
			company: '',
			address_1: '100 Market St',
			address_2: '',
			city: 'San Francisco',
			state: 'CA',
			postcode: '94105',
			country: 'US',
			phone: '555-0201',
			...billingOverrides
		},
		payment_method: paymentMethod,
		payment_data: []
	};

	const checkoutRes = await client.request('/wp-json/wc/store/v1/checkout', {
		method: 'POST',
		includeNonce: false,
		headers: {
			Nonce: storeNonce
		},
		json: payload
	});

	return { cart: cartRes.json, checkoutRes };
}

function signWebhook(timestamp, rawBody, secret = WEBHOOK_SECRET) {
	const mac = crypto.createHmac('sha256', secret).update(`${timestamp}.${rawBody}`).digest('hex');
	return `sha256=${mac}`;
}

async function pollUntil(fn, timeoutMs = 60_000, intervalMs = 1500, initialDelayMs = 1500) {
	if (initialDelayMs > 0) {
		await new Promise((r) => setTimeout(r, initialDelayMs));
	}
	const deadline = Date.now() + timeoutMs;
	let lastErr = null;
	while (Date.now() < deadline) {
		try {
			const val = await fn();
			if (val) return val;
		} catch (err) {
			lastErr = err;
		}
		await new Promise((r) => setTimeout(r, intervalMs));
	}
	throw lastErr || new Error('Timed out polling condition');
}

async function main() {
	console.log('[test] Starting Task 3 Supplier Sync end-to-end & adversarial test suite...');
	const harness = await startHarness();

	try {
		const pub = harness.publicClient;
		const sup = harness.supplierClient;
		const admin = await harness.loginAsAdmin('admin', 'password');
		const alice = await loginAsCustomer(harness.baseUrl, 'alice', 'password123');

		let targetTour = null;
		let targetDep = null;

		await test('1. Health & deterministic supplier_departure_id mapping on seeded departures + supplier /health reachable', async () => {
			const wpHealth = await pub.request('/wp-json/tour-booking/v1/health');
			assert.equal(wpHealth.status, 200);
			assert.equal(wpHealth.json.ok, true);
			assert.equal(wpHealth.json.db_version, '1.2.0');
			assert.equal(wpHealth.json.supplier_configured, true);

			const supHealth = await sup.request('/health');
			assert.equal(supHealth.status, 200);
			assert.equal(supHealth.json.ok, true);
			assert.ok(supHealth.json.departures_count >= 36, `Expected >= 36 supplier departures, got ${supHealth.json.departures_count}`);
			assert.ok(supHealth.json.version_sum >= 36);

			const toursRes = await pub.request('/wp-json/tour-booking/v1/tours?per_page=50');
			assert.equal(toursRes.status, 200);
			const tours = toursRes.json.tours || [];
			assert.ok(tours.length >= 12);

			for (const t of tours) {
				for (const d of t.departures || []) {
					assert.ok(
						typeof d.supplier_departure_id === 'string' && d.supplier_departure_id.startsWith(`sup-${t.slug}-`),
						`Departure ${d.id} missing deterministic supplier_departure_id: ${d.supplier_departure_id}`
					);
					assert.ok(d.supplier_version >= 1, `Expected supplier_version >= 1 on ${d.supplier_departure_id}`);
					if (!targetDep && d.remaining_seats >= 8 && d.booked_seats === 0) {
						targetTour = t;
						targetDep = d;
					}
				}
			}
			assert.ok(targetTour && targetDep, 'Expected a seeded departure with >= 8 remaining seats and 0 booked');

			// Verify supplier departure matches WP initial seeded state.
			const supDepRes = await sup.request(`/v1/departures/${targetDep.supplier_departure_id}`);
			assert.equal(supDepRes.status, 200);
			assert.equal(supDepRes.json.remaining_seats, targetDep.remaining_seats);
			assert.equal(supDepRes.json.capacity, targetDep.capacity);
		});

		await test('2. Outbound confirm + cancel/release updates supplier inventory & increments version with Idempotency-Key', async () => {
			const supBefore = await sup.request(`/v1/departures/${targetDep.supplier_departure_id}`);
			assert.equal(supBefore.status, 200);
			const initSupBooked = supBefore.json.booked_seats;
			const initSupVersion = supBefore.json.version;

			const createRes = await pub.request('/wp-json/tour-booking/v1/bookings', {
				method: 'POST',
				json: {
					departure_id: targetDep.id,
					seats: 2,
					customer_name: 'Supplier Sync Guest',
					customer_email: 'syncguest@example.com'
				}
			});
			assert.equal(createRes.status, 201, `Expected 201 creating booking, got ${createRes.status}: ${createRes.text}`);
			const bk = createRes.json.booking;
			assert.equal(bk.status, 'confirmed');
			assert.equal(bk.sync_status, 'confirmed');
			assert.ok(bk.supplier_booking_id.startsWith('sup-bk-'), `Expected supplier_booking_id, got ${bk.supplier_booking_id}`);

			const supAfterBook = await sup.request(`/v1/departures/${targetDep.supplier_departure_id}`);
			assert.equal(supAfterBook.status, 200);
			assert.equal(supAfterBook.json.booked_seats, initSupBooked + 2);
			assert.equal(supAfterBook.json.version, initSupVersion + 1);

			// Cancel booking -> must release seats at supplier and set sync_status='released'.
			const cancelRes = await admin.request(`/wp-json/tour-booking/v1/admin/bookings/${bk.id}/cancel`, {
				method: 'POST'
			});
			assert.equal(cancelRes.status, 200);
			assert.equal(cancelRes.json.booking.status, 'cancelled');
			assert.equal(cancelRes.json.booking.sync_status, 'released');

			const supAfterRelease = await sup.request(`/v1/departures/${targetDep.supplier_departure_id}`);
			assert.equal(supAfterRelease.status, 200);
			assert.equal(supAfterRelease.json.booked_seats, initSupBooked);
			assert.equal(supAfterRelease.json.version, initSupVersion + 2);
		});

		await test('3. External agency booking fires signed HMAC-SHA256 webhook -> WordPress updates remaining_seats & supplier_version', async () => {
			const beforeWp = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const depBefore = beforeWp.json.departures.find((d) => d.id === targetDep.id);
			const startRemaining = depBefore.remaining_seats;
			const startSupVersion = depBefore.supplier_version;

			const extRes = await sup.request('/v1/test/external-booking', {
				method: 'POST',
				json: {
					supplier_departure_id: targetDep.supplier_departure_id,
					seats: 3,
					action: 'book',
					agency: 'Viator'
				}
			});
			assert.equal(extRes.status, 200, `Expected 200 from external-booking, got ${extRes.status}: ${extRes.text}`);
			assert.equal(extRes.json.webhook_dispatched, true);
			const expectedVersion = extRes.json.departure.version;

			// Wait for async setImmediate webhook delivery to land on WordPress.
			const updatedDep = await pollUntil(async () => {
				const tourRes = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
				const d = tourRes.json.departures.find((x) => x.id === targetDep.id);
				return d && d.supplier_version >= expectedVersion ? d : null;
			});

			assert.equal(updatedDep.remaining_seats, startRemaining - 3);
			assert.equal(updatedDep.supplier_version, expectedVersion);
			assert.ok(updatedDep.supplier_version > startSupVersion);

			// Also verify external agency cancellation webhook restores seats.
			const extCancel = await sup.request('/v1/test/external-booking', {
				method: 'POST',
				json: {
					supplier_departure_id: targetDep.supplier_departure_id,
					seats: 3,
					action: 'cancel',
					agency: 'Viator'
				}
			});
			assert.equal(extCancel.status, 200);
			const cancelVersion = extCancel.json.departure.version;

			const restoredDep = await pollUntil(async () => {
				const tourRes = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
				const d = tourRes.json.departures.find((x) => x.id === targetDep.id);
				return d && d.supplier_version >= cancelVersion ? d : null;
			});
			assert.equal(restoredDep.remaining_seats, startRemaining);
		});

		await test('4. Adversarial: Invalid HMAC signature & missing signature -> 401, inventory unchanged, logged', async () => {
			const beforeTour = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const beforeDep = beforeTour.json.departures.find((d) => d.id === targetDep.id);

			const ts = String(Math.floor(Date.now() / 1000));
			const payload = {
				event_id: `evt-bad-sig-${Date.now()}`,
				event_type: 'departure.inventory_updated',
				supplier_departure_id: targetDep.supplier_departure_id,
				capacity: beforeDep.capacity,
				booked_seats: beforeDep.capacity,
				version: beforeDep.supplier_version + 10
			};
			const rawBody = JSON.stringify(payload);

			// Invalid signature.
			const badSigRes = await pub.request('/wp-json/tour-booking/v1/supplier/webhook', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-Supplier-Timestamp': ts,
					'X-Supplier-Signature': 'sha256=deadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef',
					'X-Supplier-Event-Id': payload.event_id
				},
				body: rawBody
			});
			assert.equal(badSigRes.status, 401);

			// Missing signature.
			const missingSigRes = await pub.request('/wp-json/tour-booking/v1/supplier/webhook', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-Supplier-Timestamp': ts,
					'X-Supplier-Event-Id': `${payload.event_id}-missing`
				},
				body: rawBody
			});
			assert.equal(missingSigRes.status, 401);

			const afterTour = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const afterDep = afterTour.json.departures.find((d) => d.id === targetDep.id);
			assert.equal(afterDep.remaining_seats, beforeDep.remaining_seats);
			assert.equal(afterDep.supplier_version, beforeDep.supplier_version);

			const logsRes = await admin.request('/wp-json/tour-booking/v1/admin/sync-logs?status=unauthorized&per_page=10');
			assert.equal(logsRes.status, 200);
			assert.ok(logsRes.json.logs.length >= 2, 'Unauthorized webhook attempts must be logged');
		});

		await test('5. Adversarial: Replayed old timestamp (>300s ago) -> 401, inventory unchanged', async () => {
			const beforeTour = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const beforeDep = beforeTour.json.departures.find((d) => d.id === targetDep.id);

			const oldTs = String(Math.floor(Date.now() / 1000) - 400);
			const payload = {
				event_id: `evt-old-ts-${Date.now()}`,
				event_type: 'departure.inventory_updated',
				supplier_departure_id: targetDep.supplier_departure_id,
				capacity: beforeDep.capacity,
				booked_seats: beforeDep.capacity,
				version: beforeDep.supplier_version + 20
			};
			const rawBody = JSON.stringify(payload);
			const validSigForOldTs = signWebhook(oldTs, rawBody);

			const res = await pub.request('/wp-json/tour-booking/v1/supplier/webhook', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-Supplier-Timestamp': oldTs,
					'X-Supplier-Signature': validSigForOldTs,
					'X-Supplier-Event-Id': payload.event_id
				},
				body: rawBody
			});
			assert.equal(res.status, 401);

			const afterTour = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const afterDep = afterTour.json.departures.find((d) => d.id === targetDep.id);
			assert.equal(afterDep.remaining_seats, beforeDep.remaining_seats);
			assert.equal(afterDep.supplier_version, beforeDep.supplier_version);
		});

		await test('6. Adversarial: Duplicate event_id webhook delivery -> 200 { duplicate: true }, seats NOT deducted twice', async () => {
			const beforeTour = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const beforeDep = beforeTour.json.departures.find((d) => d.id === targetDep.id);

			// Advance supplier by 1 seat without webhook so we have a real valid newer state, then send same webhook event twice manually.
			const ext = await sup.request('/v1/test/external-booking', {
				method: 'POST',
				json: {
					supplier_departure_id: targetDep.supplier_departure_id,
					seats: 1,
					action: 'book',
					agency: 'GetYourGuide',
					skip_webhook: true
				}
			});
			assert.equal(ext.status, 200);
			const evt = ext.json.event;
			const rawBody = JSON.stringify(evt);
			const ts = String(Math.floor(Date.now() / 1000));
			const sig = signWebhook(ts, rawBody);

			const firstDelivery = await pub.request('/wp-json/tour-booking/v1/supplier/webhook', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-Supplier-Timestamp': ts,
					'X-Supplier-Signature': sig,
					'X-Supplier-Event-Id': evt.event_id
				},
				body: rawBody
			});
			assert.equal(firstDelivery.status, 200);
			assert.equal(firstDelivery.json.synced, true);

			const dupDelivery = await pub.request('/wp-json/tour-booking/v1/supplier/webhook', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-Supplier-Timestamp': ts,
					'X-Supplier-Signature': sig,
					'X-Supplier-Event-Id': evt.event_id
				},
				body: rawBody
			});
			assert.equal(dupDelivery.status, 200);
			assert.equal(dupDelivery.json.duplicate, true);

			const afterTour = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const afterDep = afterTour.json.departures.find((d) => d.id === targetDep.id);
			assert.equal(afterDep.remaining_seats, beforeDep.remaining_seats - 1);
			assert.equal(afterDep.supplier_version, evt.version);
		});

		await test('7. Adversarial: Out-of-order stale version webhook (version <= current) -> 200 { ignored_stale: true }, newer seat state preserved', async () => {
			const beforeTour = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const beforeDep = beforeTour.json.departures.find((d) => d.id === targetDep.id);

			const stalePayload = {
				event_id: `evt-stale-${Date.now()}`,
				event_type: 'departure.inventory_updated',
				supplier_departure_id: targetDep.supplier_departure_id,
				capacity: beforeDep.capacity,
				booked_seats: 0,
				status: 'active',
				version: beforeDep.supplier_version // <= current
			};
			const rawBody = JSON.stringify(stalePayload);
			const ts = String(Math.floor(Date.now() / 1000));
			const sig = signWebhook(ts, rawBody);

			const staleRes = await pub.request('/wp-json/tour-booking/v1/supplier/webhook', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-Supplier-Timestamp': ts,
					'X-Supplier-Signature': sig,
					'X-Supplier-Event-Id': stalePayload.event_id
				},
				body: rawBody
			});
			assert.equal(staleRes.status, 200);
			assert.equal(staleRes.json.ignored_stale, true);

			const afterTour = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const afterDep = afterTour.json.departures.find((d) => d.id === targetDep.id);
			assert.equal(afterDep.booked_seats, beforeDep.booked_seats);
			assert.equal(afterDep.supplier_version, beforeDep.supplier_version);
		});

		await test('8. Adversarial: Supplier 500 chaos -> WordPress retries with same Idempotency-Key -> confirms cleanly without double deduction', async () => {
			const supBefore = await sup.request(`/v1/departures/${targetDep.supplier_departure_id}`);
			const initSupBooked = supBefore.json.booked_seats;
			const initSupVersion = supBefore.json.version;

			const chaosRes = await sup.request('/v1/test/chaos', {
				method: 'POST',
				json: { fail_next_confirm_500: 1 }
			});
			assert.equal(chaosRes.status, 200);

			try {
				const bookRes = await pub.request('/wp-json/tour-booking/v1/bookings', {
					method: 'POST',
					json: {
						departure_id: targetDep.id,
						seats: 2,
						customer_name: 'Retry Chaos Tester',
						customer_email: 'retrychaos@example.com'
					}
				});
				assert.equal(bookRes.status, 201, `Expected 201 after 500 retry, got ${bookRes.status}: ${bookRes.text}`);
				assert.equal(bookRes.json.booking.status, 'confirmed');
				assert.equal(bookRes.json.booking.sync_status, 'confirmed');

				const supAfter = await sup.request(`/v1/departures/${targetDep.supplier_departure_id}`);
				assert.equal(supAfter.json.booked_seats, initSupBooked + 2, 'Seats must only be deducted once across retry');
				assert.equal(supAfter.json.version, initSupVersion + 1);
			} finally {
				await sup.request('/v1/test/chaos', { method: 'POST', json: { reset: true } });
			}
		});

		await test('9. Layer C Reconciliation Pull & Admin UI: skip_webhook drift healed via POST /admin/sync-now & admin page renders', async () => {
			// Unauthenticated requests to sync admin endpoints must be rejected.
			const unauthSync = await pub.request('/wp-json/tour-booking/v1/admin/sync-now', { method: 'POST' });
			assert.equal(unauthSync.status, 401);
			const unauthLogs = await pub.request('/wp-json/tour-booking/v1/admin/sync-logs');
			assert.equal(unauthLogs.status, 401);
			const unauthAdminPost = await pub.request('/wp-admin/admin-post.php', {
				method: 'POST',
				form: { action: 'tb_admin_sync_now' }
			});
			assert.equal(unauthAdminPost.status, 401);

			const beforeWp = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const depBefore = beforeWp.json.departures.find((d) => d.id === targetDep.id);

			// Create silent drift at supplier using skip_webhook: true.
			const driftRes = await sup.request('/v1/test/external-booking', {
				method: 'POST',
				json: {
					supplier_departure_id: targetDep.supplier_departure_id,
					seats: 2,
					action: 'book',
					agency: 'Expedia',
					skip_webhook: true
				}
			});
			assert.equal(driftRes.status, 200);
			const expectedVersion = driftRes.json.departure.version;
			const expectedRemaining = driftRes.json.departure.remaining_seats;

			// Confirm WP still has stale remaining_seats before reconciliation.
			const staleWp = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const staleDep = staleWp.json.departures.find((d) => d.id === targetDep.id);
			assert.equal(staleDep.remaining_seats, depBefore.remaining_seats);

			// Trigger Layer C Reconciliation Pull.
			const syncNowRes = await admin.request('/wp-json/tour-booking/v1/admin/sync-now', { method: 'POST' });
			assert.equal(syncNowRes.status, 200, `Expected 200 from /admin/sync-now, got ${syncNowRes.status}: ${syncNowRes.text}`);
			assert.equal(syncNowRes.json.ok, true);
			assert.ok(syncNowRes.json.reconciled >= 1);

			const healedWp = await pub.request(`/wp-json/tour-booking/v1/tours/${targetTour.id}`);
			const healedDep = healedWp.json.departures.find((d) => d.id === targetDep.id);
			assert.equal(healedDep.remaining_seats, expectedRemaining);
			assert.equal(healedDep.supplier_version, expectedVersion);

			// Verify Supplier Sync admin submenu renders cleanly.
			const syncPage = await admin.request('/wp-admin/admin.php?page=tour-bookings-sync');
			assert.equal(syncPage.status, 200);
			assert.ok(syncPage.text.includes('Supplier Inventory Sync'));
			assert.ok(syncPage.text.includes('Sync Now'));
			assert.ok(syncPage.text.includes('Connected (HTTP 200)'));
		});

		await test('10. Adversarial — Last-Seat Race (409 Conflict mid-checkout): Alice holds last seat -> competitor takes it -> COD checkout flags sync_conflict & refund_required', async () => {
			const raceSupId = `sup-race-test-${Date.now()}`;
			const raceDateUtc = new Date(Date.now() + 20 * 86400_000).toISOString().slice(0, 19).replace('T', ' ');

			const supUpsert = await sup.request('/v1/test/upsert-departure', {
				method: 'POST',
				json: {
					supplier_departure_id: raceSupId,
					capacity: 1,
					booked_seats: 0,
					version: 1,
					price_cents: 19900
				}
			});
			assert.equal(supUpsert.status, 200);

			const wpCreateDep = await admin.request('/wp-json/tour-booking/v1/admin/departures', {
				method: 'POST',
				json: {
					tour_id: targetTour.id,
					departure_date: raceDateUtc,
					price_cents: 19900,
					capacity: 1,
					status: 'active',
					supplier_departure_id: raceSupId,
					supplier_version: 1
				}
			});
			assert.equal(wpCreateDep.status, 201, `Failed creating shared race departure: ${wpCreateDep.text}`);
			const raceDep = wpCreateDep.json.departure;

			try {
				// Step A: Alice starts checkout hold for the 1 remaining seat.
				const holdRes = await alice.request('/wp-json/tour-booking/v1/checkout/hold', {
					method: 'POST',
					json: {
						departure_id: raceDep.id,
						seats: 1,
						customer_name: 'Alice Morgan',
						customer_email: 'alice@example.com'
					}
				});
				assert.equal(holdRes.status, 201, `Expected 201 on Alice checkout hold, got ${holdRes.status}: ${holdRes.text}`);
				const heldBooking = holdRes.json.booking;
				assert.equal(heldBooking.status, 'pending_payment');

				// Step B: Competing agency steals the last seat at supplier with skip_webhook: true.
				const stealRes = await sup.request('/v1/test/external-booking', {
					method: 'POST',
					json: {
						supplier_departure_id: raceSupId,
						seats: 1,
						action: 'book',
						agency: 'Klook',
						skip_webhook: true
					}
				});
				assert.equal(stealRes.status, 200);
				assert.equal(stealRes.json.departure.remaining_seats, 0);
				assert.equal(stealRes.json.departure.version, 2);

				// Step C: Alice completes Store API COD checkout -> supplier returns 409 Conflict!
				const { checkoutRes } = await storeApiCheckout(alice, 'cod');
				assert.equal(checkoutRes.status, 200, `Expected Store API order creation 200, got ${checkoutRes.status}: ${checkoutRes.text}`);
				const orderId = checkoutRes.json.order_id;
				assert.ok(orderId > 0);

				// Verify booking transitioned to sync_conflict (NOT confirmed) and sync_status is sync_conflict.
				const bkCheck = await admin.request(`/wp-json/tour-booking/v1/bookings/${heldBooking.booking_ref}`);
				assert.equal(bkCheck.status, 200);
				assert.equal(bkCheck.json.booking.status, 'sync_conflict');
				assert.equal(bkCheck.json.booking.sync_status, 'sync_conflict');
				assert.equal(bkCheck.json.booking.wc_order_id, orderId);

				// Verify WooCommerce HPOS order flags _tb_sync_conflict='yes', _tb_refund_required='yes', and order note.
				const wcOrderRes = await admin.request(`/wp-json/wc/v3/orders/${orderId}`);
				assert.equal(wcOrderRes.status, 200);
				const metaMap = Object.fromEntries((wcOrderRes.json.meta_data || []).map((m) => [m.key, m.value]));
				assert.equal(metaMap._tb_sync_conflict, 'yes', 'Order missing _tb_sync_conflict=yes');
				assert.equal(metaMap._tb_refund_required, 'yes', 'Order missing _tb_refund_required=yes');
				assert.equal(metaMap._tb_refund_status, 'manual_refund_required');

				const notesRes = await admin.request(`/wp-json/wc/v3/orders/${orderId}/notes`);
				assert.equal(notesRes.status, 200);
				assert.ok(
					(notesRes.json || []).some((n) => String(n.note || '').includes('sync_conflict')),
					'Order notes must record sync_conflict note'
				);

				// Verify local departure synced to 0 remaining seats (booked_seats=1, supplier_version=2).
				const depCheck = await admin.request('/wp-json/tour-booking/v1/admin/departures?per_page=200');
				const updatedRaceDep = depCheck.json.departures.find((d) => d.id === raceDep.id);
				assert.ok(updatedRaceDep);
				assert.equal(updatedRaceDep.remaining_seats, 0);
				assert.equal(updatedRaceDep.booked_seats, 1);
				assert.equal(updatedRaceDep.supplier_version, 2);

				// Verify conflict logged in /admin/sync-logs and visible on admin Supplier Sync page.
				const conflictLogs = await admin.request(`/wp-json/tour-booking/v1/admin/sync-logs?direction=conflict&supplier_departure_id=${encodeURIComponent(raceSupId)}`);
				assert.equal(conflictLogs.status, 200);
				assert.ok(conflictLogs.json.logs.length >= 1);
				assert.equal(conflictLogs.json.logs[0].status, 'conflict');
				assert.equal(conflictLogs.json.logs[0].http_status, 409);

				const syncAdminHtml = await admin.request('/wp-admin/admin.php?page=tour-bookings-sync');
				assert.equal(syncAdminHtml.status, 200);
				assert.ok(syncAdminHtml.text.includes(heldBooking.booking_ref), 'Conflict booking ref must appear on Supplier Sync admin page');
			} finally {
				await admin.request('/wp-json/tour-booking/v1/admin/departures', {
					method: 'POST',
					json: { id: raceDep.id, status: 'inactive' }
				});
			}
		});
	} finally {
		await harness.stop();
	}

	const failed = results.filter((r) => !r.ok);
	console.log(`\n[summary] ${results.length - failed.length}/${results.length} tests passed.`);
	if (failed.length > 0) {
		process.exitCode = 1;
	}
}

main().catch((err) => {
	console.error('[fatal]', err);
	process.exit(1);
});
