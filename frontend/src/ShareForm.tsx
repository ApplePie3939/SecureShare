import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError, data, message, post } from './api';
import { date } from './format';

type Share = {
  id: number;
  expires_at: string;
  download_limit: number | null;
  download_count: number;
  status: 'active' | 'expired' | 'revoked' | 'limit_reached';
  password_required: boolean;
};

const statuses = { active: '有効', expired: '期限切れ', revoked: '停止中', limit_reached: '回数上限に到達' };

export function ShareForm({ file, onClose, onExpired }: {
  file: { id: number; name: string }; onClose: () => void; onExpired: () => void;
}) {
  const [shares, setShares] = useState<Share[]>();
  const [link, setLink] = useState('');
  const [error, setError] = useState('');
  const [historyError, setHistoryError] = useState('');
  const [copyStatus, setCopyStatus] = useState('');
  const [busy, setBusy] = useState(false);
  const urlInput = useRef<HTMLInputElement>(null);
  const panel = useRef<HTMLElement>(null);
  const path = '/files/' + file.id + '/shares';

  useEffect(() => { panel.current?.focus(); }, []);

  useEffect(() => {
    const controller = new AbortController();
    void data<Share[]>(path, { signal: controller.signal }).then((result) => {
      if (!controller.signal.aborted) setShares((existing) => existing ?? result);
    }).catch((failure: unknown) => {
      if (controller.signal.aborted) return;
      if (failure instanceof ApiError && failure.status === 401) onExpired();
      else setHistoryError(message(failure));
    });
    return () => controller.abort();
  }, [path, onExpired]);

  async function create(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    const element = event.currentTarget;
    const form = new FormData(element);
    const expires = Number(form.get('expires'));
    const limit = form.get('limit');
    const password = String(form.get('password') ?? '');
    setBusy(true);
    setError('');
    setCopyStatus('');
    try {
      const response = await post(path, {
        expires_in_days: expires,
        download_limit: limit === '' ? null : Number(limit),
        password: password || null,
      });
      const { data: created }: { data: Share & { share_url: string } } = await response.json();
      setLink(created.share_url);
      setShares((previous) => [created, ...(previous ?? [])]);
      const input = element.elements.namedItem('password');
      if (input instanceof HTMLInputElement) input.value = '';
    } catch (failure) {
      if (failure instanceof ApiError && failure.status === 401) onExpired();
      else setError(message(failure));
    } finally {
      setBusy(false);
    }
  }

  async function copy() {
    try {
      await navigator.clipboard.writeText(link);
      setCopyStatus('リンクをコピーしました。');
    } catch {
      urlInput.current?.focus();
      urlInput.current?.select();
      setCopyStatus('選択したリンクをコピーしてください。');
    }
  }

  return (
    <aside ref={panel} tabIndex={-1} className="card share-panel" aria-labelledby="share-heading">
      <div className="section-heading"><h2 id="share-heading">共有設定</h2><button onClick={onClose} disabled={busy}>閉じる</button></div>
      <p className="filename muted">{file.name}</p>
      <form onSubmit={create} className="form share-options">
        <div className="form-row">
          <label>有効期限<select name="expires" defaultValue="7">
            {[1, 3, 7, 14, 30].map((days) => <option key={days} value={days}>{days}日間</option>)}
          </select></label>
          <label>ダウンロード回数<select name="limit" defaultValue="">
            <option value="">無制限</option>
            {[1, 3, 5].map((limit) => <option key={limit} value={limit}>{limit}回</option>)}
          </select></label>
        </div>
        <label>共有パスワード（任意）<input name="password" type="password" autoComplete="new-password" minLength={8}
          maxLength={256} aria-describedby="password-hint" /></label>
        <p id="password-hint" className="muted small">設定する場合は8〜128文字</p>
        {error && <p className="notice error" role="alert">{error}</p>}
        <button className="primary" disabled={busy}>{busy ? 'リンクを作成中…' : '共有リンクを作成'}</button>
      </form>
      {link && <section className="issued">
        <label>発行した共有リンク<input ref={urlInput} value={link} readOnly onClick={(event) => event.currentTarget.select()} /></label>
        <button type="button" onClick={copy}>リンクをコピー</button>
        <p className="muted small">この画面を閉じる前にリンクをコピーしてください。</p>
        {copyStatus && <p className="notice success" role="status">{copyStatus}</p>}
      </section>}
      {historyError && <p className="notice error" role="alert">{historyError}</p>}
      {shares && shares.length > 0 && <section className="history">
        <h3>発行済みの共有</h3>
        <ul>{shares.map((share) => <li key={share.id}>
          <strong>{statuses[share.status]}</strong>
          <span>{date(share.expires_at)} まで</span>
          <span>{share.download_limit === null ? '無制限' : share.download_count + ' / ' + share.download_limit + '回'}
            {share.password_required ? ' · パスワード付き' : ''}</span>
        </li>)}</ul>
      </section>}
    </aside>
  );
}
