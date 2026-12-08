<?php
/**
 * 管理画面の「使い方」タブの文（src/Admin/HelpPage.php）から、手順書 docs/ADMIN_GUIDE.md・docs/REQUESTER_GUIDE.md を作る。
 * 使い方タブを直したら、これを流して手順書もそろえる（php tools/gen_guides.php）。WordPress は要らない。
 */

$root = dirname( __DIR__ );
$src  = (string) file_get_contents( $root . '/ship-content-mcp/src/Admin/HelpPage.php' );
$a    = strpos( $src, '	private static function admin(): void {' );
$b    = strpos( $src, '	// ---- 部品' );
if ( false === $a || false === $b ) {
	fwrite( STDERR, "HelpPage.php の形が変わりました\n" );
	exit( 1 );
}
preg_match( "/ENTRY_EXAMPLE = '([^']+)'/", $src, $m );
$body = substr( $src, $a, $b - $a );

$helpers = <<<'PHPCODE'
	private static int $fig = 0;
	private static string $out = '';
	private static array $vars = array();
	public static function run( string $who, string $entry ): string {
		self::$vars = array( '{entry}' => $entry, '{keys_url}' => '' );
		self::$fig  = 0;
		self::$out  = '';
		'pm' === $who ? self::pm() : self::admin();
		return rtrim( self::$out ) . "\n";
	}
	private static function t( string $s ): string { return strtr( $s, self::$vars ); }
	private static function w( string $s ): void { self::$out .= $s . "\n\n"; }
	private static function title( string $title, string $lead ): void { self::w( '# ' . self::t( $title ) ); self::w( self::t( $lead ) ); }
	private static function h( string $num, string $text ): void { self::w( '## ' . $num . '. ' . self::t( $text ) ); }
	private static function h3( string $text ): void { self::w( '### ' . self::t( $text ) ); }
	private static function p( string $text ): void { self::w( self::t( $text ) ); }
	private static function ul( array $items ): void { self::w( implode( "\n", array_map( static fn( $i ) => '- ' . self::t( $i ), $items ) ) ); }
	private static function ol( array $items ): void { $n = 0; self::w( implode( "\n", array_map( static function ( $i ) use ( &$n ) { return ( ++$n ) . '. ' . self::t( $i ); }, $items ) ) ); }
	private static function cell( string $c ): string { return str_replace( array( '|', "\n" ), array( '\|', ' ' ), self::t( $c ) ); }
	private static function table( array $head, array $rows ): void {
		$l = array( '| ' . implode( ' | ', array_map( array( self::class, 'cell' ), $head ) ) . ' |', '|' . str_repeat( '---|', count( $head ) ) );
		foreach ( $rows as $r ) { $l[] = '| ' . implode( ' | ', array_map( array( self::class, 'cell' ), $r ) ) . ' |'; }
		self::w( implode( "\n", $l ) );
	}
	private static function box( string $title, array $lines, string $kind = 'note' ): void {
		$l = array( '> **' . self::t( $title ) . '**' );
		foreach ( $lines as $x ) { $l[] = '>'; $l[] = '> ' . self::t( $x ); }
		self::w( implode( "\n", $l ) );
	}
	private static function pre( string $text ): void { self::w( "```text\n" . self::t( $text ) . "\n```" ); }
	private static function link_button( string $label, string $url ): void {}
	private static function fig( string $name, string $caption, bool $mock = false, int $max = 900 ): void {
		++self::$fig;
		$cap = '図' . self::$fig . '　' . self::t( $caption ) . ( $mock ? '（画面のイメージ）' : '' );
		self::w( '![' . $cap . '](../ship-content-mcp/assets/help/' . $name . '.webp)' . "\n\n*" . $cap . '*' );
	}
PHPCODE;

eval( 'final class GuideMd {' . $helpers . "\n" . $body . '}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- 手元の道具（自分の repo の文だけを読む）

$note = "<!-- このファイルは tools/gen_guides.php で、管理画面の「使い方」タブ（src/Admin/HelpPage.php）から作っています。直すときは HelpPage.php を直して作り直してください。 -->\n\n";
$lead = "このプラグインを入れたサイトの管理画面「設定 → Ship Content MCP」の「使い方（%s）」タブと同じ内容です（管理画面からは、そのまま印刷・PDF にできます）。写真は架空のサイト「サンプル工務店」で作ったもので、AI のアプリの画面は「画面のイメージ」です。\n\n";
file_put_contents( $root . '/docs/ADMIN_GUIDE.md', $note . sprintf( $lead, '管理者向け' ) . GuideMd::run( 'admin', $m[1] ) );
file_put_contents( $root . '/docs/REQUESTER_GUIDE.md', $note . sprintf( $lead, '制作担当者向け' ) . GuideMd::run( 'pm', $m[1] ) );
echo "docs/ADMIN_GUIDE.md・docs/REQUESTER_GUIDE.md を作りました\n";
