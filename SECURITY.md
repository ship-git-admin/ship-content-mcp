# セキュリティ

## 脆弱性の報告
脆弱性を見つけた場合は、公開の Issue には書かず、GitHub の **Security → Report a vulnerability**（非公開の報告）から連絡してください。
再現手順・影響する版・想定される影響を添えてください。受け取った報告は非公開のまま確認し、修正版の配布後に公表します。

## 対応方針
- 修正は新しい版としてリリースし、各サイトは WordPress の更新画面から更新します（docs/RELEASE.md）。
- 緊急時は、各サイトで「MCP を受け付ける」を外す（または `wp ship-content-mcp disable`）と、MCP の入口がなくなります。発行したトークンは1本ずつ止められます（「接続」タブ、または `wp ship-content-mcp keys revoke --key-id=…`）。
- 問題のある版のリリースは取り下げ（Draft に戻す）、前の版を最新に戻すか、修正版を出します。各サイトでの戻し方は docs/RELEASE.md の「巻き戻し」。
- 同梱ライブラリ（Plugin Update Checker）の更新は vendor.lock.json の版と指紋を更新して行います。

## このリポジトリに入れないもの
トークン・パスワード・Basic 認証の値・API キー・GitHub トークン、実サイトの ACF 定義の原本・ホスト名・URL・SSH 情報、顧客の文章・写真・ログ。`tools/secret_scan.py`（作業ツリーと全履歴）で検査します。
