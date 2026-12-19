// Scenario driver: runs e2e-state.php on the dev box over SSH (uploaded there
// by run-e2e.sh) and returns its JSON. The guard mirrors the shell runners:
// only the dev box, ever.
import { execFileSync } from 'node:child_process';
import { DEV_SSH_HOST, DEV_SSH_USER } from './dev-server.mjs';

const sshKey = process.env.E2E_SSH_KEY;
const sshHost = process.env.E2E_SSH_HOST ?? DEV_SSH_HOST;

export function setState(scenario) {
  if (!sshHost.includes(`${DEV_SSH_USER}@`) || sshHost.includes('account.vpnhood.com')) {
    throw new Error(`REFUSED: state changes only on the dev box, got: ${sshHost}`);
  }
  if (!sshKey) {
    throw new Error('E2E_SSH_KEY is not set — run through run-e2e.sh');
  }

  const password = process.env.E2E_CLIENT_PASSWORD ?? '';
  let output;
  try {
    output = execFileSync('ssh',
      ['-i', sshKey, '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', sshHost,
        `E2E_CLIENT_PASSWORD='${password}' php ~/tmp/e2e-state.php ${scenario}`],
      { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
  } catch (error) {
    // Node's own error quotes the command line, and the password with it
    throw new Error(`e2e-state.php ${scenario} failed: ${error.stderr}`);
  }
  const lastLine = output.trim().split('\n').pop();
  return JSON.parse(lastLine);
}
