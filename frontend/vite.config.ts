import { defineConfig } from 'vite';
import basicSsl from '@vitejs/plugin-basic-ssl';

const proxy = { '/api/v1': 'http://127.0.0.1:8080' };
const headers = {
  'Referrer-Policy': 'no-referrer',
  'X-Content-Type-Options': 'nosniff',
  'Permissions-Policy': 'camera=(), microphone=(), geolocation=()',
  'Content-Security-Policy': "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' blob:; connect-src 'self' wss://localhost:5173; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'",
};

export default defineConfig(({ mode }) => {
  const demo = mode === 'demo';
  const local = { host: 'localhost', port: demo ? 5174 : 5173, strictPort: true, proxy: demo ? {} : proxy, headers };
  return {
    base: demo ? '/SecureShare/' : '/',
    build: { outDir: demo ? 'dist-demo' : 'dist' },
    plugins: [basicSsl({ domains: ['localhost'] })],
    server: local,
    preview: local,
  };
});
