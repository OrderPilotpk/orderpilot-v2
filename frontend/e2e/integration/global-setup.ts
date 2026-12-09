import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import { artisan, BACKEND_DIR, FRONTEND_DIR, REPO, spawnBackend, STATE_FILE, waitHttp, writeState, type State } from './harness';

/**
 * Builds the integrated stack once for the whole run: disposable SQLite file, migrations, the integration seeder (real services),
 * `php artisan serve`, the dashboard Vite server and a storefront (webui) Vite server. Ports default to 18101/18102/18103 (override with
 * INT_BACKEND_PORT / INT_FRONTEND_PORT / INT_WEBUI_PORT); a busy port fails the run instead of silently reusing someone else's server.
 */
const free = (port: number) => new Promise<boolean>((resolve) => {
  const s = net.createServer();
  s.once('error', () => resolve(false));
  s.once('listening', () => s.close(() => resolve(true)));
  s.listen(port, '127.0.0.1');
});

export default async function globalSetup(): Promise<void> {
  const backendPort = Number(process.env.INT_BACKEND_PORT ?? 18101);
  const frontendPort = Number(process.env.INT_FRONTEND_PORT ?? 18102);
  const webuiPort = Number(process.env.INT_WEBUI_PORT ?? 18103);
  for (const p of [backendPort, frontendPort, webuiPort]) {
    if (!(await free(p))) throw new Error(`Port ${p} is busy; set INT_BACKEND_PORT / INT_FRONTEND_PORT / INT_WEBUI_PORT`);
  }
  const stamp = Date.now();
  const dbFile = path.join(os.tmpdir(), `oi-integration-${stamp}.sqlite`);
  fs.writeFileSync(dbFile, '');
  const tag = `i${String(stamp).slice(-6)}`;
  const password = `Int-${stamp.toString(36)}-Pw1!`;
  const state: State = {
    dbFile, password, tag, adminEmail: `verifier-${tag}@example.test`, backendPort, frontendPort, webuiPort,
    backendPid: 0, frontendPid: 0, webuiPid: 0, backendEnv: {}, seeded: {},
  };
  fs.rmSync(path.join(os.tmpdir(), 'oi-integration-logins.json'), { force: true });

  artisan(['migrate', '--force'], {}, state);
  const out = path.join(os.tmpdir(), `oi-seed-${stamp}.json`);
  artisan(['dev:seed-monthly-integration', `--password=${password}`, `--tag=${tag}`, `--out=${out}`], {}, state);
  artisan(['dev:seed-monthly-onboarding'], {}, state);          // the public plan the sign-up offers
  state.seeded = JSON.parse(fs.readFileSync(out, 'utf8'));

  state.backendPid = spawnBackend(state);
  await waitHttp(`http://127.0.0.1:${backendPort}/api/v1/public/onboarding-config`);

  const logOf = (n: string) => fs.openSync(path.join(os.tmpdir(), `oi-${n}-${stamp}.log`), 'a');
  const dash = spawn(process.execPath, [path.join(FRONTEND_DIR, 'node_modules/vite/bin/vite.js'), '--strictPort', '--host', '127.0.0.1'], {
    cwd: FRONTEND_DIR, windowsHide: true, stdio: ['ignore', logOf('dashboard'), logOf('dashboard')],
    env: { ...process.env, VITE_DEV_PORT: String(frontendPort), VITE_PROXY_TARGET: `http://127.0.0.1:${backendPort}` },
  });
  dash.unref();
  state.frontendPid = dash.pid!;

  // The storefront resolves its restaurant from VITE_STOREFRONT_SLUG on localhost: serve the expired one.
  const web = spawn(process.execPath, [path.join(REPO, 'webui/node_modules/vite/bin/vite.js'), '--port', String(webuiPort), '--strictPort', '--host', '127.0.0.1'], {
    cwd: path.join(REPO, 'webui'), windowsHide: true, stdio: ['ignore', logOf('webui'), logOf('webui')],
    env: { ...process.env, VITE_STOREFRONT_SLUG: String(state.seeded.expired.slug), VITE_API_URL: `http://127.0.0.1:${backendPort}/api/v1/storefront` },
  });
  web.unref();
  state.webuiPid = web.pid!;
  writeState(state);
  await waitHttp(`http://127.0.0.1:${frontendPort}/login`, 90_000);
  await waitHttp(`http://127.0.0.1:${webuiPort}/`, 90_000);
  process.env.INT_STATE = STATE_FILE;
  void BACKEND_DIR; void execFileSync;
}
