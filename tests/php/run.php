<?php
/**
 * PHP 単体の試験：php tests/php/run.php
 */

require __DIR__ . '/bootstrap.php';

use ShipContentMcp\Admin\DesktopExtension;
use ShipContentMcp\Security\ConnectionInfo;
use ShipContentMcp\Security\DeviceKeys;
use ShipContentMcp\Security\IpRules;

$results = array();
$check   = static function ( string $name, bool $ok ) use ( &$results ) {
	$results[] = array( $name, $ok );
};

// IP。
$check( 'IPv4 の CIDR', IpRules::allowed( '192.0.2.200', array( '192.0.2.128/25' ) ) && ! IpRules::allowed( '192.0.2.10', array( '192.0.2.128/25' ) ) );
$check( 'IPv4 の 1件', IpRules::allowed( '198.51.100.7', array( '198.51.100.7' ) ) && ! IpRules::allowed( '198.51.100.8', array( '198.51.100.7' ) ) );
$check( 'IPv6 の CIDR', IpRules::allowed( '2001:db8:abcd::1', array( '2001:db8::/32' ) ) && ! IpRules::allowed( '2001:db9::1', array( '2001:db8::/32' ) ) );
$check( 'v4 と v6 を混ぜない', ! IpRules::allowed( '::ffff:192.0.2.1', array( '192.0.2.0/24' ) ) );
$check( '空なら制限なし', IpRules::allowed( '203.0.113.1', array() ) );
$check( '不正な IP は拒否', ! IpRules::allowed( 'not-an-ip', array( '0.0.0.0/0' ) ) );
$check( '設定の形', IpRules::is_valid_entry( '10.0.0.0/8' ) && ! IpRules::is_valid_entry( '10.0.0.0/33' ) && ! IpRules::is_valid_entry( '10.0.0/8' ) && IpRules::is_valid_entry( '::1' ) && ! IpRules::is_valid_entry( '::1/129' ) );
$check( '/0 は全部', IpRules::allowed( '8.8.8.8', array( '0.0.0.0/0' ) ) );

// つなぎ方の表示に使う値（WordPress に依存しない部分。0.9.36 で接続コードから分けた）。
$check( '短い名前', 'example' === ConnectionInfo::default_name( 'https://www.example.co.jp/wp-json/ship-content/mcp' ) && 'my-site-com' === ConnectionInfo::default_name( 'http://my_site-com.check.example/x' ) && 'site' === ConnectionInfo::default_name( 'not a url' ) );
$ep = 'http://stage.example.invalid/wp-json/ship-content/mcp';
$check( '入口：https・別ホストに変えてよい', 'https://www.example.invalid/wp-json/ship-content/mcp' === ConnectionInfo::normalize_url( 'https://www.example.invalid/wp-json/ship-content/mcp', $ep ) && $ep === ConnectionInfo::normalize_url( $ep, $ep ) );
$check( '入口：パス違い・ID 入り・別の方式は拒否', '' === ConnectionInfo::normalize_url( 'https://www.example.invalid/wp-json/other', $ep ) && '' === ConnectionInfo::normalize_url( 'https://u:p@www.example.invalid/wp-json/ship-content/mcp', $ep ) && '' === ConnectionInfo::normalize_url( 'ftp://www.example.invalid/wp-json/ship-content/mcp', $ep ) && '' === ConnectionInfo::normalize_url( 'https://www.example.invalid/wp-json/ship-content/mcp#x', $ep ) );
$check( 'Basic 認証の形', ConnectionInfo::valid_basic_auth( '' ) && ConnectionInfo::valid_basic_auth( 'id:pw' ) && ! ConnectionInfo::valid_basic_auth( 'nocolon' ) && ! ConnectionInfo::valid_basic_auth( "id:pw\nx" ) );

// Claude デスクトップの拡張機能（.mcpb）。トークンを貼るだけ。
$m = DesktopExtension::manifest( 'example', '例のサイト', 'https://example.invalid/wp-json/ship-content/mcp', 'gate:pw', '9.9.9' );
$check( '拡張機能：必須の項目', '0.3' === $m['manifest_version'] && 'ship-content-example' === $m['name'] && '9.9.9' === $m['version'] && '' !== $m['description'] && 'Ship Inc.' === $m['author']['name'] && 'node' === $m['server']['type'] );
$check( '拡張機能：トークンは設定の欄から（ファイルには入れない）', '${user_config.token}' === $m['server']['mcp_config']['env']['SHIP_MCP_TOKEN'] && true === $m['user_config']['token']['sensitive'] && true === $m['user_config']['token']['required'] && 0 === preg_match( '/smcp_k[0-9a-f]{16}_/', (string) json_encode( $m ) ) );
$check( '拡張機能：入口と Basic 認証は入れておく（なければ入れない）', 'https://example.invalid/wp-json/ship-content/mcp' === $m['server']['mcp_config']['env']['SHIP_MCP_URL'] && 'gate:pw' === $m['server']['mcp_config']['env']['SHIP_MCP_BASIC_AUTH'] && ! isset( DesktopExtension::manifest( 'x', '', 'https://x.invalid/wp-json/ship-content/mcp', '', '1' )['server']['mcp_config']['env']['SHIP_MCP_BASIC_AUTH'] ) );
$check( '拡張機能：入口のファイルと引数が合う', 'server/ship-content-mcp-bridge.mjs' === $m['server']['entry_point'] && array( '${__dirname}/server/ship-content-mcp-bridge.mjs' ) === $m['server']['mcp_config']['args'] );
if ( class_exists( 'ZipArchive' ) ) {
	$tmp = tempnam( sys_get_temp_dir(), 'mcpb' );
	DesktopExtension::build( $tmp, $m, __DIR__ . '/../../bridge/ship-content-mcp-bridge.mjs' );
	$z = new ZipArchive();
	$z->open( $tmp );
	$names = array();
	for ( $i = 0; $i < $z->numFiles; $i++ ) {
		$names[] = $z->getNameIndex( $i );
	}
	$same = $z->getFromName( 'server/ship-content-mcp-bridge.mjs' ) === file_get_contents( __DIR__ . '/../../bridge/ship-content-mcp-bridge.mjs' );
	$back = json_decode( (string) $z->getFromName( 'manifest.json' ), true );
	$z->close();
	unlink( $tmp );
	$check( '拡張機能：ZIP の中身は manifest と中継プログラムだけ', array( 'manifest.json', 'server/ship-content-mcp-bridge.mjs' ) === $names && $same && $back === $m );
}

// トークン。
$tok = 'smcp_k0123456789abcdef_' . str_repeat( 'A', 42 ) . 'b';
$check( 'トークンの形', null !== DeviceKeys::parse_token( $tok ) && 'k0123456789abcdef' === DeviceKeys::parse_token( $tok )['key_id'] && null === DeviceKeys::parse_token( 'smcp_k0123_abc' ) && null === DeviceKeys::parse_token( $tok . 'x' ) && null === DeviceKeys::parse_token( 'Bearer ' . $tok ) );
$check( 'トークンのハッシュ（tok: 付き・64文字以内・秘密が違えば違う）', str_starts_with( DeviceKeys::token_hash( 'abc' ), 'tok:' ) && strlen( DeviceKeys::token_hash( 'abc' ) ) <= 64 && DeviceKeys::token_hash( 'abc' ) !== DeviceKeys::token_hash( 'abd' ) && DeviceKeys::is_token( array( 'public_key' => DeviceKeys::token_hash( 'x' ) ) ) && ! DeviceKeys::is_token( array( 'public_key' => base64_encode( str_repeat( 'k', 32 ) ) ) ) && ! DeviceKeys::is_token( array( 'public_key' => 'inv:x' ) ) );
$cfg = ConnectionInfo::client_configs( 'ship-example', 'http://stage.example.invalid/wp-json/ship-content/mcp', $tok, "gate:p'w" );
$check( 'AI の設定：Claude Code の1行（トークン・Basic 認証・入口）', str_starts_with( $cfg['claude_code'], "claude mcp add --transport http --scope user 'ship-example' 'http://stage.example.invalid/wp-json/ship-content/mcp'" ) && str_contains( $cfg['claude_code'], "--header 'X-Ship-MCP-Token: " . $tok . "'" ) && str_contains( $cfg['claude_code'], "--header 'Authorization: Basic " . base64_encode( "gate:p'w" ) . "'" ) );
$check( 'AI の設定：Codex（config.toml に足す）', str_contains( $cfg['codex'], '[mcp_servers.ship-example]' ) && str_contains( $cfg['codex'], 'url = "http://stage.example.invalid/wp-json/ship-content/mcp"' ) && str_contains( $cfg['codex'], '"X-Ship-MCP-Token" = "' . $tok . '"' ) && str_starts_with( $cfg['codex'], '[mcp_servers.ship-example]' ) );
$j = json_decode( $cfg['json'], true );
$check( 'AI の設定：mcpServers の形', 'http' === $j['mcpServers']['ship-example']['type'] && $tok === $j['mcpServers']['ship-example']['headers']['X-Ship-MCP-Token'] );
$cfg2 = ConnectionInfo::client_configs( 'ship-x', 'https://x.invalid/wp-json/ship-content/mcp', $tok, '' );
$check( 'AI の設定：AI に貼る文はない（0.9.35）。Antigravity の形がある（0.9.36）', ! isset( $cfg['prompt'] ) && ! isset( $cfg2['prompt'] ) && array( 'claude_code', 'codex', 'antigravity', 'antigravity_cli', 'json' ) === array_keys( $cfg ) );
$check( 'AI の設定：Antigravity の CLI の1行（フラグが名前より前・トークン・Basic）', str_starts_with( $cfg['antigravity_cli'], "agy mcp add -H 'X-Ship-MCP-Token: " . $tok . "' -H 'Authorization: Basic " ) && str_ends_with( $cfg['antigravity_cli'], " 'ship-example' 'http://stage.example.invalid/wp-json/ship-content/mcp'" ) && "agy mcp add -H 'X-Ship-MCP-Token: " . $tok . "' 'ship-x' 'https://x.invalid/wp-json/ship-content/mcp'" === $cfg2['antigravity_cli'] );
$ag = json_decode( $cfg['antigravity'], true );
$check( 'AI の設定：Antigravity（serverUrl・headers。url・type は使わない）', 'http://stage.example.invalid/wp-json/ship-content/mcp' === $ag['mcpServers']['ship-example']['serverUrl'] && $tok === $ag['mcpServers']['ship-example']['headers']['X-Ship-MCP-Token'] && 'Basic ' . base64_encode( "gate:p'w" ) === $ag['mcpServers']['ship-example']['headers']['Authorization'] && ! isset( $ag['mcpServers']['ship-example']['url'] ) && ! isset( $ag['mcpServers']['ship-example']['type'] ) );
$check( 'AI の設定：Basic 認証がなければ入れない', ! str_contains( $cfg2['claude_code'], 'Authorization' ) && ! str_contains( $cfg2['codex'], 'Authorization' ) );
$check( '同梱の中継プログラムが bridge/ と同じ', file_get_contents( __DIR__ . '/../../ship-content-mcp/assets/bridge/ship-content-mcp-bridge.mjs' ) === file_get_contents( __DIR__ . '/../../bridge/ship-content-mcp-bridge.mjs' ) );

// つなぎ方はトークンだけ（0.9.36）：OAuth・署名・接続コード・Application Password の部品がない。
$sec_dir = __DIR__ . '/../../ship-content-mcp/src/Security/';
$gone    = array_filter( array( 'OAuth', 'OAuthServer', 'SignatureAuth', 'SignatureCodec', 'SiteKey', 'NonceStore', 'ConnectionCode' ), static fn( $c ) => file_exists( $sec_dir . $c . '.php' ) );
$all_src = '';
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( __DIR__ . '/../../ship-content-mcp/src', FilesystemIterator::SKIP_DOTS ) ) as $f ) {
	if ( str_ends_with( (string) $f, '.php' ) ) {
		$all_src .= (string) file_get_contents( (string) $f );
	}
}
$all_src .= (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/ship-content-mcp.php' );
$check( 'つなぎ方はトークンだけ：古い部品のファイルがなく、どこからも使っていない', array() === $gone && 0 === preg_match( '/(OAuth|OAuthServer|SignatureAuth|SignatureCodec|SiteKey|NonceStore|ConnectionCode)::/', $all_src ) && ! str_contains( (string) file_get_contents( $sec_dir . 'TokenAuth.php' ), 'smcpo' ) );
$set_src0 = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Core/Settings.php' );
$gate_src = (string) file_get_contents( $sec_dir . 'AccessGate.php' );
$inst_src = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Core/Installer.php' );
$check( 'つなぎ方はトークンだけ：設定に OAuth・署名・Application Password の項目がなく、入口はトークンだけを通す', ! str_contains( $set_src0, "'auth_oauth'             =>" ) && ! str_contains( $set_src0, "'auth_signature'         =>" ) && ! str_contains( $set_src0, "'auth_app_password'      =>" ) && str_contains( $set_src0, "'token_http'             => true," ) && str_contains( $gate_src, 'if ( \'token\' !== $method ) {' ) );
$check( 'DB の版 7（6 で古い方式を片付け）：古いつなぎ方の表・サイトの鍵を消し、トークンでない行を止める', str_contains( (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Core/Consts.php' ), 'public const DB_VERSION = 7;' ) && str_contains( $inst_src, "DeviceKeys::revoke_non_tokens( 0 );" ) && str_contains( $inst_src, "array( 'oauth_clients', 'oauth_tokens', 'nonces' )" ) && str_contains( $inst_src, "delete_option( 'ship_content_mcp_site_key' );" ) && ! str_contains( $inst_src, 'CREATE TABLE {$nonces}' ) );
$sp_src0 = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Admin/SettingsPage.php' );
$check( '接続タブはトークンの発行と拡張機能のダウンロードだけ（招待コード・接続コード・公開鍵の登録はない）', str_contains( $sp_src0, "'トークンを発行する'" ) && str_contains( $sp_src0, 'extension_section( $endpoint )' ) && ! str_contains( $sp_src0, 'invite_section' ) && ! str_contains( $sp_src0, 'issue_section' ) && ! str_contains( $sp_src0, 'ship_content_mcp_add_key' ) );

$fix_ok = true;
foreach ( array_keys( \ShipContentMcp\Core\DomainError::MESSAGES ) as $c ) {
	$f       = \ShipContentMcp\Core\DomainError::FIX[ $c ] ?? null;
	$fix_ok  = $fix_ok && is_array( $f ) && in_array( $f[0], array( 'admin', 'requester', 'ai' ), true ) && '' !== $f[1];
}
$e1 = new \ShipContentMcp\Core\DomainError( 'WRITE-001' );
$e2 = new \ShipContentMcp\Core\DomainError( 'ACF-001' );
$check( '誤りのコードすべてに「誰が直すか」と「次にすること」がある', $fix_ok && 'admin' === $e1->who_fixes() && 'ai' === $e2->who_fixes() && str_contains( $e1->next_step(), '管理者に送る文' ) );

// AI がツールを探さなくても写真まで進める（0.9.5）：サーバーの案内・最初の返事・写真のツールの説明。
$tool_short = array_map( static fn( $t ) => substr( $t, strlen( 'ship-content/' ) ), \ShipContentMcp\MCP\Abilities::TOOLS );
$ins        = \ShipContentMcp\MCP\Server::INSTRUCTIONS;
$check(
	'サーバーの案内は短く（0.9.37：Codex がどのツールの説明にも付けるので 300字まで）、最初のツール・見直し・写真の4つ・ツールの一覧の場所・代わりをしないことがある',
	array() === array_filter( array( 'list-post-types', 'review-draft', 'stage-photo', 'view-photo', 'edit-photo', 'register-photo' ), static fn( $t ) => ! str_contains( $ins, $t ) ) && in_array( 'ship-content/list-post-types', \ShipContentMcp\MCP\Abilities::TOOLS, true ) && str_contains( $ins, 'meta.tools' ) && str_contains( $ins, 'photo / image' ) && str_contains( $ins, 'attachment_id' ) && str_contains( $ins, 'ブラウザで代わりをしない' ) && mb_strlen( $ins ) <= 300
);
$steps = implode( "\n", \ShipContentMcp\MCP\Abilities::STEPS );
$check( '最初のツール（list-post-types）の返事の手順に、元の記事の読み取り・写真の取り込み→確かめ→加工→登録・保存までがある（0.9.36）', str_contains( $steps, 'read-source' ) && str_contains( $steps, 'stage-photo' ) && str_contains( $steps, 'view-photo' ) && str_contains( $steps, 'edit-photo' ) && str_contains( $steps, 'register-photo' ) && str_contains( $steps, 'get-upload-url' ) && str_contains( $steps, 'validate-draft' ) && str_contains( $steps, 'create-draft' ) && str_contains( $steps, 'update-draft' ) && str_contains( \ShipContentMcp\MCP\Abilities::IMAGE_HINT, 'register-photo' ) && str_contains( $steps, 'source_url' ) );
$abil_src = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/MCP/Abilities.php' );
$check( '写真の4つのツールの説明に英語の言葉（Upload a photo / image）があり、ない名前（upload-local-image）を書かない', 4 === substr_count( $abil_src, "'Upload a photo / image" ) && ! str_contains( $abil_src, 'upload-local-image' ) && ! str_contains( $ins, 'upload-local-image' ) );

$check( 'ツールの印に openWorldHint（全部 false。外のサイトから確かめなしで取り込む import-image-url は 0.9.37 でなくした）', 1 === substr_count( $abil_src, '\'openWorldHint\' => $open_world,' ) && 0 === substr_count( $abil_src, '$meta( false, false, true )' ) && str_contains( $abil_src, 'bool $open_world = false' ) && ! in_array( 'ship-content/import-image-url', \ShipContentMcp\MCP\Abilities::TOOLS, true ) );
$hs = \ShipContentMcp\Media\UploadService::how_to_send( 2 );
$check(
	'転送の始まりの返事に、分割ごとのコマンドと「書き写さない」の注意がある（0.9.7）',
	2 === count( $hs['chunks'] ) && str_contains( $hs['chunks'][1]['base64_command'], 'skip=1 count=1' ) && str_ends_with( $hs['chunks'][0]['base64_command'], "| base64 | tr -d '\\n'" ) && str_contains( $hs['chunks'][0]['sha256_command'], 'shasum -a 256' ) && str_contains( $hs['note'], '書き写さない' ) && str_contains( $hs['note'], 'stage-photo' ) && ! str_contains( $hs['note'], 'import-image-url' )
);
$pg = \ShipContentMcp\MCP\Abilities::photo_guide( 12 );
$pgs = implode( "\n", array_merge( $pg['by_source'], $pg['when_stuck'] ) );
$check(
	'写真の出どころ別の手順と、取り込めないときの案内（0.9.8）：方法の順番・次の方法に移る・誤りのコード・最後は写真なしで下書き・管理画面で代わりをしない',
	5 === count( $pg['by_source'] ) && str_contains( $pg['by_source'][0], 'stage-photo' ) && str_contains( $pg['by_source'][1], 'get-upload-url' ) && str_contains( $pg['by_source'][1], 'to_stage' ) && str_contains( $pg['by_source'][2], 'how_to_send' ) && str_contains( $pg['by_source'][2], 'register-photo' ) && str_contains( $pg['by_source'][3], '制作担当者に' ) && str_contains( $pg['by_source'][4], '写真なしで下書き' )
	&& str_contains( $pgs, '2回失敗したら' ) && str_contains( $pgs, 'MEDIA-001' ) && str_contains( $pgs, 'MEDIA-002' ) && str_contains( $pgs, 'MEDIA-003' ) && str_contains( $pgs, '12MB' ) && str_contains( $pgs, '管理画面・ログイン・ブラウザで代わりに上げない' )
	&& str_contains( $pgs, 'PHOTO-001' ) && str_contains( $pgs, 'PHOTO-002' ) && str_contains( $pgs, 'PHOTO-003' ) && str_contains( $pgs, '画像が見えない' )
	&& str_contains( $abil_src, "'photos' => self::photo_guide(" ) && str_contains( $ins, 'meta.photos' )
);
$sl_src  = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Content/StructureLock.php' );
$set_src = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Core/Settings.php' );
$ds_src  = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Content/DraftService.php' );
$sn      = \ShipContentMcp\Content\StructureLock::notice( array( 'group_example' ) );
$check(
	'入力欄の構造が変わっても、初期は止めずに知らせる（止めるのは structure_strict が入のときだけ。0.9.9）',
	str_contains( $set_src, "'structure_strict'       => false," ) && str_contains( $sl_src, "if ( ! empty( Settings::get()['structure_strict'] ) ) {" ) && str_contains( $sl_src, 'return self::notice( $diff );' )
	&& 3 === substr_count( $ds_src, '$this->note_structure( StructureLock::check(' ) && ! str_contains( $ds_src, "\t\tStructureLock::check(" )
	&& str_contains( $sn, 'group_example' ) && str_contains( $sn, '書き込みは止めていません' ) && str_contains( $sn, 'get-acf-schema' ) && str_contains( $sn, '管理者に確かめ直して' )
);
$check(
	'制作方針は最初のツール（list-post-types）の返事に入り、保存の前後の返事に今の版が付く（0.9.10）',
	str_contains( $abil_src, "'creation_policy' => self::creation_policy( '' === \$one )," ) && str_contains( $abil_src, "'type_policies' => (object) \$types," ) && 3 === substr_count( $abil_src, 'self::with_policy_version( ' )
	&& str_contains( $steps, 'data.creation_policy' ) && str_contains( $abil_src, "\$out['meta']['policy_version'] = Policies::version();" ) && str_contains( $ins, '最初に list-post-types を呼ぶ（制作方針' )
);
$check(
	'保存のときに制作方針の版を確かめ（POLICY-002）、下書きに版を記録し、記事を読むときに返す（0.9.11）',
	2 === substr_count( $abil_src, "'policy_version'     => \$policy_version," ) && 2 === substr_count( $abil_src, "self::assert_policy_version( \$input );" ) && 2 === substr_count( $abil_src, 'self::record_policy_version(' )
	&& str_contains( $abil_src, "'policy' => self::saved_policy( \$post_id )," ) && isset( \ShipContentMcp\Core\DomainError::FIX['POLICY-002'] ) && 'ai' === ( new \ShipContentMcp\Core\DomainError( 'POLICY-002' ) )->who_fixes()
	&& str_contains( $steps, 'policy_version' )
);
$pt_src = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Content/PostTypes.php' );
$check(
	'分類の語の一覧を最初のツールで返し、公開される分類が空なら知らせる（0.9.12）',
	str_contains( $pt_src, 'public static function taxonomies_with_terms(' ) && str_contains( $abil_src, "'taxonomies' => PostTypes::taxonomies_with_terms( \$name )," )
	&& 3 === substr_count( $abil_src, 'self::taxonomy_warnings(' ) && str_contains( $steps, 'taxonomies[].terms' ) && str_contains( $steps, 'taxonomy_terms' )
);
// 分類の語を足す（0.9.13）。
$TS    = \ShipContentMcp\Content\TermService::class;
$works = array(
	array( 'id' => 20, 'name' => '施工部位で選ぶ', 'parent' => 0 ),
	array( 'id' => 12, 'name' => '外壁塗装', 'parent' => 20 ),
	array( 'id' => 18, 'name' => 'その他', 'parent' => 20 ),
	array( 'id' => 21, 'name' => 'エリアから選ぶ', 'parent' => 0 ),
	array( 'id' => 22, 'name' => '架空市', 'parent' => 21 ),
);
$check( '分類の語：親は、一番上（0）かその分類の語。親子のない分類は一番上だけ（0.9.14）', $TS::valid_parent( $works, true, 0 ) && $TS::valid_parent( $works, true, 21 ) && $TS::valid_parent( $works, true, 22 ) && ! $TS::valid_parent( $works, true, 999 ) && $TS::valid_parent( $works, false, 0 ) && ! $TS::valid_parent( $works, false, 21 ) );
$f1 = $TS::find_similar( $works, '架空市', 21 );
$f2 = $TS::find_similar( $works, '架空', 21 );
$f3 = $TS::find_similar( $works, '見本町', 21 );
$f4 = $TS::find_similar( $works, 'その他', 21 );
$f5 = $TS::find_similar( $works, ' 外壁塗装 ', 20 );
$check( '分類の語：同じ親の同じ名前はそれを返し、似た名前（含む・別の親の同じ名前）は候補にする', 22 === ( $f1['same']['id'] ?? 0 ) && null === $f2['same'] && array( 22 ) === array_column( $f2['similar'], 'id' ) && null === $f3['same'] && array() === $f3['similar'] && array( 18 ) === array_column( $f4['similar'], 'id' ) && 12 === ( $f5['same']['id'] ?? 0 ) );
$bad = 0;
foreach ( array( '', '   ', str_repeat( 'あ', 41 ), '<b>市</b>', 'a&b', "a\x01b" ) as $n ) {
	try {
		$TS::clean_name( $n );
	} catch ( \ShipContentMcp\Core\DomainError $e ) {
		$bad += 'INPUT-001' === $e->error_code() ? 1 : 0;
	}
}
$check( '分類の語：名前を整え、使えない名前は INPUT-001', '野々市 市' === $TS::clean_name( "　野々市　 市 " ) && 6 === $bad );
$check(
	'分類の語を足すツール（add-term）：一覧・手順・空の知らせ・最初の返事・設定・誤りのコード',
	in_array( 'ship-content/add-term', \ShipContentMcp\MCP\Abilities::TOOLS, true ) && str_contains( $steps, 'add-term' ) && str_contains( $steps, 'can_add_terms' ) && str_contains( $abil_src, 'add-term で足せます' )
	&& str_contains( $pt_src, "\$row['can_add_terms'] = \$row['public'] && TermService::enabled() && self::writable( \$post_type );" ) && str_contains( $set_src, "'allow_add_terms'        => true," )
	&& 'ai' === ( new \ShipContentMcp\Core\DomainError( 'TERM-002' ) )->who_fixes() && 'admin' === ( new \ShipContentMcp\Core\DomainError( 'TERM-001' ) )->who_fixes() && str_contains( $abil_src, "'Add a category / taxonomy term" )
);
$check(
	'手順にあるツールが一覧にないときは、新しい会話でつなぎ直す・直接呼ばない。最初の返事にこの版のツールの名前（0.9.15）',
	str_contains( $steps, 'meta.tools' ) && str_contains( $steps, '新しい会話で始め直す' ) && str_contains( $steps, '401' ) && str_contains( $abil_src, "'tools'  => self::client_tool_names()," )
	&& in_array( 'ship-content-add-term', \ShipContentMcp\MCP\Abilities::client_tool_names(), true ) && count( \ShipContentMcp\MCP\Abilities::client_tool_names() ) === count( \ShipContentMcp\MCP\Abilities::TOOLS )
);
$check(
	'下書きの通読（review-draft。0.9.25）：一覧・読むだけの印・手順・保存の返事の次にすること・保存の返事の件数・サーバーの案内',
	in_array( 'ship-content/review-draft', \ShipContentMcp\MCP\Abilities::TOOLS, true ) && in_array( 'ship-content-review-draft', \ShipContentMcp\MCP\Abilities::client_tool_names(), true )
	&& str_contains( $abil_src, "array( self::class, 'review_draft' ),\n\t\t\t\$meta( true )" ) && str_contains( $abil_src, "'Proofread / read the draft through" )
	&& str_contains( $steps, 'review-draft' ) && str_contains( $steps, '1文だけの差し替えで済ませない' ) && str_contains( \ShipContentMcp\MCP\Abilities::NEXT_AFTER_SAVE, 'review-draft' ) && str_contains( \ShipContentMcp\MCP\Abilities::NEXT_AFTER_REVIEW, '1文だけの差し替えで済ませない' )
	&& 2 === substr_count( $abil_src, 'self::review_warnings(' ) && str_contains( $ins, 'review-draft' ) && str_contains( \ShipContentMcp\Content\DraftReview::save_warning( 2 ), 'review-draft' )
);
$pg_on = \ShipContentMcp\MCP\Abilities::photo_guide( 12, true );
$check(
	'青空への置き換え・電線消し（0.9.37）：初期は「しない」の1文、方針で「する」なら画像生成の決まり。報告の項目を最初の返事と review-draft に',
	is_string( $pg['sky_and_wires'] ) && str_starts_with( $pg['sky_and_wires'], 'しない' ) && \ShipContentMcp\MCP\Abilities::SKY_RULES === $pg_on['sky_and_wires'] && str_contains( implode( "\n", $pg_on['sky_and_wires'] ), '画像生成' ) && str_contains( implode( "\n", $pg_on['sky_and_wires'] ), 'original=true' )
	&& str_contains( $abil_src, "Policies::sky_enabled() )" ) && str_contains( $abil_src, "'report' => self::REPORT," ) && str_contains( $abil_src, "'report'         => self::REPORT," ) && 9 === count( \ShipContentMcp\MCP\Abilities::REPORT ) && str_contains( $steps, 'meta.report' ) && str_contains( $steps, 'meta.hearing' ) && str_contains( $abil_src, "'hearing'        => self::hearing_of(" )
	&& str_contains( $abil_src, 'DraftReview::caution_findings( $reading, Policies::caution_words( $post_type ) )' ) && str_contains( $abil_src, 'Policies::caution_found( $all, $caution )' )
);
$us_src = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Media/UploadService.php' );
$rf_src = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Media/RemoteFetch.php' );
$check( '写真の URL を読む（stage-photo・read-source）：wp_safe_remote_get・http(s) だけ・ユーザー名なし・大きさの上限・中身で判定・ホスト名だけ記録（0.9.36 で RemoteFetch に分けた）', str_contains( $rf_src, 'wp_safe_remote_get(' ) && str_contains( $rf_src, "array( 'http', 'https' )" ) && str_contains( $rf_src, 'wp_http_validate_url( $url )' ) && str_contains( $rf_src, "isset( \$parts['user'] )" ) && str_contains( $rf_src, "'limit_response_size' => \$max_bytes + 1" ) && str_contains( $us_src, 'RemoteFetch::get(' ) && str_contains( $us_src, 'ImageSniff::sniff( substr( $got[\'body\'], 0, 16 ) )' ) && ! in_array( 'ship-content/import-image-url', \ShipContentMcp\MCP\Abilities::TOOLS, true ) );

// 使い方タブ：使う画像がすべてあり、文にサイト固有の名前がない。
$help_src = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Admin/HelpPage.php' );
preg_match_all( "/self::fig\\( '([a-z0-9_]+)'/", $help_src, $hm );
$help_imgs = array_unique( $hm[1] );
$missing   = array_filter( $help_imgs, static fn( $n ) => ! is_file( __DIR__ . '/../../ship-content-mcp/assets/help/' . $n . '.webp' ) );
preg_match( "/IMAGES = array\\((.*?)\\);/s", $help_src, $im );
preg_match_all( "/'([a-z0-9_]+)'/", $im[1] ?? '', $listed );
$check( '使い方タブ：使う画像がすべて assets/help にあり、一覧（IMAGES）とそろっている', count( $help_imgs ) >= 10 && array() === $missing && array() === array_diff( $help_imgs, $listed[1] ) && array() === array_diff( $listed[1], $help_imgs ) );
$check( '使い方タブ：取説の文にサイト名・ドメイン・入口の URL を差し込まない（どの案件でも同じ文。0.9.36 で招待コードの日数もなくした）', ! str_contains( $help_src, '{site}' ) && ! str_contains( $help_src, '{https}' ) && ! str_contains( $help_src, '{endpoint}' ) && ! str_contains( $help_src, 'get_bloginfo' ) && ! str_contains( $help_src, 'home_url' ) && ! preg_match( '/esc_html\\( \\$endpoint/', $help_src ) && ! str_contains( $help_src, '{invite_days}' ) && str_contains( $help_src, '{keys_url}' ) && str_contains( $help_src, "ENTRY_EXAMPLE = 'https://（サイトのドメイン）/wp-json/ship-content/mcp'" ) );
$sp_src = (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Admin/SettingsPage.php' );
$pm_left = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( __DIR__ . '/../../ship-content-mcp/src' ) ) as $pf ) {
	if ( $pf->isFile() && preg_match( '/(?<![A-Za-z_])PM(?![A-Za-z_0-9])/', (string) file_get_contents( $pf->getPathname() ) ) ) {
		$pm_left[] = $pf->getFilename();
	}
}
$check( '表示・AI への案内に「PM」を使わない（制作担当者。誰が直すかは requester。0.9.18）', array() === $pm_left && str_contains( (string) file_get_contents( __DIR__ . '/../../ship-content-mcp/src/Core/DomainError.php' ), "array( 'requester', " ) );
$check( '使い方タブ：管理者向けと制作担当者向けの2つのタブに分かれている', str_contains( $sp_src, "'help'        => '使い方（管理者向け）'" ) && str_contains( $sp_src, "'help_pm'     => '使い方（制作担当者向け）'" ) && str_contains( $sp_src, "HelpPage::render( 'pm' )" ) && str_contains( $sp_src, "HelpPage::render( 'admin' )" ) && str_contains( $help_src, "if ( 'pm' === \$who ) {\n\t\t\tself::pm();\n\t\t} else {\n\t\t\tself::status( \$s );\n\t\t\tself::admin();" ) );

$fail = 0;
foreach ( $results as [ $name, $ok ] ) {
	echo ( $ok ? '[OK] ' : '[NG] ' ), $name, "\n";
	$fail += $ok ? 0 : 1;
}
echo count( $results ) - $fail, '/', count( $results ), " 合格\n";
exit( $fail > 0 ? 1 : 0 );
