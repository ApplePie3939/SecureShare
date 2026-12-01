import { randomBytes } from 'node:crypto';
import { writeFileSync } from 'node:fs';

const names = ['APP_ENCRYPTION_KEY', 'APP_HMAC_KEY'];
const contents = names.map((name) => name + '=' + randomBytes(32).toString('base64')).join('\n') + '\n';
try {
  writeFileSync(new URL('../.env', import.meta.url), contents, { flag: 'wx', mode: 0o600 });
  console.log('Created .env');
} catch (error) {
  if (error.code !== 'EEXIST') throw error;
  console.log('Existing .env kept');
}
