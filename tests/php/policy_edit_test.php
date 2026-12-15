<?php
/**
 * 制作方針を行ごとに直す（0.9.59）。WordPress は使わない。
 *   php tests/php/policy_edit_test.php
 * 文はどれも架空。
 */
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../../ship-content-mcp/src/Policy/PolicyEdit.php';
use ShipContentMcp\Policy\PolicyEdit as E;

$ok = 0; $ng = 0;
function t( $name, $cond, $note = '' ) { global $ok, $ng; if ( $cond ) { $ok++; } else { $ng++; echo "NG: $name $note\n"; } }
function err( $fn ) { try { $fn(); return ''; } catch ( \InvalidArgumentException $e ) { return $e->getMessage(); } }

$text = "# 写真\n施工後は2カラム。\n施工前は枚数で決める。\n\n# 文\n長さは目安。";

$r = E::apply( $text, array( array( 'op' => 'replace', 'line' => '施工後は2カラム。', 'text' => '施工後は3カラム。' ) ), 20000 );
t( '行を書き換える', str_contains( $r['text'], '施工後は3カラム。' ) && ! str_contains( $r['text'], '施工後は2カラム。' ) && 'replace' === $r['diff'][0]['op'] && '施工後は2カラム。' === $r['diff'][0]['before'] );
t( 'ほかの行は変わらない', str_contains( $r['text'], "施工前は枚数で決める。\n\n# 文\n長さは目安。" ) );

$r = E::apply( $text, array( array( 'op' => 'add', 'after' => '施工前は枚数で決める。', 'text' => '施工中は工程の順。' ) ), 20000 );
t( '行の後ろに足す', str_contains( $r['text'], "施工前は枚数で決める。\n施工中は工程の順。\n" ) );
$r = E::apply( $text, array( array( 'op' => 'add', 'text' => '会社の強みを結びに。' ) ), 20000 );
t( 'after なしはいちばん最後', str_ends_with( $r['text'], "長さは目安。\n会社の強みを結びに。" ) && '（いちばん最後）' === $r['diff'][0]['insert_after'] );
$r = E::apply( '', array( array( 'op' => 'add', 'text' => '1行目' ) ), 20000 );
t( '空の方針にも足せる', '1行目' === $r['text'] );

$r = E::apply( $text, array( array( 'op' => 'delete', 'line' => '長さは目安。' ) ), 20000 );
t( '行を消す', ! str_contains( $r['text'], '長さは目安。' ) && 'delete' === $r['diff'][0]['op'] );

$r = E::apply( $text, array( array( 'op' => 'replace', 'line' => '  施工後は2カラム。 ', 'text' => 'A' ), array( 'op' => 'add', 'after' => 'A', 'text' => 'B' ) ), 20000 );
t( '前後の空白は無視・続けて当てる', str_contains( $r['text'], "A\nB\n施工前" ) && 2 === count( $r['diff'] ) );

t( 'ない行は断る（近い行を出す）', str_contains( err( fn() => E::apply( $text, array( array( 'op' => 'replace', 'line' => '施工後は2カラムにする。', 'text' => 'x' ) ), 20000 ) ), '近い行：施工後は2カラム。' ) );
t( '同じ行が2つなら断る', str_contains( err( fn() => E::apply( "a\nb\na", array( array( 'op' => 'delete', 'line' => 'a' ) ), 20000 ) ), '2 行' ) );
t( 'op の間違いを断る', '' !== err( fn() => E::apply( $text, array( array( 'op' => 'rewrite', 'text' => 'x' ) ), 20000 ) ) );
t( '空の text を断る', '' !== err( fn() => E::apply( $text, array( array( 'op' => 'replace', 'line' => '長さは目安。', 'text' => ' ' ) ), 20000 ) ) );
t( '空の changes を断る', '' !== err( fn() => E::apply( $text, array(), 20000 ) ) );
t( '上限の字数を超えたら断る', str_contains( err( fn() => E::apply( $text, array( array( 'op' => 'add', 'text' => str_repeat( 'あ', 30 ) ) ), 40 ) ), '40 字' ) );
t( '数が多すぎたら断る', '' !== err( fn() => E::apply( $text, array_fill( 0, E::MAX_CHANGES + 1, array( 'op' => 'add', 'text' => 'x' ) ), 20000 ) ) );

$c  = array( array( 'op' => 'add', 'text' => 'x' ) );
t( '確認の印：同じなら同じ', E::token( 3, 'type', 'works', $c ) === E::token( 3, 'type', 'works', $c ) );
t( '確認の印：版・場所・中身が違えば違う', E::token( 3, 'type', 'works', $c ) !== E::token( 4, 'type', 'works', $c ) && E::token( 3, 'type', 'works', $c ) !== E::token( 3, 'site_context', '', $c ) && E::token( 3, 'type', 'works', $c ) !== E::token( 3, 'type', 'works', array( array( 'op' => 'add', 'text' => 'y' ) ) ) );
t( '直せる場所：初期（types）は会社の欄と投稿タイプだけ', E::allowed( 'types', 'site_context' ) && E::allowed( 'types', 'type' ) && ! E::allowed( 'types', 'site' ) && ! E::allowed( 'off', 'type' ) && E::allowed( 'all', 'site' ) && ! E::allowed( 'xx', 'type' ) );

echo ( 0 === $ng ? 'OK' : 'NG' ) . " policy_edit {$ok}/" . ( $ok + $ng ) . "\n";
exit( $ng ? 1 : 0 );
