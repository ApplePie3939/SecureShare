import { createRoot } from 'react-dom/client';
import { Admin, Workspace } from './Admin';
import { demoShareUrl, sampleToken } from './demoShare';
import { Recipient } from './Recipient';
import './style.css';

const root = createRoot(document.getElementById('root')!);
const demo = import.meta.env.MODE === 'demo';

function render() {
  const hash = window.location.hash;
  const recipient = hash.startsWith('#/s/') || hash === '#/download';
  root.render(
    <>
      <header className="topbar">
        <div className="topbar-content">
          <span className="brand"><span className="brand-mark" aria-hidden="true">S</span> SecureShare</span>
          <span className="topbar-label">{demo && 'デモ · '}{recipient ? '共有ファイル' : '管理画面'}</span>
        </div>
      </header>
      {demo && <nav className="demo-nav" aria-label="デモの画面">
        {recipient ? <a className="demo-link" href="#/">管理画面へ</a>
          : <a className="demo-link" href={demoShareUrl(sampleToken)}>受け取り画面のサンプルを開く</a>}
      </nav>}
      {recipient
        ? <Recipient key={hash} token={hash.startsWith('#/s/') ? hash.slice(4) : undefined} />
        : demo ? <Workspace view="files" />
          : <Admin view={hash === '#/logs' ? 'logs' : hash === '#/settings' ? 'settings' : 'files'} />}
    </>,
  );
}

render();
window.addEventListener('hashchange', render);
