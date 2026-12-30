// Run after editing the bundled Mira/Achen client. Fingerprint the whole ESM
// graph so browser caches cannot mix incompatible exports or split Vue instances.
// No bundler or network access is needed. Pass --check to verify without writing.
import { createHash } from 'node:crypto';
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join, posix, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const base = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const root = join(base, 'public/assets/user/xboard/achen-1.4.4');
const view = join(base, 'resources/views/client/builtin.blade.php');
const blade = readFileSync(view, 'utf8');
const check = process.argv.includes('--check');
const scripts = dir => readdirSync(join(root, dir)).filter(f => f.endsWith('.js')).map(f => dir + f);
const files = ['app.css', 'index.html', ...scripts(''), ...scripts('chunks-v2/')].sort();
const linked = new Set(['index.html']);
const content = new Map();
const hash = createHash('sha256');

function rewrite(name, text, version) {
  // Keep the static preview and Blade entry on the same startup/retry logic.
  if (name === 'index.html') {
    for (const tag of ['style', 'script']) {
      const pattern = new RegExp('<' + tag + ' id="theme-startup-' + tag + '">[\\s\\S]*?</' + tag + '>');
      const block = blade.match(pattern)?.[0];
      if (!block || !pattern.test(text)) throw new Error('Missing startup ' + tag);
      const newline = text.includes('\r\n') ? '\r\n' : '\n';
      text = text.replace(pattern, () => block.replace(/\r?\n/g, newline));
    }
  }
  return text.replace(/(["'])((?:\.\.?\/)[\w./-]+\.(?:js|css))(?:\?v=[\w-]*)?\1/g, (_, quote, ref) => {
    const target = posix.join(posix.dirname(name), ref);
    if (!files.includes(target)) throw new Error(name + ' references missing asset ' + ref);
    linked.add(target);
    return quote + ref + '?v=' + version + quote;
  });
}

for (const file of files) {
  const text = readFileSync(join(root, file), 'utf8');
  content.set(file, text);
  hash.update(file).update('\0').update(rewrite(file, text.replace(/\r\n/g, '\n'), '')).update('\0');
}
for (const file of files) {
  if (!linked.has(file)) throw new Error('Unreferenced asset ' + file);
}

const tag = hash.digest('hex').slice(0, 12);
const updated = blade.replace(/(\/app\.(?:css|js)\?v=)[a-z0-9]+-/g, (_, prefix) => prefix + tag + '-');
if (!['js', 'css'].every(ext => updated.includes('/app.' + ext + '?v=' + tag + '-'))) {
  throw new Error('Missing built-in client entry in ' + view);
}
function write(path, old, value) {
  if (old === value) return;
  if (check) throw new Error('Stale asset ' + path + '. Run node scripts/version-builtin-theme.mjs');
  writeFileSync(path, value);
}
for (const [name, text] of content) write(join(root, name), text, rewrite(name, text, tag));
write(view, blade, updated);
console.log(files.length + ' built-in theme files, asset version ' + tag);
