<?php
/**
 * 学んだルール（0.9.56）：直しの記録・候補の作り方・数え方・選び方・字数の上限。WordPress は使わない。
 *   php tests/php/lessons_test.php
 * 文はどれも架空。
 */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['opt'] = array();
function get_option( $k, $d = false ) { return $GLOBALS['opt'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opt'][ $k ] = $v; return true; }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s ) ); }
require __DIR__ . '/../../ship-content-mcp/src/Policy/Lessons.php';
use ShipContentMcp\Policy\Lessons as L;

$ok = 0; $ng = 0;
function t( $name, $cond, $note = '' ) { global $ok, $ng; if ( $cond ) { $ok++; } else { $ng++; echo "NG: $name $note\n"; } }

// 初期のルール：汎用（数字・URL なし）、上限の字数の中、最初の返事に全部入る
$texts = array_column( array_values( L::BUILTIN ), 'text' );
t( '初期のルールに記事ごとの数字がない', ! L::has_specific_number( implode( '', $texts ) ) && ! L::has_specific_number( '1つの文にまとめる' ) && L::has_specific_number( '32字にする' ) );
t( '初期のルールは上限の字数の中', max( array_map( 'mb_strlen', $texts ) ) <= L::RULE_MAX );
$first = L::for_ai( 'works', L::BUDGET_FIRST );
t( '初期のルールは最初の返事に全部入る', count( $first['rules'] ) === count( L::BUILTIN ) && ! isset( $first['omitted'] ), (string) count( $first['rules'] ) );

// 記録：lesson は候補になり、同じ文は同じ候補に数える（別々の記事の数）
$r1 = L::record( 'works', 101, 5, array( array( 'field' => 'お客様からの声', 'kind' => 'format', 'instruction' => '改行を減らして', 'before' => 'あ。<br>い。', 'after' => 'あ。い。', 'lesson' => 'お客様の声の後ろに、まとめの文を足さない。' ) ) );
$r2 = L::record( 'works', 102, 5, array( array( 'field' => 'お客様からの声', 'kind' => 'format', 'instruction' => '同じ', 'lesson' => 'お客様の声の後ろに まとめの文を 足さない' ) ) );
$r3 = L::record( 'works', 102, 5, array( array( 'field' => 'お客様からの声', 'kind' => 'format', 'instruction' => '同じ記事でもう一度', 'same_as' => $r1['recorded'][0]['rule'] ) ) );
$s  = L::get();
t( '記録したらすぐ有効なルールになる（0.9.61）', 's1' === $r1['recorded'][0]['rule'] && 'active' === $s['rules'][0]['status'] );
t( '同じ文は同じルール', 's1' === $r2['recorded'][0]['rule'] && 1 === count( $s['rules'] ) );
t( '記事の数は別々の記事で数える', array( 101, 102 ) === $s['rules'][0]['posts'], json_encode( $s['rules'][0]['posts'] ) );
t( '記録は3件', 3 === count( $s['log'] ) && 'あ。い。' === $s['log'][0]['after'] && 'あ。い。' === $s['log'][0]['before'] );
t( '記録したルールはすぐ AI に渡る', in_array( 's1', array_column( L::for_ai( 'works', L::BUDGET_GET )['rules'], 'id' ), true ) );

// 初期のルールに同じ趣旨（same_as）：記録だけ（ルールは増えない）
$r4 = L::record( 'works', 103, 5, array( array( 'field' => 'ご提案内容', 'kind' => 'japanese', 'instruction' => '報告の口調', 'same_as' => 'b12' ) ) );
t( '初期のルールに数える', 'b12' === $r4['recorded'][0]['rule'] && 1 === count( L::get()['rules'] ) );

// 数字のある lesson は知らせる
$r5 = L::record( 'works', 104, 5, array( array( 'field' => 'タイトル', 'kind' => 'japanese', 'instruction' => 'x', 'lesson' => 'タイトルは32字にする。' ) ) );
t( '数字の知らせ', 1 === count( $r5['warnings'] ) );

// 文を直せる。初期のルールの文は書き換えない
L::act( 's1', 'edit', 1, 'お客様の声の後ろに、まとめの文を足さない（言葉はそのまま）。', null, array( '声' ) );
$voice = L::for_ai( 'works', L::BUDGET_GET, 'お客様からの声' );
t( '直したルールが先に渡る', 's1' === $voice['rules'][0]['id'] && false !== mb_strpos( $voice['rules'][0]['text'], '言葉はそのまま' ) );
t( '初期のルールの文は書き換えない', false === L::act( 'b04', 'edit', 1, '別の文' ) && L::BUILTIN['b04']['text'] === array_values( array_filter( L::all(), fn( $r ) => 'b04' === $r['id'] ) )[0]['text'] );
L::act( 'b04', 'off', 1 );
t( '止めた初期のルールは渡らない', ! in_array( 'b04', array_column( L::for_ai( 'works', L::BUDGET_GET )['rules'], 'id' ), true ) );
L::act( 'b04', 'on', 1 );
t( '戻せる', in_array( 'b04', array_column( L::for_ai( 'works', L::BUDGET_GET )['rules'], 'id' ), true ) );

// 字数の上限：超える分は省き、数を知らせる
for ( $i = 0; $i < 30; $i++ ) {
	L::add( '架空のルールその' . str_repeat( 'あ', 60 ) . $i, 'other', array(), '', 1 );
}
$cut = L::for_ai( 'works', L::BUDGET_FIRST );
$len = array_sum( array_map( fn( $r ) => mb_strlen( $r['text'] ) + 8, $cut['rules'] ) );
t( '上限を超えない', $len <= L::BUDGET_FIRST, (string) $len );
t( '省いた数を知らせる', isset( $cut['omitted'] ) );

// 別の投稿タイプのルールは渡さない
$id = L::add( 'ブログだけのルール', 'other', array(), 'blog', 1 );
t( '別の投稿タイプ', ! in_array( $id, array_column( L::for_ai( 'works', 100000 )['rules'], 'id' ), true ) && in_array( $id, array_column( L::for_ai( 'blog', 100000 )['rules'], 'id' ), true ) );

// 候補の上限
$GLOBALS['opt'] = array();
for ( $i = 0; $i < L::MAX_SITE_RULES + 3; $i++ ) {
	$res = L::record( 'works', 200 + $i, 5, array( array( 'field' => 'x', 'kind' => 'other', 'instruction' => 'x', 'lesson' => '架空の候補' . str_repeat( 'い', $i + 1 ) ) ) );
}
t( '候補の上限', L::MAX_SITE_RULES === count( L::get()['rules'] ) && 1 === count( $res['warnings'] ) );

// 記録の上限
$GLOBALS['opt'] = array();
$many = array_fill( 0, L::FIXES_MAX, array( 'field' => 'x', 'kind' => 'other', 'instruction' => 'x' ) );
for ( $i = 0; $i < 16; $i++ ) {
	L::record( 'works', 300, 5, $many );
}
t( '記録の上限', L::LOG_MAX === count( L::get()['log'] ) );

// 整え：タグ・URL・改行を除く
t( 'lesson の整え', 'ああ いい' === L::clean_lesson( "<b>ああ</b>\nいい https://example.com/a" ) );


// 全体の目安（0.9.57）：制作方針の字数を引いた残りだけ、学んだルールに使う
t( '方針が短ければ学んだルールは上限まで', L::BUDGET_FIRST === L::first_budget( 10000 ) );
t( '方針で目安に近づくと減る', 500 === L::first_budget( L::READ_TARGET - 500 ) );
t( '方針が目安を超えたら0', 0 === L::first_budget( L::READ_TARGET + 1 ) );

// 参考の記事を字数の上限に収める
$mk = fn( $n, $len ) => array( 'n' => $n, 'name' => '架空' . $n, 'good' => array(), 'fields' => array( array( 'name' => '概要', 'text' => str_repeat( 'あ', $len ) ), array( 'name' => '施工中', 'text' => str_repeat( 'い', $len ) ) ) );
[ $o1, $n1 ] = L::fit_references( array( $mk( 1, 1000 ), $mk( 2, 1000 ) ), 9000 );
t( '上限の中なら全部', 2 === count( $o1 ) && '' === $n1 );
[ $o2, $n2 ] = L::fit_references( array( $mk( 1, 2000 ), $mk( 2, 2000 ), $mk( 3, 2000 ) ), 9000 );
t( '入りきらない2本目からは返さず番号を知らせる', 2 === count( $o2 ) && false !== mb_strpos( $n2, '3番' ) );
[ $o3, $n3 ] = L::fit_references( array( $mk( 1, 6000 ) ), 9000 );
$len3 = array_sum( array_map( fn( $f ) => mb_strlen( $f['name'] ) + mb_strlen( $f['text'] ), $o3[0]['fields'] ) );
t( '1本目が長すぎるときは欄の途中で切る', 1 === count( $o3 ) && $len3 <= 9000 + 20 && false !== mb_strpos( $n3, '切りました' ), (string) $len3 );


// 初期のルールを当てる投稿タイプ（0.9.58）
$rs = L::merge_rules( array(), array( array( 'id' => 's9', 'text' => 'メニューだけのルール', 'kind' => 'other', 'post_type' => 'menu', 'status' => 'active' ) ), array( 'works' ) );
$menu = array_column( L::select( $rs, 'menu', 100000 )['rules'], 'id' );
$works = array_column( L::select( $rs, 'works', 100000 )['rules'], 'id' );
t( 'メニューには初期のルールを当てない', array( 's9' ) === $menu, implode( ',', $menu ) );
t( '施工事例には初期のルールを当てる', in_array( 'b01', $works, true ) && ! in_array( 's9', $works, true ) );
t( '投稿タイプ未定なら初期のルールは渡さない', ! in_array( 'b01', array_column( L::select( $rs, '', 100000 )['rules'], 'id' ), true ) );

// 管理者が足すルールにも投稿タイプ（0.9.60）。あとから変えられる
$GLOBALS['opt'] = array();
$m1 = L::add( 'メニューの説明は3行までにする。', 'format', array(), 'menu', 1 );
$m2 = L::add( 'どの記事も見出しを短くする。', 'format', array(), '', 1 );
$pick = static fn( $pt ) => array_column( L::select( L::merge_rules( array(), L::get()['rules'], array( 'works' ) ), $pt, 100000 )['rules'], 'id' );
t( '足したルールはその投稿タイプにだけ', in_array( $m1, $pick( 'menu' ), true ) && ! in_array( $m1, $pick( 'works' ), true ) );
t( 'すべての投稿タイプ（空）はどれにも', in_array( $m2, $pick( 'menu' ), true ) && in_array( $m2, $pick( 'works' ), true ) );
t( '当てる投稿タイプを変えられる', L::set_post_type( $m1, 'works' ) && in_array( $m1, $pick( 'works' ), true ) && ! in_array( $m1, $pick( 'menu' ), true ) && ! L::set_post_type( $m1, 'works' ) && ! L::set_post_type( 'b01', 'menu' ) );

// 0.9.60 までの「候補」は有効として扱う
$GLOBALS['opt'] = array( L::OPTION => array( 'rules' => array( array( 'id' => 's1', 'text' => '古い候補のルール。', 'kind' => 'format', 'post_type' => 'works', 'status' => 'candidate' ) ) ) );
t( '古い候補は有効として渡る', in_array( 's1', array_column( L::for_ai( 'works', L::BUDGET_GET )['rules'], 'id' ), true ) );

echo "OK $ok / NG $ng\n";
exit( $ng > 0 ? 1 : 0 );
