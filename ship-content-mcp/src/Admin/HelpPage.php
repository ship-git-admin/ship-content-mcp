<?php
/**
 * 管理画面の「使い方（管理者向け）」「使い方（制作担当者向け）」タブ（0.9.16 で2つのタブに分けた）。
 *
 * - 取説の文は、どの案件でも同じにする。サイト名・ドメイン・入口の URL は差し込まない（案件名が取説に出ないように。0.9.16）。
 *   差し込むのは、設定の値（招待コード・許可の期限の日数）と、管理画面へのリンクだけ。
 * - 管理者向けの最初の「このサイトの状態」だけは、このサイトの設定を確かめる表（URL・サイト名は出さない）。
 * - 写真は assets/help/ の画像（架空のサイト「サンプル工務店」で撮ったもの。AI のアプリの画面は「画面のイメージ」）。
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
use ShipContentMcp\Security\OAuth;

defined( 'ABSPATH' ) || exit;

final class HelpPage {

	/** 使い方で使う画像（assets/help/<名前>.webp）。試験で、すべてあることを確かめる。 */
	public const IMAGES = array(
		'pm_flow_oauth',
		'admin_settings_oauth',
		'admin_invite_form',
		'admin_invite_result',
		'pm_authorize',
		'admin_invite_list',
		'admin_prelaunch',
		'pm_ai_admin_message',
		'pm_paste_prompt_oauth',
		'pm_ai_registered_oauth',
		'pm_basic_dialog',
		'pm_auth_done',
		'pm_ai_check',
		'pm_request',
		'pm_ai_pm_fix',
		'pm_authorize_error',
		'pm_authorize_antigravity',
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
			'{entry}'       => self::ENTRY_EXAMPLE,
			'{invite_days}' => (string) $s['oauth_invite_days'],
			'{grant_days}'  => (string) $s['oauth_grant_days'],
			'{keys_url}'    => admin_url( 'options-general.php?page=' . SettingsPage::SLUG . '&tab=keys' ),
		);
		self::$fig  = 0;

		$other = 'pm' === $who ? array( 'help', '管理者向けの取説は「使い方（管理者向け）」タブにあります。' ) : array( 'help_pm', '制作担当者に渡す取説は「使い方（制作担当者向け）」タブにあります（そのまま印刷・PDF にして渡せます）。' );

		self::style();
		echo '<div class="scm-help">';
		echo '<div class="scm-help-top scm-noprint"><button type="button" class="button button-primary" onclick="window.print();">' . ( 'pm' === $who ? '制作担当者向けの取説を印刷・PDF に保存' : '管理者向けの取説を印刷・PDF に保存' ) . '</button>';
		echo ' <a class="button" href="' . esc_url( admin_url( 'options-general.php?page=' . SettingsPage::SLUG . '&tab=' . $other[0] ) ) . '">' . esc_html( $other[1] ) . '</a></div>';
		echo '<p class="description scm-noprint">どの案件でも同じ内容です（期限の日数だけ、このサイトの設定の値）。写真は、架空のサイト「サンプル工務店」で撮ったものです。AI のアプリの画面は「画面のイメージ」で、実際の画面とは細部が違うことがあります。</p>';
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
		$p       = Policies::get();
		$policy  = '' !== $p['site']['text'] || array() !== array_filter( array_column( $p['types'], 'text' ) );
		$invites = 0;
		$grants  = 0;
		foreach ( DeviceKeys::all() as $row ) {
			if ( ! empty( $row['revoked_at'] ) || OAuth::expired( $row ) ) {
				continue;
			}
			$kind     = OAuth::kind( $row );
			$invites += 'invite' === $kind ? 1 : 0;
			$grants  += 'oauth' === $kind ? 1 : 0;
		}
		$rows = array(
			array( 'MCP を受け付ける', (bool) $s['enabled'], $s['enabled'] ? '有効' : '無効（「基本設定」で有効にする）' ),
			array( 'ブラウザで許可してつなぐ', (bool) $s['auth_oauth'], $s['auth_oauth'] ? '有効（招待コード ' . $s['oauth_invite_days'] . ' 日・接続の期限の初期値 ' . $s['oauth_grant_days'] . ' 日）' : '無効（「基本設定」で有効にする）' ),
			array( '書き込める投稿タイプ', array() !== $writable, array() !== $writable ? implode( '・', $writable ) : 'まだない（「基本設定」で「試験中」以上にする）' ),
			array( '制作方針', $policy, $policy ? '書いてある（版 ' . Policies::version() . '）' : 'まだ書いていない（「制作方針」タブ）' ),
			array( '入口', true, str_starts_with( $endpoint, 'https://' ) ? 'https://（このまま制作担当者に教えられます）' : 'http://（https:// で開けるなら、招待コードを発行するときに入口の URL を https:// に変える）' ),
			array( '招待コード・接続', true, '未使用の招待コード ' . $invites . ' 件・有効な接続 ' . $grants . ' 件' ),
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
		self::title( '管理者向け：招待コードを発行して、制作担当者に渡す', '制作担当者が自分の AI から記事の下書きを作れるようにする手順です。' );

		self::h( '1', 'このしくみと、管理者がすること' );
		self::p( '制作担当者が自分の AI（Claude・Codex・Antigravity など）に頼むと、サイトに記事の下書きができます。管理者がするのは、**招待コード**を発行して制作担当者に送ることだけです。制作担当者は、AI に文を貼るか（つなぎ方A）、AI のアプリの設定の画面に入口の URL を登録して（つなぎ方B）、ブラウザで招待コードを入れて許可します。' );
		self::fig( 'pm_flow_oauth', '全体の流れ' );
		self::ol( array( '最初に1回、サイトの準備を確かめる（Basic 認証があるサイトでは、サーバーの設定を1か所変える）', '制作担当者のパソコン1台ごとに、招待コードを発行する', '出てきた「① AI に貼る文」「② 招待コード」「③ 入口の URL」を制作担当者に DM で送る', 'サイトを公開するときに、MCP を片付けて外す' ) );
		self::box(
			'このやり方のよいところ',
			array(
				'制作担当者は招待コードを**ブラウザの画面にだけ**入れます。秘密が AI の会話に入らない（AI の会社のサーバーを通らない）ので、トークンを貼る方式より安全です。',
				'Windows でも Mac でも同じ手順です。制作担当者がコマンドを打つ必要は、ほとんどありません。',
				'Claude のアプリ・ChatGPT のアプリ（Codex）・Antigravity は、アプリの設定の画面に入口の URL を登録する、それぞれの標準のつなぎ方でつながります（制作担当者向けの 4.）。',
				'招待コードは1回だけ・{invite_days} 日以内に使えます。許可した接続の期限は発行するときに選べ（1週間〜1年・無期限。初期 {grant_days} 日）、一覧から1台ずつ止められます。',
			)
		);
		self::box( '大事なこと', array( 'この仕組みは、**公開前（制作中）のサイトで使う前提**です。サイトを公開するときは、必ずプラグインごと外します（8.）。' ), 'warn' );

		self::h( '2', '最初に1回：サイトの準備を確かめる' );
		self::p( '「基本設定」で確かめます。上の「このサイトの状態」がすべて ✓ なら、準備はできています。デモサイトで整えておけば、コピーしたサイトにもそのまま入ります。' );
		self::fig( 'admin_settings_oauth', '「基本設定」の関係する項目' );
		self::table(
			array( '確かめること', 'よい状態' ),
			array(
				array( 'MCP を受け付ける', '有効' ),
				array( 'ブラウザで許可してつなぐ（OAuth）', '有効（初期で有効）' ),
				array( '招待コード・接続の期限', '初期は 7日・90日。接続の期限は、招待コードを発行するときにも選べる' ),
				array( 'Web 版の AI からの接続も許す', 'ふつうはオフ。Claude のアプリ（デスクトップのチャット・Web 版）のカスタムコネクタでつなぐ制作担当者がいて、入口が https:// のときだけオン（Claude Code・Codex・Antigravity は、オフのままでつながります）' ),
				array( '使う投稿タイプ', '「試験合格」か「稼働」' ),
				array( '制作方針', '書いてある（AI はつないで最初に受け取り、途中で変わったら保存の前に読み直します）' ),
			)
		);
		self::ul( array( 'REST を止めるコード（セキュリティの Snippet など）があるサイトでは、`ship-content/` を通す例外が要ります。', '制作担当者に教える入口は https:// をおすすめします（`{entry}`）。Claude のアプリのカスタムコネクタは https:// だけです（Claude Code は http:// でも「AI に貼る文」でつながり、Codex・Antigravity は http:// でもアプリの画面でつながります）。' ) );
		self::h3( 'Basic 認証があるサイト（公開前のサイト）' );
		self::p( 'AI は、Basic 認証を付けたまま接続の手続きをできません。そこで、**AI が自動で呼ぶ道だけ**を Basic 認証の例外にします。サイトのページと、制作担当者が許可する画面は Basic 認証のままです。例外にした道も、トークンがなければ何もできません。' );
		self::p( 'サーバーの `.htaccess` の、Basic 認証の部分（`AuthUserFile` から `require valid-user` まで）を、次の形にします。**変更する前に `.htaccess` の控えを取ってください。**' );
		self::pre(
			"SetEnvIf Request_URI \"^/wp-json/ship-content/(mcp|oauth/(register|token|revoke)|upload/[a-f0-9]{48})/?$\" SHIP_MCP_OPEN\n"
			. "SetEnvIf Request_URI \"^/\\.well-known/(oauth-protected-resource|oauth-authorization-server|openid-configuration)\" SHIP_MCP_OPEN\n"
			. "AuthUserFile （いまの行のまま）\nAuthName （いまの行のまま）\nAuthType Basic\n<RequireAny>\nRequire env SHIP_MCP_OPEN\nRequire env REDIRECT_SHIP_MCP_OPEN\nRequire valid-user\n</RequireAny>"
		);
		self::ul( array( 'サーバーの管理画面（Xserver の「アクセス制限」など）で Basic 認証を設定し直すと、この形が元に戻ることがあります。戻ると、ブラウザで許可する接続だけが使えなくなります。', 'WordPress がドメインの直下にあるサイトで使えます。' ) );

		self::h( '3', '招待コードを発行する' );
		self::p( '「接続」タブのいちばん上、「招待コードを発行する」で入れて、ボタンを押します。' );
		self::fig( 'admin_invite_form', '「接続」タブの「招待コードを発行する」' );
		self::table(
			array( '項目', '入れるもの' ),
			array(
				array( 'ユーザー', 'そのままでよい（最初は「MCP 用のユーザーを新しく作る」、2回目からは作った MCP 用のユーザーが選ばれています）。この接続で作った下書きは、このユーザーが作ったものになります' ),
				array( '制作担当者の名前', 'あとで見分けるための名前（例：山田（MacBook））' ),
				array( '接続の期限', '制作担当者が「許可する」を押した日から、つながる期間（1週間・1か月・3か月・6か月・1年・無期限）。最初は基本設定の値（{grant_days} 日）が選ばれています。短い試しなら短く、担当の制作担当者なら長くする。無期限は、一覧で「止める」を押すか、公開の前に片付けるまで使えます' ),
				array( '入口の URL', 'https:// の入口があれば https:// に変える（`{entry}`）。「/wp-json/…」は変えない。AI に登録する名前（ship-…）は、この URL のドメインから決まります' ),
			)
		);
		self::ul( array( '**制作担当者1人のパソコン1台ごとに1つ**発行します。' ) );
		self::link_button( '「接続」タブを開く', '{keys_url}' );

		self::h( '4', '制作担当者に送る' );
		self::p( '発行すると、緑の枠に3つ出ます。それぞれ「コピー」を押して、制作担当者に DM で送ります。「使い方（制作担当者向け）」タブを印刷・PDF にして一緒に渡すと、制作担当者が迷いません。' );
		self::fig( 'admin_invite_result', '発行した直後の画面（招待コードは使えない例）' );
		self::table(
			array( '送るもの', '制作担当者がすること' ),
			array(
				array( '① AI に貼る文', '自分の AI にそのまま貼る（秘密は入っていません）' ),
				array( '② 招待コード', 'ブラウザに出る「接続の許可」の画面に入れて「許可する」を押す。**AI には貼らない**' ),
				array( '③ 入口の URL', 'つなぎ方B で、AI のアプリ（Claude のアプリ・ChatGPT のアプリ（Codex）・Antigravity）の設定の画面に登録する（秘密は入っていません）' ),
				array( '（Basic 認証があるサイト）サイトの確認用の ID とパスワード', '許可の画面を開いたときに、ブラウザが聞いてくるので入れる' ),
			)
		);
		self::ul( array( '**招待コードはこの1回しか表示されません。**サーバーには招待コードそのものは残りません。', '招待コードは、使われるまでの間は合鍵と同じです。DM でだけ送り、送り先を間違えたら 6. の「止める」を行います。' ) );

		self::h( '5', '制作担当者がブラウザで許可する画面' );
		self::p( '制作担当者が AI に文を貼るか、アプリの画面に入口の URL を登録してつなぎ始めると、制作担当者のブラウザに次の画面が出ます。制作担当者が招待コードを入れて「許可する」を押すと、一覧に「ブラウザで許可した接続」として出ます。' );
		self::fig( 'pm_authorize', '「AI からの接続を許可しますか？」の画面', false, 520 );
		self::ul( array( '「つなごうとしている AI」は、AI が名乗った名前です（文を貼ってつなぐ AI は「コマンドでつなぐ AI（Claude Code など）」、アプリの画面でつなぐ AI は「Claude」「Codex」「Google Antigravity」などの名前）。', '画面には「人から送られてきたリンクで開いた場合は、許可しないでください」と出ます。', '招待コードを続けて間違えると、15分受け付けなくなります。' ) );

		self::h( '6', '止める・発行し直す' );
		self::p( '「接続」タブの一覧で、その行の「止める」を押します。止めた瞬間から、その AI ではつながりません。止めた行は消さずに残ります（「記録」タブと照らし合わせるため）。' );
		self::fig( 'admin_invite_list', '一覧（見本の行）' );
		self::table(
			array( 'こんなとき', 'すること' ),
			array(
				array( '招待コードを間違った相手に送った', 'その招待コードを止めて、新しく発行して送り直す' ),
				array( '制作担当者が担当を外れた・パソコンをなくした', 'その制作担当者の接続を止める' ),
				array( '制作担当者がパソコンを替えた', '新しいパソコン用に招待コードを発行する（古い接続は止める）' ),
				array( '接続の期限が切れた（発行のときに選んだ期間）', '新しい招待コードを発行して送る' ),
				array( '招待コードの期限が切れた（{invite_days} 日）', '新しく発行して送り直す' ),
			)
		);

		self::h( '7', 'デモサイトからコピーしたサイトで使う' );
		self::p( 'ブラウザで許可する接続は**サイトごと**です。コピーしたサイトでは、そのサイトの「接続」タブで招待コードを発行して、制作担当者に送ります（制作担当者はそのサイト用にもう一度許可します）。設定と制作方針は、コピーしたサイトにそのまま入ります。Basic 認証を設定したら、2. の例外の形にします。' );

		self::h( '8', '公開するとき：片付ける' );
		self::fig( 'admin_prelaunch', '「接続」タブの「公開の前に片付ける」' );
		self::ol(
			array(
				'「すべて止めて、MCP を止める」を押す（招待コード・接続・トークン・鍵がすべて止まり、MCP の入口がなくなります）',
				'「プラグイン」の画面で「Ship Content MCP」と「MCP Adapter」を無効にして、削除する（このプラグインの設定・制作方針・記録・ロールも消えます。作った下書きと写真は残ります）',
				'REST を止めるコードに足した `ship-content/` の例外を外す',
				'Basic 認証を外す（2. の例外の行も一緒に消えます）',
				'要らなければ、MCP 用のユーザーを削除する（作った下書きは、担当者に引き継ぐ）',
			)
		);

		self::h( '9', '困ったとき' );
		self::p( '制作担当者の AI は、つながらないときに原因を見分けます。**管理者が直すものだけ**、AI が「管理者に送る文」を作り、制作担当者がそれを送ってきます。制作担当者の側で直せるもの（写し間違い・アプリの開き直しなど）は、AI が制作担当者に直し方を伝えます。' );
		self::fig( 'pm_ai_admin_message', '制作担当者の AI が作る「管理者に送る文」の例' );
		self::p( 'AI が確かめた `.well-known/oauth-protected-resource` の状態で、サーバーの設定の問題が分かります：200 は正常、401（Basic）は 2. の Basic 認証の例外がない、404 は MCP か「ブラウザで許可してつなぐ」が止まっている（またはプラグインがない）。' );
		self::table(
			array( '制作担当者から届く言葉', '管理者がすること' ),
			array(
				array( '招待コードが違います', 'そのまま貼り直すよう伝える。直らなければ発行し直す' ),
				array( 'この招待コードは使用済みです／期限が切れています', '新しく発行して送る' ),
				array( 'ブラウザで許可する画面にならない・Needs authentication のまま', '2. の Basic 認証の例外、「ブラウザで許可してつなぐ」、https:// の入口を確かめる' ),
				array( '認証に失敗しました（MCP-002：接続の期限が切れたか、止められています）', '新しい招待コードを発行して送る' ),
				array( 'AI が「手順にあるツールが、ツールの一覧にない」と言う', 'プラグインが新しくなる前に始めた会話です。接続は切れていません。AI に手元の呼び出し（~/.ship-mcp）で続けてもらうか、新しい会話で始め直してもらう（ログインし直しは要らない）' ),
				array( 'AI が制作担当者に「設定ファイル（config.toml など）に書いて、アプリを開き直して」「インターネットにつながらない」と言う', 'AI のアプリの制限（サンドボックス）で止まったまま、文の手順を飛ばしています（0.9.33 より前のトークンの文でも起きます）。新しい「AI に貼る文」を送り、制作担当者から AI に「貼った文のとおり、許可を求めて実行して」と伝えてもらう' ),
				array( '前は使えていたのに、AI が「ツールが見つからない」と言う', '接続が切れています（期限切れ・止めた・AI のアプリがトークンを延長できなかった）。新しい招待コードを発行して送り、制作担当者の AI につなぎ直してもらう（AI に貼る文の手順をやり直す）。古い接続は止める' ),
				array( 'Claude のアプリのカスタムコネクタでつなげない', '入口が https:// か、基本設定の「Web 版の AI からの接続も許す」がオンかを確かめる（http:// の入口では使えない。そのときは Claude Code で「AI に貼る文」を使ってもらう）。「記録」タブに「register: invalid_redirect_uri」があれば、設定がオフ' ),
				array( 'Antigravity で「Authenticate」が出ない（Unauthorized のまま）', 'プラグインを 0.9.34 以上にする（それより前は、Antigravity の戻り先を受け付けない。「記録」タブに「register: invalid_redirect_uri」が出る）' ),
				array( 'MCP の入口が見つかりません（404）', '「MCP を受け付ける」と入口の URL を確かめる' ),
				array( 'この操作は許可されていません（AUTH-001）', '「Content MCP Operator」のユーザーで発行し直す' ),
				array( 'まだ書き込みが許可されていません（WRITE-001）', '投稿タイプを「試験中」以上にする' ),
				array( 'AI が「入力欄の構造が、管理者が確かめた後に変わっています」と言う・診断の「確かめた構造」が黄色', 'ACF の変更が意図どおりか・表示を確かめて、基本設定の「いまの構造を確かめ直した」を保存（書き込みは止まっていません）' ),
				array( 'AI が「分類の語を足せない」と言う（TERM-001）', '足してほしい語を分類の画面で足すか、基本設定の「AI が分類の語を足せる」を入にする' ),
				array( '管理者が確かめた後に変わりました（ACF-003）', '「入力欄が変わったら書き込みを止める」が入のときだけ出ます。表示を確かめて、基本設定の「いまの構造を確かめ直した」を保存' ),
			)
		);

		self::h( '10', '参考：WP-CLI・記録・トークン' );
		self::pre( "wp ship-content-mcp keys invite --for-user=new --label='山田（MacBook）' --grant-days=90 --entry-url={entry}\nwp ship-content-mcp keys list\nwp ship-content-mcp keys revoke --key-id=<鍵 ID>\nwp ship-content-mcp prelaunch --yes\nwp ship-content-mcp status" );
		self::ul(
			array(
				'「記録」タブに、AI の登録・許可・トークンの発行・認証の失敗・ツールの実行・管理の操作が残ります。招待コードやトークンの中身は残りません。',
				'ブラウザで許可する接続に対応していない AI には、「接続」タブの「トークンを発行する」を使えます（トークンは AI の会話に入ります）。トークンの「AI に貼る文」も、招待コードの文と同じく、AI がつないで、その会話のまま記事を作れます（ブラウザの許可はありません）。',
			)
		);
	}

	// ---- 制作担当者向け -------------------------------------------------------------------

	private static function pm(): void {
		self::$fig = 0;
		self::title( '制作担当者向け：AI につないで、記事の下書きを作る', 'サイト（WordPress）に、自分の AI から記事の下書きを作るための手順です。文を AI に貼るか、AI のアプリの設定の画面に入口の URL を登録して、ブラウザで「許可する」を押すだけです。' );

		self::h( '1', 'これでできること' );
		self::p( 'AI に普通の言葉で頼むと、サイトに記事の下書きができます。公開は、人が WordPress の管理画面で確かめてから行います。AI にできるのは、下書きの作成と修正だけです（公開・削除はできません）。' );
		self::fig( 'pm_flow_oauth', '全体の流れ' );

		self::h( '2', '用意するもの・つなぎ方を選ぶ' );
		self::table(
			array( '管理者から届くもの', '使い方' ),
			array(
				array( '① AI に貼る文', '「つなぎ方A」で、自分の AI にそのまま貼る（秘密は入っていません）' ),
				array( '② 招待コード（XXXX-XXXX-XXXX-XXXX-XXXX）', 'ブラウザの「接続の許可」の画面にだけ入れる。**AI には貼らない**。1回だけ・{invite_days} 日以内' ),
				array( '③ 入口の URL（…/wp-json/ship-content/mcp）', '「つなぎ方B」で、AI のアプリの設定の画面に登録する（秘密は入っていません）' ),
			)
		);
		self::p( 'つなぎ方は2つあります。使う AI のアプリで選びます。どちらでも、最後にブラウザで招待コードを入れて「許可する」を押します（5.）。' );
		self::table(
			array( '使う AI', 'つなぎ方' ),
			array(
				array( 'Claude のアプリ（デスクトップのチャット・Web 版）', '**B（4.）**。入口の URL が https:// で、管理者が「Web 版の AI からの接続」を許しているときだけ。http:// のときは、Claude Code で A を使う' ),
				array( 'Claude Code（デスクトップアプリの「Code」・ターミナル）', '**A（3.）**。http:// でも https:// でも同じ' ),
				array( 'Codex（ChatGPT のデスクトップアプリ・Codex の CLI・IDE）', '**B（4.）**か A（3.）。http:// でも使える' ),
				array( 'Antigravity（アプリ・IDE・CLI）', '**B（4.）**。http:// でも使える（許可の後に、出たコードを Antigravity に貼る手間が1つあります）' ),
				array( 'Cursor・VS Code など、コマンドを実行できる AI', 'A（3.）' ),
			)
		);
		self::box( '招待コードは AI に貼らないでください', array( '招待コードは、ブラウザに出る「接続の許可」の画面にだけ入れます。AI に貼ると、AI の会社のサーバーを通ってしまいます。' ) );

		self::h( '3', 'つなぎ方A：文を AI に貼る（Claude Code・Codex など）' );
		self::p( 'コマンドを実行できる AI に「① AI に貼る文」を貼ると、AI がつなぐ準備から、つながったかの確かめまでを自分で行います。`/mcp`・ターミナル・設定の画面は使いません。' );
		self::ol( array( '管理者から届いた「AI に貼る文」を、丸ごとコピーする', '自分の AI を開いて、新しい会話に貼って送る', 'AI が「このコマンドを実行してよいか」と聞いたら「**許可**」を押す。AI がつなぐ準備をして、ブラウザに「接続の許可」の画面を開きます（開かなかったときは、AI が出した URL をクリックして開きます）', 'ブラウザで招待コードを入れて「許可する」を押し（5.）、AI の画面に戻って「**許可した**」と伝える。AI が鍵を受け取って登録し、つながったかを確かめます' ) );
		self::fig( 'pm_paste_prompt_oauth', '届いた文を貼って送る', true );
		self::fig( 'pm_ai_registered_oauth', 'AI が許可の画面を開き、「許可した」と伝えると、つながったことを確かめて、その会話のまま使える（Claude Code の例）', true );

		self::h( '4', 'つなぎ方B：アプリの画面で登録する（Claude・Codex・Antigravity）' );
		self::p( '「③ 入口の URL」を AI のアプリの設定の画面に登録すると、アプリがブラウザに「接続の許可」の画面を開きます。そこで招待コードを入れて「許可する」を押すと、つながります（5.）。アプリの画面は英語のことがあるので、英語の表示も書いています。アプリが新しくなると、場所や名前が少し変わることがあります。' );
		self::h3( 'Claude のアプリ（デスクトップのチャット・Web 版）' );
		self::box( 'この方法を使えるとき', array( '入口の URL が **https://** で始まり、管理者が「Web 版の AI からの接続も許す」をオンにしているときだけです（Claude のアプリは、Anthropic のサーバーからサイトにつなぐため）。http:// のときは、Claude Code で「つなぎ方A」を使います。' ), 'warn' );
		self::ol(
			array(
				'Claude を開き、「Customize（カスタマイズ）」→「Connectors（コネクタ）」を開く',
				'「+ Add（追加）」→「Add custom connector（カスタムコネクタを追加）」を押す',
				'URL の欄に「③ 入口の URL」を貼って、「Continue（続ける）」を押す',
				'名前を確かめる（変えてもよい）。「Sign-in method（サインインの方法）」は Claude が選んだまま（OAuth・Automatic registration (DCR)）にして、「Add（追加）」を押す',
				'一覧に出たこのコネクタの「Connect（連携）」を押す。ブラウザに「接続の許可」の画面が開きます（5.）',
				'許可すると Claude に戻ります。会話の左下の「+」→「Connectors（コネクタ）」で、このコネクタをオンにして使います',
			)
		);
		self::ul( array( 'Team・Enterprise のプランでは、組織のオーナーが先に「Organization settings（組織の設定）」→「Connectors」で追加します。各自は「Customize」→「Connectors」で、そのコネクタの「Connect」を押すだけです。', 'Free のプランでは、カスタムコネクタは1つまでです。' ) );
		self::h3( 'Codex（ChatGPT のデスクトップアプリ）' );
		self::p( 'ChatGPT のデスクトップアプリ・Codex の CLI・IDE の拡張は、同じ設定を使います。どれか1つで登録すれば、ほかでも使えます。http:// の入口でも使えます。' );
		self::ol(
			array(
				'ChatGPT のデスクトップアプリで「Settings（設定）」→「MCP servers」を開く',
				'「Add server」を押す。名前（例：`ship-site`。半角の英数字と - だけ）を入れ、「Streamable HTTP」を選んで、URL の欄に「③ 入口の URL」を貼る',
				'「Save」を押してから、「Restart」を押す',
				'一覧のこのサーバーに出る「Authenticate」を押す。ブラウザに「接続の許可」の画面が開きます（5.）',
				'許可すると、ブラウザに「終わった」という画面が出ます。タブを閉じてアプリに戻ります。入力欄で `/mcp` と打つと、つながったサーバーが見えます',
			)
		);
		self::ul( array( 'ターミナルを使うなら `codex mcp add ship-site --url （③ 入口の URL）` でも同じです（登録するとすぐにブラウザが開きます。開かなければ `codex mcp login ship-site`）。' ) );
		self::h3( 'Antigravity（アプリ・IDE・CLI）' );
		self::p( 'Antigravity は、一覧にないサーバーを設定ファイル（mcp_config.json）に書いて登録します。書くのは Antigravity の AI に頼めます。http:// の入口でも使えます。' );
		self::ol(
			array(
				'Antigravity の AI に、下の「頼み方」の文を（③ 入口の URL を入れて）送る。AI が「ファイルを書いてよいか」と聞いたら許可する',
				'MCP サーバーの一覧を開く（アプリは「Customizations」→「Installed」→「MCP Servers」、IDE はエージェントの欄の上の「…」→「MCP Servers」→「Manage MCP Servers」、CLI は `/mcp`）',
				'このサーバー（ship-site）の「Authenticate」を押す（出ていなければ、そのサーバーの「⋮」→「Restart」をしてから）。ブラウザに「接続の許可」の画面が開きます（5.）',
				'許可すると、Antigravity のページに「Paste this code into your application to complete authentication」とコードが出ます。「Copy to clipboard」を押してコピーする',
				'Antigravity に戻り、「Enter authorization code」の欄に貼って「Submit」を押す（CLI は、「Paste the authorization code below」の欄に貼って Enter）。サーバーに緑の印（Authed）とツールの数が出たら、つながっています',
			)
		);
		self::box( '頼み方（Antigravity の AI に送る文）', array( 'MCP サーバーを1つ登録してください。ファイル ~/.gemini/config/mcp_config.json の mcpServers に、名前 ship-site で "serverUrl": "（③ 入口の URL）" の1つを足してください。', 'ほかのサーバーの設定は消さないでください。ファイルが空なら、新しく書いてください。トークンやヘッダーは要りません（このあと、ブラウザで許可します）。' ), 'plain' );
		self::ul( array( 'CLI なら、1. の代わりに `agy mcp add ship-site （③ 入口の URL）` でも登録できます。', 'コードは 10 分で使えなくなります。許可したら、すぐに貼ってください。' ) );

		self::h( '5', 'ブラウザで許可する（どのつなぎ方でも同じ）' );
		self::ol(
			array(
				'公開前のサイトでは、ブラウザが ID とパスワードを聞いてきます。いつもサイトの確認に使っているものを入れます',
				'「AI からの接続を許可しますか？」の画面で、「つなごうとしている AI」が自分の AI（Claude・Codex・Google Antigravity・コマンドでつなぐ AI など）であることを確かめる',
				'管理者から届いた**招待コード**を貼って、「**許可する**」を押す',
				'許可した後：つなぎ方A は、ブラウザのタブを閉じて AI の画面に戻り、「**許可した**」と伝えます。つなぎ方B の Claude・Codex は、そのままアプリに戻ります（ブラウザのタブは閉じてかまいません）。Antigravity は、出たコードを Antigravity に貼ります（4.）',
			)
		);
		self::fig( 'pm_basic_dialog', 'サイトの確認用の ID とパスワード（公開前のサイトだけ）', true );
		self::fig( 'pm_authorize', '接続の許可の画面（つなぎ方A）', false, 520 );
		self::fig( 'pm_authorize_antigravity', '接続の許可の画面（つなぎ方B・Antigravity の例。「つなごうとしている AI」と「許可したあとの戻り先」に、アプリの名前が出ます）', false, 520 );
		self::fig( 'pm_auth_done', '許可した後の画面（つなぎ方A。つなぎ方B では、アプリの画面に戻るか、Antigravity のコードの画面になります）', false, 520 );
		self::box( 'この画面で許可してよいのは', array( '**自分で AI につなごうとして、開いた画面のときだけ**です。人から送られてきたリンクで開いた画面では、許可しないでください（その人の AI がつながってしまいます）。' ), 'warn' );
		self::ul( array( '許可した後に、AI に「許可した」と伝えそびれた・Antigravity にコードを貼りそびれた・アプリの画面に戻れなかったときは、招待コードはもう使われています。管理者に新しい招待コードをもらって、やり直します。' ) );

		self::h( '6', 'つながったか確かめる' );
		self::p( '**つなぎ方A**：AI が「つながりました」と言って、使える投稿タイプを見せたら、つながっています。**そのまま同じ会話で、記事を頼めます**（新しい会話にしたり、アプリを開き直したりする必要はありません）。' );
		self::p( '**つなぎ方B**：アプリの一覧で、このサーバー（コネクタ）がつながった表示になっていたら、AI に「登録した MCP サーバーのツールで、使える投稿タイプを見せて」と頼みます。施工事例などの名前が出たら、つながっています（Claude のアプリは、会話の「+」→「Connectors」でオンにしてから頼みます）。' );
		self::p( '2回目からは、新しい会話でも何もしなくてもつながります。許可の期限は、管理者が招待コードごとに決めています（ふつうは {grant_days} 日。無期限のこともあります）。切れたら、管理者に新しい招待コードをもらって、同じつなぎ方をやり直します。' );
		self::fig( 'pm_ai_check', 'つながったか確かめる（つなぎ方A の例）', true );

		self::h( '7', '使い方' );
		self::p( 'つないだ会話のまま、または AI の新しい会話で、伝えたいことを普通に書きます。事実（費用・工期・製品名・お客様の名前）は、渡したものだけが使われます。足りないと AI が聞いてきます。' );
		self::box( '頼み方の例', array( '施工事例の下書きを作ってください。', '・地域：○○市（番地は書かない）／建物：木造2階建て／施工箇所：外壁・屋根', '・お客様のご要望：（聞いた内容）／ご提案：（提案した内容）', '・費用・工期：（書いてよければ）', '・写真：ピクチャの「現場A」フォルダ。before_ で始まるものが施工前、after_ が施工後' ), 'plain' );
		self::fig( 'pm_request', '頼み方と返事の例', true );
		self::ul( array( '写真は、手元のファイルなら、AI がサイトから「アップロード用の URL」をもらい、コマンド（curl）で送ります。「このコマンドを実行してよいか」と聞かれたら「許可」します。写真が誰でも開ける URL にあるなら、その URL を伝えるだけで、サイトが取り込みます（「取り込んでよいか」と聞かれたら「許可」します）。', '作り終わったら、WordPress の管理画面の「下書き」で確かめ、プレビューを見て直してから、人が公開します。', '直したいときは「下書き ○○ のご提案を、こう直して」と頼みます。' ) );
		self::h3( '公開済みの記事を参考にする' );
		self::box( '頼み方の例', array( '公開済みの施工事例「（題名の一部）」を参考に、同じ構成（使う入力欄・写真の並べ方）で、次の現場の下書きを作ってください。', '参考の記事の文章や数字（費用・お客様の名前など）は写さないでください。' ), 'plain' );

		self::h( '8', '写真で気をつけること' );
		self::ul( array( '送れるのは JPEG・PNG・WebP だけです。iPhone の HEIC は、JPEG に変えてから送ります。', '撮影場所（GPS）などの情報は、サイトに登録するときに消えます。', '**サイトに登録した写真は、記事が下書きのままでも、URL を知っていれば誰でも見られます。**公開してよい写真だけを送ってください（お客様の顔・表札・車のナンバーに注意）。' ) );

		self::h( '9', '別のサイト・別のパソコンで使う' );
		self::ul( array( '**別のサイト**：接続はサイトごとです。管理者から、そのサイトの「AI に貼る文」（または入口の URL）と招待コードをもらって、3. か 4. と 5. をもう一度行います。', '**別のパソコン**：パソコンごとに招待コードが要ります。古いパソコンを使わなくなったら、管理者に伝えて止めてもらいます。' ) );

		self::h( '10', '困ったとき' );
		self::p( 'まず**自分の AI に、画面に出た言葉をそのまま伝えます**。AI が原因を見分けて、あなたの側で直せるものは直し方を、管理者が直すものは「管理者に送る文」を出します。「管理者に送る文」が出たときだけ、それをコピーして管理者に送ります。' );
		self::fig( 'pm_ai_pm_fix', '自分で直せるときの案内の例', true );
		self::fig( 'pm_ai_admin_message', '管理者に送る文の例（招待コードなどの秘密は入りません）', true );
		self::fig( 'pm_authorize_error', '招待コードが違うときの画面', false, 520 );
		self::table(
			array( '出る言葉・様子', 'すること' ),
			array(
				array( '招待コードが違います', '届いた招待コードを、そのまま貼り直す（別のサイトのものでないか確かめる）' ),
				array( 'この招待コードは使用済みです／期限が切れています', '管理者に新しい招待コードをもらう（AI が作る「管理者に送る文」を送る）' ),
				array( '間違いが続いたので、しばらく受け付けません', '15分ほど待ってから、AI の画面でやり直す' ),
				array( 'この画面の URL が欠けています／この画面は、もう使われました／AI の登録が見つかりません', 'AI に「1つ目のコマンドからやり直して」と頼む（招待コードがまだ使われていなければ、同じものが使えます）' ),
				array( 'ブラウザが開かない', 'つなぎ方A は、AI に「URL を見せて」と頼み、出た URL をクリックして開く。つなぎ方B は、アプリの画面に出た URL（Antigravity の CLI は「Your browser should open automatically. If not:」の下）を開く' ),
				array( 'Claude のアプリのコネクタで「つなげない」「Couldn\'t connect」などと出る', '入口の URL が http:// か、管理者が「Web 版の AI からの接続」を許していません。管理者に伝えるか、Claude Code で「つなぎ方A」を使う' ),
				array( 'Codex・Antigravity で「Authenticate」が出ない・押しても許可の画面が開かない', 'そのサーバーを「Restart」する。それでもだめなら、入口の URL の写し間違い（最後の /mcp まで）を確かめる。直らなければ、出た言葉を管理者に伝える（Antigravity は、サイトのプラグインが 0.9.34 より前だとつなげません）' ),
				array( 'Antigravity のページに「No authorization code found」と出る・コードを貼ったら失敗した', 'もう一度「Authenticate」から。招待コードがもう使われていたら（「使用済みです」と出たら）、管理者に新しい招待コードをもらう' ),
				array( 'Claude Code で、ブラウザで許可したのに「Needs authentication」のまま', '古い「AI に貼る文」（`/mcp` で認証する手順）でつないでいます。管理者から新しい「AI に貼る文」をもらって、新しい会話に貼り直す（AI がコマンドでつなぐ手順が入っています）' ),
				array( 'AI が「手順にあるツールが、一覧にない」と言う', 'プラグインが新しくなる前に始めた会話です。AI に「手元の呼び出し（~/.ship-mcp）で続けて」と伝える。それでもだめなら、作業を下書きに保存してもらい、新しい会話で続ける（ログインし直しは要らない）' ),
				array( 'AI が「設定ファイルに書いて」「アプリを開き直して」「インターネットにつながらない」と言う', 'AI のアプリの制限（サンドボックス）で止まっています。AI に「貼った文のとおり、許可を求めて実行して」と伝え、「このコマンドを実行してよいか」と聞かれたら許可を押す。古い文なら、管理者に新しい「AI に貼る文」をもらう' ),
				array( 'MCP のツールが見つからない・使えない', 'つないだばかりの会話ではふつうのことです。AI に「手元の呼び出し（~/.ship-mcp）で続けて」と伝える。前は使えていたのに「鍵が使えません」と出るなら、管理者に新しい招待コードをもらって、AI につなぎ直してもらう' ),
				array( 'AI が WordPress の管理画面やログインを使おうとする', '止めて、「MCP のツールだけで進めて」と伝える。WordPress の ID・パスワードは AI に渡さない（下書きも写真も、MCP のツールだけで扱えます）' ),
				array( 'アップロード用 URL が使えません', 'AI に「写真をもう一度送って」と頼む（URL は30分・1回だけ使えます）' ),
				array( 'AI が「写真を登録できない」と言う', '写真の URL（誰でも開けるもの）か、写真のファイルの場所を AI に伝える。それでもだめなら、写真なしで下書きを作ってもらい、写真は WordPress の管理画面で入れる（AI には管理画面を使わせない）' ),
				array( 'ほかの編集があった・編集中（CONFLICT-001）', '管理画面でその記事を開いている人に閉じてもらってから、もう一度頼む' ),
			)
		);
		self::p( 'パソコンをなくしたとき、担当を外れたときは、すぐに管理者に伝えて、接続を止めてもらいます。' );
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
