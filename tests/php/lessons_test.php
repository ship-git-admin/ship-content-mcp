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
t( '候補ができる', 's1' === $r1['recorded'][0]['rule'] && 'candidate' === $s['rules'][0]['status'] );
t( '同じ文は同じ候補', 's1' === $r2['recorded'][0]['rule'] && 1 === count( $s['rules'] ) );
t( '記事の数は別々の記事で数える', array( 101, 102 ) === $s['rules'][0]['posts'], json_encode( $s['rules'][0]['posts'] ) );
t( '記録は3件', 3 === count( $s['log'] ) && 'あ。い。' === $s['log'][0]['after'] && 'あ。い。' === $s['log'][0]['before'] );
t( '候補はまだ AI に渡らない', ! in_array( 's1', array_column( L::for_ai( 'works', L::BUDGET_GET )['rules'], 'id' ), true ) );

// 初期のルールに同じ趣旨（same_as）：記録だけ（候補は増えない）
$r4 = L::record( 'works', 103, 5, array( array( 'field' => 'ご提案内容', 'kind' => 'japanese', 'instruction' => '報告の口調', 'same_as' => 'b12' ) ) );
t( '初期のルールに数える', 'b12' === $r4['recorded'][0]['rule'] && 1 === count( L::get()['rules'] ) );

// 数字のある lesson は知らせる
$r5 = L::record( 'works', 104, 5, array( array( 'field' => 'タイトル', 'kind' => 'japanese', 'instruction' => 'x', 'lesson' => 'タイトルは32字にする。' ) ) );
t( '数字の知らせ', 1 === count( $r5['warnings'] ) );

// 採用すると渡り、文は直してから採用できる。初期のルールの文は書き換えない
L::act( 's1', 'approve', 1, 'お客様の声の後ろに、まとめの文を足さない（言葉はそのまま）。', null, array( '声' ) );
$voice = L::for_ai( 'works', L::BUDGET_GET, 'お客様からの声' );
t( '採用したルールが先に渡る', 's1' === $voice['rules'][0]['id'] && false !== mb_strpos( $voice['rules'][0]['text'], '言葉はそのまま' ) );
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

echo "OK $ok / NG $ng\n";
exit( $ng > 0 ? 1 : 0 );
