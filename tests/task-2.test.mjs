import assert from 'node:assert/strict';
import { CookieJar, createHttpClient, startHarness } from './lib/harness.mjs';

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

function assertNoErrors(res, label) {
	const body = String(res.text || '');
	assert.ok(!body.includes('Fatal error'), `${label}: leaked PHP fatal error`);
	assert.ok(!body.includes('WordPress database error'), `${label}: leaked WP DB error`);
	assert.ok(!body.includes('SQLite3'), `${label}: leaked SQLite error`);
	assert.ok(!body.includes('Uncaught Error'), `${label}: leaked uncaught error`);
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
	assert.ok(storeNonce, 'Store API Nonce header missing from GET /wc/store/v1/cart');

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

async function main() {
	console.log('[test] Starting Task 2 WooCommerce & My Account end-to-end + adversarial test suite...');
	const harness = await startHarness();

	try {
		const pub = harness.publicClient;
		const admin = await harness.loginAsAdmin('admin', 'password');
		const alice = await loginAsCustomer(harness.baseUrl, 'alice', 'password123');
		const bob = await loginAsCustomer(harness.baseUrl, 'bob', 'password123');

		let tours = [];
		let openTour = null;
		let openDep = null;
		let aliceNewBookingId = 0;
		let aliceNewOrderId = 0;
		let aliceSeededUpcomingId = 0;
		let aliceSeededUpcomingRef = 'TB-SEED-ALICE-0001';
		let aliceSeededPastId = 0;
		let bobSeededId = 0;

		await test('1. HPOS compatibility declared/enabled and DB schema bumped to 1.1.0', async () => {
			const healthRes = await pub.request('/wp-json/tour-booking/v1/health');
			assert.equal(healthRes.status, 200);
			assert.equal(healthRes.json.ok, true);
			assert.equal(healthRes.json.woocommerce, true);
			assert.equal(healthRes.json.db_ready, true);
			assert.ok(['1.1.0', '1.2.0'].includes(healthRes.json.db_version), `Expected db_version >= 1.1.0, got ${healthRes.json.db_version}`);
			assert.equal(healthRes.json.hpos_compatible, true, 'Plugin must declare HPOS compatibility');
			assert.equal(healthRes.json.hpos_enabled, true, 'HPOS custom_order_tables must be enabled');

			const featuresPage = await admin.request('/wp-admin/admin.php?page=wc-settings&tab=advanced&section=features');
			assert.equal(featuresPage.status, 200);
			assertNoErrors(featuresPage, 'WC features page');
			assert.ok(
				!featuresPage.text.includes('incompatible with the currently enabled WooCommerce features'),
				'WC features page should not flag Tour Booking as incompatible'
			);
		});

		await test('2. Single tour renders WooCommerce button alongside direct booking, and /my-account/tour-bookings/ isolates Alice vs Bob', async () => {
			const toursRes = await pub.request('/wp-json/tour-booking/v1/tours?per_page=50');
			assert.equal(toursRes.status, 200);
			tours = toursRes.json.tours || [];
			assert.ok(tours.length >= 12);

			for (const t of tours) {
				for (const d of t.departures || []) {
					if (d.remaining_seats >= 6 && !openDep) {
						openDep = d;
						openTour = t;
					}
				}
			}
			assert.ok(openTour && openDep, 'Expected an open departure with >= 6 remaining seats');

			const tourPath = new URL(openTour.permalink).pathname;
			const singlePage = await alice.request(tourPath);
			assert.equal(singlePage.status, 200);
			assertNoErrors(singlePage, 'Single tour page');
			assert.ok(singlePage.text.includes('Complete Booking'), 'Missing direct booking button');
			assert.ok(singlePage.text.includes('Reserve &amp; Pay via WooCommerce') || singlePage.text.includes('Reserve & Pay via WooCommerce'), 'Missing WooCommerce checkout button');
			assert.ok(singlePage.text.includes('/checkout/hold'), 'Missing localized checkoutHoldUrl');

			const myAccHtml = await alice.request('/my-account/tour-bookings/');
			assert.equal(myAccHtml.status, 200, `Expected 200 on /my-account/tour-bookings/, got ${myAccHtml.status}`);
			assertNoErrors(myAccHtml, 'My Account Tour Bookings');
			assert.ok(myAccHtml.text.includes('My Tour Bookings'), 'Missing My Tour Bookings heading');
			assert.ok(myAccHtml.text.includes('TB-SEED-ALICE-0001'), 'Missing Alice upcoming seeded booking');
			assert.ok(myAccHtml.text.includes('TB-SEED-ALICE-PAST'), 'Missing Alice past seeded booking');
			assert.ok(!myAccHtml.text.includes('TB-SEED-BOB-0001'), 'Alice My Account page must NOT leak Bob booking');

			const aliceMyRes = await alice.request('/wp-json/tour-booking/v1/my-bookings');
			assert.equal(aliceMyRes.status, 200);
			const allAlice = aliceMyRes.json.bookings || [];
			const upcomingSeeded = allAlice.find((b) => b.booking_ref === 'TB-SEED-ALICE-0001');
			const pastSeeded = allAlice.find((b) => b.booking_ref === 'TB-SEED-ALICE-PAST');
			assert.ok(upcomingSeeded, 'Alice REST /my-bookings missing TB-SEED-ALICE-0001');
			assert.ok(pastSeeded, 'Alice REST /my-bookings missing TB-SEED-ALICE-PAST');
			assert.ok(upcomingSeeded.wc_order_id > 0, 'Alice upcoming seeded booking must have wc_order_id');
			assert.equal(upcomingSeeded.can_cancel, true);
			assert.equal(pastSeeded.can_cancel, false);
			aliceSeededUpcomingId = upcomingSeeded.id;
			aliceSeededPastId = pastSeeded.id;

			const bobMyRes = await bob.request('/wp-json/tour-booking/v1/my-bookings');
			assert.equal(bobMyRes.status, 200);
			const bobSeeded = (bobMyRes.json.bookings || []).find((b) => b.booking_ref === 'TB-SEED-BOB-0001');
			assert.ok(bobSeeded, 'Bob REST /my-bookings missing TB-SEED-BOB-0001');
			assert.ok(!(bobMyRes.json.bookings || []).some((b) => b.booking_ref.includes('ALICE')), 'Bob /my-bookings must never include Alice bookings');
			bobSeededId = bobSeeded.id;
		});

		await test('3. Happy path: WooCommerce hold -> cart pricing/meta -> Store API COD checkout confirms booking & attaches HPOS order', async () => {
			const beforeTour = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			const beforeDep = beforeTour.json.departures.find((d) => d.id === openDep.id);
			const initialRemaining = beforeDep.remaining_seats;

			// Non-admin attempt to shorten hold_seconds or tamper price must be ignored cleanly.
			const holdRes = await alice.request('/wp-json/tour-booking/v1/checkout/hold', {
				method: 'POST',
				json: {
					departure_id: openDep.id,
					seats: 2,
					customer_name: 'Alice Morgan',
					customer_email: 'alice@example.com',
					customer_phone: '555-0201',
					price_cents: 1,
					total_cents: 1,
					status: 'confirmed',
					hold_seconds: 1
				}
			});
			assert.equal(holdRes.status, 201, `Expected 201 from /checkout/hold, got ${holdRes.status}: ${holdRes.text}`);
			const heldBooking = holdRes.json.booking;
			assert.equal(heldBooking.status, 'pending_payment');
			assert.equal(heldBooking.total_cents, openDep.price_cents * 2);
			assert.ok(heldBooking.hold_expires_at, 'Hold must have hold_expires_at');
			// Verify non-admin hold_seconds=1 was clamped to 15 minutes (~900s).
			const expMs = Date.parse(heldBooking.hold_expires_at.replace(' ', 'T') + 'Z');
			assert.ok(expMs - Date.now() > 600_000, 'Non-admin hold TTL must remain ~15 minutes');
			aliceNewBookingId = heldBooking.id;

			// Verify seats are held immediately.
			const duringHoldTour = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			const duringHoldDep = duringHoldTour.json.departures.find((d) => d.id === openDep.id);
			assert.equal(duringHoldDep.remaining_seats, initialRemaining - 2);

			// Checkout page loads cleanly for Alice.
			const checkoutPage = await alice.request('/checkout/');
			assert.equal(checkoutPage.status, 200);
			assertNoErrors(checkoutPage, 'WooCommerce /checkout/');

			// Inspect Store API cart + place order via COD.
			const { cart, checkoutRes } = await storeApiCheckout(alice, 'cod');
			assert.equal(cart.items.length, 1);
			assert.equal(cart.items[0].quantity, 1);
			assert.equal(Number(cart.totals.total_price), openDep.price_cents * 2);

			assert.equal(checkoutRes.status, 200, `Expected 200 from Store API checkout, got ${checkoutRes.status}: ${checkoutRes.text}`);
			aliceNewOrderId = checkoutRes.json.order_id;
			assert.ok(aliceNewOrderId > 0, 'Expected valid WooCommerce order_id');

			// Booking must now be confirmed with wc_order_id attached and hold_expires_at cleared.
			const myAfter = await alice.request('/wp-json/tour-booking/v1/my-bookings');
			assert.equal(myAfter.status, 200);
			const confirmedBk = myAfter.json.bookings.find((b) => b.id === aliceNewBookingId);
			assert.ok(confirmedBk, 'Confirmed booking missing from Alice /my-bookings');
			assert.equal(confirmedBk.status, 'confirmed');
			assert.equal(confirmedBk.wc_order_id, aliceNewOrderId);
			assert.equal(confirmedBk.hold_expires_at, null);

			// Confirm seats were NOT double-counted on confirmation.
			const afterConfirmTour = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			const afterConfirmDep = afterConfirmTour.json.departures.find((d) => d.id === openDep.id);
			assert.equal(afterConfirmDep.remaining_seats, initialRemaining - 2);
		});

		await test('4. Adversarial: IDOR (Bob cannot view or cancel Alice booking via REST or admin-post.php; unauth gets 401)', async () => {
			// Unauthenticated rejections.
			const unauthList = await pub.request('/wp-json/tour-booking/v1/my-bookings');
			assert.equal(unauthList.status, 401);
			const unauthCancel = await pub.request(`/wp-json/tour-booking/v1/my-bookings/${aliceNewBookingId}/cancel`, { method: 'POST' });
			assert.equal(unauthCancel.status, 401);
			const unauthExpire = await pub.request('/wp-json/tour-booking/v1/admin/expire-holds', { method: 'POST' });
			assert.equal(unauthExpire.status, 401);
			const unauthAdminPost = await pub.request('/wp-admin/admin-post.php', {
				method: 'POST',
				form: { action: 'tb_customer_cancel_booking', booking_id: String(aliceNewBookingId) }
			});
			assert.equal(unauthAdminPost.status, 401);

			// Bob attempts to view Alice's booking by ref (no email and wrong email).
			const bobLookupNoEmail = await bob.request(`/wp-json/tour-booking/v1/bookings/${aliceSeededUpcomingRef}`);
			assert.equal(bobLookupNoEmail.status, 403);
			const bobLookupBobEmail = await bob.request(`/wp-json/tour-booking/v1/bookings/${aliceSeededUpcomingRef}?email=bob@example.com`);
			assert.equal(bobLookupBobEmail.status, 403);

			// Bob attempts to cancel Alice's booking via REST.
			const bobRestCancel = await bob.request(`/wp-json/tour-booking/v1/my-bookings/${aliceNewBookingId}/cancel`, {
				method: 'POST'
			});
			assert.equal(bobRestCancel.status, 403, `Expected 403 for Bob IDOR REST cancel, got ${bobRestCancel.status}`);

			// Bob fetches his own My Account page to grab his valid tb_cancel_nonce, then tampers booking_id to Alice's ID!
			const bobMyAcc = await bob.request('/my-account/tour-bookings/');
			assert.equal(bobMyAcc.status, 200);
			const bobNonceMatch = bobMyAcc.text.match(/name="tb_cancel_nonce"\s+value="([^"]+)"/);
			assert.ok(bobNonceMatch, 'Expected Bob to have a valid tb_cancel_nonce for his own booking');

			const bobPostIdor = await bob.request('/wp-admin/admin-post.php', {
				method: 'POST',
				form: {
					action: 'tb_customer_cancel_booking',
					booking_id: String(aliceNewBookingId),
					tb_cancel_nonce: bobNonceMatch[1]
				},
				redirect: 'manual'
			});
			assert.equal(bobPostIdor.status, 403, `Expected 403 for Bob IDOR admin-post cancel, got ${bobPostIdor.status}`);

			// Verify Alice's booking is still confirmed.
			const verifyAlice = await alice.request('/wp-json/tour-booking/v1/my-bookings');
			const stillConfirmed = verifyAlice.json.bookings.find((b) => b.id === aliceNewBookingId);
			assert.equal(stillConfirmed.status, 'confirmed');
		});

		await test('5. Adversarial: Price & cart quantity tampering are blocked server-side and WC order matches authoritative total', async () => {
			const beforeTour = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			const beforeDep = beforeTour.json.departures.find((d) => d.id === openDep.id);

			const holdRes = await alice.request('/wp-json/tour-booking/v1/checkout/hold', {
				method: 'POST',
				json: {
					departure_id: openDep.id,
					seats: 3,
					customer_name: 'Alice Morgan',
					customer_email: 'alice@example.com',
					unit_price_cents: 1,
					price_cents: 1,
					total_cents: 1
				}
			});
			assert.equal(holdRes.status, 201);
			const expectedTotalCents = beforeDep.price_cents * 3;
			assert.equal(holdRes.json.booking.total_cents, expectedTotalCents);

			// Attempt to tamper cart quantity from 1 -> 5 via Store API.
			const cartRes = await alice.request('/wp-json/wc/store/v1/cart', { method: 'GET', includeNonce: false });
			const storeNonce = cartRes.headers.get('nonce') || '';
			const itemKey = cartRes.json.items[0].key;

			const updateQtyRes = await alice.request('/wp-json/wc/store/v1/cart/update-item', {
				method: 'POST',
				includeNonce: false,
				headers: { Nonce: storeNonce },
				json: { key: itemKey, quantity: 5 }
			});
			assert.ok(updateQtyRes.status >= 400 && updateQtyRes.status < 500, `Expected 4xx when tampering cart qty, got ${updateQtyRes.status}`);

			// Complete checkout and verify WC order total matches authoritative price * 3.
			const { checkoutRes } = await storeApiCheckout(alice, 'cod');
			assert.equal(checkoutRes.status, 200);
			const wcOrderRes = await admin.request(`/wp-json/wc/v3/orders/${checkoutRes.json.order_id}`);
			assert.equal(wcOrderRes.status, 200);
			const wcTotalCents = Math.round( parseFloat( wcOrderRes.json.total ) * 100 );
			assert.equal(wcTotalCents, expectedTotalCents, 'WC order total must match authoritative server total');

			// Clean up by cancelling this test booking via Alice REST cancel.
			const cancelCleanup = await alice.request(`/wp-json/tour-booking/v1/my-bookings/${holdRes.json.booking.id}/cancel`, {
				method: 'POST'
			});
			assert.equal(cancelCleanup.status, 200);
			assert.equal(cancelCleanup.json.booking.status, 'cancelled');
		});

		await test('6. Adversarial: Duplicate WC paid/cancel order status transitions are idempotent (never double-count seats)', async () => {
			const tourSnapshot1 = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			const remainingDuringConfirmed = tourSnapshot1.json.departures.find((d) => d.id === openDep.id).remaining_seats;

			// Trigger order transitions processing -> completed -> processing -> completed on aliceNewOrderId.
			for (const status of ['completed', 'processing', 'completed']) {
				const upd = await admin.request(`/wp-json/wc/v3/orders/${aliceNewOrderId}`, {
					method: 'PUT',
					json: { status }
				});
				assert.equal(upd.status, 200, `Failed to update order ${aliceNewOrderId} to ${status}: ${upd.text}`);
			}

			const tourSnapshot2 = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			const remainingAfterDuplicatePaid = tourSnapshot2.json.departures.find((d) => d.id === openDep.id).remaining_seats;
			assert.equal(remainingAfterDuplicatePaid, remainingDuringConfirmed, 'Duplicate paid hooks must not double-count seats');

			// Customer cancels aliceNewBookingId via REST -> releases 2 seats and records manual refund note on COD order.
			const cancelRes = await alice.request(`/wp-json/tour-booking/v1/my-bookings/${aliceNewBookingId}/cancel`, {
				method: 'POST'
			});
			assert.equal(cancelRes.status, 200);
			assert.equal(cancelRes.json.booking.status, 'cancelled');
			assert.equal(cancelRes.json.departure.remaining_seats, remainingDuringConfirmed + 2);
			assert.equal(cancelRes.json.wc_order.refund_status, 'manual_refund_required');

			// Also cancel the WC order directly to ensure order cancel hook does NOT double-release seats!
			const wcCancel = await admin.request(`/wp-json/wc/v3/orders/${aliceNewOrderId}`, {
				method: 'PUT',
				json: { status: 'cancelled' }
			});
			assert.equal(wcCancel.status, 200);

			const tourSnapshot3 = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			const remainingAfterWcCancel = tourSnapshot3.json.departures.find((d) => d.id === openDep.id).remaining_seats;
			assert.equal(remainingAfterWcCancel, remainingDuringConfirmed + 2, 'Order cancel hook must not double-release seats');

			// Also test Alice cancels seeded upcoming booking TB-SEED-ALICE-0001 via My Account HTML form (admin-post.php)!
			const aliceMyAcc = await alice.request('/my-account/tour-bookings/');
			assert.equal(aliceMyAcc.status, 200);
			const rowRegex = new RegExp(`data-booking-id="${aliceSeededUpcomingId}"[\\s\\S]*?name="tb_cancel_nonce"\\s+value="([^"]+)"`);
			const match = aliceMyAcc.text.match(rowRegex);
			assert.ok(match, 'Could not find cancel nonce for seeded upcoming Alice booking in My Account HTML');

			const postCancel = await alice.request('/wp-admin/admin-post.php', {
				method: 'POST',
				form: {
					action: 'tb_customer_cancel_booking',
					booking_id: String(aliceSeededUpcomingId),
					tb_cancel_nonce: match[1]
				},
				redirect: 'manual'
			});
			assert.equal(postCancel.status, 302, `Expected 302 redirect on customer cancel form, got ${postCancel.status}`);
			const redir = new URL(postCancel.headers.get('location'));
			const follow = await alice.request(redir.pathname + redir.search);
			assert.equal(follow.status, 200);
			assert.ok(follow.text.includes('cancelled'), 'Expected cancellation confirmation notice');
		});

		await test('7. Adversarial: Expired hold releases seats, blocks checkout placement, and marks refund_required if paid when full', async () => {
			const beforeTour = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			const beforeDep = beforeTour.json.departures.find((d) => d.id === openDep.id);
			const initialRemaining = beforeDep.remaining_seats;

			// Non-admin cannot call /admin/expire-holds.
			const bobExpire = await bob.request('/wp-json/tour-booking/v1/admin/expire-holds', { method: 'POST' });
			assert.equal(bobExpire.status, 403);

			// Admin starts a 1-second hold for testing expiry deterministically.
			const shortHold = await admin.request('/wp-json/tour-booking/v1/checkout/hold', {
				method: 'POST',
				json: {
					departure_id: openDep.id,
					seats: 2,
					customer_name: 'Short Hold Guest',
					customer_email: 'shorthold@example.com',
					hold_seconds: 1
				}
			});
			assert.equal(shortHold.status, 201);
			const holdId = shortHold.json.booking.id;

			const duringHold = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			assert.equal(duringHold.json.departures.find((d) => d.id === openDep.id).remaining_seats, initialRemaining - 2);

			// Wait 2.5s so hold_expires_at <= UTC_NOW.
			await new Promise((r) => setTimeout(r, 2500));

			const expireRes = await admin.request('/wp-json/tour-booking/v1/admin/expire-holds', { method: 'POST' });
			assert.equal(expireRes.status, 200);
			assert.equal(typeof expireRes.json.expired_count, 'number');
			assert.ok(Array.isArray(expireRes.json.expired_ids));

			const afterExpireTour = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			assert.equal(afterExpireTour.json.departures.find((d) => d.id === openDep.id).remaining_seats, initialRemaining);

			// Attempting to place checkout order for that expired hold in cart must be rejected!
			const { checkoutRes: expiredCheckoutRes } = await storeApiCheckout(admin, 'cod');
			assert.ok(
				expiredCheckoutRes.status >= 400 && expiredCheckoutRes.status < 500,
				`Expected 4xx blocking checkout for expired hold, got ${expiredCheckoutRes.status}: ${expiredCheckoutRes.text}`
			);

			// Verify booking is expired (whether expired by /admin/expire-holds or background Action Scheduler).
			const expiredLookup = await admin.request(`/wp-json/tour-booking/v1/bookings/${shortHold.json.booking.booking_ref}`);
			assert.equal(expiredLookup.status, 200);
			assert.equal(expiredLookup.json.booking.status, 'expired');
			assert.ok(expireRes.json.expired_ids.includes(holdId) || expiredLookup.json.booking.status === 'expired');

			// Also verify BACS order placed BEFORE expiry, where hold expires & remaining seats get booked out, marks refund_required when paid!
			const tempDepRes = await admin.request('/wp-json/tour-booking/v1/admin/departures', {
				method: 'POST',
				json: {
					tour_id: openTour.id,
					departure_date: new Date(Date.now() + 10 * 86400_000).toISOString().slice(0, 19).replace('T', ' '),
					price_cents: 32000,
					capacity: 2,
					status: 'active'
				}
			});
			assert.equal(tempDepRes.status, 201);
			const cap2Dep = tempDepRes.json.departure;

			try {
				const bacsHold = await admin.request('/wp-json/tour-booking/v1/checkout/hold', {
					method: 'POST',
					json: {
						departure_id: cap2Dep.id,
						seats: 2,
						customer_name: 'Late BACS Payer',
						customer_email: 'latebacs@example.com',
						hold_seconds: 60
					}
				});
				assert.equal(bacsHold.status, 201);

				// Place BACS order while hold is still valid (puts order in `on-hold`, booking in `pending_payment`).
				const { checkoutRes: bacsOrderRes } = await storeApiCheckout(admin, 'bacs');
				assert.equal(bacsOrderRes.status, 200, `Expected 200 for BACS order placement, got ${bacsOrderRes.status}: ${bacsOrderRes.text}`);
				const bacsOrderId = bacsOrderRes.json.order_id;

				// Move hold expiry into the past as admin, then run expire-holds to release the 2 seats.
				const setExpRes = await admin.request(`/wp-json/tour-booking/v1/admin/bookings/${bacsHold.json.booking.id}/hold-expiry`, {
					method: 'POST',
					json: { offset_seconds: -5 }
				});
				assert.equal(setExpRes.status, 200);

				const exp2 = await admin.request('/wp-json/tour-booking/v1/admin/expire-holds', { method: 'POST' });
				assert.equal(exp2.status, 200);
				const bacsAfterExpire = await admin.request(`/wp-json/tour-booking/v1/bookings/${bacsHold.json.booking.booking_ref}`);
				assert.equal(bacsAfterExpire.status, 200);
				assert.equal(bacsAfterExpire.json.booking.status, 'expired', 'BACS hold must be expired before seat re-claim');

				// Another customer books all 2 seats while hold is expired.
				const stealRes = await pub.request('/wp-json/tour-booking/v1/bookings', {
					method: 'POST',
					json: {
						departure_id: cap2Dep.id,
						seats: 2,
						customer_name: 'Prompt Customer',
						customer_email: 'prompt@example.com'
					}
				});
				assert.equal(stealRes.status, 201);

				// Now BACS payment arrives late -> order transitions to processing -> re-hold fails cleanly and marks refund_required!
				const latePayRes = await admin.request(`/wp-json/wc/v3/orders/${bacsOrderId}`, {
					method: 'PUT',
					json: { status: 'processing' }
				});
				assert.equal(latePayRes.status, 200);
				const checkOrderRes = await admin.request(`/wp-json/wc/v3/orders/${bacsOrderId}`);
				assert.equal(checkOrderRes.status, 200);
				const refundMeta = (checkOrderRes.json.meta_data || []).find((m) => m.key === '_tb_refund_required');
				assert.equal(refundMeta?.value, 'yes', 'Order must be flagged _tb_refund_required=yes when late payment loses seats');

				const notesRes = await admin.request(`/wp-json/wc/v3/orders/${bacsOrderId}/notes`);
				assert.equal(notesRes.status, 200);
				assert.ok((notesRes.json || []).some((n) => String(n.note || '').includes('refund_required')), 'Order notes must record refund_required note');

				const lateBkCheck = await admin.request(`/wp-json/tour-booking/v1/bookings/${bacsHold.json.booking.booking_ref}`);
				assert.equal(lateBkCheck.json.booking.status, 'expired', 'Booking must remain expired when re-hold has no seats');
			} finally {
				await admin.request('/wp-json/tour-booking/v1/admin/departures', {
					method: 'POST',
					json: { id: cap2Dep.id, status: 'inactive' }
				});
			}
		});

		await test('8. Adversarial: Cancellation policy window blocks cancelling past bookings and <24h departures', async () => {
			// Past seeded booking cannot be cancelled.
			const pastCancel = await alice.request(`/wp-json/tour-booking/v1/my-bookings/${aliceSeededPastId}/cancel`, {
				method: 'POST'
			});
			assert.equal(pastCancel.status, 400, `Expected 400 cancelling past booking, got ${pastCancel.status}`);

			// Create a departure 6 hours from now (inside 24h cancellation window).
			const soonDateUtc = new Date(Date.now() + 6 * 3600_000).toISOString().slice(0, 19).replace('T', ' ');
			const soonDepRes = await admin.request('/wp-json/tour-booking/v1/admin/departures', {
				method: 'POST',
				json: {
					tour_id: openTour.id,
					departure_date: soonDateUtc,
					price_cents: 32000,
					capacity: 5,
					status: 'active'
				}
			});
			assert.equal(soonDepRes.status, 201);
			const soonDep = soonDepRes.json.departure;

			try {
				// Alice books & pays for 1 seat on the <24h departure.
				const soonHold = await alice.request('/wp-json/tour-booking/v1/checkout/hold', {
					method: 'POST',
					json: {
						departure_id: soonDep.id,
						seats: 1,
						customer_name: 'Alice Morgan',
						customer_email: 'alice@example.com'
					}
				});
				assert.equal(soonHold.status, 201);
				const { checkoutRes: soonCheckout } = await storeApiCheckout(alice, 'cod');
				assert.equal(soonCheckout.status, 200);

				// Attempt to cancel within 24h window -> strictly rejected (400)!
				const soonCancel = await alice.request(`/wp-json/tour-booking/v1/my-bookings/${soonHold.json.booking.id}/cancel`, {
					method: 'POST'
				});
				assert.equal(soonCancel.status, 400, `Expected 400 cancelling <24h departure, got ${soonCancel.status}`);

				const checkSoon = await alice.request('/wp-json/tour-booking/v1/my-bookings');
				const stillConfirmed = checkSoon.json.bookings.find((b) => b.id === soonHold.json.booking.id);
				assert.equal(stillConfirmed.status, 'confirmed');
				assert.equal(stillConfirmed.can_cancel, false);
			} finally {
				await admin.request('/wp-json/tour-booking/v1/admin/departures', {
					method: 'POST',
					json: { id: soonDep.id, status: 'inactive' }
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
