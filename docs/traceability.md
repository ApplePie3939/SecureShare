# 要件トレーサビリティ

## 機能要件

| 要件 | 設計箇所 | 主な受け入れ試験 |
|---|---|---|
| FR-001〜006 | architecture §3、security §2〜3、OpenAPI `/auth/*` | パスワード→MFA状態遷移、TOTP再利用拒否、復旧コード一回限り、logout、試行制限 |
| FR-007〜013 | architecture §5、database `files`、OpenAPI `/files*` | 対応形式、20 MiB拒否、1 GiB同時超過防止、検索、削除、使用量 |
| FR-014〜020 | architecture §4/6、database `shares` | 32-byte token、期限選択、パスワード、1/3/5回、停止、再共有 |
| FR-021〜022 | architecture §6、OpenAPI public preview/download | 対応形式inline、Office/ZIP拒否、認可後attachment、上限到達拒否 |
| FR-023〜026 | database `access_logs`、security §6、OpenAPI `/logs` | 全public操作の成功/失敗/IP/日時、秘密非記録、管理画面フィルター |

## 非機能要件

| 要件 | 設計・検証 |
|---|---|
| NFR-001 | deployment HTTPS強制、HSTS、HTTPからのredirect試験 |
| NFR-002〜003 | security §3、password hash検査、TOTP/復旧試験 |
| NFR-004 | architecture 認証状態、全管理APIの未認証・MFA未完了試験 |
| NFR-005 | database/APIのprepared statement規約、SQLi payload試験 |
| NFR-006 | React escaping、CSP、ファイル名XSS試験 |
| NFR-007 | CSRF header + Origin検査、欠落/不一致試験 |
| NFR-008 | deploymentの公開外storage、URL直接指定404試験 |
| NFR-009 | architecture §5、偽装MIME、壊れたZIP、DOCX/XLSX偽装試験 |
| NFR-010 | architecture §4、token長/一意性/hash保存/ログ非露出試験 |

## 工程完了条件

### 第1工程: 設計

- [x] 画面遷移とUI-001〜UI-011を定義
- [x] DB物理設計と排他境界を定義
- [x] OpenAPI 3.1を定義
- [x] セキュリティ、配置、backup/recoveryを定義
- [x] OpenAPI lint
- [ ] Mermaid表示確認（GitHub表示時に実施）

### 第2工程以降

実装時は要件定義書の受け入れ基準を自動試験または手動試験IDへ割り当て、この文書へ結果と証跡を追記する。

### ローカル共有フローの確認結果

2026年12月1日、Docker Compose（PHP 8.2、MySQL 8）とローカルHTTPSで確認した。ブラウザ操作には別々のChromeコンテキストを使用し、受け手側は幅390pxでも確認した。

| 試験ID | 確認した操作 | 結果 |
|---|---|---|
| SHARE-01 | 管理者ログインとTOTP、日本語名ファイルのアップロード、共有設定、リンクのコピー | 成功 |
| SHARE-02 | 別セッションでパスワード入力・解除、ページ再読込、ダウンロード | 保存名とSHA-256が元ファイルと一致 |
| SHARE-03 | 無制限リンク、期限切れ、共有パスワードの連続誤入力 | 無制限リンクは複数回取得でき、期限切れと試行上限は拒否 |
| SHARE-04 | 残り1回のリンクへの同時アクセスと、保存実体が見つからない場合 | 同時アクセスは片方のみ取得。保存実体がない場合は回数を消費しない |
| SHARE-05 | 未認証・TOTP未完了の管理操作、CSRFとOrigin、サイズ・形式不正、保存実体への直接アクセス | 拒否 |

### ファイル削除と共有停止の確認結果

2026年12月2日、専用のDocker Compose環境（PHP 8.2、MySQL 8）とローカルHTTPSで確認した。管理者と受け手は別々のChromeコンテキストを使い、確認ダイアログと受け取り画面は幅390pxで操作した。

| 試験ID | 対象と確認した操作 | 結果 |
|---|---|---|
| REVOKE-01 | FR-019。2本発行し、確認のキャンセル後に片方だけ停止。停止を再送。 | 解除済みの受け手でも停止したリンクはダウンロード不可。別のリンクは引き続き取得でき、停止日時は再送しても変わらない。 |
| DELETE-01 | FR-012。確認後にファイルを削除し、一覧、使用量、複数の共有リンク、保存先、履歴を確認。 | 一覧と保存先から消え、使用量は0 B。リンクはすべて利用不可となり、アクセス履歴のファイル名は保持された。 |
| DELETE-02 | FR-012。試験DBで削除を失敗させ、削除と公開操作を並行させる試験も実施。 | DBエラー時は実体のSHA-256、使用量、共有状態が維持された。公開操作と競合しても削除が完了し、その後のダウンロードは拒否された。 |
| DELETE-03 | FR-012。隔離ファイルの清掃を実行。 | 指定時間を過ぎた削除済みファイルを消去。対応するDB行が残るファイルと対象外のファイルは保持された。 |
| ADMIN-01 | NFR-004、NFR-007。両APIへ未認証、TOTP未完了、所有者以外、CSRF欠落、Origin不一致でアクセス。 | すべて拒否。 |

既存の SHARE-01〜05 の共有フローも再試験し、残り1回のリンクへの同時アクセスでは1件だけダウンロードできることを再確認した。

