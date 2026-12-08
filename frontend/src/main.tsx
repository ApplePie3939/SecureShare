import { createRoot } from 'react-dom/client';
import { Admin } from './Admin';
import { Recipient } from './Recipient';
import './style.css';

const root = createRoot(document.getElementById('root')!);

function render() {
  const hash = window.location.hash;
  const recipient = hash.startsWith('#/s/') || hash === '#/download';
  root.render(
    <>
      <header className="topbar">
        <div className="topbar-content">
          <span className="brand"><span className="brand-mark" aria-hidden="true">S</span> SecureShare</span>
          <span className="topbar-label">{recipient ? '共有ファイル' : '管理画面'}</span>
        </div>
      </header>
      {recipient
        ? <Recipient key={hash} token={hash.startsWith('#/s/') ? hash.slice(4) : undefined} />
        : <Admin view={hash === '#/logs' ? 'logs' : hash === '#/settings' ? 'settings' : 'files'} />}
    </>,
  );
}

render();
window.addEventListener('hashchange', render);
