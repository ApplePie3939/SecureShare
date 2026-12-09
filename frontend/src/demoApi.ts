import { demoShareUrl, sampleToken } from './demoShare';

type Share = {
  id: number;
  token: string;
  expiresAt: number;
  limit: number | null;
  downloads: number;
  revoked: boolean;
};

type State = { registeredAt: number | null; shares: Share[] };

const storageKey = 'secureshare.demo.v1';
const day = 86400_000;
const sampleName = 'SecureShareサンプル.txt';
const sampleContent = 'SecureShare のデモへようこそ。\nこのサンプルファイルをプレビューして、ダウンロードまでお試しいただけます。\n';
const sampleBytes = new TextEncoder().encode(sampleContent).length;
const fixedShare: Share = {
  id: 0, token: sampleToken, expiresAt: Date.now() + 7 * day, limit: null, downloads: 0, revoked: false,
};

function readState(): State {
  const saved = localStorage.getItem(storageKey);
  if (saved !== null) {
    try {
      const state = JSON.parse(saved);
      if (state && (state.registeredAt === null || Number.isFinite(state.registeredAt)) && Array.isArray(state.shares)) {
        return state;
      }
    } catch {
      // The versioned demo state can be recreated from the bundled sample.
    }
  }
  return { registeredAt: null, shares: [] };
}

function saveState(state: State): void {
  localStorage.setItem(storageKey, JSON.stringify(state));
}

function json(data: object, status = 200): Response {
  return Response.json({ data }, { status });
}

function error(status: number, code: string, message: string): Response {
  return Response.json({ error: { code, message } }, { status });
}

function body(options?: RequestInit): Record<string, unknown> {
  return typeof options?.body === 'string' ? JSON.parse(options.body) : {};
}

function shareStatus(share: Share) {
  if (share.revoked) return 'revoked';
  if (share.expiresAt <= Date.now()) return 'expired';
  if (share.limit !== null && share.downloads >= share.limit) return 'limit_reached';
  return 'active';
}

function sharePayload(share: Share) {
  return {
    id: share.id,
    expires_at: new Date(share.expiresAt).toISOString(),
    download_limit: share.limit,
    download_count: share.downloads,
    status: shareStatus(share),
    password_required: false,
  };
}

function filePayload(registeredAt: number) {
  return {
    id: 1, name: sampleName, size_bytes: sampleBytes, extension: 'txt', created_at: new Date(registeredAt).toISOString(),
  };
}

function shareResponse(route: string, state: State, options?: RequestInit): Response {
  const resolving = route === '/public/shares/resolve' && options?.method === 'POST';
  const token = resolving ? body(options).token : new Headers(options?.headers).get('X-Share-Context');
  const share = token === sampleToken ? fixedShare : state.shares.find((record) => record.token === token);
  if (!share || shareStatus(share) !== 'active') {
    return error(410, 'PUBLIC_UNAVAILABLE', 'このデモリンクは利用できません。');
  }
  if (resolving || route === '/public/shares/current') {
    return Response.json({ data: {
      ...sharePayload(share), file_name: sampleName, size_bytes: sampleBytes, mime_type: 'text/plain',
      previewable: true, unlocked: true,
    } }, { headers: { 'X-Share-Context': share.token } });
  }
  if (route === '/public/shares/download' && share.limit !== null) {
    share.downloads++;
    saveState(state);
  }
  return new Response(sampleContent, { headers: { 'Content-Type': 'text/plain; charset=UTF-8' } });
}

function respond(path: string, options?: RequestInit): Response {
  const url = new URL(path, window.location.origin);
  const method = options?.method ?? 'GET';
  const route = `${method} ${url.pathname}`;
  if (route === 'GET /csrf' || route === 'GET /public/csrf') return json({ token: 'demo' });
  const state = readState();

  switch (route) {
    case 'GET /files': {
      const term = (url.searchParams.get('q') ?? '').toLowerCase();
      const files = state.registeredAt !== null && sampleName.toLowerCase().includes(term)
        ? [filePayload(state.registeredAt)] : [];
      return Response.json({ data: files, meta: { total_pages: files.length } });
    }
    case 'GET /files/usage':
      return json({ used_bytes: state.registeredAt === null ? 0 : sampleBytes, limit_bytes: 1024 ** 3 });
    case 'POST /files':
      state.registeredAt ??= Date.now();
      saveState(state);
      return json(filePayload(state.registeredAt), 201);
    case 'DELETE /files/1':
      saveState({ registeredAt: null, shares: [] });
      return new Response(null, { status: 204 });
    case 'GET /files/1/shares':
      return json(state.shares.map(sharePayload).reverse());
    case 'POST /files/1/shares': {
      if (state.registeredAt === null) return error(404, 'NOT_FOUND', 'サンプルを登録してください。');
      const { expires_in_days: days, download_limit: limit } = body(options);
      if (typeof days !== 'number' || ![1, 3, 7, 14, 30].includes(days) ||
          !(limit === null || limit === 1 || limit === 3 || limit === 5)) {
        return error(422, 'BAD_INPUT', '共有設定を確認してください。');
      }
      const share: Share = {
        id: (state.shares.at(-1)?.id ?? 0) + 1, token: crypto.randomUUID(), expiresAt: Date.now() + days * day,
        limit, downloads: 0, revoked: false,
      };
      state.shares.push(share);
      saveState(state);
      return json({ ...sharePayload(share), token: share.token, share_url: demoShareUrl(share.token) }, 201);
    }
    case 'POST /public/shares/resolve':
    case 'GET /public/shares/current':
    case 'GET /public/shares/preview':
    case 'GET /public/shares/download':
      return shareResponse(url.pathname, state, options);
  }

  const revoke = /^POST \/shares\/(\d+)\/revoke$/.exec(route);
  const share = revoke && state.shares.find((record) => record.id === Number(revoke[1]));
  if (share) {
    share.revoked = true;
    saveState(state);
    return json(sharePayload(share));
  }
  return error(404, 'NOT_FOUND', 'デモで利用できる操作を選択してください。');
}

export async function demoRequest(path: string, options?: RequestInit): Promise<Response> {
  const run = () => {
    options?.signal?.throwIfAborted();
    return respond(path, options);
  };
  return navigator.locks ? navigator.locks.request(storageKey, run) : run();
}
