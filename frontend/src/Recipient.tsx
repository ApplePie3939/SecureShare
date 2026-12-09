import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError, message, post, request } from './api';
import { bytes, date } from './format';

type PublicShare = {
  file_name: string;
  size_bytes: number;
  mime_type: string;
  previewable: boolean;
  unlocked: boolean;
  expires_at: string;
  download_limit: number | null;
  download_count: number;
};

const paths = '/public/shares/';
const missing = 'この共有リンクは利用できません。送信者にリンクの再発行をご依頼ください。';
const contextKey = import.meta.env.MODE === 'demo' ? 'secureshare.demo.public.context' : 'secureshare.public.context';

async function readShare(response: Response): Promise<PublicShare> {
  const tag = response.headers.get('X-Share-Context');
  if (tag) sessionStorage.setItem(contextKey, tag);
  return (await response.json()).data;
}

function MediaPreview({ file, name }: { file: Blob; name: string }) {
  const [url, setUrl] = useState<string>();
  useEffect(() => {
    const objectUrl = URL.createObjectURL(file);
    setUrl(objectUrl);
    return () => URL.revokeObjectURL(objectUrl);
  }, [file]);

  if (!url) return null;
  if (file.type === 'application/pdf') {
    return <a href={url} target="_blank" rel="noopener noreferrer">PDFを別タブで開く</a>;
  }
  return <img src={url} alt={name} />;
}

export function Recipient({ token }: { token?: string }) {
  const [share, setShare] = useState<PublicShare>();
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState<'unlock' | 'preview' | 'download'>();
  const [error, setError] = useState('');
  const [fatal, setFatal] = useState(false);
  const [preview, setPreview] = useState<string | Blob>();
  const [downloaded, setDownloaded] = useState(false);

  useEffect(() => {
    let active = true;
    async function load() {
      try {
        let response: Response;
        if (token !== undefined) {
          sessionStorage.removeItem(contextKey);
          response = await post(paths + 'resolve', { token });
        } else {
          const tag = sessionStorage.getItem(contextKey);
          if (!tag) throw new ApiError(401, 'UNAUTHORIZED', missing);
          response = await request(paths + 'current', { headers: { 'X-Share-Context': tag } });
        }
        if (active) setShare(await readShare(response));
      } catch (failure) {
        if (active) {
          setError(failure instanceof ApiError && failure.status < 500 ? missing : message(failure));
          setFatal(true);
        }
      } finally {
        if (active) {
          if (token !== undefined) history.replaceState(null, '', '#/download');
          setLoading(false);
        }
      }
    }
    void load();
    return () => { active = false; };
  }, [token]);

  async function unlock(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    const input = event.currentTarget;
    const password = new FormData(input).get('password');
    setBusy('unlock');
    setError('');
    try {
      const tag = sessionStorage.getItem(contextKey);
      if (!tag) throw new ApiError(401, 'UNAUTHORIZED', missing);
      setShare(await readShare(await post(paths + 'unlock', { password }, tag)));
      input.reset();
    } catch (failure) {
      report(failure);
    } finally {
      setBusy(undefined);
    }
  }

  function report(failure: unknown) {
    if (failure instanceof ApiError && (failure.status === 410 || failure.status === 404 || failure.code === 'UNAUTHORIZED')) {
      setFatal(true);
      setError(missing);
    } else {
      setError(message(failure));
    }
  }

  async function showPreview() {
    if (!share || busy) return;
    setBusy('preview');
    setError('');
    setPreview(undefined);
    try {
      const tag = sessionStorage.getItem(contextKey);
      if (!tag) throw new ApiError(401, 'UNAUTHORIZED', missing);
      const response = await request(paths + 'preview', { headers: { 'X-Share-Context': tag } });
      setPreview(share.mime_type === 'text/plain' ? await response.text() : await response.blob());
    } catch (failure) {
      report(failure);
    } finally {
      setBusy(undefined);
    }
  }

  async function download() {
    if (!share || busy) return;
    setBusy('download');
    setError('');
    try {
      const tag = sessionStorage.getItem(contextKey);
      if (!tag) throw new ApiError(401, 'UNAUTHORIZED', missing);
      const response = await request(paths + 'download', { headers: { 'X-Share-Context': tag } });
      const objectUrl = URL.createObjectURL(await response.blob());
      const save = document.createElement('a');
      save.href = objectUrl;
      save.download = share.file_name;
      save.click();
      window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
      setDownloaded(true);
      if (share.download_limit !== null) {
        const count = share.download_count + 1;
        setShare({ ...share, download_count: count });
        if (count >= share.download_limit) setPreview(undefined);
      }
    } catch (failure) {
      report(failure);
    } finally {
      setBusy(undefined);
    }
  }

  const remaining = share?.download_limit == null ? null : Math.max(share.download_limit - share.download_count, 0);
  return (
    <main className="centered">
      <section className="card recipient" aria-labelledby="recipient-heading">
        <h1 id="recipient-heading">{fatal ? '共有リンクを開けません' : '共有ファイル'}</h1>
        {loading && <p role="status">共有リンクを確認中…</p>}
        {error && <p className="notice error" role="alert">{error}</p>}
        {share && !fatal && <>
          <div className="file-summary">
            <strong className="filename">{share.file_name}</strong>
            <span className="muted small">{bytes(share.size_bytes)}</span>
          </div>
          <dl className="details">
            <div><dt>有効期限</dt><dd>{date(share.expires_at)}</dd></div>
            <div><dt>残り回数</dt><dd>{remaining === null ? '無制限' : remaining + '回'}</dd></div>
          </dl>
          {share.unlocked
            ? <>
              <div className="recipient-actions">
                {share.previewable
                  ? <button onClick={showPreview} disabled={Boolean(busy) || remaining === 0}>
                    {busy === 'preview' ? 'プレビューを読み込み中…' : 'プレビュー'}
                  </button>
                  : <p className="muted small">プレビュー非対応</p>}
                <button className="primary download" onClick={download} disabled={Boolean(busy) || remaining === 0}>
                  {busy === 'download' ? 'ダウンロード中…' : 'ダウンロード'}
                </button>
              </div>
              {preview !== undefined && <section className="file-preview" aria-label="ファイルのプレビュー">
                {typeof preview === 'string'
                  ? <pre tabIndex={0}>{preview}</pre>
                  : <MediaPreview file={preview} name={share.file_name} />}
              </section>}
            </>
            : <form onSubmit={unlock} className="form">
              <label>共有パスワード<input name="password" type="password" required maxLength={256} /></label>
              <button className="primary" disabled={Boolean(busy)}>{busy ? '確認中…' : '解除する'}</button>
            </form>}
          {downloaded && <p className="notice success" role="status">ダウンロードを開始しました。</p>}
        </>}
      </section>
    </main>
  );
}
