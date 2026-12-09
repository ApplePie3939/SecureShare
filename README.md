# SecureShare

管理者がファイルを登録して共有リンクを発行し、受け手がブラウザからダウンロードできます。現在はローカルでこの流れを確認できます。

## GitHub Pages デモ

[操作デモ](https://applepie3939.github.io/SecureShare/) では、サンプルTXTの登録、共有リンクの発行、プレビュー、ダウンロードを試せます。発行したリンクと取得回数はブラウザ内に保存されます。発行したリンクは同じブラウザの別タブで開きます。別端末で受け取り画面を試す場合は、[固定サンプル](https://applepie3939.github.io/SecureShare/#/s/demo-sample) を開いてください。

ローカルでデモをプレビューするには、依存関係をインストールした後に次を実行します。

```powershell
npm.cmd --prefix frontend run build:demo
npm.cmd --prefix frontend run preview:demo
```

プレビューは [https://localhost:5174/SecureShare/](https://localhost:5174/SecureShare/) で、ローカル用の自己署名証明書を使用します。更新を公開するときは、GitHub の Pages 設定で公開元を GitHub Actions に設定し、`main` から `Publish SecureShare demo` を手動実行します。

## ローカルで起動

Docker Desktop（Linux コンテナ）と Node.js 24 を使います。PowerShell でリポジトリのルートから実行します。

```powershell
node scripts/init-local.mjs
docker compose up -d --build
docker compose exec api php bin/migrate.php
docker compose exec api php bin/create-admin.php admin@example.test
npm.cmd --prefix frontend ci
npm.cmd --prefix frontend run dev
```

管理者作成時に12文字以上のパスワードを入力し、表示された設定キーを認証アプリに登録します。設定は時間ベース、SHA-1、6桁、30秒です。初回起動時の `.env` に暗号鍵が生成されます。DBを使い続ける場合は同じ鍵を保持してください。

開発サーバーは [https://localhost:5173](https://localhost:5173) です。ローカル開発用の自己署名証明書を使用するため、ブラウザに確認画面が出る場合は、このアドレスに限って続行してください。APIの8080番ポートはViteのプロキシ用です。

## 復旧コード

TOTPでログイン後、「アカウント・認証設定」でパスワードと認証アプリの新しい6桁コードを入力し、復旧コードを10個発行します。表示中に安全な場所へ保存してください。認証アプリを使えないときは、ログインの認証画面で「復旧コードを使う」を選び、未使用のコードを1個入力します。再発行すると以前のコードはすべて無効になります。

## アップロードからダウンロードまで

1. 管理者としてログインし、認証アプリのコードを入力します。
2. ファイルを選んで「アップロード」を押します。登録後に「共有設定」が開きます。
3. 有効期限、ダウンロード回数、必要に応じてパスワードを設定し、「共有リンクを作成」を押します。表示されたリンクは画面を閉じる前にコピーしてください。
4. 同じPCの別ブラウザプロファイルでリンクを開きます。パスワードを設定した場合は解除し、「ダウンロード」を押します。

停止する場合は Vite を Ctrl+C で終了し、ルートで `docker compose down` を実行します。DBとファイルはDockerのボリュームに残ります。

詳しい設計は [docs/README.md](docs/README.md) を参照してください。
