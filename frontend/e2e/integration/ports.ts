import { execFileSync } from 'node:child_process';

/** Kills whatever listens on a port WE chose for this stack (php -S may outlive the artisan serve parent PID). */
export function killPort(port: number): void {
  try {
    const out = execFileSync('netstat', ['-ano', '-p', 'tcp'], { encoding: 'utf8' });
    for (const line of out.split(/\r?\n/)) {
      if (line.includes(`127.0.0.1:${port} `) && line.includes('LISTENING')) {
        const pid = Number(line.trim().split(/\s+/).pop());
        if (pid) execFileSync('taskkill', ['/PID', String(pid), '/T', '/F'], { stdio: 'ignore' });
      }
    }
  } catch { /* nothing listening */ }
}
