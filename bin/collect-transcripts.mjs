import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const REPO_ROOT = path.resolve(__dirname, '..');
const BRAIN_ROOT = path.join(os.homedir(), '.gemini', 'antigravity', 'brain');
const OUT_DIR = path.join(REPO_ROOT, 'transcripts');

const SESSIONS = [
  { outName: 'task-0.jsonl', ids: ['e5999ec4-813d-4f79-bd07-9ab448cf287c', '9610307c-996d-4f85-a156-e2decc31729d'] },
  { outName: 'task-1.jsonl', ids: ['5b3819c0-5b09-4a95-9b34-8b5c2e3ec4ae'] },
  { outName: 'task-2.jsonl', ids: ['d3f6a7d4-674d-4e80-8963-d3ff5cda411e'] },
  { outName: 'task-3.jsonl', ids: ['63476a15-9f85-4394-8319-05d271392cb9'] },
];

const SECRET_PATTERNS = [
  ['Google API Key', /AIza[0-9A-Za-z\-_]{35}/g],
  ['OpenAI/Stripe Key', /\bsk-(?:live|test|proj)?[0-9A-Za-z]{20,}/g],
  ['GitHub PAT', /\bgh[pousr]_[0-9A-Za-z]{36}/g],
  ['AWS Access Key', /\bAKIA[0-9A-Z]{16}\b/g],
  ['Private Key Block', /-----BEGIN [A-Z ]*PRIVATE KEY-----/g],
];

fs.mkdirSync(OUT_DIR, { recursive: true });

const LEGACY_EXTRAS = ['browser-research.jsonl', 'coordinator.jsonl'];
for (const extra of LEGACY_EXTRAS) {
  const extraPath = path.join(OUT_DIR, extra);
  if (fs.existsSync(extraPath)) {
    fs.rmSync(extraPath, { force: true });
    console.log(`[CLEAN] Removed ${extra} (keeping one file per task: task-0..3.jsonl)`);
  }
}

function tryCollectSession(sessionId, destPath) {
  const sessionRoot = path.join(BRAIN_ROOT, sessionId);
  const logDir = path.join(sessionRoot, '.system_generated', 'logs');
  const fullLog = path.join(logDir, 'transcript_full.jsonl');
  const compactLog = path.join(logDir, 'transcript.jsonl');
  const chunksFullDir = path.join(logDir, 'chunks', 'transcript_full');
  const chunksCompactDir = path.join(logDir, 'chunks', 'transcript');

  if (fs.existsSync(fullLog)) {
    fs.copyFileSync(fullLog, destPath);
    return `transcript_full.jsonl (${sessionId})`;
  }
  if (fs.existsSync(compactLog)) {
    fs.copyFileSync(compactLog, destPath);
    return `transcript.jsonl (${sessionId})`;
  }
  const fullCount = tryConcatChunks(chunksFullDir, destPath);
  if (fullCount) {
    return `chunks/transcript_full (${fullCount} chunk(s), ${sessionId})`;
  }
  const compactCount = tryConcatChunks(chunksCompactDir, destPath);
  if (compactCount) {
    return `chunks/transcript (${compactCount} chunk(s), ${sessionId})`;
  }
  return null;
}

function tryConcatChunks(chunksDir, destPath) {
  if (!fs.existsSync(chunksDir)) return false;
  const files = fs
    .readdirSync(chunksDir, { withFileTypes: true })
    .filter((d) => d.isFile() && d.name.endsWith('.jsonl'))
    .map((d) => d.name)
    .sort();
  if (files.length === 0) return false;

  const parts = files.map((name) => fs.readFileSync(path.join(chunksDir, name)));
  fs.writeFileSync(destPath, Buffer.concat(parts));
  return files.length;
}

let copied = 0;
for (const { outName, ids } of SESSIONS) {
  const dest = path.join(OUT_DIR, outName);

  let sourceDesc = null;
  for (const sessionId of ids) {
    sourceDesc = tryCollectSession(sessionId, dest);
    if (sourceDesc) break;
  }

  if (!sourceDesc) {
    console.warn(`[WARN] Missing log for ${outName} (tried: ${ids.join(', ')})`);
    continue;
  }

  const bytes = fs.statSync(dest).size;
  console.log(`[OK] ${outName} <- ${sourceDesc} (${bytes.toLocaleString()} bytes)`);
  copied++;

  const content = fs.readFileSync(dest, 'utf8');
  for (const [label, regex] of SECRET_PATTERNS) {
    regex.lastIndex = 0;
    const matches = content.match(regex);
    if (matches && matches.length > 0) {
      console.warn(`[WARN] Potential ${label} matched in ${outName} (${matches.length} hit(s)). Inspect before uploading!`);
    }
  }
}

console.log(`\nCollected ${copied}/${SESSIONS.length} transcript file(s) into ${OUT_DIR}`);
console.log('Next step: run "node bin/package-submission.mjs" to rebuild submission.zip.');
