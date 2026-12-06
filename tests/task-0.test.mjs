import assert from 'node:assert/strict';
import { startHarness } from './lib/harness.mjs';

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

function decodeHtmlEntities(str) {
	return str
		.replace(/&amp;/g, '&')
		.replace(/&#038;/g, '&')
		.replace(/&lt;/g, '<')
		.replace(/&gt;/g, '>')
		.replace(/&quot;/g, '"');
}

async function main() {
	console.log('[test] Starting Task 0 end-to-end & adversarial test suite...');
	const harness = await startHarness();

	try {
		const pub = harness.publicClient;
		const admin = await harness.loginAsAdmin('admin', 'password');

		let tours = [];
		let openDeparture = null;
		let openTour = null;
		let lowCapDeparture = null;
		let soldOutDeparture = null;
		let createdBooking = null;

		await test('1. Health check reports db_ready, seeded, WooCommerce, 12+ tours, 30+ departures', async () => {
			const res = await pub.request('/wp-json/tour-booking/v1/health');
			assert.equal(res.status, 200);
			assert.ok(res.json);
			assert.equal(res.json.ok, true);
			assert.equal(res.json.db_ready, true);
			assert.equal(res.json.seeded, true);
			assert.equal(res.json.woocommerce, true);
			assert.ok(res.json.tour_count >= 12, `Expected >= 12 tours, got ${res.json.tour_count}`);
			assert.ok(res.json.departure_count >= 30, `Expected >= 30 departures, got ${res.json.departure_count}`);
		});

		await test('2. GET /tours and GET /tours/{id} return destinations and departures with remaining_seats', async () => {
			const res = await pub.request('/wp-json/tour-booking/v1/tours?per_page=50');
			assert.equal(res.status, 200);
			assert.ok(Array.isArray(res.json?.tours));
			assert.ok(res.json.tours.length >= 12);
			tours = res.json.tours;

			const destNames = new Set();
			for (const t of tours) {
				for (const d of t.destinations || []) {
					destNames.add(d.name);
				}
				assert.ok(Array.isArray(t.departures));
				for (const dep of t.departures) {
					assert.equal(dep.remaining_seats, dep.capacity - dep.booked_seats);
					if (dep.capacity === 3 && dep.booked_seats === 0 && !lowCapDeparture) {
						lowCapDeparture = dep;
					}
					if (dep.remaining_seats === 0 && !soldOutDeparture) {
						soldOutDeparture = dep;
					}
					if (dep.remaining_seats >= 6 && !openDeparture) {
						openDeparture = dep;
						openTour = t;
					}
				}
			}

			for (const expectedDest of ['Dhaka', 'Sylhet', 'Sundarbans', "Cox's Bazar", 'Bandarban', 'Darjeeling', 'Kathmandu']) {
				assert.ok(destNames.has(expectedDest), `Missing destination: ${expectedDest}`);
			}
			assert.ok(openDeparture, 'Expected at least one open departure with >= 6 remaining seats');
			assert.ok(lowCapDeparture, 'Expected seeded low-capacity departure (capacity=3, booked_seats=0)');
			assert.ok(soldOutDeparture, 'Expected seeded sold-out departure (remaining_seats=0)');

			// Single tour detail check.
			const singleRes = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			assert.equal(singleRes.status, 200);
			assert.equal(singleRes.json.id, openTour.id);
			assert.ok(Array.isArray(singleRes.json.departures));
		});

		await test('3. Frontend pages (/tours/, /browse-tours/, and single tour) render cleanly without PHP errors', async () => {
			const archiveRes = await pub.request('/tours/');
			assert.equal(archiveRes.status, 200);
			assert.ok(!archiveRes.text.includes('Fatal error'), 'Archive has PHP fatal error');

			const pageRes = await pub.request('/browse-tours/');
			assert.equal(pageRes.status, 200);
			assert.ok(pageRes.text.includes('tb-tour-grid'), 'Tours page missing shortcode grid');
			assert.ok(pageRes.text.includes(openTour.title), 'Tours page missing seeded tour title');

			const tourPath = new URL(openTour.permalink).pathname;
			const singleHtml = await pub.request(tourPath);
			assert.equal(singleHtml.status, 200);
			assert.ok(singleHtml.text.includes('tb-booking-form'), 'Single tour missing booking form');
			assert.ok(singleHtml.text.includes('tb_booking_nonce'), 'Single tour missing booking nonce');
		});

		await test('4. Happy path booking computes total_cents server-side and decrements remaining_seats', async () => {
			const initialRemaining = openDeparture.remaining_seats;
			const seatsToBook = 2;

			const res = await pub.request('/wp-json/tour-booking/v1/bookings', {
				method: 'POST',
				json: {
					departure_id: openDeparture.id,
					seats: seatsToBook,
					customer_name: 'Alice Walker',
					customer_email: 'alice.walker@example.com',
					customer_phone: '+1-555-0101',
					notes: 'Window seat preference'
				}
			});

			assert.equal(res.status, 201, `Expected 201, got ${res.status}: ${res.text}`);
			assert.ok(res.json?.booking);
			createdBooking = res.json.booking;
			assert.equal(createdBooking.status, 'confirmed');
			assert.equal(createdBooking.seats, seatsToBook);
			assert.equal(createdBooking.unit_price_cents, openDeparture.price_cents);
			assert.equal(createdBooking.total_cents, openDeparture.price_cents * seatsToBook);
			assert.ok(createdBooking.booking_ref.startsWith('TB-'));

			// Verify tour departure remaining_seats decremented by 2.
			const tourRes = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			assert.equal(tourRes.status, 200);
			const updatedDep = tourRes.json.departures.find((d) => d.id === openDeparture.id);
			assert.equal(updatedDep.remaining_seats, initialRemaining - seatsToBook);
		});

		await test('5. Booking lookup requires matching email query param or admin capability', async () => {
			const noEmail = await pub.request(`/wp-json/tour-booking/v1/bookings/${createdBooking.booking_ref}`);
			assert.ok([401, 403].includes(noEmail.status), `Expected 401/403 without email, got ${noEmail.status}`);

			const wrongEmail = await pub.request(`/wp-json/tour-booking/v1/bookings/${createdBooking.booking_ref}?email=other@example.com`);
			assert.equal(wrongEmail.status, 403);

			const validEmail = await pub.request(`/wp-json/tour-booking/v1/bookings/${createdBooking.booking_ref}?email=alice.walker@example.com`);
			assert.equal(validEmail.status, 200);
			assert.equal(validEmail.json.booking.booking_ref, createdBooking.booking_ref);

			const adminLookup = await admin.request(`/wp-json/tour-booking/v1/bookings/${createdBooking.booking_ref}`);
			assert.equal(adminLookup.status, 200);
			assert.equal(adminLookup.json.booking.id, createdBooking.id);
		});

		await test('6. Adversarial: 10 concurrent bookings on 3-seat departure allow exactly 3 successes and 7 conflicts (409)', async () => {
			assert.equal(lowCapDeparture.capacity, 3);
			assert.equal(lowCapDeparture.booked_seats, 0);

			const requests = Array.from({ length: 10 }, (_, idx) =>
				pub.request('/wp-json/tour-booking/v1/bookings', {
					method: 'POST',
					timeoutMs: 180_000,
					json: {
						departure_id: lowCapDeparture.id,
						seats: 1,
						customer_name: `Race Runner ${idx + 1}`,
						customer_email: `runner${idx + 1}@example.com`
					}
				})
			);

			const responses = await Promise.all(requests);
			const successes = responses.filter((r) => r.status === 201);
			const conflicts = responses.filter((r) => r.status === 409);
			const unexpected = responses.filter((r) => r.status !== 201 && r.status !== 409);

			assert.equal(unexpected.length, 0, `Unexpected statuses: ${unexpected.map((r) => `${r.status}:${r.text}`).join(', ')}`);
			assert.equal(successes.length, 3, `Expected exactly 3 bookings to succeed, got ${successes.length}`);
			assert.equal(conflicts.length, 7, `Expected 7 409 conflicts, got ${conflicts.length}`);

			const depTourRes = await pub.request(`/wp-json/tour-booking/v1/tours/${lowCapDeparture.tour_id}`);
			assert.equal(depTourRes.status, 200);
			const checkedDep = depTourRes.json.departures.find((d) => d.id === lowCapDeparture.id);
			assert.equal(checkedDep.booked_seats, 3);
			assert.equal(checkedDep.remaining_seats, 0);
			assert.ok(checkedDep.booked_seats <= checkedDep.capacity);
		});

		await test('7. Adversarial: invalid seat counts (0, -3, 999, 1.5, abc) are rejected with 400', async () => {
			for (const badSeats of [0, -3, 999, 1.5, 'abc']) {
				const res = await pub.request('/wp-json/tour-booking/v1/bookings', {
					method: 'POST',
					json: {
						departure_id: openDeparture.id,
						seats: badSeats,
						customer_name: 'Bad Seats Tester',
						customer_email: 'badseats@example.com'
					}
				});
				assert.equal(res.status, 400, `Expected 400 for seats=${JSON.stringify(badSeats)}, got ${res.status}`);
			}
		});

		await test('8. Adversarial: client price tampering (total_cents: 1, unit_price_cents: 1) is ignored', async () => {
			const res = await pub.request('/wp-json/tour-booking/v1/bookings', {
				method: 'POST',
				json: {
					departure_id: openDeparture.id,
					seats: 2,
					customer_name: 'Tamper Tester',
					customer_email: 'tamper@example.com',
					unit_price_cents: 1,
					total_cents: 1,
					price_cents: 1,
					status: 'cancelled'
				}
			});
			assert.equal(res.status, 201);
			assert.equal(res.json.booking.unit_price_cents, openDeparture.price_cents);
			assert.equal(res.json.booking.total_cents, openDeparture.price_cents * 2);
			assert.equal(res.json.booking.status, 'confirmed');
		});

		await test('9. Adversarial: XSS payload in customer_name is escaped safely in admin bookings HTML', async () => {
			const xssPayload = '<script>alert("xss")</script>';
			const res = await pub.request('/wp-json/tour-booking/v1/bookings', {
				method: 'POST',
				json: {
					departure_id: openDeparture.id,
					seats: 1,
					customer_name: xssPayload,
					customer_email: 'xss@example.com'
				}
			});
			assert.equal(res.status, 201);

			const adminPage = await admin.request('/wp-admin/admin.php?page=tour-bookings');
			assert.equal(adminPage.status, 200);
			assert.ok(adminPage.text.includes('&lt;script&gt;'), 'Admin HTML must escape <script> to &lt;script&gt;');
			assert.ok(!adminPage.text.includes('<script>alert'), 'Admin HTML must never contain raw <script>alert');
		});

		await test('10. Adversarial: CSV formula injection is neutralized on admin CSV export', async () => {
			const formulaName = '=SUM(1,1)';
			const res = await pub.request('/wp-json/tour-booking/v1/bookings', {
				method: 'POST',
				json: {
					departure_id: openDeparture.id,
					seats: 1,
					customer_name: formulaName,
					customer_email: 'csvtest@example.com'
				}
			});
			assert.equal(res.status, 201);

			const adminPage = await admin.request('/wp-admin/admin.php?page=tour-bookings');
			assert.equal(adminPage.status, 200);
			const match = adminPage.text.match(/href="([^"]*action=tb_export_bookings_csv[^"]*)"/);
			assert.ok(match, 'Export CSV link not found on admin bookings page');

			const exportPath = new URL(decodeHtmlEntities(match[1])).pathname + new URL(decodeHtmlEntities(match[1])).search;
			const csvRes = await admin.request(exportPath);
			assert.equal(csvRes.status, 200);
			assert.ok(csvRes.headers.get('content-type')?.includes('text/csv'));
			assert.ok(csvRes.text.includes("'=SUM(1,1)"), 'Formula payload must be single-quote prefixed in CSV');
		});

		await test('11. Adversarial: unauthenticated requests to admin REST & admin-post.php actions are rejected (401/403)', async () => {
			const r1 = await pub.request('/wp-json/tour-booking/v1/admin/bookings');
			assert.ok([401, 403].includes(r1.status), `Expected 401/403 for GET /admin/bookings, got ${r1.status}`);

			const r2 = await pub.request(`/wp-json/tour-booking/v1/admin/bookings/${createdBooking.id}/cancel`, {
				method: 'POST'
			});
			assert.ok([401, 403].includes(r2.status), `Expected 401/403 for POST cancel, got ${r2.status}`);

			const r3 = await pub.request('/wp-json/tour-booking/v1/admin/departures', {
				method: 'POST',
				json: { tour_id: openTour.id, departure_date: '2026-12-01 09:00:00', price_cents: 10000, capacity: 5 }
			});
			assert.ok([401, 403].includes(r3.status), `Expected 401/403 for POST /admin/departures, got ${r3.status}`);

			const r4 = await pub.request('/wp-admin/admin-post.php', {
				method: 'POST',
				form: { action: 'tb_admin_booking_action', booking_id: String(createdBooking.id), booking_action: 'cancel' }
			});
			assert.ok([401, 403].includes(r4.status), `Expected 401/403 for unauth admin-post booking action, got ${r4.status}`);

			const r5 = await pub.request('/wp-admin/admin-post.php?action=tb_export_bookings_csv');
			assert.ok([401, 403].includes(r5.status), `Expected 401/403 for unauth admin-post CSV export, got ${r5.status}`);
		});

		await test('12. Adversarial: booking a past departure or sold-out departure is rejected (400/409)', async () => {
			const depsRes = await admin.request('/wp-json/tour-booking/v1/admin/departures?per_page=200');
			assert.equal(depsRes.status, 200);
			const pastDep = depsRes.json.departures.find((d) => d.is_past === true);
			assert.ok(pastDep, 'Expected at least one seeded past departure');

			const pastAttempt = await pub.request('/wp-json/tour-booking/v1/bookings', {
				method: 'POST',
				json: {
					departure_id: pastDep.id,
					seats: 1,
					customer_name: 'Time Traveler',
					customer_email: 'past@example.com'
				}
			});
			assert.equal(pastAttempt.status, 400, `Expected 400 for past departure, got ${pastAttempt.status}`);

			const soldOutAttempt = await pub.request('/wp-json/tour-booking/v1/bookings', {
				method: 'POST',
				json: {
					departure_id: soldOutDeparture.id,
					seats: 1,
					customer_name: 'Late Guest',
					customer_email: 'soldout@example.com'
				}
			});
			assert.equal(soldOutAttempt.status, 409, `Expected 409 for sold-out departure, got ${soldOutAttempt.status}`);
		});

		await test('13. Admin cancels booking and releases seats idempotently', async () => {
			const beforeTour = await pub.request(`/wp-json/tour-booking/v1/tours/${openTour.id}`);
			const beforeDep = beforeTour.json.departures.find((d) => d.id === openDeparture.id);
			const remainingBeforeCancel = beforeDep.remaining_seats;

			const cancelRes = await admin.request(`/wp-json/tour-booking/v1/admin/bookings/${createdBooking.id}/cancel`, {
				method: 'POST'
			});
			assert.equal(cancelRes.status, 200);
			assert.equal(cancelRes.json.booking.status, 'cancelled');
			assert.equal(cancelRes.json.departure.remaining_seats, remainingBeforeCancel + createdBooking.seats);

			// Second cancel must be idempotent (no double seat release).
			const cancelAgain = await admin.request(`/wp-json/tour-booking/v1/admin/bookings/${createdBooking.id}/cancel`, {
				method: 'POST'
			});
			assert.equal(cancelAgain.status, 200);
			assert.equal(cancelAgain.json.booking.status, 'cancelled');
			assert.equal(cancelAgain.json.departure.remaining_seats, remainingBeforeCancel + createdBooking.seats);
		});

		await test('14. Fallback admin-post.php public booking submission creates booking and shows flash notice', async () => {
			const tourPath = new URL(openTour.permalink).pathname;
			const pageRes = await pub.request(tourPath);
			assert.equal(pageRes.status, 200);

			const nonceMatch = pageRes.text.match(/name="tb_booking_nonce"\s+value="([^"]+)"/);
			assert.ok(nonceMatch, 'Could not find tb_booking_nonce in single tour HTML');

			const postRes = await pub.request('/wp-admin/admin-post.php', {
				method: 'POST',
				form: {
					action: 'tb_public_create_booking',
					tour_id: String(openTour.id),
					departure_id: String(openDeparture.id),
					tb_booking_nonce: nonceMatch[1],
					seats: '1',
					customer_name: 'Fallback Form Guest',
					customer_email: 'fallback@example.com',
					customer_phone: '555-0199',
					notes: 'Non-JS fallback test'
				},
				redirect: 'manual'
			});
			assert.equal(postRes.status, 302, `Expected 302 redirect from admin-post.php, got ${postRes.status}`);
			const loc = postRes.headers.get('location');
			assert.ok(loc && loc.includes('tb_notice='), `Expected tb_notice redirect URL, got ${loc}`);

			const noticeUrl = new URL(loc);
			const followRes = await pub.request(noticeUrl.pathname + noticeUrl.search);
			assert.equal(followRes.status, 200);
			assert.ok(followRes.text.includes('Booking confirmed!'), 'Flash confirmation message missing after redirect');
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
