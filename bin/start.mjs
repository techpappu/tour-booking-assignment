#!/usr/bin/env node
import { spawn, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '..');

function loadEnvFile(envPath) {
  const vars = {};
  if (!fs.existsSync(envPath)) {
    return vars;
  }
  const lines = fs.readFileSync(envPath, 'utf8').split(/\r?\n/);
  for (const rawLine of lines) {
    const line = rawLine.trim();
    if (!line || line.startsWith('#')) continue;
    const eqIndex = line.indexOf('=');
    if (eqIndex <= 0) continue;
    const key = line.slice(0, eqIndex).trim();
    let value = line.slice(eqIndex + 1).trim();
    if (
      (value.startsWith('"') && value.endsWith('"')) ||
      (value.startsWith("'") && value.endsWith("'"))
    ) {
      value = value.slice(1, -1);
    }
    vars[key] = value;
  }
  return vars;
}

function ensureDockerAvailable() {
  const res = spawnSync('docker', ['compose', 'version'], {
    cwd: ROOT_DIR,
    stdio: 'ignore'
  });
  if (res.status !== 0) {
    console.error('[start] Docker Compose v2 (`docker compose`) is required and must be running.');
    process.exit(res.status ?? 1);
  }
}

function main() {
  ensureDockerAvailable();

  const fileEnv = loadEnvFile(path.join(ROOT_DIR, '.env'));
  const env = { ...fileEnv, ...process.env };
  const wpPort = env.TB_WP_PORT || '8080';
  const supplierPort = env.TB_SUPPLIER_PORT || '4000';

  console.log(`[start] Building and starting Docker stack (WordPress=http://127.0.0.1:${wpPort}, Supplier=http://127.0.0.1:${supplierPort})...`);

  const child = spawn('docker', ['compose', 'up', '--build'], {
    cwd: ROOT_DIR,
    stdio: 'inherit',
    env
  });

  const shutdown = () => {
    if (!child.killed) {
      try {
        child.kill('SIGINT');
      } catch {
        // ignore
      }
    }
  };

  process.on('SIGINT', shutdown);
  process.on('SIGTERM', shutdown);

  child.on('exit', (code) => {
    process.exit(code ?? 0);
  });
}

main();
