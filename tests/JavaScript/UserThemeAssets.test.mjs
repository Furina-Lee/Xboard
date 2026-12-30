import { test } from 'node:test';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

test('both built-in theme entry points and their module preloads use the current asset version', () => {
  const script = fileURLToPath(new URL('../../scripts/version-builtin-theme.mjs', import.meta.url));
  execFileSync(process.execPath, [script, '--check']);
});

test('admin and client pages can link every static import without executing browser code', () => {
  const script = fileURLToPath(new URL('../../scripts/check-browser-modules.mjs', import.meta.url));
  const flags = process.allowedNodeEnvironmentFlags.has('--experimental-vm-modules') ? ['--experimental-vm-modules'] : [];
  execFileSync(process.execPath, [...flags, script], { stdio: 'pipe' });
});
