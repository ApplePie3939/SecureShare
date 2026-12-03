import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError, message, request } from './api';

const actions = {
  resolve: '共有リンクの確認',
  unlock: 'パスワード解除',
  preview: 'プレビュー',
  download: 'ダウンロード',
} as const;

const reasons: Record<string, string> = {
  OK: '—',
  NOT_FOUND: '共有が見つかりません',
  EXPIRED: '期限切れ',
  REVOKED: '共有停止',
  LIMIT_REACHED: '回数上限に到達',
  NO_GRANT: '共有セッションなし',
  PASSWORD_REQUIRED: 'パスワードが必要',
  INVALID_PASSWORD: 'パスワード不一致',
  RATE_LIMITED: '試行回数の上限に到達',
  PREVIEW_UNSUPPORTED: 'プレビュー非対応',
  STORAGE_ERROR: '保存ファイルの読み込み失敗',
};

const logTime = new Intl.DateTimeFormat('ja-JP', { dateStyle: 'medium', timeStyle: 'medium' });

type AccessLog = {
  id: number;
  file_name: string | null;
  action: keyof typeof actions;
  outcome: 'success' | 'failure';
  reason_code: string;
  ip_address: string;
  created_at: string;
};

type LogList = { data: AccessLog[]; meta: { total: number; total_pages: number } };

function localDayBoundary(day: string, nextDay = false): string {
  const [year, month, date] = day.split('-').map(Number);
  const boundary = new Date(0);
  boundary.setHours(0, 0, 0, 0);
  boundary.setFullYear(year, month - 1, date + Number(nextDay));
  return boundary.toISOString();
}

export function AccessLogs({ onExpired }: { onExpired: () => void }) {
  const [filters, setFilters] = useState(() => new URLSearchParams());
  const [page, setPage] = useState(1);
  const [revision, revise] = useState(0);
  const [list, setList] = useState<LogList>();
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [dateError, setDateError] = useState('');

  useEffect(() => {
    const controller = new AbortController();
    const params = new URLSearchParams(filters);
    params.set('page', String(page));
    setLoading(true);
    setLoadError('');

    void request('/logs?' + params, { signal: controller.signal })
      .then((response): Promise<LogList> => response.json())
      .then((result) => {
        if (controller.signal.aborted) return;
        const lastPage = Math.max(1, result.meta.total_pages);
        if (page > lastPage) {
          setPage(lastPage);
          return;
        }
        setList(result);
        setLoading(false);
      }).catch((error: unknown) => {
        if (controller.signal.aborted) return;
        if (error instanceof ApiError && error.status === 401) onExpired();
        else setLoadError(message(error));
        setLoading(false);
      });
    return () => controller.abort();
  }, [filters, page, revision, onExpired]);

  function search(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const fields = new FormData(event.currentTarget);
    const from = String(fields.get('from') ?? '');
    const to = String(fields.get('to') ?? '');
    if (from && to && from > to) {
      setDateError('終了日は開始日以降を指定してください。');
      return;
    }
    const next = new URLSearchParams();
    for (const name of ['action', 'outcome']) {
      const value = fields.get(name);
      if (typeof value === 'string' && value !== '') next.set(name, value);
    }
    if (from) next.set('from', localDayBoundary(from));
    if (to) next.set('to', localDayBoundary(to, true));
    setDateError('');
    setPage(1);
    setFilters(next);
  }

  return (
    <section className="card" aria-label="共有アクセス履歴">
      <form className="log-filters" onSubmit={search} onReset={() => {
        setDateError('');
        setPage(1);
        setFilters(new URLSearchParams());
      }}>
        <label>開始日<input type="date" name="from" min="0001-01-01" max="9999-12-31" /></label>
        <label>終了日<input type="date" name="to" min="0001-01-01" max="9999-12-31"
          aria-invalid={dateError ? true : undefined} aria-describedby={dateError ? 'log-date-error' : undefined} /></label>
        <label>操作<select name="action">
          <option value="">すべて</option>
          {Object.entries(actions).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </select></label>
        <label>成否<select name="outcome">
          <option value="">すべて</option>
          <option value="success">成功</option>
          <option value="failure">失敗</option>
        </select></label>
        <div className="action-buttons">
          <button className="primary">絞り込む</button>
          <button type="reset">クリア</button>
        </div>
      </form>
      {dateError && <p className="notice error" id="log-date-error" role="alert">{dateError}</p>}
      {loading && <p role="status">アクセス履歴を読み込み中…</p>}
      {loadError && <div className="notice error" role="alert">{loadError} <button onClick={() => revise((value) => value + 1)}>再試行</button></div>}
      {!loading && !loadError && list && (list.data.length === 0
        ? <p className="empty" role="status">該当するアクセス履歴がありません。</p>
        : <>
          <p className="muted small" role="status">{list.meta.total}件</p>
          <div className="log-table-scroll" role="region" aria-label="アクセス履歴一覧" tabIndex={0}>
            <table className="log-table">
              <thead><tr>
                <th scope="col">日時</th><th scope="col">操作</th><th scope="col">成否</th>
                <th scope="col">理由</th><th scope="col">IPアドレス</th><th scope="col">ファイル名</th>
              </tr></thead>
              <tbody>{list.data.map((row) => (
                <tr key={row.id}>
                  <td><time dateTime={row.created_at}>{logTime.format(new Date(row.created_at))}</time></td>
                  <td>{actions[row.action]}</td>
                  <td>{row.outcome === 'success' ? '成功' : '失敗'}</td>
                  <td>{Object.hasOwn(reasons, row.reason_code) ? reasons[row.reason_code] : row.reason_code}</td>
                  <td className="log-ip">{row.ip_address || '—'}</td>
                  <td className="filename">{row.file_name ?? '不明'}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
          {list.meta.total_pages > 1 && <nav className="pagination" aria-label="アクセス履歴のページ">
            <button disabled={page === 1} onClick={() => setPage(page - 1)}>前へ</button>
            <span>{page} / {list.meta.total_pages}</span>
            <button disabled={page >= list.meta.total_pages} onClick={() => setPage(page + 1)}>次へ</button>
          </nav>}
        </>)}
    </section>
  );
}
