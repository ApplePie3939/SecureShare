import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError, data, message, post } from './api';
import { ConfirmAction } from './ConfirmAction';

export function AccountSettings({ onExpired }: { onExpired: () => void }) {
  const [remaining, setRemaining] = useState<number>();
  const [codes, setCodes] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [loadAttempt, retry] = useState(0);
  const [confirmReplace, setConfirmReplace] = useState(false);
  const [error, setError] = useState('');
  const form = useRef<HTMLFormElement>(null);
  const issuedHeading = useRef<HTMLHeadingElement>(null);

  useEffect(() => {
    const controller = new AbortController();
    void data<{ recovery_codes_remaining: number }>('/auth/me', { signal: controller.signal })
      .then((user) => {
        if (!controller.signal.aborted) setRemaining(user.recovery_codes_remaining);
      })
      .catch((error: unknown) => {
        if (controller.signal.aborted) return;
        if (error instanceof ApiError && error.status === 401) onExpired();
        else setError(message(error));
      })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [loadAttempt, onExpired]);
  useEffect(() => { issuedHeading.current?.focus(); }, [codes]);

  async function issue() {
    const element = form.current;
    if (!element || busy) return;
    const fields = new FormData(element);
    setBusy(true);
    setError('');
    try {
      const response = await post('/auth/recovery-codes', { password: fields.get('password'), totp_code: fields.get('totp_code') });
      const { data: { codes } }: { data: { codes: string[] } } = await response.json();
      setRemaining(codes.length);
      setCodes(codes);
    } catch (error) {
      if (error instanceof ApiError && error.status === 401 && error.code !== 'REAUTH_FAILED') onExpired();
      else setError(message(error));
    } finally {
      element.reset();
      setBusy(false);
    }
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    if (remaining === 0) void issue();
    else {
      setError('');
      setConfirmReplace(true);
    }
  }

  return (
    <section className="card recovery-settings" aria-labelledby="recovery-settings-heading">
      <h2 id="recovery-settings-heading">復旧コード</h2>
      {loading && <p role="status">読み込み中…</p>}
      {error && <p className="notice error" role="alert">{error}</p>}
      {!loading && remaining === undefined && <button onClick={() => { setError(''); setLoading(true); retry(loadAttempt + 1); }}>
        再試行
      </button>}
      {remaining !== undefined && <>
        <dl className="details recovery-details">
          <div><dt>TOTP認証</dt><dd>有効</dd></div>
          <div><dt>未使用のコード</dt><dd>{remaining}個</dd></div>
        </dl>
        {codes.length > 0 ? (
          <div className="issued">
            <h3 tabIndex={-1} ref={issuedHeading}>発行した復旧コード</h3>
            <p>各コードは一度だけ使用できます。この画面を閉じる前に安全な場所に保存してください。</p>
            <ol className="recovery-codes">
              {codes.map((code) => <li key={code}><code>{code}</code></li>)}
            </ol>
            <button type="button" onClick={() => setCodes([])}>閉じる</button>
          </div>
        ) : (
          <form className="form" ref={form} onSubmit={submit}>
            <p>認証アプリを使えないときに備えて、復旧コードを10個発行できます。</p>
            <label>パスワード<input name="password" type="password" autoComplete="current-password" disabled={busy} required /></label>
            <label>認証アプリのコード<input name="totp_code" inputMode="numeric" autoComplete="one-time-code"
              aria-describedby="recovery-totp-help" pattern="[0-9]{6}" maxLength={6} disabled={busy} required /></label>
            <p className="muted small" id="recovery-totp-help">ログイン直後は、認証アプリに次のコードが表示されるまでお待ちください。</p>
            <button className="primary" disabled={busy}>
              {busy ? '発行中…' : remaining > 0 ? '復旧コードを再発行' : '復旧コードを発行'}
            </button>
          </form>
        )}
      </>}
      {confirmReplace && <ConfirmAction title="復旧コードを再発行しますか？" action="再発行する"
        onConfirm={issue} onClose={() => setConfirmReplace(false)} onExpired={onExpired}>
        保存済みの復旧コードはすべて無効になります。
      </ConfirmAction>}
    </section>
  );
}
