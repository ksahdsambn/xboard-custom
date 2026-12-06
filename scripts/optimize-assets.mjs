#!/usr/bin/env node
// Asset optimizer for theme/XboardCustom (no dependencies).
//  1. compacts the pretty-printed i18n payload in i18n-extra.js (idempotent, drops BOM/CRLF)
//  2. regenerates precompressed .gz/.br siblings for nginx gzip_static / brotli_static
// Usage: node scripts/optimize-assets.mjs [--check]
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'theme', 'XboardCustom', 'assets');
const check = process.argv.includes('--check');
let dirty = false;

function compactI18n(file) {
  let src = fs.readFileSync(file, 'utf8').replace(/^\uFEFF/, '').replace(/\r\n/g, '\n');
  const start = src.indexOf('var payload = {');
  const end = src.indexOf('};\n', start);
  if (start < 0 || end < 0) throw new Error('i18n payload markers not found');
  const open = start + 'var payload = '.length;
  const json = src.slice(open, end + 1);
  const compact = JSON.stringify(JSON.parse(json));
  const next = src.slice(0, open) + compact + src.slice(end + 1);
  return next;
}

function write(file, content) {
  const current = fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : '';
  if (current === content) return;
  dirty = true;
  if (!check) fs.writeFileSync(file, content);
}

// a corrupt or truncated sibling counts as stale instead of aborting the run
function inflatesTo(inflate, target, data) {
  try {
    return inflate(fs.readFileSync(target)).equals(data);
  } catch {
    return false;
  }
}

function precompress(file) {
  const data = fs.readFileSync(file);
  const gz = zlib.gzipSync(data, { level: 9 });
  const br = zlib.brotliCompressSync(data, { params: { [zlib.constants.BROTLI_PARAM_QUALITY]: 11, [zlib.constants.BROTLI_PARAM_SIZE_HINT]: data.length } });
  for (const [ext, buf, inflate] of [['.gz', gz, zlib.gunzipSync], ['.br', br, zlib.brotliDecompressSync]]) {
    const target = file + ext;
    const exists = fs.existsSync(target);
    // --check only flags stale files; missing ones are generated at deploy time (see PR notes)
    const stale = exists ? !inflatesTo(inflate, target, data) : !check;
    if (stale) {
      dirty = true;
      if (!check) fs.writeFileSync(target, buf);
    }
  }
}

const i18n = path.join(root, 'i18n-extra.js');
write(i18n, compactI18n(i18n));
for (const name of ['umi.js', 'i18n-extra.js', 'wallet-center.js', 'wallet-center.css', 'theme-polish.css']) {
  precompress(path.join(root, name));
}

if (check && dirty) {
  console.error('assets are not optimized; run: node scripts/optimize-assets.mjs');
  process.exit(1);
}
console.log(dirty ? 'assets optimized' : 'assets already optimized');
