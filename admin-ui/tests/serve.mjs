// Serve the committed production entry with local test settings only on loopback.
import { createServer } from 'node:http';
import { readFileSync, existsSync } from 'node:fs';
const dir = '../public/assets/admin-next/';
const base = '/assets/admin-next/';
const entry = JSON.parse(readFileSync(dir + 'manifest.json', 'utf8'))['src/main.tsx'];
const html = readFileSync('index.html', 'utf8')
  .replace('/src/main.tsx', base + entry.file)
  .replace('</head>', entry.css.map((css) => `<link rel="stylesheet" fetchpriority="high" data-href="${base}${css}">`).join('') + '</head>');
createServer((req, res) => {
  const url = new URL(req.url, 'http://127.0.0.1');
  if (url.pathname === base) return res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(html);
  const file = url.pathname.slice(base.length);
  if (!url.pathname.startsWith(base) || !/^assets\/[\w.-]+\.(css|js)$/.test(file) || !existsSync(dir + file)) {
    return res.writeHead(404).end();
  }
  res.writeHead(200, { 'Content-Type': file.endsWith('.css') ? 'text/css' : 'text/javascript' }).end(readFileSync(dir + file));
}).listen(4173, '127.0.0.1');
