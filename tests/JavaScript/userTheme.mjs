import { readFileSync } from 'node:fs';

const root = new URL('../../public/assets/user/xboard/achen-1.4.4/', import.meta.url);
const index = readFileSync(new URL('index.html', root), 'utf8');
const version = index.match(/app\.js\?v=([0-9a-f]{12})"/)?.[1];
if (!version) throw new Error('Missing theme version');

export function themeModule(name) {
  return import(new URL('chunks-v2/' + name + '?v=' + version, root));
}
