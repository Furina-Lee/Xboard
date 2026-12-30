// Run with node --experimental-vm-modules. Linking checks the browser imports
// (including pages loaded only after navigation) without executing any browser code.
import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { SourceTextModule } from 'node:vm';

const base = new URL('../public/assets/', import.meta.url);
const client = 'user/xboard/achen-1.4.4/';
const modules = new Map();
for (const dir of ['admin-next/assets/', client, client + 'chunks/', client + 'chunks-v2/']) {
  for (const file of readdirSync(new URL(dir, base)).filter(name => name.endsWith('.js'))) {
    const url = new URL(dir + file, base);
    const module = new SourceTextModule(readFileSync(url, 'utf8'), { identifier: url.href });
    modules.set(fileURLToPath(url), module);
  }
}

function resolveImport(specifier, from) {
  const target = new URL(specifier, from.identifier);
  const module = modules.get(fileURLToPath(target));
  if (!module) throw new Error(from.identifier + ' refers to missing module ' + specifier);
  return module;
}

for (const module of modules.values()) {
  if (module.status !== 'unlinked') continue;
  try {
    await module.link(resolveImport);
  } catch (cause) {
    throw new Error('Cannot link ' + fileURLToPath(module.identifier), {cause});
  }
}
console.log('Linked ' + modules.size + ' browser modules.');
