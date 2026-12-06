import { spawn, spawnSync } from 'node:child_process';
import net from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '..', '..');

const DEFAULT_BOOT_TIMEOUT_MS = 180_000;
const DEFAULT_REQUEST_TIMEOUT_MS = 30_000;

/**
 * Reserve an available ephemeral localhost TCP port.
 */
export function getFreePort() {
	return new Promise((resolve, reject) => {
		const server = net.createServer();
		server.unref();
		server.on('error', reject);
		server.listen(0, '127.0.0.1', () => {
			const address = server.address();
			const port = typeof address === 'object' && address ? address.port : 0;
			server.close((err) => {
				if (err) reject(err);
				else resolve(port);
			});
		});
	});
}

/**
 * Parse `--url=...` CLI flag if supplied.
 */
export function parseCliUrl(argv = process.argv.slice(2)) {
	for (const arg of argv) {
		if (arg.startsWith('--url=')) {
			return arg.slice('--url='.length).replace(/\/+$/, '');
		}
	}
	if (process.env.TB_TEST_URL) {
		return process.env.TB_TEST_URL.replace(/\/+$/, '');
	}
	return null;
}

/**
 * Parse `--supplier-url=...` CLI flag if supplied.
 */
export function parseCliSupplierUrl(argv = process.argv.slice(2)) {
	for (const arg of argv) {
		if (arg.startsWith('--supplier-url=')) {
			return arg.slice('--supplier-url='.length).replace(/\/+$/, '');
		}
	}
	if (process.env.TB_SUPPLIER_URL) {
		return process.env.TB_SUPPLIER_URL.replace(/\/+$/, '');
	}
	return null;
}

/**
 * Minimal cookie jar supporting multiple Set-Cookie headers.
 */
export class CookieJar {
	constructor() {
		this.cookies = new Map();
	}

	ingestResponse(res) {
		const rawList = typeof res.headers.getSetCookie === 'function'
			? res.headers.getSetCookie()
			: [];
		for (const headerVal of rawList) {
			const firstPart = String(headerVal).split(';')[0];
			const eqIdx = firstPart.indexOf('=');
			if (eqIdx <= 0) continue;
			const name = firstPart.slice(0, eqIdx).trim();
			const value = firstPart.slice(eqIdx + 1).trim();
			if (value === '' || value.toLowerCase() === 'deleted') {
				this.cookies.delete(name);
			} else {
				this.cookies.set(name, value);
			}
		}
	}

	toHeader() {
		if (this.cookies.size === 0) return '';
		return Array.from(this.cookies.entries())
			.map(([k, v]) => `${k}=${v}`)
			.join('; ');
	}
}

/**
 * Run a Docker Compose command and capture output on failure.
 */
function runDockerCompose(args, env) {
	return new Promise((resolve, reject) => {
		const logs = [];
		const child = spawn('docker', ['compose', ...args], {
			cwd: ROOT_DIR,
			env,
			stdio: ['ignore', 'pipe', 'pipe']
		});

		const collect = (chunk) => {
			const lines = chunk.toString('utf8').split(/\r?\n/).filter(Boolean);
			for (const line of lines) {
				logs.push(line);
				if (logs.length > 120) logs.shift();
			}
		};

		child.stdout?.on('data', collect);
		child.stderr?.on('data', collect);
		child.on('error', reject);
		child.on('exit', (code) => {
			if (code === 0) resolve(logs);
			else reject(new Error(`docker compose ${args.join(' ')} failed (code=${code}):\n${logs.join('\n')}`));
		});
	});
}

function readComposeLogs(projectName, env) {
	try {
		const res = spawnSync('docker', ['compose', '-p', projectName, 'logs', '--tail=40'], {
			cwd: ROOT_DIR,
			env,
			encoding: 'utf8'
		});
		return (res.stdout || '') + (res.stderr || '');
	} catch {
		return '';
	}
}

/**
 * Wait until `/wp-json/tour-booking/v1/health` responds with `ok: true` and `seeded: true`.
 */
export async function waitForHealth(baseUrl, timeoutMs = DEFAULT_BOOT_TIMEOUT_MS, projectName = '', composeEnv = null) {
	const deadline = Date.now() + timeoutMs;
	let lastError = null;
	const healthUrl = `${baseUrl}/wp-json/tour-booking/v1/health`;

	while (Date.now() < deadline) {
		try {
			const res = await fetch(healthUrl, {
				signal: AbortSignal.timeout(10_000)
			});
			if (res.ok) {
				const data = await res.json();
				if (data && data.ok === true && data.seeded === true) {
					return data;
				}
			}
			lastError = new Error(`HTTP ${res.status} from health check`);
		} catch (err) {
			lastError = err;
		}
		await new Promise((r) => setTimeout(r, 1000));
	}

	const logTail = projectName ? `\nRecent Docker logs:\n${readComposeLogs(projectName, composeEnv || process.env)}` : '';
	throw new Error(`Timed out waiting for ${healthUrl}: ${lastError?.message || 'unknown error'}${logTail}`);
}

/**
 * Create an HTTP client bound to baseUrl (optionally carrying cookies + WP REST nonce).
 */
export function createHttpClient(baseUrl, jar = null, restNonce = '') {
	async function request(urlPath, options = {}) {
		const target = urlPath.startsWith('http://') || urlPath.startsWith('https://')
			? urlPath
			: `${baseUrl}${urlPath.startsWith('/') ? '' : '/'}${urlPath}`;

		const headers = { ...(options.headers || {}) };
		let body = options.body;

		if (options.json !== undefined) {
			headers['Content-Type'] = 'application/json';
			body = JSON.stringify(options.json);
		} else if (options.form !== undefined) {
			headers['Content-Type'] = 'application/x-www-form-urlencoded';
			body = new URLSearchParams(options.form).toString();
		}

		if (jar) {
			const cookieHeader = jar.toHeader();
			if (cookieHeader) {
				headers['Cookie'] = cookieHeader;
			}
		}
		if (restNonce && options.includeNonce !== false && !headers['X-WP-Nonce']) {
			headers['X-WP-Nonce'] = restNonce;
		}

		const res = await fetch(target, {
			method: options.method || 'GET',
			headers,
			body,
			redirect: options.redirect || 'manual',
			signal: AbortSignal.timeout(options.timeoutMs || DEFAULT_REQUEST_TIMEOUT_MS)
		});

		if (jar) {
			jar.ingestResponse(res);
		}

		const text = await res.text();
		let json = null;
		try {
			json = JSON.parse(text);
		} catch {
			// not JSON
		}

		return {
			status: res.status,
			ok: res.ok,
			headers: res.headers,
			text,
			json
		};
	}

	return {
		baseUrl,
		jar,
		restNonce,
		request
	};
}

/**
 * Boot isolated Docker Compose stack (or attach to `--url=...`) and provide helpers.
 */
export async function startHarness(options = {}) {
	const existingUrl = options.url || parseCliUrl();
	let baseUrl = existingUrl;
	let supplierUrl = options.supplierUrl || parseCliSupplierUrl() || (existingUrl ? 'http://127.0.0.1:4000' : '');
	let projectName = '';
	let composeEnv = null;

	const cleanupSignals = [];
	const teardownCompose = () => {
		if (!projectName) return;
		const name = projectName;
		projectName = '';
		try {
			spawnSync('docker', ['compose', '-p', name, 'down', '-v', '--remove-orphans'], {
				cwd: ROOT_DIR,
				env: composeEnv || process.env,
				stdio: 'ignore'
			});
		} catch {
			// ignore
		}
	};

	const stop = async () => {
		for (const { event, fn } of cleanupSignals) {
			process.off(event, fn);
		}
		cleanupSignals.length = 0;
		teardownCompose();
	};

	if (!baseUrl) {
		const wpPort = await getFreePort();
		const supplierPort = await getFreePort();
		baseUrl = `http://127.0.0.1:${wpPort}`;
		supplierUrl = `http://127.0.0.1:${supplierPort}`;
		projectName = `tbtest_${wpPort}`;
		composeEnv = {
			...process.env,
			TB_WP_PORT: String(wpPort),
			TB_SUPPLIER_PORT: String(supplierPort),
			TB_SUPPLIER_WEBHOOK_SECRET: process.env.TB_SUPPLIER_WEBHOOK_SECRET || 'tb-dev-webhook-secret',
			TB_SUPPLIER_API_KEY: process.env.TB_SUPPLIER_API_KEY || 'tb-dev-supplier-key'
		};

		for (const event of ['SIGINT', 'SIGTERM']) {
			const fn = () => {
				teardownCompose();
				process.exit(130);
			};
			process.on(event, fn);
			cleanupSignals.push({ event, fn });
		}

		await runDockerCompose(['-p', projectName, 'up', '-d', '--build'], composeEnv);
	}

	try {
		const health = await waitForHealth(
			baseUrl,
			options.bootTimeoutMs || DEFAULT_BOOT_TIMEOUT_MS,
			projectName,
			composeEnv
		);

		const publicClient = createHttpClient(baseUrl);

		async function loginAsAdmin(username = 'admin', password = 'password') {
			const jar = new CookieJar();
			const anonClient = createHttpClient(baseUrl, jar);

			// 1. Prime test cookie.
			await anonClient.request('/wp-login.php', { method: 'GET' });

			// 2. Authenticate via wp-login.php.
			const loginRes = await anonClient.request('/wp-login.php', {
				method: 'POST',
				form: {
					log: username,
					pwd: password,
					'wp-submit': 'Log In',
					redirect_to: `${baseUrl}/wp-admin/`,
					testcookie: '1'
				},
				redirect: 'manual'
			});

			const hasLoggedInCookie = Array.from(jar.cookies.keys()).some((name) =>
				name.startsWith('wordpress_logged_in_')
			);
			if (!hasLoggedInCookie) {
				throw new Error(`Admin login failed (status=${loginRes.status}). No wordpress_logged_in cookie received.`);
			}

			// 3. Fetch WP REST nonce via admin-ajax.php?action=rest-nonce.
			const nonceRes = await anonClient.request('/wp-admin/admin-ajax.php?action=rest-nonce', {
				method: 'GET',
				redirect: 'manual'
			});
			const restNonce = (nonceRes.text || '').trim();
			if (nonceRes.status !== 200 || !/^[a-f0-9]{6,32}$/i.test(restNonce)) {
				throw new Error(`Failed to fetch REST nonce (status=${nonceRes.status}, body=${nonceRes.text})`);
			}

			return createHttpClient(baseUrl, jar, restNonce);
		}

		return {
			baseUrl,
			supplierUrl,
			health,
			publicClient,
			supplierClient: createHttpClient(supplierUrl),
			loginAsAdmin,
			stop
		};
	} catch (err) {
		await stop();
		throw err;
	}
}
