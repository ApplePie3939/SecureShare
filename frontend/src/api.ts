export class ApiError extends Error {
  constructor(public status: number, public code: string, message: string, public requestId?: string) {
    super(message);
  }
}

export async function request(path: string, options?: RequestInit) {
  const response = import.meta.env.MODE === 'demo'
    ? await (await import('./demoApi')).demoRequest(path, options)
    : await fetch('/api/v1' + path, { ...options, cache: 'no-store' });
  if (!response.ok) {
    const body = await response.json().catch(() => null);
    const error = body?.error;
    throw new ApiError(response.status, error?.code ?? 'HTTP_ERROR',
      error?.message ?? 'サーバーに接続できませんでした。', error?.request_id);
  }
  return response;
}

export async function data<T>(path: string, options?: RequestInit): Promise<T> {
  return (await (await request(path, options)).json()).data;
}

async function mutate(method: 'POST' | 'DELETE', path: string, body?: Record<string, unknown> | FormData, context?: string) {
  const publicRoute = path.startsWith('/public/');
  const csrf = await data<{ token: string }>(publicRoute ? '/public/csrf' : '/csrf');
  const headers = new Headers({ 'X-CSRF-Token': csrf.token });
  if (context) headers.set('X-Share-Context', context);
  if (body instanceof FormData) return request(path, { method, headers, body });
  if (body) headers.set('Content-Type', 'application/json');
  return request(path, { method, headers, body: body && JSON.stringify(body) });
}

export function post(path: string, body?: Record<string, unknown> | FormData, context?: string) {
  return mutate('POST', path, body, context);
}

export function remove(path: string) {
  return mutate('DELETE', path);
}

export function message(error: unknown): string {
  if (error instanceof ApiError) {
    return error.status >= 500 && error.requestId ? error.message + '（問い合わせID ' + error.requestId + '）' : error.message;
  }
  return '通信に失敗しました。接続を確認して、もう一度お試しください。';
}
