<?php
define( 'ABSPATH', __DIR__ . '/' );
use ShipContentMcp\Content\SourceReader as Reader;
use ShipContentMcp\Content\SourceAudit as Audit;
foreach ( array( 'Content/SourceReader', 'Content/SourceAudit', 'Media/PhotoStage' ) as $name ) {
	require __DIR__ . '/../../ship-content-mcp/src/' . $name . '.php';
}
function get_transient( $key ) { return $GLOBALS['cache']; }
function get_post_meta( $id, $key, $single ) { return json_encode( array( 'source_url' => "https://example.org/$id.jpg" ) ); }
function wp_get_post_parent_id( $id ) { return 0; }
function check_source( $condition, $label ) {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
}
$url = 'https://example.org/works/one/';
$html = '<meta charset="UTF-8"><main><nav><a href="/bad">ナビ</a></nav><p id="x' . chr( 230 ) . '">日本語の本文</p><table><tr><th>使用商材</th><td>【テラス】<br><a href="/menu/1/" target="_blank" rel="noopener noreferrer">詳しく</a><br>【窓】<a href="../two/">詳しく</a></td></tr></table><a href="javascript:void(0)">ボタン</a><a href="mailto:a@example.org">連絡</a><a href="#x">ページ内</a><a href="x.jpg"><img src="/10.jpg" alt="写真"></a></main>';
$cache = Reader::parse( $html, $url );
check_source( str_contains( $cache['text'], '日本語の本文' ), 'UTF-8' );
check_source( array_column( $cache['links'], 'url' ) === array( 'https://example.org/menu/1/', 'https://example.org/works/two/' ), 'destinations' );
check_source( array_column( $cache['links'], 'context' ) === array( 'テラス', '窓' ), 'anchor context' );
check_source( '使用商材' === $cache['links'][0]['section'] && '_blank' === $cache['links'][0]['target'], 'table' );
$warnings = array();
$paths = array( 10 => 'image', 11 => 'featured_media' );
$issues = Audit::photo_errors( $url, $paths, 0, $warnings );
check_source( 1 === count( $issues ) && 'featured_media' === $issues[0]['path'], 'unrelated photo' );
$issues = Audit::photo_errors( '', $paths, 0, $warnings, array( 10, 12 ) );
check_source( 'unregistered_photo' === $issues[0]['code'] && str_contains( implode( '', $warnings ), '#12' ), 'registration list' );
$original = 'ひび割れ（クラック） 約120万円 約10日 ACME サンプラ 1616タイプ';
check_source( ! Audit::facts( $original, $original ), 'unchanged' );
$miss = array_column( Audit::facts( $original, 'ひび割れ 120万円 約110日' ), 'excerpt' );
foreach ( array( 'クラック', '約120万円', '約10日', 'サンプラ', '1616' ) as $key ) {
	check_source( in_array( $key, $miss, true ), $key );
}
$cache['links'] = array();
$cache['images'][0]['caption'] = '雨水が入るのを防ぐために補修しました。';
check_source( in_array( 'source_caption', array_column( Audit::review( $url, array(), array() ), 'kind' ), true ), 'caption' );
$cache['text'] = "## この記事の監修者\n創業80年";
check_source( ! in_array( 'source_fact', array_column( Audit::review( $url, array(), array() ), 'kind' ), true ), 'profile' );
$cache = false;
check_source( 'source_unavailable' === Audit::review( $url, array(), array() )[0]['kind'], 'expired' );
echo "OK source audit\n";
