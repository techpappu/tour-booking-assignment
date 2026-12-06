#!/usr/bin/env node
import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '..');

const HOST = (process.env.HOST || '127.0.0.1').trim();
const PORT = Number(process.env.PORT || 4000);
const WP_WEBHOOK_URL = (process.env.WP_WEBHOOK_URL || '').trim();
const WEBHOOK_SECRET = process.env.TB_SUPPLIER_WEBHOOK_SECRET || 'tb-dev-webhook-secret';
const API_KEY = process.env.TB_SUPPLIER_API_KEY || 'tb-dev-supplier-key';

const departures = new Map();
const holds = new Map();
const bookings = new Map();
const idempotencyCache = new Map();

const chaos = {
	fail_next_confirm_500: 0,
	delay_next_ms: 0,
	force_conflict_next: 0
};

function nowIso() {
	return new Date().toISOString().slice(0, 19).replace('T', ' ');
}

function sleep(ms) {
	return new Promise((resolve) => setTimeout(resolve, ms));
}

function formatDeparture(dep) {
	const capacity = Number(dep.capacity);
	const bookedSeats = Number(dep.booked_seats);
	return {
		supplier_departure_id: dep.supplier_departure_id,
		tour_slug: dep.tour_slug || '',
		departure_index: dep.departure_index ?? 0,
		price_cents: Number(dep.price_cents || 0),
		capacity,
		booked_seats: bookedSeats,
		remaining_seats: Math.max(0, capacity - bookedSeats),
		status: dep.status || 'active',
		version: Number(dep.version || 1),
		updated_at: dep.updated_at || nowIso()
	};
}

function initInventoryFromFixtures() {
	const dataPath = path.join(ROOT_DIR, 'fixtures', 'tours-data.json');
	if (!fs.existsSync(dataPath)) {
		console.warn(`[mock-supplier] Warning: ${dataPath} not found; starting with empty inventory.`);
		return;
	}

	const raw = fs.readFileSync(dataPath, 'utf8');
	const data = JSON.parse(raw);
	const tours = Array.isArray(data?.tours) ? data.tours : [];

	for (const tour of tours) {
		const slug = String(tour?.slug || '').trim();
		if (!slug) continue;
		const deps = Array.isArray(tour.departures) ? tour.departures : [];
		deps.forEach((dep, index) => {
			const supplierDepartureId = `sup-${slug}-${index}`;
			const capacity = Math.max(1, Number(dep?.capacity || 10));
			const bookedSeats = Math.max(0, Math.min(capacity, Number(dep?.booked_seats || 0)));
			departures.set(supplierDepartureId, {
				supplier_departure_id: supplierDepartureId,
				tour_slug: slug,
				departure_index: index,
				price_cents: Math.max(0, Number(dep?.price_cents || 10000)),
				capacity,
				booked_seats: bookedSeats,
				status: String(dep?.status || 'active'),
				version: 1,
				updated_at: nowIso()
			});
		});
	}
}

function sendJson(res, status, body) {
	const payload = JSON.stringify(body);
	res.writeHead(status, {
		'Content-Type': 'application/json; charset=utf-8',
		'Content-Length': Buffer.byteLength(payload)
	});
	res.end(payload);
}

function readJsonBody(req, maxBytes = 1_048_576) {
	return new Promise((resolve, reject) => {
		const chunks = [];
		let total = 0;

		req.on('data', (chunk) => {
			total += chunk.length;
			if (total > maxBytes) {
				reject(Object.assign(new Error('Request body too large'), { status: 413 }));
				req.destroy();
				return;
			}
			chunks.push(chunk);
		});

		req.on('end', () => {
			const raw = Buffer.concat(chunks).toString('utf8').trim();
			if (!raw) {
				resolve({});
				return;
			}
			try {
				const parsed = JSON.parse(raw);
				if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
					resolve(parsed);
				} else {
					reject(Object.assign(new Error('JSON body must be an object'), { status: 400 }));
				}
			} catch {
				reject(Object.assign(new Error('Invalid JSON payload'), { status: 400 }));
			}
		});

		req.on('error', (err) => reject(err));
	});
}

function checkOptionalApiKey(req) {
	const provided = req.headers['x-supplier-api-key'];
	if (provided === undefined || provided === '') {
		return true;
	}
	return String(provided) === API_KEY;
}

function getIdempotencyKey(req) {
	const raw = req.headers['idempotency-key'];
	if (typeof raw !== 'string') return '';
	return raw.trim();
}

function signWebhookPayload(timestamp, rawBody) {
	const mac = crypto
		.createHmac('sha256', WEBHOOK_SECRET)
		.update(`${timestamp}.${rawBody}`)
		.digest('hex');
	return `sha256=${mac}`;
}

async function dispatchSignedWebhook(eventPayload) {
	if (!WP_WEBHOOK_URL) {
		return;
	}

	const rawBody = JSON.stringify(eventPayload);
	const timestamp = String(Math.floor(Date.now() / 1000));
	const signature = signWebhookPayload(timestamp, rawBody);

	try {
		const res = await fetch(WP_WEBHOOK_URL, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-Supplier-Event-Id': eventPayload.event_id,
				'X-Supplier-Timestamp': timestamp,
				'X-Supplier-Signature': signature
			},
			body: rawBody,
			signal: AbortSignal.timeout(60_000)
		});
		if (!res.ok) {
			const text = await res.text().catch(() => '');
			console.warn(`[mock-supplier] Webhook delivery HTTP ${res.status}: ${text.slice(0, 200)}`);
		}
	} catch (err) {
		console.warn(`[mock-supplier] Webhook delivery failed: ${err?.message || err}`);
	}
}

function parseChaosCount(val) {
	if (typeof val === 'boolean') return val ? 1 : 0;
	const n = Number.parseInt(String(val ?? 0), 10);
	return Number.isFinite(n) && n > 0 ? n : 0;
}

async function handleRequest(req, res) {
	const url = new URL(req.url || '/', `http://${req.headers.host || '127.0.0.1'}`);
	const pathname = url.pathname.replace(/\/+$/, '') || '/';
	const method = (req.method || 'GET').toUpperCase();

	if (method === 'GET' && pathname === '/health') {
		let versionSum = 0;
		for (const dep of departures.values()) {
			versionSum += Number(dep.version || 0);
		}
		return sendJson(res, 200, {
			ok: true,
			departures_count: departures.size,
			version_sum: versionSum
		});
	}

	if (pathname.startsWith('/v1/') && !pathname.startsWith('/v1/test/')) {
		if (!checkOptionalApiKey(req)) {
			return sendJson(res, 401, {
				error: 'unauthorized',
				message: 'Invalid X-Supplier-Api-Key.'
			});
		}
	}

	if (method === 'GET' && pathname === '/v1/departures') {
		const list = Array.from(departures.values()).map(formatDeparture);
		return sendJson(res, 200, { departures: list });
	}

	if (method === 'GET' && pathname.startsWith('/v1/departures/')) {
		const id = decodeURIComponent(pathname.slice('/v1/departures/'.length));
		const dep = departures.get(id);
		if (!dep) {
			return sendJson(res, 404, { error: 'departure_not_found', message: 'Departure not found.' });
		}
		const formatted = formatDeparture(dep);
		return sendJson(res, 200, { ...formatted, departure: formatted });
	}

	let body = {};
	if (method === 'POST' || method === 'PUT') {
		try {
			body = await readJsonBody(req);
		} catch (err) {
			return sendJson(res, err.status || 400, { error: 'bad_request', message: err.message });
		}
	}

	if (method === 'POST' && pathname === '/v1/holds') {
		const idemKey = getIdempotencyKey(req);
		if (!idemKey) {
			return sendJson(res, 400, { error: 'missing_idempotency_key', message: 'Idempotency-Key header is required.' });
		}

		const cacheKey = `hold:${idemKey}`;
		if (idempotencyCache.has(cacheKey)) {
			const cached = idempotencyCache.get(cacheKey);
			return sendJson(res, cached.status, cached.body);
		}

		const supDepId = String(body.supplier_departure_id || '').trim();
		const seats = Number.parseInt(String(body.seats ?? 0), 10);
		const bookingRef = String(body.booking_ref || '').trim();

		if (!supDepId || !Number.isFinite(seats) || seats < 1) {
			return sendJson(res, 400, { error: 'invalid_request', message: 'supplier_departure_id and positive seats are required.' });
		}

		const dep = departures.get(supDepId);
		if (!dep) {
			return sendJson(res, 404, { error: 'departure_not_found', message: 'Supplier departure not found.' });
		}

		const remaining = Math.max(0, dep.capacity - dep.booked_seats);
		if (dep.status !== 'active' || remaining < seats) {
			const conflictBody = {
				error: dep.status !== 'active' ? 'departure_inactive' : 'insufficient_seats',
				message: 'Not enough seats remaining on supplier.',
				supplier_departure_id: supDepId,
				remaining_seats: remaining,
				booked_seats: dep.booked_seats,
				capacity: dep.capacity,
				version: dep.version,
				departure: formatDeparture(dep)
			};
			idempotencyCache.set(cacheKey, { status: 409, body: conflictBody });
			return sendJson(res, 409, conflictBody);
		}

		dep.booked_seats += seats;
		dep.version += 1;
		dep.updated_at = nowIso();

		const holdId = `sup-hold-${crypto.randomUUID().slice(0, 12)}`;
		holds.set(holdId, {
			hold_id: holdId,
			supplier_departure_id: supDepId,
			seats,
			booking_ref: bookingRef,
			status: 'held',
			created_at: nowIso()
		});

		const okBody = {
			ok: true,
			hold_id: holdId,
			supplier_departure_id: supDepId,
			booking_ref: bookingRef,
			seats,
			status: 'held',
			departure: formatDeparture(dep)
		};
		idempotencyCache.set(cacheKey, { status: 201, body: okBody });
		return sendJson(res, 201, okBody);
	}

	if (method === 'POST' && pathname === '/v1/bookings/confirm') {
		const idemKey = getIdempotencyKey(req);
		if (!idemKey) {
			return sendJson(res, 400, { error: 'missing_idempotency_key', message: 'Idempotency-Key header is required.' });
		}

		if (chaos.delay_next_ms > 0) {
			const delayMs = chaos.delay_next_ms;
			chaos.delay_next_ms = 0;
			await sleep(delayMs);
		}

		const cacheKey = `confirm:${idemKey}`;
		if (idempotencyCache.has(cacheKey)) {
			const cached = idempotencyCache.get(cacheKey);
			return sendJson(res, cached.status, cached.body);
		}

		if (chaos.fail_next_confirm_500 > 0) {
			chaos.fail_next_confirm_500 -= 1;
			return sendJson(res, 500, {
				error: 'simulated_supplier_500',
				message: 'Simulated transient supplier 500 error.'
			});
		}

		const supDepId = String(body.supplier_departure_id || '').trim();
		const holdId = String(body.hold_id || '').trim();
		const bookingRef = String(body.booking_ref || '').trim();
		const seats = Number.parseInt(String(body.seats ?? 0), 10);

		if (chaos.force_conflict_next > 0) {
			chaos.force_conflict_next -= 1;
			const dep = departures.get(supDepId);
			return sendJson(res, 409, {
				error: 'forced_conflict',
				message: 'Simulated supplier 409 conflict.',
				supplier_departure_id: supDepId,
				remaining_seats: dep ? Math.max(0, dep.capacity - dep.booked_seats) : 0,
				booked_seats: dep ? dep.booked_seats : 0,
				capacity: dep ? dep.capacity : 0,
				version: dep ? dep.version : 0,
				departure: dep ? formatDeparture(dep) : null
			});
		}

		if (holdId && holds.has(holdId)) {
			const hold = holds.get(holdId);
			const dep = departures.get(hold.supplier_departure_id);
			if (!dep) {
				return sendJson(res, 404, { error: 'departure_not_found', message: 'Departure not found.' });
			}
			if (hold.status === 'released') {
				return sendJson(res, 409, {
					error: 'hold_released',
					message: 'Supplier hold was already released.',
					departure: formatDeparture(dep)
				});
			}

			let supplierBookingId = hold.supplier_booking_id || '';
			if (hold.status !== 'confirmed') {
				hold.status = 'confirmed';
				supplierBookingId = `sup-bk-${crypto.randomUUID().slice(0, 12)}`;
				hold.supplier_booking_id = supplierBookingId;
				dep.version += 1;
				dep.updated_at = nowIso();
				bookings.set(supplierBookingId, {
					supplier_booking_id: supplierBookingId,
					hold_id: holdId,
					supplier_departure_id: hold.supplier_departure_id,
					booking_ref: bookingRef || hold.booking_ref,
					seats: hold.seats,
					status: 'confirmed',
					created_at: nowIso()
				});
			}

			const okBody = {
				ok: true,
				supplier_booking_id: supplierBookingId,
				hold_id: holdId,
				supplier_departure_id: hold.supplier_departure_id,
				booking_ref: bookingRef || hold.booking_ref,
				seats: hold.seats,
				status: 'confirmed',
				departure: formatDeparture(dep)
			};
			idempotencyCache.set(cacheKey, { status: 200, body: okBody });
			return sendJson(res, 200, okBody);
		}

		if (!supDepId || !Number.isFinite(seats) || seats < 1) {
			return sendJson(res, 400, { error: 'invalid_request', message: 'supplier_departure_id and positive seats are required.' });
		}

		const dep = departures.get(supDepId);
		if (!dep) {
			return sendJson(res, 404, { error: 'departure_not_found', message: 'Supplier departure not found.' });
		}

		const remaining = Math.max(0, dep.capacity - dep.booked_seats);
		if (dep.status !== 'active' || remaining < seats) {
			const conflictBody = {
				error: dep.status !== 'active' ? 'departure_inactive' : 'insufficient_seats',
				message: 'Not enough seats remaining on supplier.',
				supplier_departure_id: supDepId,
				remaining_seats: remaining,
				booked_seats: dep.booked_seats,
				capacity: dep.capacity,
				version: dep.version,
				departure: formatDeparture(dep)
			};
			idempotencyCache.set(cacheKey, { status: 409, body: conflictBody });
			return sendJson(res, 409, conflictBody);
		}

		dep.booked_seats += seats;
		dep.version += 1;
		dep.updated_at = nowIso();

		const supplierBookingId = `sup-bk-${crypto.randomUUID().slice(0, 12)}`;
		bookings.set(supplierBookingId, {
			supplier_booking_id: supplierBookingId,
			hold_id: '',
			supplier_departure_id: supDepId,
			booking_ref: bookingRef,
			seats,
			status: 'confirmed',
			created_at: nowIso()
		});

		const okBody = {
			ok: true,
			supplier_booking_id: supplierBookingId,
			supplier_departure_id: supDepId,
			booking_ref: bookingRef,
			seats,
			status: 'confirmed',
			departure: formatDeparture(dep)
		};
		idempotencyCache.set(cacheKey, { status: 200, body: okBody });
		return sendJson(res, 200, okBody);
	}

	if (method === 'POST' && pathname === '/v1/bookings/release') {
		const idemKey = getIdempotencyKey(req);
		if (!idemKey) {
			return sendJson(res, 400, { error: 'missing_idempotency_key', message: 'Idempotency-Key header is required.' });
		}

		const cacheKey = `release:${idemKey}`;
		if (idempotencyCache.has(cacheKey)) {
			const cached = idempotencyCache.get(cacheKey);
			return sendJson(res, cached.status, cached.body);
		}

		const supBookingId = String(body.supplier_booking_id || '').trim();
		const holdId = String(body.hold_id || '').trim();
		const bookingRef = String(body.booking_ref || '').trim();

		let record = null;
		if (supBookingId && bookings.has(supBookingId)) {
			record = bookings.get(supBookingId);
		} else if (holdId && holds.has(holdId)) {
			record = holds.get(holdId);
		} else if (bookingRef) {
			for (const b of bookings.values()) {
				if (b.booking_ref === bookingRef) {
					record = b;
					break;
				}
			}
			if (!record) {
				for (const h of holds.values()) {
					if (h.booking_ref === bookingRef) {
						record = h;
						break;
					}
				}
			}
		}

		if (!record) {
			return sendJson(res, 404, { error: 'booking_not_found', message: 'Supplier booking or hold not found.' });
		}

		const dep = departures.get(record.supplier_departure_id);
		if (!dep) {
			return sendJson(res, 404, { error: 'departure_not_found', message: 'Supplier departure not found.' });
		}

		if (record.status !== 'released') {
			record.status = 'released';
			if (record.hold_id && holds.has(record.hold_id)) {
				holds.get(record.hold_id).status = 'released';
			}
			dep.booked_seats = Math.max(0, dep.booked_seats - Number(record.seats || 0));
			dep.version += 1;
			dep.updated_at = nowIso();
		}

		const okBody = {
			ok: true,
			status: 'released',
			supplier_booking_id: record.supplier_booking_id || '',
			hold_id: record.hold_id || '',
			supplier_departure_id: dep.supplier_departure_id,
			departure: formatDeparture(dep)
		};
		idempotencyCache.set(cacheKey, { status: 200, body: okBody });
		return sendJson(res, 200, okBody);
	}

	if (method === 'POST' && pathname === '/v1/test/external-booking') {
		const supDepId = String(body.supplier_departure_id || '').trim();
		const action = String(body.action || 'book').trim().toLowerCase();
		const agency = String(body.agency || 'Viator').trim();
		const seats = Number.parseInt(String(body.seats ?? 1), 10);
		const skipWebhook = Boolean(body.skip_webhook);

		if (!supDepId || !Number.isFinite(seats) || seats < 1) {
			return sendJson(res, 400, { error: 'invalid_request', message: 'supplier_departure_id and positive seats are required.' });
		}
		const dep = departures.get(supDepId);
		if (!dep) {
			return sendJson(res, 404, { error: 'departure_not_found', message: 'Supplier departure not found.' });
		}

		if (action === 'book') {
			const remaining = Math.max(0, dep.capacity - dep.booked_seats);
			if (remaining < seats) {
				return sendJson(res, 409, {
					error: 'insufficient_seats',
					message: 'Not enough remaining seats for external booking.',
					departure: formatDeparture(dep)
				});
			}
			dep.booked_seats += seats;
		} else if (action === 'cancel') {
			dep.booked_seats = Math.max(0, dep.booked_seats - seats);
		} else {
			return sendJson(res, 400, { error: 'invalid_action', message: 'Action must be "book" or "cancel".' });
		}

		dep.version += 1;
		dep.updated_at = nowIso();

		const eventPayload = {
			event_id: `evt-${crypto.randomUUID()}`,
			event_type: action === 'cancel' ? 'departure.seats_released' : 'departure.inventory_updated',
			agency,
			supplier_departure_id: supDepId,
			capacity: dep.capacity,
			booked_seats: dep.booked_seats,
			remaining_seats: Math.max(0, dep.capacity - dep.booked_seats),
			status: dep.status,
			version: dep.version,
			updated_at: dep.updated_at
		};

		if (!skipWebhook && WP_WEBHOOK_URL) {
			setImmediate(() => {
				dispatchSignedWebhook(eventPayload);
			});
		}

		return sendJson(res, 200, {
			ok: true,
			action,
			agency,
			seats,
			webhook_dispatched: !skipWebhook && Boolean(WP_WEBHOOK_URL),
			event: eventPayload,
			departure: formatDeparture(dep)
		});
	}

	if (method === 'POST' && pathname === '/v1/test/chaos') {
		if (body.reset) {
			chaos.fail_next_confirm_500 = 0;
			chaos.delay_next_ms = 0;
			chaos.force_conflict_next = 0;
		}
		if ('fail_next_confirm_500' in body) {
			chaos.fail_next_confirm_500 = parseChaosCount(body.fail_next_confirm_500);
		}
		if ('delay_next_ms' in body) {
			chaos.delay_next_ms = parseChaosCount(body.delay_next_ms);
		}
		if ('force_conflict_next' in body) {
			chaos.force_conflict_next = parseChaosCount(body.force_conflict_next);
		}
		return sendJson(res, 200, { ok: true, chaos: { ...chaos } });
	}

	if (method === 'POST' && pathname === '/v1/test/upsert-departure') {
		const supDepId = String(body.supplier_departure_id || '').trim();
		if (!supDepId) {
			return sendJson(res, 400, { error: 'invalid_request', message: 'supplier_departure_id is required.' });
		}
		const capacity = Math.max(1, Number.parseInt(String(body.capacity ?? 10), 10) || 10);
		const bookedSeats = Math.max(0, Math.min(capacity, Number.parseInt(String(body.booked_seats ?? 0), 10) || 0));
		const version = Math.max(1, Number.parseInt(String(body.version ?? 1), 10) || 1);
		const priceCents = Math.max(0, Number.parseInt(String(body.price_cents ?? 10000), 10) || 10000);
		const status = String(body.status || 'active');

		const dep = {
			supplier_departure_id: supDepId,
			tour_slug: String(body.tour_slug || ''),
			departure_index: Number(body.departure_index ?? 0),
			price_cents: priceCents,
			capacity,
			booked_seats: bookedSeats,
			status,
			version,
			updated_at: nowIso()
		};
		departures.set(supDepId, dep);

		return sendJson(res, 200, {
			ok: true,
			departure: formatDeparture(dep)
		});
	}

	return sendJson(res, 404, { error: 'not_found', message: `Route not found: ${method} ${pathname}` });
}

initInventoryFromFixtures();

const server = http.createServer((req, res) => {
	handleRequest(req, res).catch((err) => {
		console.error('[mock-supplier] Unhandled request error:', err);
		if (!res.headersSent) {
			sendJson(res, 500, { error: 'internal_error', message: 'Internal supplier error.' });
		}
	});
});

server.listen(PORT, HOST, () => {
	console.log(`[mock-supplier] Listening on http://${HOST}:${PORT} (${departures.size} departures loaded)`);
});

function shutdown() {
	server.close(() => process.exit(0));
	setTimeout(() => process.exit(0), 2000).unref();
}

process.on('SIGINT', shutdown);
process.on('SIGTERM', shutdown);
