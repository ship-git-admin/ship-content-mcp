<?php
/**
 * 制作方針の「そろえる表記」の読み取りと数え方（0.9.24）。WordPress は使わない。
 *   php tests/php/notation_test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
function get_option( $k, $d = false ) { return $d; }
function sanitize_textarea_field( $s ) { return (string) $s; }
function sanitize_key( $s ) { return (string) $s; }
require __DIR__ . '/../../ship-content-mcp/src/Policy/Policies.php';
use ShipContentMcp\Policy\Policies;

$ok = 0; $ng = 0;
function t( $name, $cond, $note = '' ) { global $ok, $ng; if ( $cond ) { $ok++; } else { $ng++; echo "NG: $name $note\n"; } }

$policy = "# このサイトの設定\n- 会社名：見本工務店\n- そろえる表記（見本の記事に合わせる。お客様の声も同じ）：ヒビ割れ（「ひび割れ」と書かない）、外壁全体（「外壁全面」）、3回塗り（「3工程」「3度塗り」）、風雨（「雨風」）、破風板（「破風」）、カビ、錆、普段（「ふだん」）、工期は「約1週間」「約10日」の形（「1週間ほど」と書かない）。付帯部を並べるときは「軒先・軒天・雨樋」の順。";
$p = Policies::parse_notation( $policy );
$avoid = array_column( $p, 'avoid' );
t( '読み取った数', 8 === count( $p ), json_encode( $p, JSON_UNESCAPED_UNICODE ) );
t( 'ひび割れ → ヒビ割れ', in_array( array( 'use' => 'ヒビ割れ', 'avoid' => 'ひび割れ' ), $p, true ) );
t( '1つに2つの言葉', in_array( '3工程', $avoid, true ) && in_array( '3度塗り', $avoid, true ) );
t( '工期の形', in_array( '1週間ほど', $avoid, true ) );
t( '見出しのかっこ・並べる順の行は読まない', ! in_array( '軒先・軒天・雨樋', $avoid, true ) && ! in_array( 'カビ', $avoid, true ) );
t( 'ひな形のまま（【】）の行は読まない', array() === Policies::parse_notation( "- そろえる表記：【一覧にする。例：ヒビ割れ（「ひび割れ」と書かない）】" ) );
t( 'そろえる表記の行がなければ空', array() === Policies::parse_notation( "- ヒビ割れ（「ひび割れ」と書かない）" ) );
$f = Policies::notation_found( "外壁のひび割れを補修し、破風板と破風を塗りました。ひび割れは2か所。雨風に強い。破風板の色。", $p );
t( '数え方', array( '「ひび割れ」2か所 → ヒビ割れ', '「雨風」1か所 → 風雨', '「破風」1か所 → 破風板' ) === $f, json_encode( $f, JSON_UNESCAPED_UNICODE ) );
t( '合っていれば何も出ない', array() === Policies::notation_found( 'ヒビ割れを補修し、外壁全体を3回塗りで仕上げ、破風板も塗りました。', $p ) );
// 0.9.37：気をつける言葉
$c = Policies::parse_caution( "# このサイトの設定\n- 気をつける言葉（使うときは、何をしたかと一緒に）：整える、意識しました、「心がけました」。\n- そろえる表記：ヒビ割れ（「ひび割れ」と書かない）" );
t( '気をつける言葉の読み取り（かっこの注・かぎかっこ・句点を外す）', array( '整える', '意識しました', '心がけました' ) === $c, json_encode( $c, JSON_UNESCAPED_UNICODE ) );
t( '気をつける言葉：ひな形のまま（【】）・行がなければ空', array() === Policies::parse_caution( '- 気をつける言葉：【例：整える】' ) && array() === Policies::parse_caution( '- 整える' ) );
t( '気をつける言葉の数え方（「整えて」「心がけて」にも当たる）', array( '「整える」3か所', '「心がけました」2か所' ) === Policies::caution_found( '表面を整える。下地を整えて塗りました。整えました。丁寧を心がけました。手早さを心がけて', $c ) && '整え' === Policies::caution_stem( '整える' ) && '意識し' === Policies::caution_stem( '意識しました' ) && 'かねません' === Policies::caution_stem( 'かねません' ) );
echo $ng ? "NG {$ng} 件（OK {$ok} 件）\n" : "OK {$ok} 件\n";
exit( $ng ? 1 : 0 );
