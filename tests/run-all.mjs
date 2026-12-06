#!/usr/bin/env node
import { spawn } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseCliSupplierUrl, parseCliUrl, startHarness } from './lib/harness.mjs';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '..');

function runScript(scriptRelPath, baseUrl, supplierUrl) {
	return new Promise((resolve, reject) => {
		const args = [path.join(ROOT_DIR, scriptRelPath), `--url=${baseUrl}`];
		if (supplierUrl) {
			args.push(`--supplier-url=${supplierUrl}`);
		}
		const child = spawn(process.execPath, args, {
			cwd: ROOT_DIR,
			stdio: 'inherit',
			env: process.env
		});
		child.on('error', reject);
		child.on('exit', (code) => {
			if (code === 0) resolve();
			else reject(new Error(`${scriptRelPath} exited with code ${code}`));
		});
	});
}

async function main() {
	const existingUrl = parseCliUrl();
	const existingSupplierUrl = parseCliSupplierUrl();

	let harness = null;
	let baseUrl = existingUrl;
	let supplierUrl = existingSupplierUrl;

	if (!baseUrl) {
		console.log('[run-all] Booting clean Docker WordPress + MySQL + WooCommerce + Mock Supplier instance...');
		harness = await startHarness();
		baseUrl = harness.baseUrl;
		supplierUrl = harness.supplierUrl;
		console.log(`[run-all] Environment ready: WP=${baseUrl} | Supplier=${supplierUrl}`);
	}

	const suites = [
		'tests/task-0.test.mjs',
		'tests/task-1.test.mjs',
		'tests/task-2.test.mjs',
		'tests/task-3.test.mjs'
	];

	try {
		for (const suite of suites) {
			console.log(`\n==================== ${suite} ====================`);
			await runScript(suite, baseUrl, supplierUrl);
		}
		console.log('\n[run-all] ALL 4 SUITES PASSED.');
	} finally {
		if (harness) {
			await harness.stop();
		}
	}
}

main().catch((err) => {
	console.error('[run-all] FAILED:', err.message);
	process.exit(1);
});
