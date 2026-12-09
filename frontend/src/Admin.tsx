import { useCallback, useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError, data, message, post, remove, request } from './api';
import { bytes, date } from './format';
import { ShareForm } from './ShareForm';
import { ConfirmAction } from './ConfirmAction';
import { AccessLogs } from './AccessLogs';
import { AccountSettings } from './AccountSettings';

type User = { email: string };
type RecordFile = { id: number; name: string; size_bytes: number; extension: string; created_at: string };
type FileList = { data: RecordFile[]; meta: { total_pages: number } };
type Usage = { used_bytes: number; limit_bytes: number };
type State = 'loading' | 'guest' | 'mfa_pending' | 'authenticated' | 'unreachable';
type AdminView = 'files' | 'logs' | 'settings';
type Account = {
  email: string;
  logout: () => Promise<void>;
  logoutBusy: boolean;
  logoutError: string;
  onExpired: () => void;
};
const viewTitles = { files: 'ファイル管理', logs: 'アクセス履歴', settings: 'アカウント・認証設定' };
const demo = import.meta.env.MODE === 'demo';

export function Admin({ view }: { view: AdminView }) {
  const [state, setState] = useState<State>('loading');
  const [user, setUser] = useState<User>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [useRecovery, setUseRecovery] = useState(false);
  const [mfaDeadline, setMfaDeadline] = useState(0);
  const mfaInput = useRef<HTMLInputElement>(null);
  const onExpired = useCallback(() => {
    setUser(undefined);
    setError('セッションの有効期限が切れました。再度ログインしてください。');
    setState('guest');
  }, []);
  const expireMfa = useCallback(() => {
    setError('認証の有効期限が切れました。再度ログインしてください。');
    setState('guest');
  }, []);

  const refresh = useCallback(async () => {
    try {
      setUser(await data<User>('/auth/me'));
      setState('authenticated');
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        setState('guest');
      } else {
        setError(message(error));
        setState('unreachable');
      }
    }
  }, []);
  useEffect(() => { void refresh(); }, [refresh]);
  useEffect(() => {
    if (state !== 'mfa_pending') return;
    const timer = window.setTimeout(expireMfa, Math.max(0, mfaDeadline - Date.now()));
    return () => window.clearTimeout(timer);
  }, [state, mfaDeadline, expireMfa]);
  useEffect(() => { mfaInput.current?.focus(); }, [state, useRecovery]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setBusy(true);
    setError('');
    try {
      if (state === 'guest') {
        await post('/auth/login', { email: form.get('email'), password: form.get('password') });
        setUseRecovery(false);
        setMfaDeadline(Date.now() + 5 * 60 * 1000);
        setState('mfa_pending');
      } else {
        await post(useRecovery ? '/auth/mfa/recovery' : '/auth/mfa/totp', { code: form.get('code') });
        await refresh();
      }
    } catch (error) {
      if (state === 'mfa_pending' &&
          (Date.now() >= mfaDeadline || (error instanceof ApiError && error.code === 'MFA_SESSION_EXPIRED'))) {
        expireMfa();
      } else if (error instanceof ApiError && error.status === 401) {
        setError(state === 'guest' ? 'メールアドレスとパスワードを確認してください。'
          : useRecovery ? '復旧コードを確認してください。' : '認証コードを確認してください。');
      } else {
        setError(message(error));
      }
    } finally {
      setBusy(false);
    }
  }

  async function logout() {
    setBusy(true);
    setError('');
    try {
      await post('/auth/logout');
      setUser(undefined);
      setState('guest');
    } catch (error) {
      setError(message(error));
    } finally {
      setBusy(false);
    }
  }

  if (state === 'authenticated') {
    return <Workspace view={view} account={{ email: user?.email ?? '', logout, logoutBusy: busy, logoutError: error, onExpired }} />;
  }

  return (
    <main className="centered">
      <section className="card account" aria-labelledby="account-heading">
        <h1 id="account-heading">{state === 'mfa_pending'
          ? useRecovery ? '復旧コードの確認' : '認証コードの確認'
          : '管理者ログイン'}</h1>
        {error && <p className="notice error" role="alert">{error}</p>}
        {state === 'loading' && <p role="status">接続中…</p>}
        {state === 'unreachable' && <button className="primary" onClick={() => { setError(''); void refresh(); }}>再試行</button>}
        {(state === 'guest' || state === 'mfa_pending') && (
          <form key={state + String(useRecovery)} onSubmit={submit} className="form">
            {state === 'guest' ? <>
              <label>メールアドレス<input name="email" type="email" autoComplete="username" required /></label>
              <label>パスワード<input name="password" type="password" autoComplete="current-password" required /></label>
            </> : useRecovery ? <>
              <p className="muted">保存した未使用の復旧コードを1個入力してください。</p>
              <label>復旧コード<input ref={mfaInput} name="code" autoComplete="off"
                autoCapitalize="characters" spellCheck={false} maxLength={32} required /></label>
            </> : <>
              <p className="muted">認証アプリに表示される6桁のコードを入力してください。</p>
              <label>認証コード<input ref={mfaInput} name="code" inputMode="numeric" autoComplete="one-time-code"
                pattern="[0-9]{6}" maxLength={6} required /></label>
            </>}
            <button className="primary" disabled={busy}>{state === 'guest' ? 'ログイン' : '認証する'}</button>
            {state === 'mfa_pending' && <div className="action-buttons">
              <button type="button" disabled={busy} onClick={() => { setUseRecovery(!useRecovery); setError(''); }}>
                {useRecovery ? '認証アプリを使う' : '復旧コードを使う'}
              </button>
              <button type="button" disabled={busy} onClick={logout}>ログインに戻る</button>
            </div>}
          </form>
        )}
      </section>
    </main>
  );
}

export function Workspace({ view, account }: { view: AdminView; account?: Account }) {
  const onExpired = account?.onExpired;
  const [files, setFiles] = useState<FileList>();
  const [usage, setUsage] = useState<Usage>();
  const [selected, setSelected] = useState<File>();
  const [shareFile, setShareFile] = useState<RecordFile>();
  const [deleteTarget, setDeleteTarget] = useState<RecordFile>();
  const [page, setPage] = useState(1);
  const [term, setTerm] = useState('');
  const [search, setSearch] = useState('');
  const [revision, revise] = useState(0);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [listError, setListError] = useState('');
  const [uploadError, setUploadError] = useState('');
  const [notice, setNotice] = useState('');
  const [deleteNotice, setDeleteNotice] = useState('');
  const fileInput = useRef<HTMLInputElement>(null);
  const filesHeading = useRef<HTMLHeadingElement>(null);

  useEffect(() => {
    if (view !== 'files') return;
    const controller = new AbortController();
    const params = new URLSearchParams({ page: String(page), q: search });
    setListError('');
    setLoading(true);
    void Promise.all([
      request('/files?' + params, { signal: controller.signal }).then((response): Promise<FileList> => response.json()),
      data<Usage>('/files/usage', { signal: controller.signal }),
    ]).then(([list, storage]) => {
      if (controller.signal.aborted) return;
      const lastPage = Math.max(1, list.meta.total_pages);
      if (page > lastPage) {
        setPage(lastPage);
        return;
      }
      setFiles(list);
      setUsage(storage);
    }).catch((error: unknown) => {
      if (controller.signal.aborted) return;
      if (error instanceof ApiError && error.status === 401 && onExpired) onExpired();
      else setListError(message(error));
    }).finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [view, page, search, revision, onExpired]);

  useEffect(() => {
    if (!busy) return;
    const confirmLeave = (event: BeforeUnloadEvent) => { event.preventDefault(); };
    window.addEventListener('beforeunload', confirmLeave);
    return () => window.removeEventListener('beforeunload', confirmLeave);
  }, [busy]);

  function selectFile(file?: File) {
    setSelected(file);
    setUploadError('');
    setNotice('');
  }

  async function upload(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy || (!demo && !selected)) return;
    setUploadError('');
    setNotice('');
    if (selected && selected.size > 20 * 1024 ** 2) {
      setUploadError('1ファイルの上限は20 MiBです。');
      return;
    }
    setBusy(true);
    const element = event.currentTarget;
    const form = new FormData();
    if (selected) form.set('file', selected);
    try {
      const result = await post('/files', demo ? undefined : form);
      const { data: file }: { data: RecordFile } = await result.json();
      element.reset();
      setSelected(undefined);
      setPage(1);
      setTerm('');
      setSearch('');
      revise((value) => value + 1);
      setNotice(file.name + (demo ? 'を登録しました。' : 'をアップロードしました。'));
      setShareFile(file);
    } catch (error) {
      if (error instanceof ApiError && error.status === 401 && onExpired) onExpired();
      else setUploadError(message(error));
    } finally {
      setBusy(false);
    }
  }

  async function deleteFile(file: RecordFile) {
    await remove('/files/' + file.id);
    setFiles((previous) => previous && { ...previous, data: previous.data.filter((item) => item.id !== file.id) });
    setShareFile((previous) => previous?.id === file.id ? undefined : previous);
    revise((value) => value + 1);
    setDeleteNotice(file.name + 'を削除しました。');
    requestAnimationFrame(() => filesHeading.current?.focus());
  }

  return (
    <main className="workspace">
      <div className="page-heading">
        <div>
          <h1>{viewTitles[view]}</h1>
          {account && <p className="muted">{account.email}</p>}
          {demo && <p className="muted">サンプルを登録すると、発行したリンクを同じブラウザの別タブで試せます。</p>}
        </div>
        {account && <button onClick={account.logout} disabled={account.logoutBusy}>ログアウト</button>}
      </div>
      {account?.logoutError && <p className="notice error" role="alert">{account.logoutError}</p>}
      {account && <nav className="workspace-nav" aria-label="管理画面">
        <a href="#/" aria-current={view === 'files' ? 'page' : undefined}>ファイル管理</a>
        <a href="#/logs" aria-current={view === 'logs' ? 'page' : undefined}>アクセス履歴</a>
        <a href="#/settings" aria-current={view === 'settings' ? 'page' : undefined}>アカウント・認証設定</a>
      </nav>}
      {account && view === 'logs' && <AccessLogs onExpired={account.onExpired} />}
      {account && view === 'settings' && <AccountSettings onExpired={account.onExpired} />}
      <div className="workspace-grid" hidden={view !== 'files'}>
        <div className="stack">
          <section className="card" aria-labelledby="upload-heading">
            <h2 id="upload-heading">{demo ? 'サンプルファイル' : 'アップロード'}</h2>
            <form className="form" onSubmit={upload}>
              {!demo && <>
                <label className="file-picker" onDragOver={(event) => event.preventDefault()} onDrop={(event) => {
                  event.preventDefault();
                  if (busy) return;
                  if (event.dataTransfer.files.length !== 1) {
                    setUploadError('ファイルは1つずつ選択してください。');
                    return;
                  }
                  if (fileInput.current) fileInput.current.value = '';
                  selectFile(event.dataTransfer.files[0]);
                }}>
                  ファイルを選択、またはここにドロップ
                  <input ref={fileInput} type="file" accept=".jpg,.jpeg,.png,.webp,.pdf,.txt,.zip,.docx,.xlsx"
                    onChange={(event) => selectFile(event.target.files?.[0])} disabled={busy} />
                </label>
                {selected && <p className="muted small filename">選択中 · {selected.name}（{bytes(selected.size)}）</p>}
                <p className="muted small">1ファイル20 MiBまで。信頼できるファイルを選択してください。</p>
              </>}
              {uploadError && <p className="notice error" role="alert">{uploadError}</p>}
              {notice && <p className="notice success" role="status">{notice}</p>}
              {demo
                ? <button className="primary" disabled={busy}>{busy ? '登録中…' : 'サンプルファイルを登録'}</button>
                : <button className="primary" disabled={!selected || busy}>{busy ? 'アップロード中…' : 'アップロード'}</button>}
            </form>
          </section>
          <section className="card" aria-labelledby="files-heading">
            <div className="section-heading"><h2 id="files-heading" ref={filesHeading} tabIndex={-1}>ファイル一覧</h2>
              {usage && <span className="muted small">{bytes(usage.used_bytes)} / {bytes(usage.limit_bytes)} 使用中</span>}
            </div>
            <form className="search" onSubmit={(event) => {
              event.preventDefault();
              setPage(1);
              setSearch(term);
            }}>
              <input type="search" aria-label="ファイル名を検索" placeholder="ファイル名で検索" value={term}
                maxLength={255} onChange={(event) => setTerm(event.target.value)} />
              <button>検索</button>
            </form>
            {deleteNotice && <p className="notice success filename" role="status">{deleteNotice}</p>}
            {listError ? <div className="notice error" role="alert">{listError} <button onClick={() => revise((value) => value + 1)}>再試行</button></div>
              : loading && !files ? <p role="status">ファイルを読み込み中…</p>
                : files?.data.length === 0 ? <p className="empty">{search ? '一致するファイルがありません。'
                  : demo ? '登録済みのサンプルファイルはありません。' : 'アップロード済みのファイルはありません。'}</p>
                  : <ul className="files" aria-busy={loading}>
                    {files?.data.map((file) => <li key={file.id}>
                      <div><strong className="filename">{file.name}</strong><div className="muted small">{bytes(file.size_bytes)} · {date(file.created_at)}</div></div>
                      <div className="action-buttons">
                        <button aria-label={file.name + 'の共有設定'} onClick={() => setShareFile(file)}>共有設定</button>
                        <button className="danger" aria-label={file.name + 'を削除'} onClick={() => {
                          setDeleteNotice('');
                          setDeleteTarget(file);
                        }}>削除</button>
                      </div>
                    </li>)}
                  </ul>}
            {files && files.meta.total_pages > 1 && <nav className="pagination" aria-label="ファイル一覧のページ">
              <button disabled={page === 1 || loading} onClick={() => setPage(page - 1)}>前へ</button>
              <span>{page} / {files.meta.total_pages}</span>
              <button disabled={page >= files.meta.total_pages || loading} onClick={() => setPage(page + 1)}>次へ</button>
            </nav>}
          </section>
        </div>
        {shareFile && <ShareForm file={shareFile} key={shareFile.id} onExpired={onExpired} onClose={() => setShareFile(undefined)} />}
      </div>
      {view === 'files' && deleteTarget && <ConfirmAction title="ファイルを完全に削除しますか？" action="削除する"
        onConfirm={() => deleteFile(deleteTarget)} onClose={() => setDeleteTarget(undefined)} onExpired={onExpired}>
        「{deleteTarget.name}」を削除すると、このファイルの共有リンクはすべて使えなくなります。
      </ConfirmAction>}
    </main>
  );
}
