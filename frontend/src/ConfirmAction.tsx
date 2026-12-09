import { useEffect, useId, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { ApiError, message } from './api';

export function ConfirmAction({ title, action, children, onConfirm, onClose, onExpired }: {
  title: string;
  action: string;
  children: ReactNode;
  onConfirm: () => Promise<void>;
  onClose: () => void;
  onExpired?: () => void;
}) {
  const heading = useId();
  const description = useId();
  const dialog = useRef<HTMLDialogElement>(null);
  const cancel = useRef<HTMLButtonElement>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    const element = dialog.current;
    element?.showModal();
    cancel.current?.focus();
    return () => element?.close();
  }, []);

  function close() {
    dialog.current?.close();
    onClose();
  }

  async function confirm() {
    if (busy) return;
    setBusy(true);
    setError('');
    try {
      await onConfirm();
      close();
    } catch (failure) {
      if (failure instanceof ApiError && failure.status === 401 && onExpired) onExpired();
      else setError(message(failure));
    } finally {
      setBusy(false);
    }
  }

  return (
    <dialog className="card confirm-dialog" ref={dialog} aria-labelledby={heading} aria-describedby={description}
      onCancel={(event) => { event.preventDefault(); if (!busy) close(); }}>
      <h2 id={heading}>{title}</h2>
      <p id={description} className="filename">{children}</p>
      {error && <p className="notice error" role="alert">{error}</p>}
      <div className="action-buttons">
        <button type="button" ref={cancel} disabled={busy} onClick={close}>キャンセル</button>
        <button type="button" className="danger" disabled={busy} onClick={() => void confirm()}>
          {busy ? '処理中…' : action}
        </button>
      </div>
    </dialog>
  );
}
