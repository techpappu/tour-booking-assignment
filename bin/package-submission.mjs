import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT = path.resolve(__dirname, '..');
const STAGING = path.join(ROOT, '.tmp', 'pkg');
const ZIP_OUT = path.join(ROOT, 'submission.zip');

const EXCLUDED_DIRS = new Set(['node_modules', '.git', '.tmp']);
const EXCLUDED_EXTENSIONS = new Set(['.pdf', '.log']);
const EXCLUDED_FILES = new Set(['submission.zip']);

const ALLOWED_DEV_STRINGS = new Set([
  'tb-dev-webhook-secret',
  'tb-dev-supplier-key',
  'password123',
]);

const HIGH_RISK_SECRET_PATTERNS = [
  { name: 'Google API Key', regex: /AIza[0-9A-Za-z\-_]{35}/g },
  { name: 'OpenAI/Stripe Key', regex: /\bsk-(?:live|test|proj)?[0-9A-Za-z]{20,}/g },
  { name: 'GitHub PAT', regex: /\bgh[pousr]_[0-9A-Za-z]{36}/g },
  { name: 'AWS Access Key', regex: /\bAKIA[0-9A-Z]{16}\b/g },
  { name: 'Private Key Block', regex: /-----BEGIN [A-Z ]*PRIVATE KEY-----/g },
];

function checkGitTrackedSecrets() {
  try {
    const trackedRaw = execFileSync('git', ['ls-files'], { cwd: ROOT, encoding: 'utf8' });
    const tracked = trackedRaw.split(/\r?\n/).filter(Boolean);
    const forbiddenTracked = tracked.filter((f) => {
      const base = path.basename(f);
      return base === '.env' || /\.(?:pem|key|p12)$/i.test(base);
    });
    if (forbiddenTracked.length > 0) {
      throw new Error(`Forbidden secret files are tracked by Git: ${forbiddenTracked.join(', ')}`);
    }
  } catch (err) {
    if (err.message.startsWith('Forbidden secret files')) {
      throw err;
    }
    console.warn(`[warn] Skipping git ls-files check: ${err.message}`);
  }
}

function shouldInclude(relPath, dirent) {
  const parts = relPath.split(/[\\/]/);
  for (const part of parts) {
    if (EXCLUDED_DIRS.has(part)) return false;
  }
  if (dirent.isDirectory()) return true;
  if (EXCLUDED_FILES.has(dirent.name) && parts.length === 1) return false;
  const ext = path.extname(dirent.name).toLowerCase();
  if (EXCLUDED_EXTENSIONS.has(ext)) return false;
  return true;
}

function copyTree(srcDir, dstDir, relBase = '') {
  const entries = fs.readdirSync(srcDir, { withFileTypes: true });
  let fileCount = 0;

  for (const entry of entries) {
    const relPath = relBase ? path.join(relBase, entry.name) : entry.name;
    if (!shouldInclude(relPath, entry)) continue;

    const srcPath = path.join(srcDir, entry.name);
    const dstPath = path.join(dstDir, entry.name);

    if (entry.isDirectory()) {
      fs.mkdirSync(dstPath, { recursive: true });
      fileCount += copyTree(srcPath, dstPath, relPath);
    } else if (entry.isFile()) {
      fs.mkdirSync(path.dirname(dstPath), { recursive: true });
      fs.copyFileSync(srcPath, dstPath);
      fileCount++;
    }
  }

  return fileCount;
}

function scanStagedTreeForSecrets(dir, relBase = '') {
  const warnings = [];
  const entries = fs.readdirSync(dir, { withFileTypes: true });

  for (const entry of entries) {
    const relPath = relBase ? `${relBase}/${entry.name}` : entry.name;
    const fullPath = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      warnings.push(...scanStagedTreeForSecrets(fullPath, relPath));
      continue;
    }

    const ext = path.extname(entry.name).toLowerCase();
    if (['.png', '.jpg', '.jpeg', '.gif', '.webp', '.woff', '.woff2', '.zip'].includes(ext)) {
      continue;
    }

    const content = fs.readFileSync(fullPath, 'utf8');
    for (const { name, regex } of HIGH_RISK_SECRET_PATTERNS) {
      regex.lastIndex = 0;
      let match;
      while ((match = regex.exec(content)) !== null) {
        if (!ALLOWED_DEV_STRINGS.has(match[0])) {
          warnings.push(`${relPath}: matched ${name}`);
        }
      }
    }
  }

  return warnings;
}

function createZipArchive(stagingDir, zipOut) {
  if (fs.existsSync(zipOut)) {
    fs.rmSync(zipOut, { force: true });
  }

  if (process.platform === 'win32') {
    const psScript = [
      'Add-Type -AssemblyName System.IO.Compression.FileSystem',
      `[System.IO.Compression.ZipFile]::CreateFromDirectory('${stagingDir.replace(/'/g, "''")}', '${zipOut.replace(/'/g, "''")}', [System.IO.Compression.CompressionLevel]::Optimal, $false)`,
    ].join('; ');
    execFileSync('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', psScript], {
      stdio: 'inherit',
    });
  } else {
    execFileSync('zip', ['-r', '-q', zipOut, '.'], {
      cwd: stagingDir,
      stdio: 'inherit',
    });
  }
}

function verifyZipArchive(zipOut) {
  if (process.platform !== 'win32') {
    return [];
  }
  const psScript = [
    'Add-Type -AssemblyName System.IO.Compression.FileSystem',
    `$z = [System.IO.Compression.ZipFile]::OpenRead('${zipOut.replace(/'/g, "''")}')`,
    'try { $z.Entries | ForEach-Object { $_.FullName -replace "\\\\", "/" } } finally { $z.Dispose() }',
  ].join('; ');
  const output = execFileSync('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', psScript], {
    encoding: 'utf8',
    maxBuffer: 10 * 1024 * 1024,
  });
  return output.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
}

function main() {
  console.log('Preparing submission package...');
  checkGitTrackedSecrets();

  if (fs.existsSync(STAGING)) {
    fs.rmSync(STAGING, { recursive: true, force: true });
  }
  fs.mkdirSync(STAGING, { recursive: true });

  try {
    const copiedCount = copyTree(ROOT, STAGING);
    const secretWarnings = scanStagedTreeForSecrets(STAGING);
    if (secretWarnings.length > 0) {
      throw new Error(`Refusing to package suspected real secrets:\n - ${secretWarnings.join('\n - ')}`);
    }

    createZipArchive(STAGING, ZIP_OUT);
    const sizeBytes = fs.statSync(ZIP_OUT).size;
    const entries = verifyZipArchive(ZIP_OUT);
    const entrySet = new Set(entries);

    console.log(`\n[OK] Built ${path.basename(ZIP_OUT)} (${copiedCount} staged files, ${(sizeBytes / 1024).toFixed(1)} KB)`);

    const checklist = [
      { label: 'code/tour-booking/tour-booking.php', ok: entrySet.has('code/tour-booking/tour-booking.php') },
      { label: 'README.md', ok: entrySet.has('README.md') },
      { label: 'RUN.md', ok: entrySet.has('RUN.md') },
      { label: '.env (zip root)', ok: entrySet.has('.env') },
      { label: '.env.example', ok: entrySet.has('.env.example') },
      { label: 'docker-compose.yml', ok: entrySet.has('docker-compose.yml') },
      { label: 'docker/Dockerfile', ok: entrySet.has('docker/Dockerfile') },
      { label: 'mock-supplier/server.mjs', ok: entrySet.has('mock-supplier/server.mjs') },
      { label: 'tests/run-all.mjs', ok: entrySet.has('tests/run-all.mjs') },
      { label: 'fixtures/seed.php', ok: entrySet.has('fixtures/seed.php') },
    ];

    console.log('\nCore package checklist:');
    for (const item of checklist) {
      console.log(`  [${item.ok ? 'PASS' : 'MISS'}] ${item.label}`);
    }

    const transcriptFiles = ['task-0.jsonl', 'task-1.jsonl', 'task-2.jsonl', 'task-3.jsonl'];
    const presentTranscripts = transcriptFiles.filter((f) => entrySet.has(`transcripts/${f}`));
    if (presentTranscripts.length === transcriptFiles.length) {
      console.log('  [PASS] transcripts/task-0..3.jsonl all present');
    } else {
      console.log(
        `  [ACTION NEEDED] transcripts present: ${presentTranscripts.length}/4. Run "node bin/collect-transcripts.mjs" and re-run "node bin/package-submission.mjs".`
      );
    }

    if (entrySet.has('REPO_URL.txt')) {
      console.log('  [PASS] REPO_URL.txt present');
    } else {
      console.log('  [INFO] REPO_URL.txt omitted (optional since code/ is bundled inside archive)');
    }

    const leaked = entries.filter((e) => e.includes('node_modules/') || e.startsWith('.git/') || e.startsWith('.tmp/'));
    if (leaked.length > 0) {
      throw new Error(`Excluded artifacts leaked into zip: ${leaked.slice(0, 5).join(', ')}`);
    }

    const missingRequired = checklist.filter((c) => !c.ok);
    if (missingRequired.length > 0) {
      process.exitCode = 1;
    }
  } finally {
    if (fs.existsSync(STAGING)) {
      fs.rmSync(STAGING, { recursive: true, force: true });
    }
  }
}

main();
