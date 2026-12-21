# Ship Content MCP

社内の制作担当者が、手元の AI エージェントから MCP で WordPress につなぎ、許可した投稿タイプの**下書き**を作る・直すための WordPress プラグインです。

- WordPress 公式の [MCP Adapter](https://github.com/WordPress/mcp-adapter)（別プラグイン）の上で動く、自作の MCP サーバーです。
- WordPress 側では AI を呼びません（AI の API キーを WordPress に置きません）。文章や写真の判断は、制作担当者の AI エージェントが行います。
- 入力欄（ACF）の構造は、その場で読みます。事前のマッピングは要りません。
- 制作方針は、管理画面に自然な文章で書きます（サイト共通・投稿タイプ別）。
- 公開・予約・削除・ACF の定義の変更・テーマやプラグインの変更は、できません。

> 版 0.9.36。制作担当者の試運用の前の段階です。

## 必要なもの

- WordPress 6.9 以上（Abilities API）、PHP 8.1 以上
- 公式 MCP Adapter（WordPress.org のプラグイン `mcp-adapter`）
- ACF（入力欄の構造を読むとき）
- 写真のツール（`view-photo`・`edit-photo` など）を使うときは、サーバーに Imagick
- 制作担当者の AI のアプリ：HTTP の MCP にヘッダーを付けられるもの（ChatGPT のアプリ（Codex）・Antigravity・Claude Code・Cursor など）か、Claude のアプリ（デスクトップ。拡張機能でつなぐ）

## 入れ方（管理者）

1. 公式 MCP Adapter と、このプラグインを入れて有効にします。
2. 「設定 → Ship Content MCP → 基本設定」で、使う投稿タイプ（初期は `works`）を確かめて、「MCP を受け付ける」を有効にします。入口が http://（公開前の確認用 URL）なら「トークンを HTTP でも受け付ける」も有効にします。
3. 「接続」タブで、制作担当者1人のパソコン1台ごとにトークンを発行します（MCP 用のユーザーも、そこで作れます）。
4. 「制作方針」に、サイト共通と投稿タイプ別の方針を書きます。
5. 「診断」で、問題がないか確かめます。

REST を止めるコード（セキュリティの Snippet など）があるサイトでは、MCP の入口 `ship-content/` を通すようにしてください。

## 制作担当者の AI でつなぐ（トークン）

つなぎ方は1つです。管理者が「接続」タブで**トークン**を発行すると、「① 入口の URL」と「② トークン」（`smcp_` で始まる）が出ます。制作担当者は、自分の AI のアプリの設定にその2つを入れるだけです。Claude のアプリ（デスクトップ）だけは、管理画面からダウンロードした**拡張機能のファイル**（`.mcpb`）を入れてから、トークンを貼ります。トークンは AI の会話には貼りません。アプリごとに「どこを開いて、どの欄に何を入れるか」は、管理画面の「使い方（制作担当者向け）」タブと [docs/REQUESTER_GUIDE.md](docs/REQUESTER_GUIDE.md) に図つきで載っています。

| アプリ | 開く場所 | 入れるもの |
|---|---|---|
| ChatGPT のアプリ（Codex） | 設定 →「プラグイン」→「MCP」→「追加」→「カスタム MCP に接続する」 | 名前・タイプ「ストリーミング可能な HTTP」・URL に ①・ヘッダーのキー `X-Ship-MCP-Token`・値に ② → 「保存する」 |
| Claude のアプリ（デスクトップ） | 拡張機能のファイル（`.mcpb`）をダブルクリック（または 設定 → 拡張機能 にドラッグ） | 「インストール」→ 設定の「トークン」の欄に ② |
| Antigravity（アプリ・IDE・CLI） | MCP Servers → Manage MCP Servers → View raw config（`mcp_config.json`） | 発行の結果の「Antigravity に貼る設定」（`serverUrl` と `headers`）を足す。CLI は `agy mcp add -H 'X-Ship-MCP-Token: …' 名前 URL` |
| Claude Code | ターミナル | 発行の結果の `claude mcp add --transport http … --header 'X-Ship-MCP-Token: …'` を実行 |
| そのほか（Cursor など） | アプリの MCP の設定 | 発行の結果の mcpServers の形（`url` と `headers`） |

- トークンは合鍵と同じです。期限はなく、管理者が「止める」を押すまで使えます。サイトにはトークンのハッシュだけを置きます。
- トークンは `X-Ship-MCP-Token` ヘッダーで送ります（`Authorization: Bearer smcp_…` でも受け付けます）。http の入口でも使えますが、暗号化されないので、公開前（制作中）だけの前提です。
- 拡張機能のファイルにはトークンが入っていません（入口の URL だけ）。何人に送っても構いません。中身は中継プログラム `bridge/ship-content-mcp-bridge.mjs`（Claude のアプリの中の Node.js で動く）で、トークンを付けて入口へ送ります。
- サーバーの Basic 認証があるサイトでは、MCP の入口と写真の受け取り口だけを Basic 認証の例外にします（[docs/ADMIN_GUIDE.md](docs/ADMIN_GUIDE.md) の 2.）。例外を入れられないサイトは、発行するときに Basic 認証の欄を入れます（発行の結果と拡張機能のファイルに入ります）。
- デモサイトで発行したトークンは、DB ごとコピーしたサイトにも入ります。コピーしたサイトでは、そのサイトでトークンを発行し直して送ります。
- 公開するときは「すべて止めて、MCP を止める」を押し、プラグインを削除します（削除するとプラグインのデータも消えます）。
- 0.9.35 までのつなぎ方（ブラウザで許可する接続（OAuth・招待コード）・接続コード・端末の公開鍵の署名・Application Password）は、0.9.36 でなくしました。更新すると、それらの接続は止まります（つなぎ直しはトークンで）。

## ツール

| ツール | すること |
|---|---|
| `ship-content-list-post-types` | 使える投稿タイプ・分類（選べる語の一覧つき）・状態・書き込めるか・制作方針・手順 |
| `ship-content-get-creation-policy` | 制作方針（サイト共通・投稿タイプ別）。同じものが `list-post-types` の返事（`creation_policy`）にも入る。途中で変わったときの読み直し用 |
| `ship-content-get-acf-schema` | 入力欄（ACF）の構造（field key・型・選択肢・レイアウト・入れ子・条件表示）と `schema_fingerprint` |
| `ship-content-search-posts` | 記事を探す（公開済み・下書き） |
| `ship-content-get-post` | 記事を読む（ACF の値は保存されたままの形と、画面に出る形 `view`。`if_match` 付き） |
| `ship-content-get-reference-articles` | 参考の記事を読む（管理者が「参考の記事」タブに入れた、ほかのサイトの良い記事を入力欄の形に整えたもの。工事の内容 `work` に近いものを最大3本。書き方の参考で、事実の資料ではない） |
| `ship-content-read-source` | 元の記事のページを読む（本文の文と写真の一覧。`stage_photos=true` で写真をまとめて作業場所に置く） |
| `ship-content-validate-draft` | 保存の前に確かめる（書かない。誤り・消える内容・差分） |
| `ship-content-create-draft` | 下書きを作る（状態は必ず下書き。読んだ制作方針の版 `policy_version` が要る） |
| `ship-content-update-draft` | 下書きを直す（指定した部分だけ。消す変更は `allow_removals` が要る） |
| `ship-content-review-draft` | 下書きを頭から通して読む（読むだけ）。画面の順の文、日本語の気になる所、写真がない・確かめていない写真・元の記事の写真の使い残し・見本より大きく短い欄、参考の記事と同じ言い回し・参考の記事にしかない商品名や言葉、制作方針の確かめの節 |
| `ship-content-add-term` | カテゴリを足す（記事に合うカテゴリがないときだけ。同じカテゴリは作らず返し、似たカテゴリがあれば候補を返す。基本設定で止められる） |
| `ship-content-stage-photo` | 写真の URL か登録済みの写真を、サイトの作業場所に置く（外からは開けない・24時間で消える） |
| `ship-content-view-photo` | 作業場所の写真を画像で返す（全体・区画・拡大。直す前と見比べられる） |
| `ship-content-edit-photo` | 隠す（ぼかし・塗りつぶし）・切り出し・回転・仕上げ（明るさ・コントラスト・彩度）・ひとつ戻す |
| `ship-content-register-photo` | 作業場所の写真をメディアに登録する（位置情報などを消す。外観の写る写真は、全部の区画を見てからでないと登録しない） |
| `ship-content-get-upload-url` | 手元の写真のファイルを送る URL（30分・1回）と curl のコマンド。`to_stage` で作業場所に送る |
| `ship-content-prepare-upload`・`ship-content-upload-chunk`・`ship-content-finish-upload` | 写真の分割転送（JPEG・PNG・WebP。返事の `how_to_send` のコマンドの出力をそのまま渡す） |

Claude のアプリの拡張機能（中継プログラム）は、ローカルのツール `ship-content-upload-local-image` も AI に見せます。AI は写真のファイルのパスを渡すだけで、読み込み・分割・送信は中継プログラムが行います。送れるのは `SHIP_MCP_UPLOAD_DIRS`（既定はホームフォルダ）の中の、隠しフォルダでない画像だけです。**メディアの写真は、記事が下書きのままでも URL を知っていれば見られます。** 公開してよい写真だけを登録してください。

ACF の値は、上の階層も入れ子も field key で指定します。flexible content の行は `acf_fc_layout` にレイアウトの name を入れます。

投稿タイプの状態：「未検証」は読み取りだけ、「試験中」は書き込みの試験（作った下書きに試験の印）、「試験合格」「稼働」で書き込めます。

## 手順書

- 管理画面の「設定 → Ship Content MCP」の「使い方（管理者向け）」「使い方（制作担当者向け）」タブに、取説（写真つき）がある。どの案件でも同じ文で、サイト名・ドメインは入らない。それぞれ印刷・PDF にして渡せる。
- 制作担当者向け：[docs/REQUESTER_GUIDE.md](docs/REQUESTER_GUIDE.md)（アプリごとのつなぎ方・確かめ方・頼み方・写真・困ったとき）
- 管理者向け：[docs/ADMIN_GUIDE.md](docs/ADMIN_GUIDE.md)（準備・トークンの発行と送り方・止め方・コピーしたサイト・公開のときの片付け・WP-CLI）
- この2つは、使い方タブの文（`src/Admin/HelpPage.php`）から `php tools/gen_guides.php` で作っています。使い方タブを直したら作り直します。

## 安全の決まり

- 認証：トークンだけ（`X-Ship-MCP-Token` ヘッダー、または `Authorization: Bearer smcp_…`）。サイトにはトークンの SHA-256 だけを置き、1本ずつ止められます。Cookie・Application Password での利用は不可。トークンで認証したリクエストは、MCP の入口のほかの REST には届きません。
- ユーザー：`read` と専用の権限だけ。投稿の編集・公開・アップロードなどの権限を持つユーザーは拒否（初期設定）。
- ツールは自作サーバーの一覧にだけ載せ、コアの REST・公式の既定サーバーには出しません。
- 記録：接続・ツールの実行・認証の失敗を記録します（本文・画像・パスワードは記録しません）。
- 決定の理由は [docs/DECISIONS.md](docs/DECISIONS.md)。

## 試験

```bash
tools/test.sh
```

WordPress 上では `wp ship-content-mcp selftest`（読み取り中心）と `wp ship-content-mcp status`（診断）。

管理用の WP-CLI：`wp ship-content-mcp enable|disable`、`wp ship-content-mcp keys list|token|revoke`（`token` は `--for-user=<ID か new> --label=<名前> [--entry-url=<https の入口>] [--basic-auth-stdin]`、`revoke` は `--key-id=<鍵 ID>`）、`wp ship-content-mcp prelaunch [--yes]`（公開の前の片付け）、`wp ship-content-mcp cleanup-tests [--yes]`（試験の下書きの片付け）。

## 配布・更新

- 配布は GitHub のリリースに添付した `ship-content-mcp-X.Y.Z.zip`（管理画面の「プラグイン > 新規追加 > アップロード」でも入れられる）。入れた後は、WordPress の「更新」画面に新しい版が出る（同梱の Plugin Update Checker）。
- 中継プログラム `ship-content-mcp-bridge.mjs`（Claude のアプリの拡張機能の中身）も、同じリリースに添付する。拡張機能のファイルは、各サイトの管理画面でそのサイトの入口の URL を入れて作る。
- リリース・巻き戻しの手順は [docs/RELEASE.md](docs/RELEASE.md)、脆弱性の報告は [SECURITY.md](SECURITY.md)。

## ライセンス

GPL-2.0-or-later（同梱の Plugin Update Checker などは MIT。`ship-content-mcp/THIRD_PARTY_NOTICES.txt`）
