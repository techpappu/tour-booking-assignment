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

function assertNoSqlErrors(res, label) {
	const body = String(res.text || '');
	assert.ok(!body.includes('WordPress database error'), `${label}: leaked WP DB error`);
	assert.ok(!body.includes('SQL syntax'), `${label}: leaked SQL syntax error`);
	assert.ok(!body.includes('SQLite3'), `${label}: leaked SQLite error`);
	assert.ok(!body.includes('Fatal error'), `${label}: leaked PHP fatal error`);
}

async function main() {
	console.log('[test] Starting Task 1 end-to-end & adversarial test suite...');
	const harness = await startHarness();

	try {
		const pub = harness.publicClient;
		const admin = await harness.loginAsAdmin('admin', 'password');

		await test('1. Destination filter works by slug (sylhet, dhaka) and numeric term_id', async () => {
			const sylhetRes = await pub.request('/wp-json/tour-booking/v1/tours/search?destination=sylhet');
			assert.equal(sylhetRes.status, 200);
			assert.equal(sylhetRes.json.total, 2, `Expected 2 Sylhet tours, got ${sylhetRes.json.total}`);
			assert.equal(sylhetRes.json.tours.length, 2);
			for (const tour of sylhetRes.json.tours) {
				const slugs = (tour.destinations || []).map((d) => d.slug);
				assert.ok(slugs.includes('sylhet'), `Tour ${tour.title} missing sylhet destination`);
			}

			const sylhetTermId = sylhetRes.json.tours[0].destinations.find((d) => d.slug === 'sylhet')?.id;
			assert.ok(sylhetTermId > 0, 'Expected valid sylhet term ID');

			const sylhetByIdRes = await pub.request(`/wp-json/tour-booking/v1/tours/search?destination=${sylhetTermId}`);
			assert.equal(sylhetByIdRes.status, 200);
			assert.equal(sylhetByIdRes.json.total, 2);

			const dhakaRes = await pub.request('/wp-json/tour-booking/v1/tours/search?destination=dhaka');
			assert.equal(dhakaRes.status, 200);
			assert.equal(dhakaRes.json.total, 2);
			for (const tour of dhakaRes.json.tours) {
				const slugs = (tour.destinations || []).map((d) => d.slug);
				assert.ok(slugs.includes('dhaka'), `Tour ${tour.title} missing dhaka destination`);
			}
		});

		await test('2. Date range filter & sold-out exclusion (excludes Sundarbans 8/8 sold-out departure)', async () => {
			const sundarbansLegacy = await pub.request('/wp-json/tour-booking/v1/tours?destination=sundarbans&per_page=50');
			assert.equal(sundarbansLegacy.status, 200);

			let soldOutDep = null;
			let soldOutTour = null;
			let openCruiseDep = null;
			for (const t of sundarbansLegacy.json.tours || []) {
				for (const d of t.departures || []) {
					if (d.capacity === 8 && d.booked_seats === 8 && d.remaining_seats === 0) {
						soldOutDep = d;
						soldOutTour = t;
					} else if (t.slug === 'sundarbans-mangrove-wildlife-river-cruise' && d.remaining_seats > 0) {
						if (!openCruiseDep) openCruiseDep = d;
					}
				}
			}
			assert.ok(soldOutDep, 'Expected seeded Sundarbans 8/8 sold-out departure');
			assert.ok(openCruiseDep, 'Expected open departure on Sundarbans Mangrove Cruise');

			const soldOutDate = soldOutDep.departure_date.slice(0, 10);
			const soldOutWindowRes = await pub.request(
				`/wp-json/tour-booking/v1/tours/search?destination=sundarbans&date_from=${soldOutDate}&date_to=${soldOutDate}`
			);
			assert.equal(soldOutWindowRes.status, 200);
			const matchedIds = (soldOutWindowRes.json.tours || []).map((t) => t.id);
			assert.ok(
				!matchedIds.includes(soldOutTour.id),
				`Sold-out departure date (${soldOutDate}) must exclude ${soldOutTour.title}`
			);

			// Open departure date window on the same tour DOES return it.
			const openDate = openCruiseDep.departure_date.slice(0, 10);
			const openWindowRes = await pub.request(
				`/wp-json/tour-booking/v1/tours/search?destination=sundarbans&date_from=${openDate}&date_to=${openDate}`
			);
			assert.equal(openWindowRes.status, 200);
			const openTourFound = (openWindowRes.json.tours || []).find((t) => t.id === soldOutTour.id);
			assert.ok(openTourFound, `Expected open date (${openDate}) to return ${soldOutTour.title}`);
			for (const d of openTourFound.departures) {
				assert.ok(d.remaining_seats > 0, 'Returned matching departure must have remaining seats > 0');
				assert.notEqual(d.id, soldOutDep.id, 'Sold-out departure must never appear in search results');
			}
		});

		await test('3. Past departure exclusion (querying past dates returns 0; all search departures are future & open)', async () => {
			const depsRes = await admin.request('/wp-json/tour-booking/v1/admin/departures?per_page=200');
			assert.equal(depsRes.status, 200);
			const pastDep = (depsRes.json.departures || []).find((d) => d.is_past === true);
			assert.ok(pastDep, 'Expected at least one seeded past departure');

			const pastDate = pastDep.departure_date.slice(0, 10);
			const pastSearchRes = await pub.request(`/wp-json/tour-booking/v1/tours/search?date_from=${pastDate}&date_to=${pastDate}`);
			assert.equal(pastSearchRes.status, 200);
			assert.equal(pastSearchRes.json.total, 0, 'Past departure window must return 0 tours');
			assert.equal(pastSearchRes.json.tours.length, 0);

			const allSearch = await pub.request('/wp-json/tour-booking/v1/tours/search?per_page=50');
			assert.equal(allSearch.status, 200);
			assert.ok(allSearch.json.tours.length >= 12);
			for (const t of allSearch.json.tours) {
				assert.ok(t.departures.length > 0, `Tour ${t.title} must have >= 1 bookable departure`);
				for (const d of t.departures) {
					assert.equal(d.status, 'active');
					assert.equal(d.is_past, false, `Departure ${d.id} in search must not be past`);
					assert.ok(d.remaining_seats > 0, `Departure ${d.id} in search must not be sold out`);
				}
			}
		});

		await test('4. Price range filter, keyword search, combined filters, and sort orders', async () => {
			const priceRangeRes = await pub.request('/wp-json/tour-booking/v1/tours/search?min_price=100&max_price=200&per_page=50');
			assert.equal(priceRangeRes.status, 200);
			assert.ok(priceRangeRes.json.tours.length >= 3, 'Expected at least 3 tours in $100-$200 range');
			for (const t of priceRangeRes.json.tours) {
				for (const d of t.departures) {
					assert.ok(d.price_cents >= 10000 && d.price_cents <= 20000, `Unexpected departure price ${d.price_cents}`);
				}
			}

			// Combined filter: destination + price + keyword search.
			const combinedRes = await pub.request(
				'/wp-json/tour-booking/v1/tours/search?destination=sylhet&min_price=100&max_price=200&search=Lawachara'
			);
			assert.equal(combinedRes.status, 200);
			assert.equal(combinedRes.json.total, 1);
			assert.equal(combinedRes.json.tours[0].slug, 'sylhet-srimangal-lawachara-tea-estate-tour');

			// Sort orders: price_asc, price_desc, date_asc, title_asc.
			const priceAsc = await pub.request('/wp-json/tour-booking/v1/tours/search?sort=price_asc&per_page=50');
			assert.equal(priceAsc.status, 200);
			for (let i = 1; i < priceAsc.json.tours.length; i++) {
				assert.ok(
					priceAsc.json.tours[i - 1].min_price_cents <= priceAsc.json.tours[i].min_price_cents,
					'price_asc order violated'
				);
			}

			const priceDesc = await pub.request('/wp-json/tour-booking/v1/tours/search?sort=price_desc&per_page=50');
			assert.equal(priceDesc.status, 200);
			for (let i = 1; i < priceDesc.json.tours.length; i++) {
				assert.ok(
					priceDesc.json.tours[i - 1].min_price_cents >= priceDesc.json.tours[i].min_price_cents,
					'price_desc order violated'
				);
			}

			const dateAsc = await pub.request('/wp-json/tour-booking/v1/tours/search?sort=date_asc&per_page=50');
			assert.equal(dateAsc.status, 200);
			for (let i = 1; i < dateAsc.json.tours.length; i++) {
				assert.ok(
					dateAsc.json.tours[i - 1].next_departure_date <= dateAsc.json.tours[i].next_departure_date,
					'date_asc order violated'
				);
			}

			const titleAsc = await pub.request('/wp-json/tour-booking/v1/tours/search?sort=title_asc&per_page=50');
			assert.equal(titleAsc.status, 200);
			for (let i = 1; i < titleAsc.json.tours.length; i++) {
				assert.ok(
					titleAsc.json.tours[i - 1].title.toLowerCase() <= titleAsc.json.tours[i].title.toLowerCase(),
					'title_asc order violated'
				);
			}

			const page2 = await pub.request('/wp-json/tour-booking/v1/tours/search?page=2&per_page=5');
			assert.equal(page2.status, 200);
			assert.equal(page2.json.page, 2);
			assert.equal(page2.json.per_page, 5);
			assert.equal(page2.json.tours.length, 5);
			assert.ok(page2.json.total >= 12);
			assert.ok(page2.json.total_pages >= 3);
		});

		await test('5. Gutenberg block tour-booking/tours-grid is registered with expected attributes', async () => {
			const destTerms = await pub.request('/wp-json/wp/v2/tour_destination?per_page=100');
			assert.equal(destTerms.status, 200);
			assert.ok(Array.isArray(destTerms.json) && destTerms.json.length >= 6, 'Expected >= 6 tour_destination terms');

			const res = await admin.request('/wp-json/wp/v2/block-types/tour-booking/tours-grid');
			assert.equal(res.status, 200, `Expected 200 for block type, got ${res.status}: ${res.text}`);
			assert.equal(res.json.name, 'tour-booking/tours-grid');
			assert.equal(res.json.api_version, 3);
			assert.equal(res.json.title, 'Tour Booking Grid');

			const attrs = res.json.attributes || {};
			for (const expectedAttr of [
				'destination',
				'dateFrom',
				'dateTo',
				'minPrice',
				'maxPrice',
				'postsToShow',
				'layout',
				'columns',
				'sortBy',
				'showFilters'
			]) {
				assert.ok(expectedAttr in attrs, `Missing block attribute: ${expectedAttr}`);
			}
		});

		await test('6. Block Editor SSR preview renders Sylhet tours in list layout and excludes Sundarbans', async () => {
			const res = await admin.request(
				'/wp-json/wp/v2/block-renderer/tour-booking/tours-grid?context=edit&attributes[destination]=sylhet&attributes[layout]=list'
			);
			assert.equal(res.status, 200, `Expected 200 from block-renderer, got ${res.status}: ${res.text}`);
			const rendered = res.json?.rendered || '';
			assert.ok(rendered.includes('tb-layout-list'), 'Rendered block preview missing tb-layout-list');
			assert.ok(rendered.includes('Sylhet Ratargul Swamp'), 'Preview missing Sylhet Ratargul tour');
			assert.ok(rendered.includes('Srimangal Lawachara'), 'Preview missing Srimangal Lawachara tour');
			assert.ok(!rendered.includes('Sundarbans Mangrove'), 'Preview must exclude Sundarbans tours');
		});

		await test('7. Frontend page /featured-sylhet-tours/ renders Gutenberg block cleanly', async () => {
			const pageRes = await pub.request('/featured-sylhet-tours/');
			assert.equal(pageRes.status, 200);
			assertNoSqlErrors(pageRes, '/featured-sylhet-tours/');
			assert.ok(pageRes.text.includes('tb-layout-list'), 'Featured Sylhet page missing tb-layout-list');
			assert.ok(pageRes.text.includes('Sylhet Ratargul Swamp'), 'Featured Sylhet page missing Sylhet tour 1');
			assert.ok(pageRes.text.includes('Srimangal Lawachara'), 'Featured Sylhet page missing Sylhet tour 2');
			assert.ok(!pageRes.text.includes('Sundarbans Mangrove'), 'Featured Sylhet page must exclude Sundarbans tours');
			assert.ok(!pageRes.text.includes('Old Dhaka Dawn'), 'Featured Sylhet page must exclude Dhaka tours');
		});

		await test("8. SSR catalog filter on /browse-tours/?tb_dest=coxs-bazar&tb_max_price=200 renders filtered tours and filter UI", async () => {
			const res = await pub.request('/browse-tours/?tb_dest=coxs-bazar&tb_max_price=200');
			assert.equal(res.status, 200);
			assertNoSqlErrors(res, '/browse-tours/ filtered');
			assert.ok(res.text.includes('tb-catalog-filters'), 'Catalog missing filter form');
			assert.ok(res.text.includes('name="tb_dest"'), 'Catalog missing destination select');
			assert.ok(res.text.includes('name="tb_date_from"'), 'Catalog missing date_from input');
			assert.ok(res.text.includes('name="tb_date_to"'), 'Catalog missing date_to input');
			assert.ok(res.text.includes('name="tb_min_price"'), 'Catalog missing min_price input');
			assert.ok(res.text.includes('name="tb_max_price"'), 'Catalog missing max_price input');
			assert.ok(res.text.includes('name="tb_q"'), 'Catalog missing keyword search input');
			assert.ok(res.text.includes('name="tb_sort"'), 'Catalog missing sort select');
			assert.ok(res.text.includes('tb-filter-reset'), 'Catalog missing reset link');
			assert.ok(res.text.includes('tour-search.js'), 'Catalog page missing progressive tour-search.js');

			assert.ok(res.text.includes('Marine Drive'), "Expected Cox's Bazar Marine Drive tour (<= $200)");
			assert.ok(!res.text.includes('Teknaf Coastal Voyage'), "Expected Saint Martin's Island ($265) to be excluded");
			assert.ok(!res.text.includes('Old Dhaka Dawn'), 'Expected Dhaka tour to be excluded');

			// SSR invalid range displays friendly validation notice cleanly.
			const invalidSsr = await pub.request('/browse-tours/?tb_min_price=500&tb_max_price=100');
			assert.equal(invalidSsr.status, 200);
			assertNoSqlErrors(invalidSsr, '/browse-tours/ invalid range');
			assert.ok(invalidSsr.text.includes('tb-alert-error'), 'SSR invalid range should render user-friendly alert');
		});

		await test('9. Adversarial: inverted price & date ranges and malformed dates return 400', async () => {
			const invPrice = await pub.request('/wp-json/tour-booking/v1/tours/search?min_price=500&max_price=100');
			assert.equal(invPrice.status, 400, `Expected 400 for inverted price range, got ${invPrice.status}`);

			const invCents = await pub.request('/wp-json/tour-booking/v1/tours/search?min_price_cents=50000&max_price_cents=10000');
			assert.equal(invCents.status, 400);

			const negPrice = await pub.request('/wp-json/tour-booking/v1/tours/search?min_price=-10');
			assert.equal(negPrice.status, 400);

			const badPrice = await pub.request('/wp-json/tour-booking/v1/tours/search?max_price=abc');
			assert.equal(badPrice.status, 400);

			const invDate = await pub.request('/wp-json/tour-booking/v1/tours/search?date_from=2027-06-10&date_to=2027-06-01');
			assert.equal(invDate.status, 400, `Expected 400 for inverted date range, got ${invDate.status}`);

			for (const badDate of ['2026-99-99', 'invalid', '2026-02-29', '2026-6-1']) {
				const r = await pub.request(`/wp-json/tour-booking/v1/tours/search?date_from=${encodeURIComponent(badDate)}`);
				assert.equal(r.status, 400, `Expected 400 for malformed date_from=${badDate}, got ${r.status}`);
			}
		});

		await test('10. Adversarial: SQL injection in destination, search, sort and excessive per_page=99999 are safely handled', async () => {
			const sqliDest = await pub.request(
				`/wp-json/tour-booking/v1/tours/search?destination=${encodeURIComponent("sylhet' OR '1'='1")}`
			);
			assert.ok([200, 400].includes(sqliDest.status));
			assertNoSqlErrors(sqliDest, 'SQLi destination');
			if (sqliDest.status === 200) {
				assert.equal(sqliDest.json.total, 0);
			}

			const sqliSearch = await pub.request(
				`/wp-json/tour-booking/v1/tours/search?search=${encodeURIComponent("' OR 1=1; DROP TABLE wp_posts; --")}`
			);
			assert.equal(sqliSearch.status, 200);
			assertNoSqlErrors(sqliSearch, 'SQLi search');
			assert.equal(sqliSearch.json.total, 0);

			const sqliSort = await pub.request(
				`/wp-json/tour-booking/v1/tours/search?sort=${encodeURIComponent('date_asc; DROP TABLE wp_posts;--')}`
			);
			assert.equal(sqliSort.status, 400, `Expected 400 for invalid/SQLi sort in REST, got ${sqliSort.status}`);
			assertNoSqlErrors(sqliSort, 'SQLi sort');

			const hugePerPage = await pub.request('/wp-json/tour-booking/v1/tours/search?per_page=99999');
			assert.equal(hugePerPage.status, 200);
			assert.ok(hugePerPage.json.per_page <= 50, `Expected per_page <= 50, got ${hugePerPage.json.per_page}`);
			assert.ok(hugePerPage.json.tours.length <= 50);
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
