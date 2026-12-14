// Node's watch mode reruns this entry point when a PHP or JavaScript file changes.
import { spawnSync } from 'node:child_process';

const result = spawnSync(process.execPath, [process.env.npm_execpath, 'run', 'lint:all'], {
    stdio: 'inherit',
});
process.exitCode = result.status ?? 1;
