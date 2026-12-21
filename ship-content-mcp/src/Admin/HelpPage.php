<?php
/**
 * 管理画面の「使い方（管理者向け）」「使い方（制作担当者向け）」タブ（0.9.16 で2つのタブに分けた。0.9.36 でつなぎ方をトークンと拡張機能だけにした）。
 *
 * - 取説の文は、どの案件でも同じにする。サイト名・ドメイン・入口の URL は差し込まない（案件名が取説に出ないように。0.9.16）。
 *   差し込むのは、入口の URL の書き方の例と、管理画面へのリンクだけ。
 * - 管理者向けの最初の「このサイトの状態」だけは、このサイトの設定を確かめる表（URL・サイト名は出さない）。
 * - 写真は assets/help/ の画像（架空のサイト「サンプル工務店」・example.com で作ったもの。AI のアプリの画面は「画面のイメージ」）。
 * - それぞれのタブを、そのまま印刷・PDF に保存して渡せる。
 *
 * 文の中の **太字** と `コード` は、表示のときに強調・等幅にする（それ以外はすべてエスケープする）。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Admin;

use ShipContentMcp\Content\PostTypes;
use ShipContentMcp\Core\Settings;
use ShipContentMcp\MCP\Server;
use ShipContentMcp\Policy\Policies;
use ShipContentMcp\Security\DeviceKeys;

defined( 'ABSPATH' ) || exit;

final class HelpPage {

	/** 使い方で使う画像（assets/help/<名前>.webp）。試験で、すべてあることを確かめる。 */
	public const IMAGES = array(
		'flow_token',
		'admin_settings',
		'admin_keys_form',
		'admin_token_result',
		'admin_prelaunch',
		'pm_apps',
		'pm_chatgpt_open',
		'pm_chatgpt_form',
		'pm_claude_install',
		'pm_claude_token',
		'pm_agy_config',
		'pm_claude_code',
		'pm_ai_check',
		'pm_request',
	);

	private static int $fig = 0;

	/** @var array<string,string> */
	private static array $vars = array();

	/** 入口の URL の書き方（どの案件でも同じ。ドメインは書かない）。 */
	public const ENTRY_EXAMPLE = 'https://（サイトのドメイン）/wp-json/ship-content/mcp';

	/**
	 * @param string $who admin（管理者向け）か pm（制作担当者向け）
	 */
	public static function render( string $who = 'admin' ): void {
		$s   = Settings::get();
		$who = 'pm' === $who ? 'pm' : 'admin';

		self::$vars = array(
			'{entry}'    => self::ENTRY_EXAMPLE,
			'{keys_url}' => admin_url( 'options-general.php?page=' . SettingsPage::SLUG . '&tab=keys' ),
		);
		self::$fig  = 0;

		$other = 'pm' === $who ? array( 'help', '管理者向けの取説は「使い方（管理者向け）」タブにあります。' ) : array( 'help_pm', '制作担当者に渡す取説は「使い方（制作担当者向け）」タブにあります（そのまま印刷・PDF にして渡せます）。' );

		self::style();
		echo '<div class="scm-help">';
		echo '<div class="scm-help-top scm-noprint"><button type="button" class="button button-primary" onclick="window.print();">' . ( 'pm' === $who ? '制作担当者向けの取説を印刷・PDF に保存' : '管理者向けの取説を印刷・PDF に保存' ) . '</button>';
		echo ' <a class="button" href="' . esc_url( admin_url( 'options-general.php?page=' . SettingsPage::SLUG . '&tab=' . $other[0] ) ) . '">' . esc_html( $other[1] ) . '</a></div>';
		echo '<p class="description scm-noprint">どの案件でも同じ内容です。写真は、架空のサイト「サンプル工務店」で作ったものです。AI のアプリの画面は「画面のイメージ」で、アプリが新しくなると、場所や名前が少し変わることがあります。</p>';
		if ( 'pm' === $who ) {
			self::pm();
		} else {
			self::status( $s );
			self::admin();
		}
		echo '</div>';
	}

	// ---- このサイトの状態 ---------------------------------------------------------

	/**
	 * @param array<string,mixed> $s
	 */
	private static function status( array $s ): void {
		$endpoint = Server::endpoint();
		$writable = array();
		foreach ( PostTypes::allowed() as $pt ) {
			if ( in_array( (string) ( $s['post_types'][ $pt ]['status'] ?? '' ), Settings::WRITABLE_STATUSES, true ) ) {
				$obj        = get_post_type_object( $pt );
				$writable[] = ( $obj ? $obj->label : $pt ) . '（' . $pt . '）';
			}
		}
		$p      = Policies::get();
		$policy = '' !== $p['site']['text'] || array() !== array_filter( array_column( $p['types'], 'text' ) );
		$tokens = 0;
		foreach ( DeviceKeys::all() as $row ) {
			$tokens += ( empty( $row['revoked_at'] ) && DeviceKeys::is_token( $row ) ) ? 1 : 0;
		}
		$https = str_starts_with( $endpoint, 'https://' );
		if ( $https ) {
			$entry = array( true, 'https://（このまま制作担当者に教えられます）' );
		} elseif ( $s['token_http'] ) {
			$entry = array( true, 'http://（「トークンを HTTP でも受け付ける」が有効なので、このままつながります。https:// で開けるなら、トークンを発行するときに入口の URL を https:// に変える）' );
		} else {
			$entry = array( false, 'http://（「トークンを HTTP でも受け付ける」が無効なので、この入口ではつながりません。「基本設定」で有効にするか、https:// の入口を使う）' );
		}
		$rows = array(
			array( 'MCP を受け付ける', (bool) $s['enabled'], $s['enabled'] ? '有効' : '無効（「基本設定」で有効にする）' ),
			array( '書き込める投稿タイプ', array() !== $writable, array() !== $writable ? implode( '・', $writable ) : 'まだない（「基本設定」で「試験中」以上にする）' ),
			array( '制作方針', $policy, $policy ? '書いてある（版 ' . Policies::version() . '）' : 'まだ書いていない（「制作方針」タブ）' ),
			array( '入口', $entry[0], $entry[1] ),
			array( '発行したトークン', true, '有効なトークン ' . $tokens . ' 件' ),
		);
		echo '<div class="scm-help-status scm-noprint"><h2>このサイトの状態</h2><table class="widefat striped"><tbody>';
		foreach ( $rows as [ $label, $ok, $text ] ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td><span class="scm-mark ' . ( $ok ? 'ok' : 'ng' ) . '">' . ( $ok ? '✓' : '!' ) . '</span> ' . esc_html( $text ) . '</td></tr>';
		}
		echo '</tbody></table><p class="description">赤の「!」があれば、先に直してください。細かい確認は「診断」タブにあります。</p></div>';
	}

	// ---- 管理者向け ----------------------------------------------------------------

	private static function admin(): void {
		self::$fig = 0;
		self::title( '管理者向け：トークンを発行して、制作担当者に渡す', '制作担当者が自分の AI のアプリから、サイトに記事の下書きを作れるようにする手順です。管理者がするのは、トークンを発行して送ることだけです。' );

		self::h( '1', 'このしくみ' );
		self::p( '制作担当者が自分の AI（ChatGPT のアプリ（Codex）・Claude のアプリ・Antigravity・Claude Code など）に頼むと、サイトに記事の下書きができます。つなぎ方は1つです。管理者が**トークン**を発行して**入口の URL** と一緒に送り、制作担当者がアプリの設定にその2つを入れます。Claude のアプリだけは、**拡張機能のファイル**を入れてからトークンを貼ります。' );
		self::fig( 'flow_token', '全体の流れ' );
		self::ol( array( '最初に1回、サイトの準備を確かめる（2.）', '制作担当者1人のパソコン1台ごとに、トークンを発行する（3.）', '「① 入口の URL」「② トークン」を送る。Claude のアプリを使う人には「③ 拡張機能のファイル」も。「使い方（制作担当者向け）」を印刷・PDF にして一緒に渡す（4.）', 'サイトを公開するときに、MCP を片付けて外す（7.）' ) );
		self::box( '大事なこと', array( 'トークンは合鍵と同じです。期限はなく、「止める」を押すまで使えます。本人にだけ、チャットやメールに残らない渡し方で送ってください。', 'この仕組みは、**公開前（制作中）のサイトで使う前提**です。サイトを公開するときは、必ずプラグインごと外します（7.）。' ), 'warn' );

		self::h( '2', '最初に1回：サイトの準備を確かめる' );
		self::p( '「基本設定」で確かめます。上の「このサイトの状態」がすべて ✓ なら、準備はできています。デモサイトで整えておけば、コピーしたサイトにもそのまま入ります。' );
		self::fig( 'admin_settings', '「基本設定」の関係する項目' );
		self::table(
			array( '確かめること', 'よい状態' ),
			array(
				array( 'MCP を受け付ける', '有効' ),
				array( '使える投稿タイプ', '使う投稿タイプにチェックを入れて、「試験合格」か「稼働」' ),
				array( 'トークンを HTTP でも受け付ける', '入口が http://（公開前の確認用 URL）なら有効。https:// だけで使うなら無効でよい' ),
				array( '制作方針', '書いてある（AI はつないで最初に受け取り、途中で変わったら保存の前に読み直します）' ),
				array( '参考の記事（任意）', 'ほかのサイトの良い記事を、このサイトの入力欄の形に整えて入れてある（「参考の記事」タブ。AI は書く前に、工事の内容に近いものを読みます。書き方の参考で、事実の資料にはしません）' ),
			)
		);
		self::ul( array( 'REST を止めるコード（セキュリティの Snippet など）があるサイトでは、`ship-content/` を通す例外が要ります。', '制作担当者に教える入口は、https:// で開けるなら https:// にします（`{entry}`）。トークンと記事の文が暗号化されます。' ) );
		self::h3( 'Basic 認証があるサイト（公開前のサイト）' );
		self::p( 'AI のアプリの多くは、Basic 認証の ID とパスワードを入れられません。そこで、**MCP の入口と、写真の受け取り口だけ**を Basic 認証の例外にします。サイトのページと管理画面は Basic 認証のままです。例外にした道も、トークンがなければ何もできません。' );
		self::p( 'サーバーの `.htaccess` の、Basic 認証の部分（`AuthUserFile` から `require valid-user` まで）を、次の形にします。**変更する前に `.htaccess` の控えを取ってください。**' );
		self::pre(
			"SetEnvIf Request_URI \"^/wp-json/ship-content/(mcp|upload/[a-f0-9]{48})/?$\" SHIP_MCP_OPEN\n"
			. "AuthUserFile （いまの行のまま）\nAuthName （いまの行のまま）\nAuthType Basic\n<RequireAny>\nRequire env SHIP_MCP_OPEN\nRequire env REDIRECT_SHIP_MCP_OPEN\nRequire valid-user\n</RequireAny>"
		);
		self::ul( array( 'サーバーの管理画面（Xserver の「アクセス制限」など）で Basic 認証を設定し直すと、この形が元に戻ることがあります。戻ると AI からつながらなくなります。', '例外を入れられないサイトでは、トークンを発行するときに「Basic 認証」の欄に「ID:パスワード」を入れます（発行の結果と拡張機能のファイルに入ります）。', '0.9.35 までの例外の行（`oauth/`・`.well-known`）が残っていても害はありません（消してもかまいません）。', 'WordPress がドメインの直下にあるサイトで使えます。' ) );

		self::h( '3', 'トークンを発行する' );
		self::p( '「接続」タブの「1. トークンを発行する」で入れて、ボタンを押します。' );
		self::fig( 'admin_keys_form', '「接続」タブ（トークンの発行と、拡張機能のダウンロード）' );
		self::table(
			array( '項目', '入れるもの' ),
			array(
				array( '制作担当者の名前', 'あとで見分けるための名前（例：山田（MacBook））' ),
				array( 'ユーザー', 'そのままでよい（最初は「MCP 用のユーザーを新しく作る」、2回目からは作った MCP 用のユーザーが選ばれています）。このトークンで作った下書きは、このユーザーが作ったものになります' ),
				array( '入口の URL', 'https:// で開けるなら https:// に変える（`{entry}`）。「/wp-json/…」は変えない' ),
				array( 'Basic 認証', 'ふつうは空のまま。2. の例外を入れられないサイトだけ「ID:パスワード」' ),
			)
		);
		self::ul( array( '**制作担当者1人のパソコン1台ごとに1つ**発行します。漏れたときに、その人の分だけ止められます。' ) );
		self::link_button( '「接続」タブを開く', '{keys_url}' );

		self::h( '4', '制作担当者に送る' );
		self::p( '発行すると、緑の枠に出ます。それぞれ「コピー」を押して写し、制作担当者に送ります。**トークンはこの1回しか表示されません**（サーバーにはトークンそのものは残りません）。' );
		self::fig( 'admin_token_result', '発行した直後の画面（見本。このトークンは使えません）' );
		self::table(
			array( '送るもの', '制作担当者がすること' ),
			array(
				array( '① 入口の URL', 'アプリの設定に入れる（秘密は入っていません）' ),
				array( '② トークン（smcp_ で始まる）', 'アプリの設定の欄に入れる。Claude のアプリは、拡張機能を入れるときに貼る。**AI の会話には貼らない**' ),
				array( '③ 拡張機能のファイル（.mcpb）※ Claude のアプリを使う人だけ', 'ダブルクリックして入れる（ファイルにトークンは入っていません。「接続」タブの「2.」からも、いつでもダウンロードできます）' ),
				array( '（Antigravity・Claude Code を使う人）そのまま貼れる設定・コマンド', '緑の枠の下の「そのまま貼れる形」を開いて、その人のアプリの分を送る（トークンが入っています）' ),
			)
		);
		self::box( '送り方', array( 'トークンは、パスワード管理ソフトの共有など、チャットやメールに残らない渡し方で、本人にだけ送ってください。間違えて送ったら、すぐに 5. の「止める」を押して発行し直します。', '「使い方（制作担当者向け）」タブを印刷・PDF にして一緒に渡すと、アプリごとに、どこを開いてどの欄に何を入れるかが図で分かります。' ), 'warn' );

		self::h( '5', '止める・発行し直す' );
		self::p( '「接続」タブの「発行したトークン」の一覧で、その行の「止める」を押します。止めた瞬間から、そのトークンを入れた AI ではつながりません。止めた行は消さずに残ります（「記録」タブと照らし合わせるため）。「最後に使った日時」で、つながっているかも分かります。' );
		self::table(
			array( 'こんなとき', 'すること' ),
			array(
				array( 'トークンを間違った相手に送った・漏れたかもしれない', 'そのトークンを止めて、新しく発行して送り直す' ),
				array( '制作担当者が担当を外れた・パソコンをなくした', 'その人のトークンを止める' ),
				array( '制作担当者がパソコンを替えた', '新しく発行して送る（古いほうは止める）' ),
				array( '0.9.35 までのつなぎ方（招待コード・ブラウザで許可・接続コード）でつないでいた', '0.9.36 に更新したときに止まっています（一覧では、名前の後ろに「（古いつなぎ方）」と付いて「止めた」と出ます）。トークンを発行して、つなぎ直してもらう' ),
			)
		);

		self::h( '6', 'デモサイトからコピーしたサイトで使う' );
		self::p( 'トークンはサイトごとです。コピーしたサイトでは、そのサイトの「接続」タブでトークンを発行して、そのサイトの入口の URL と一緒に送ります（制作担当者は、アプリにそのサイトを別の名前で足します）。Claude のアプリ用の拡張機能のファイルにも入口の URL が入っているので、そのサイトでダウンロードし直します。コピー元のトークンも DB ごと入っているので、要らなければ一覧で止めます。設定・制作方針・参考の記事は、そのまま入ります。Basic 認証を設定したら、2. の例外の形にします。' );

		self::h( '7', '公開するとき：片付ける' );
		self::fig( 'admin_prelaunch', '「接続」タブの「公開の前に片付ける」' );
		self::ol(
			array(
				'「すべて止めて、MCP を止める」を押す（トークンがすべて止まり、MCP の入口がなくなります）',
				'「プラグイン」の画面で「Ship Content MCP」と「MCP Adapter」を無効にして、削除する（このプラグインの設定・制作方針・記録・ロールも消えます。作った下書きと写真は残ります）',
				'REST を止めるコードに足した `ship-content/` の例外を外す',
				'Basic 認証を外す（2. の例外の行も一緒に消えます）',
				'要らなければ、MCP 用のユーザーを削除する（作った下書きは、担当者に引き継ぐ）',
				'制作担当者に、アプリからこのサイトの登録（Claude のアプリは拡張機能）を消してもらう（そのままでもつながりませんが、一覧に残ります）',
			)
		);

		self::h( '8', '困ったとき' );
		self::p( '制作担当者からは、画面に出た言葉・使っているアプリの名前・いつ何をしたかが届きます（制作担当者向けの 12.）。まず「診断」タブ、次に「記録」タブ（認証の失敗が残ります）を見ます。' );
		self::table(
			array( '制作担当者から届く言葉・様子', '管理者がすること' ),
			array(
				array( 'アプリで「エラー」「failed」・ツールが出ない', '「記録」タブを見る。何も残っていなければ、AI がサイトに届いていません（入口の URL の写し間違い・2. の Basic 認証の例外がない）。「unsupported auth: none」ならトークンが付いていません（ヘッダーの名前 `X-Ship-MCP-Token` の写し間違い、Claude のアプリは拡張機能のトークンの欄が空）' ),
				array( '認証に失敗しました（MCP-002：トークンが違います）', 'トークンを、前後の空白なしで入れ直してもらう。直らなければ発行し直して送る' ),
				array( '認証に失敗しました（MCP-002：このトークンは止められています）', '新しく発行して送る' ),
				array( '認証に失敗しました（MCP-002：このサイトは HTTP ではトークンを受け付けません）', '「基本設定」の「トークンを HTTP でも受け付ける」を有効にするか、https:// の入口を使う' ),
				array( 'ID とパスワードを聞かれる・401 と出る（Basic 認証）', '2. の Basic 認証の例外を確かめる（診断の「サーバーの Basic 認証」の行）' ),
				array( 'MCP の入口が見つかりません（404）', '「MCP を受け付ける」と入口の URL を確かめる' ),
				array( 'この操作は許可されていません（AUTH-001）', '「Content MCP Operator」のユーザーで発行し直す' ),
				array( 'まだ書き込みが許可されていません（WRITE-001）', '投稿タイプを「試験中」以上にする' ),
				array( 'AI が「手順にあるツールが、ツールの一覧にない」と言う', 'プラグインが新しくなる前に始めた会話です。接続は切れていません。新しい会話で始め直してもらう' ),
				array( 'AI が「入力欄の構造が、管理者が確かめた後に変わっています」と言う・診断の「確かめた構造」が黄色', 'ACF の変更が意図どおりか・表示を確かめて、基本設定の「いまの構造を確かめ直した」を保存（書き込みは止まっていません）' ),
				array( 'AI が「カテゴリを足せない」と言う（TERM-001）', '足してほしいカテゴリを分類の画面で足すか、基本設定の「AI がカテゴリを足せる」を入にする' ),
				array( '管理者が確かめた後に変わりました（ACF-003）', '「入力欄が変わったら書き込みを止める」が入のときだけ出ます。表示を確かめて、基本設定の「いまの構造を確かめ直した」を保存' ),
			)
		);

		self::h( '9', '参考：WP-CLI・記録' );
		self::pre( "wp ship-content-mcp keys token --for-user=new --label='山田（MacBook）' --entry-url={entry}\nwp ship-content-mcp keys list\nwp ship-content-mcp keys revoke --key-id=<鍵 ID>\nwp ship-content-mcp prelaunch --yes\nwp ship-content-mcp status" );
		self::ul( array( '`keys token` は、① 入口の URL・② トークンと、Antigravity・Claude Code にそのまま貼れる形を出します（トークンはこの1回だけ）。', '「記録」タブに、トークンの発行・認証の失敗・ツールの実行・管理の操作が残ります。トークンの中身は残りません。' ) );
	}

	// ---- 制作担当者向け -------------------------------------------------------------------

	private static function pm(): void {
		self::$fig = 0;
		self::title( '制作担当者向け：AI のアプリにサイトをつないで、記事の下書きを作る', '管理者から届いた「入口の URL」と「トークン」を、自分の AI のアプリの設定に入れるだけです（最初に1回。数分で終わります）。そのあとは、AI の会話で頼むと、サイトに記事の下書きができます。' );

		self::h( '1', 'これでできること' );
		self::p( 'AI に普通の言葉で頼むと、サイトに記事の下書きができます。公開は、人が WordPress の管理画面で確かめてから行います。AI にできるのは、下書きの作成と修正だけです（公開・削除はできません）。' );
		self::fig( 'flow_token', '全体の流れ' );

		self::h( '2', '管理者から届くもの' );
		self::table(
			array( '届くもの', '使い方' ),
			array(
				array( '① 入口の URL（…/wp-json/ship-content/mcp）', 'アプリの設定に入れる（秘密は入っていません）' ),
				array( '② トークン（smcp_ で始まる長い文字）', 'アプリの設定の欄に入れる。合鍵と同じなので、**人に見せない・AI の会話に貼らない**' ),
				array( '③ 拡張機能のファイル（ship-○○.mcpb）※ Claude のアプリを使うときだけ', 'ダブルクリックして入れる（5.）' ),
				array( '（Antigravity・Claude Code を使うとき）そのまま貼れる設定・コマンド', '6.・7. で使う' ),
			)
		);
		self::box( 'トークンは AI の会話に貼らないでください', array( 'トークンは、アプリの設定の欄にだけ入れます。AI の会話に貼ると、AI の会社のサーバーを通ってしまいます。' ), 'warn' );

		self::h( '3', '使うアプリの手順を選ぶ' );
		self::p( '自分が使うアプリの節だけ読めば足ります。どのアプリも「① と ② を設定に入れる」だけです。' );
		self::fig( 'pm_apps', 'アプリごとの入れ方（早見）' );
		self::table(
			array( '使う AI のアプリ', '読む節' ),
			array(
				array( 'ChatGPT のデスクトップアプリ（Codex）・Codex の CLI・IDE', '4.' ),
				array( 'Claude のデスクトップアプリ', '5.' ),
				array( 'Antigravity（アプリ・IDE・CLI）', '6.' ),
				array( 'Claude Code（ターミナル）', '7.' ),
				array( 'そのほかの MCP に対応した AI（Cursor など）', '下の「そのほかのアプリ」' ),
			)
		);
		self::p( '**そのほかのアプリ**：アプリの「MCP サーバーを追加する」画面で、種類は「Streamable HTTP」（または「HTTP」）、URL に ①、ヘッダーに名前 `X-Ship-MCP-Token`・値 ② を入れます。管理者から届いた「mcpServers の形」の設定を貼れるアプリもあります。' );

		self::h( '4', 'ChatGPT のアプリ（Codex）' );
		self::p( 'ChatGPT のデスクトップアプリの設定から入れます。Codex の CLI・IDE の拡張も同じ設定を使うので、どれか1つで入れれば、ほかでも使えます。' );
		self::ol(
			array(
				'「設定」を開き、「**プラグイン、スキル、MCP を管理**」を開く',
				'「**MCP**」のタブを選んで、「**追加**」を押す。「カスタム MCP に接続する」の画面が開きます',
				'「名前」に、半角の英数字と - で名前を入れる（例：`ship-example`。サイトが複数なら `ship-example2` などに）',
				'「MCP サーバーのタイプ」で「**ストリーミング可能な HTTP**」を選ぶ（最初は「STDIO」が選ばれています）',
				'「URL」に ① を貼る',
				'「ヘッダー」の左の欄（キー）に `X-Ship-MCP-Token`、右の欄（値）に ② を貼る。「Bearer トークン環境変数」「環境変数からのヘッダー」は空のまま',
				'「**保存する**」を押す。MCP の一覧に出て、オンになっていれば完了です',
			)
		);
		self::fig( 'pm_chatgpt_open', '「設定」→「プラグイン、スキル、MCP を管理」→「MCP」→「追加」', true );
		self::fig( 'pm_chatgpt_form', '「カスタム MCP に接続する」の画面で入れるところ', true );
		self::ul( array( 'つないだ後は、**新しい会話**で頼みます（8.）。' ) );

		self::h( '5', 'Claude のアプリ（デスクトップ）' );
		self::p( '管理者から届いた ③ のファイルを入れて、② を貼ります。Claude のアプリは、最新の版にしておきます。' );
		self::ol(
			array(
				'③ のファイル（`ship-example.mcpb` など）を**ダブルクリック**する。Claude のアプリが開きます（開かないときは、Claude の「設定」→「拡張機能」の画面に、ファイルをドラッグします）',
				'「Ship Content MCP（サイト名）をインストールしますか？」と出たら「**インストール**」を押す（「Claude が審査していない拡張機能…を追加しますか？」と出たら「**拡張機能を追加**」）',
				'拡張機能の設定の「**トークン**」の欄に ② を貼る（「写真のフォルダ」は空のままでかまいません）',
				'「**保存**」を押す。拡張機能が「有効」になっていれば完了です',
			)
		);
		self::fig( 'pm_claude_install', 'ファイルを開いて「インストール」', true );
		self::fig( 'pm_claude_token', '「トークン」の欄に ② を貼って「保存」', true );
		self::ul( array( '拡張機能は、そのパソコンの Claude のアプリで使えます（Web 版の Claude・スマホのアプリでは使えません）。', 'トークンを入れ替えるときは、「設定」→「拡張機能」でこの拡張機能を開き、「トークン」を貼り直して保存します。' ) );

		self::h( '6', 'Antigravity（アプリ・IDE・CLI）' );
		self::p( 'Antigravity は、設定ファイル（`mcp_config.json`）に、管理者から届いた「Antigravity に貼る設定」を足します。アプリ・IDE・CLI は同じファイルを使うので、どれか1つで足せば、ほかでも使えます。' );
		self::p( '**IDE で足す（画面で）**' );
		self::ol(
			array(
				'エージェントの欄の上の「…」→「**MCP Servers**」を開く',
				'「**Manage MCP Servers**」→「**View raw config**」を押す（`mcp_config.json` が開きます）',
				'届いた設定を貼る。ファイルが空か `{"mcpServers": {}}` だけなら、届いた設定で丸ごと置き換える。ほかのサーバーがあるときは、届いた設定の `"ship-…": { … }` のかたまりを、`"mcpServers": {` のすぐ後ろに貼り、かたまりの最後に `,`（カンマ）を足す',
				'保存して、MCP Servers の一覧に戻る。サーバーに緑の印とツールの数が出れば完了です（出なければ、そのサーバーの「⋮」→「Restart」）',
			)
		);
		self::fig( 'pm_agy_config', '「MCP Servers」→「Manage MCP Servers」→「View raw config」に貼る', true );
		self::p( '**アプリで足す**：「Customizations」→「Installed」→「MCP Servers」の見出しの「Copy Config File Path」で、ファイルの場所をコピーします。そのファイルをテキストエディタで開いて、上の 3. と同じように貼って保存し、サーバーの「⋮」→「Restart」を押します。' );
		self::p( '**ターミナルが使えるなら（いちばん簡単）**：管理者から届いた「Antigravity に登録するコマンド」（`agy mcp add` で始まる1行）を、ターミナルに貼って実行します。`agy` を起動して `/mcp` と打ち、サーバーに ✓ とツールの名前が出れば完了です。' );
		self::ul( array( '設定ファイルにはトークンがそのまま入ります。ファイルを人に渡さないでください。' ) );

		self::h( '7', 'Claude Code（ターミナル）' );
		self::ol(
			array(
				'管理者から届いた「Claude Code に登録するコマンド」（`claude mcp add` で始まる1行）を、丸ごとコピーする',
				'ターミナル（Mac は「ターミナル」、Windows は「PowerShell」）に貼って実行する',
				'`claude` と打って Claude Code を起動し（起動していれば、終了して起動し直す）、`/mcp` と打つ。サイトが「connected」になっていれば完了です',
			)
		);
		self::fig( 'pm_claude_code', 'コマンドを貼って実行し、`/mcp` で確かめる', true );
		self::ul( array( 'Claude のデスクトップアプリの「Code」も、ここで登録したサイトを使います。', '登録をやり直すときは、先に `claude mcp remove ship-example --scope user`（`ship-example` はコマンドの中の名前）で前の登録を消します。' ) );

		self::h( '8', 'つながったか確かめる' );
		self::p( 'AI の**新しい会話**で「登録した MCP サーバー（ship-example）のツールで、使える投稿タイプを見せて」と頼みます。施工事例などの名前が出たら、つながっています。つなぐ前に開いていた会話には、ツールが出ないことがあります。2回目からは、新しい会話でも何もしなくてもつながります。' );
		self::fig( 'pm_ai_check', 'つながったか確かめる（例）', true );

		self::h( '9', '使い方' );
		self::p( 'AI の会話で、伝えたいことを普通に書きます。事実（費用・工期・製品名・お客様の名前）は、渡したものだけが使われます。足りないと AI が聞いてきます。' );
		self::box( '頼み方の例', array( '施工事例の下書きを作ってください。', '・地域：○○市（番地は書かない）／建物：木造2階建て／施工箇所：外壁・屋根', '・お客様のご要望：（聞いた内容）／ご提案：（提案した内容）', '・費用・工期：（書いてよければ）', '・写真：ピクチャの「現場A」フォルダ。before_ で始まるものが施工前、after_ が施工後' ), 'plain' );
		self::fig( 'pm_request', '頼み方と返事の例', true );
		self::ul( array( '写真は、パソコンの中のファイルなら、その場所を伝えます。誰でも開ける URL にあるなら、その URL を伝えるだけで、サイトが取り込みます。AI が「このコマンドを実行してよいか」「取り込んでよいか」と聞いたら「許可」します。', '作り終わったら、WordPress の管理画面の「下書き」で確かめ、プレビューを見て直してから、人が公開します。', '直したいときは「下書き ○○ のご提案を、こう直して」と頼みます。' ) );
		self::h3( '公開済みの記事を参考にする' );
		self::box( '頼み方の例', array( '公開済みの施工事例「（題名の一部）」を参考に、同じ構成（使う入力欄・写真の並べ方）で、次の現場の下書きを作ってください。', '参考の記事の文章や数字（費用・お客様の名前など）は写さないでください。' ), 'plain' );

		self::h( '10', '写真で気をつけること' );
		self::ul( array( '送れるのは JPEG・PNG・WebP だけです。iPhone の HEIC は、JPEG に変えてから送ります。', '撮影場所（GPS）などの情報は、サイトに登録するときに消えます。', '**サイトに登録した写真は、記事が下書きのままでも、URL を知っていれば誰でも見られます。**公開してよい写真だけを送ってください（お客様の顔・表札・車のナンバーに注意）。' ) );

		self::h( '11', '別のサイト・別のパソコンで使う' );
		self::ul( array( '**別のサイト**：トークンはサイトごとです。管理者から、そのサイトの ①②（Claude のアプリは ③ も）をもらって、別の名前（例：`ship-example2`）でもう一度入れます。', '**別のパソコン**：パソコンごとにトークンをもらいます。古いパソコンを使わなくなったら、管理者に伝えて止めてもらいます。' ) );

		self::h( '12', '困ったとき' );
		self::p( '画面に出た言葉で、下の表から探します。表にないときや直らないときは、**画面に出た言葉（画面の写真）・使っているアプリの名前・いつ何をしたか**を管理者に送ります。トークン・パスワードは送らないでください。' );
		self::table(
			array( '出る言葉・様子', 'すること' ),
			array(
				array( 'アプリで「エラー」「failed」と出る・ツールが出ない', '① の URL が最後の `/mcp` まで正しいか、ヘッダーの名前が `X-Ship-MCP-Token`（大文字・小文字も同じ）か、② が `smcp_` から最後まで切れずに入っているかを確かめる' ),
				array( 'ChatGPT のアプリで、URL の欄が出ない・「起動用コマンド」の欄が出る', 'タイプが「STDIO」になっています。「ストリーミング可能な HTTP」を選ぶ（保存した後に変えるときは、一度消してから追加し直す）' ),
				array( 'Claude のアプリで、拡張機能を入れられない', 'アプリを最新の版にする。ファイルの名前が `.mcpb` のまま（`.zip` などに変わっていない）か確かめる' ),
				array( 'Claude のアプリで、ツールが出ない', '「設定」→「拡張機能」で、この拡張機能が「有効」か、「トークン」の欄に ② が入っているかを確かめる' ),
				array( 'Antigravity で、サーバーに ✗ が出る・一覧に出ない', '貼った設定の形（カンマ・カッコ）を確かめる。ほかのサーバーと名前が重なっていないか確かめる。直したら「⋮」→「Restart」' ),
				array( '認証に失敗しました（MCP-002：トークンが違います）', '② を、前後の空白なしで入れ直す' ),
				array( '認証に失敗しました（MCP-002：このトークンは止められています）・前は使えていたのに使えない', '管理者に新しいトークンをもらって、アプリの設定の ② を入れ替える' ),
				array( 'ID とパスワードを聞かれる・401 と出る', '管理者に伝える（サイトの設定の問題です）' ),
				array( 'AI が「手順にあるツールが、一覧にない」と言う', 'サイトのプラグインが新しくなる前に始めた会話です。AI に作業を下書きに保存してもらい、新しい会話で続ける' ),
				array( 'AI が WordPress の管理画面やログインを使おうとする', '止めて、「MCP のツールだけで進めて」と伝える。WordPress の ID・パスワードは AI に渡さない（下書きも写真も、MCP のツールだけで扱えます）' ),
				array( 'アップロード用 URL が使えません', 'AI に「写真をもう一度送って」と頼む（URL は30分・1回だけ使えます）' ),
				array( 'AI が「写真を登録できない」と言う', '写真の URL（誰でも開けるもの）か、写真のファイルの場所を AI に伝える。それでもだめなら、写真なしで下書きを作ってもらい、写真は WordPress の管理画面で入れる（AI には管理画面を使わせない）' ),
				array( 'ほかの編集があった・編集中（CONFLICT-001）', '管理画面でその記事を開いている人に閉じてもらってから、もう一度頼む' ),
			)
		);
		self::p( 'パソコンをなくしたとき、担当を外れたときは、すぐに管理者に伝えて、トークンを止めてもらいます。' );
	}

	// ---- 部品 ----------------------------------------------------------------------

	/** 変数を埋めて、**太字** と `コード` だけを HTML にする（ほかはエスケープ）。 */
	private static function t( string $text ): string {
		$text = strtr( $text, self::$vars );
		$html = esc_html( $text );
		$html = (string) preg_replace( '/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $html );
		return (string) preg_replace( '/`(.+?)`/u', '<code>$1</code>', $html );
	}

	private static function title( string $title, string $lead ): void {
		echo '<div class="scm-help-title"><h2>' . self::t( $title ) . '</h2><p>' . self::t( $lead ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
	}

	private static function h( string $num, string $text ): void {
		echo '<h3 class="scm-h"><span>' . esc_html( $num ) . '</span>' . self::t( $text ) . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
	}

	private static function h3( string $text ): void {
		echo '<h4 class="scm-h4">' . self::t( $text ) . '</h4>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
	}

	private static function p( string $text ): void {
		echo '<p>' . self::t( $text ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
	}

	/**
	 * @param list<string> $items
	 */
	private static function ul( array $items ): void {
		echo '<ul class="scm-ul">';
		foreach ( $items as $i ) {
			echo '<li>' . self::t( $i ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
		}
		echo '</ul>';
	}

	/**
	 * @param list<string> $items
	 */
	private static function ol( array $items ): void {
		echo '<ol class="scm-ol">';
		foreach ( $items as $i ) {
			echo '<li>' . self::t( $i ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
		}
		echo '</ol>';
	}

	/**
	 * @param list<string>       $head
	 * @param list<list<string>> $rows
	 */
	private static function table( array $head, array $rows ): void {
		echo '<table class="widefat striped scm-table"><thead><tr>';
		foreach ( $head as $h ) {
			echo '<th>' . self::t( $h ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr>';
			foreach ( $r as $c ) {
				echo '<td>' . self::t( $c ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * @param list<string> $lines
	 */
	private static function box( string $title, array $lines, string $kind = 'note' ): void {
		echo '<div class="scm-box scm-box-' . esc_attr( $kind ) . '"><p class="scm-box-title">' . self::t( $title ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
		foreach ( $lines as $l ) {
			echo '<p>' . self::t( $l ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
		}
		echo '</div>';
	}

	private static function pre( string $text ): void {
		echo '<pre class="scm-pre">' . esc_html( strtr( $text, self::$vars ) ) . '</pre>';
	}

	private static function link_button( string $label, string $url ): void {
		echo '<p class="scm-noprint"><a class="button button-primary" href="' . esc_url( strtr( $url, self::$vars ) ) . '">' . esc_html( $label ) . '</a></p>';
	}

	private static function fig( string $name, string $caption, bool $mock = false, int $max = 900 ): void {
		++self::$fig;
		$file = SHIP_CONTENT_MCP_DIR . '/assets/help/' . $name . '.webp';
		$size = is_readable( $file ) ? @getimagesize( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 読めない画像は大きさなしで出す
		$dims = is_array( $size ) ? ' width="' . (int) $size[0] . '" height="' . (int) $size[1] . '"' : '';
		$url  = plugins_url( 'assets/help/' . $name . '.webp', SHIP_CONTENT_MCP_FILE );
		echo '<figure class="scm-fig" style="max-width:' . (int) $max . 'px"><img src="' . esc_url( $url ) . '"' . $dims . ' alt="' . esc_attr( $caption ) . '" loading="lazy" decoding="async">';
		echo '<figcaption>図' . (int) self::$fig . '　' . self::t( $caption ) . ( $mock ? '<span class="scm-mock">（画面のイメージ）</span>' : '' ) . '</figcaption></figure>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- t() でエスケープ済み
	}

	private static function style(): void {
		echo '<style>
.scm-help{max-width:960px;overflow-wrap:anywhere}.scm-help code,.scm-help td{word-break:break-all}
.scm-help-top{margin:14px 0 6px;display:flex;flex-wrap:wrap;gap:6px}
.scm-help-status{margin:10px 0 24px}.scm-help-status th{width:200px}
.scm-mark{display:inline-block;width:20px;height:20px;line-height:20px;text-align:center;border-radius:50%;color:#fff;font-weight:700;font-size:12px}
.scm-mark.ok{background:#00a32a}.scm-mark.ng{background:#d63638}
.scm-help-title{margin:28px 0 8px;padding:14px 16px;background:#fff;border-left:4px solid #b44a1e}
.scm-help-title h2{margin:0 0 4px;font-size:1.5em}.scm-help-title p{margin:0;color:#50575e}
.scm-h{display:flex;align-items:center;gap:10px;font-size:1.25em;margin:28px 0 10px;padding-bottom:6px;border-bottom:1px solid #dcdcde}
.scm-h span{display:inline-flex;align-items:center;justify-content:center;min-width:28px;height:28px;border-radius:50%;background:#b44a1e;color:#fff;font-size:14px}
.scm-h4{font-size:1.05em;margin:18px 0 6px}
.scm-help p,.scm-help li{font-size:14px;line-height:1.8}
.scm-ul{list-style:disc;margin-left:1.6em}.scm-ol{margin-left:1.8em}
.scm-table{margin:8px 0 14px}.scm-table td,.scm-table th{font-size:13px;line-height:1.6;vertical-align:top}
.scm-box{margin:12px 0;padding:10px 14px;border:1px solid #f0c27a;background:#fff8e5;border-radius:4px}
.scm-box-warn{border-color:#f0a8a8;background:#fcf0f1}.scm-box-plain{border-color:#dcdcde;background:#f6f7f7}
.scm-box p{margin:4px 0}.scm-box-title{font-weight:700}
.scm-pre{white-space:pre-wrap;word-break:break-all;background:#f6f7f7;border:1px solid #dcdcde;padding:10px 12px;font-size:12px;line-height:1.6}
.scm-fig{margin:12px auto 18px;text-align:center}.scm-fig img{max-width:100%;height:auto;border:1px solid #dcdcde;border-radius:4px;background:#fff}
.scm-fig figcaption{font-size:12px;color:#646970;margin-top:4px}.scm-mock{color:#b44a1e;margin-left:4px}
@media print{
#adminmenumain,#adminmenuback,#adminmenuwrap,#wpadminbar,#wpfooter,.nav-tab-wrapper,.wrap>h1,.notice,.update-nag,.scm-noprint{display:none!important}
#wpcontent,#wpbody-content{margin:0!important;padding:0!important}html.wp-toolbar{padding:0!important}
.scm-fig,.scm-box,.scm-table tr{break-inside:avoid}.scm-h,.scm-h4{break-after:avoid}
}
</style>';
	}
}
