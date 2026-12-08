<?php
/**
 * 参考の記事（0.9.38）の読み分け・選び方・見直しの知らせ。WordPress は使わない。
 *   php tests/php/reference_test.php
 * 文はどれも架空。
 */
define( 'ABSPATH', __DIR__ . '/' );
function get_option( $k, $d = false ) { return $d; }
function sanitize_textarea_field( $s ) { return (string) $s; }
function sanitize_key( $s ) { return (string) $s; }
require __DIR__ . '/../../ship-content-mcp/src/Content/DraftReview.php';
require __DIR__ . '/../../ship-content-mcp/src/Policy/References.php';
use ShipContentMcp\Content\DraftReview as R;
use ShipContentMcp\Policy\References as Ref;

$ok = 0; $ng = 0;
function t( $name, $cond, $note = '' ) { global $ok, $ng; if ( $cond ) { $ok++; } else { $ng++; echo "NG: $name $note\n"; } }

$text = <<<TXT
この行は読まない（最初の === より前）
=== 参考の記事
名前: 外壁・屋根塗装（戸建て）
工事: 外壁塗装, 屋根塗装、付帯部塗装
良い所:
- 施工中を工程ごとに、なぜ要るか → 何をしたか → 気をつけたこと の順で書いている
- ご提案で、材料を選んだ理由をこの家の症状と結び付けている

■ コンセプト説明文
見本町の築30年のお住まいです。

■ 使用商材・建材
■外壁塗装
見本化研｜ミホンセランフレックス
■屋根塗装
見本ペイント｜ミホンルーフⅡ（上塗り）

■ 施工中：縁切り
写真の説明：屋根 縁切り／屋根 縁切り
屋根材の重なりにタスペーサーを差し込み、雨水の抜け道を残しました。塗料で隙間がふさがると、入った雨水が抜けずに下地を傷めるためです。

■ お客様からの声
担当の方がハイパフォーマンスな提案をしてくれました。

=== 参考の記事
名前: 浴室の入れ替え
工事: 設備交換
良い所: 解体の前に、配管の位置を確かめた話を書いている
■ 施工中：解体
古い浴槽を外しました。
=== 欄がない記事
名前: 空の記事
工事: 外壁塗装
TXT;

$p = Ref::parse( $text );
t( '2本を読み、欄のない記事は誤りに', 2 === count( $p['items'] ) && 1 === count( $p['errors'] ), json_encode( $p['errors'], JSON_UNESCAPED_UNICODE ) );
$a = $p['items'][0];
t( '名前・工事（、と , の両方で分ける）', '外壁・屋根塗装（戸建て）' === $a['name'] && array( '外壁塗装', '屋根塗装', '付帯部塗装' ) === $a['work'] );
t( '良い所（- の行）', 2 === count( $a['good'] ) && 1 === count( $p['items'][1]['good'] ) );
t( '欄（■ と空白）と、使用商材の ■外壁塗装 は欄の文', 4 === count( $a['fields'] ) && '使用商材・建材' === $a['fields'][1]['name'] && false !== strpos( $a['fields'][1]['text'], '■外壁塗装' ) );
t( '施工中の欄の名前', '施工中：縁切り' === $a['fields'][2]['name'] );
$rd = Ref::reading( $a );
t( 'reading は写真の説明の行を除く', 4 === count( $rd ) && false === strpos( $rd[2]['text'], '写真の説明' ) );

// 選び方
$s = Ref::select( $p['items'], '外壁塗装 付帯部', 3 );
t( '工事の内容で選ぶ（外壁塗装・付帯部 → 1本目だけ）', 1 === count( $s ) && 1 === $s[0]['n'] );
t( '合わなければ空（トイレ）', array() === Ref::select( $p['items'], 'トイレ 内装', 3 ) );
t( '言葉がなければ先頭から', 2 === count( Ref::select( $p['items'], '', 3 ) ) );
t( '名前でも少し合う（浴室）', 1 === count( $s2 = Ref::select( $p['items'], '浴室', 3 ) ) && 2 === $s2[0]['n'] );
$near = array( 'n' => 9, 'name' => '外壁塗装だけ', 'work' => array( '外壁塗装' ), 'good' => array(), 'fields' => array(), 'chars' => 0 );
$wide = array( 'n' => 8, 'name' => '外壁と設備', 'work' => array( '外壁塗装', '設備交換', '雨樋交換' ), 'good' => array(), 'fields' => array(), 'chars' => 0 );
t( '同じ点なら、頼まれていない工事の少ない記事が先', 9 === Ref::select( array( $wide, $near ), '外壁塗装', 1 )[0]['n'] );
t( '上限は3本', 3 === count( Ref::select( array_fill( 0, 5, $a ), '外壁', 9 ) ) );

// 事実の言葉
$terms = Ref::terms( $p['items'] );
t( '商品名（｜の後ろ。末尾の（工程名）は外す）', isset( $terms['ミホンセランフレックス'] ) && true === $terms['ミホンセランフレックス'][1] && isset( $terms['ミホンルーフⅡ'] ) );
t( 'カタカナの言葉（タスペーサー）', isset( $terms['タスペーサー'] ) && false === $terms['タスペーサー'][1] );
t( 'お客様の声のカタカナは数えない', ! isset( $terms['ハイパフォーマンス'] ) );
$pt = Ref::parse( "=== 参考の記事\n名前: 句読点\n工事: 外壁塗装\n\n■ 施工後のテキスト\n給湯器は、エコキュートに。「マイルドサビ」・バルコニー・ベランダーー。\n" );
$tt = Ref::terms( $pt['items'] );
t( 'カタカナの言葉に句読点・括弧・中黒を含めない', isset( $tt['エコキュート'], $tt['マイルドサビ'], $tt['バルコニー'], $tt['ベランダーー'] ) && 4 === count( $tt ), json_encode( array_keys( $tt ), JSON_UNESCAPED_UNICODE ) );

$draft = array(
	array( 'where' => 'ご提案内容', 'text' => '外壁にはミホンセランフレックスを選びました。屋根にはタスペーサーを入れました。' ),
	array( 'where' => '施工中 › テキスト', 'text' => '外壁を高圧洗浄しました。' ),
);
$f1 = R::reference_fact_findings( $draft, $terms, null );
t( '元の資料が分からないときは商品名だけ', 1 === count( $f1 ) && 'reference_fact' === $f1[0]['kind'] && false !== mb_strpos( $f1[0]['message'], 'ミホンセランフレックス' ), json_encode( $f1, JSON_UNESCAPED_UNICODE ) );
$f2 = R::reference_fact_findings( $draft, $terms, '元の記事：外壁はミホンセランフレックスで塗りました。' );
t( '元の記事があれば、元の記事にない言葉（タスペーサー）だけ', 1 === count( $f2 ) && false !== mb_strpos( $f2[0]['message'], 'タスペーサー' ) && false !== mb_strpos( $f2[0]['excerpt'], 'タスペーサーを入れました' ) );
t( '制作方針にある言葉は知らせない', array() === R::reference_fact_findings( $draft, $terms, '', '材料の例：ミホンセランフレックス、タスペーサー' ) );

// 同じ言い回し
$refs = array( array( 'name' => $a['name'], 'reading' => $rd ) );
$copy = R::reference_findings(
	array( array( 'where' => '施工中 › テキスト（2番目）', 'text' => '屋根材の重なりに部材を差し込み、雨水の抜け道を残しました。塗料で隙間がふさがると、入った雨水が抜けずに下地を傷めるためです。今回は北側の面から順に進めました。' ) ),
	$refs
);
t( '参考の記事と同じ言い回し → copy_reference', 1 === count( $copy ) && 'copy_reference' === $copy[0]['kind'] && false !== mb_strpos( $copy[0]['message'], '外壁・屋根塗装（戸建て）' ), json_encode( $copy, JSON_UNESCAPED_UNICODE ) );
t( '同じ言い回しがなければ何も返さない', array() === R::reference_findings( array( array( 'where' => '施工中 › テキスト', 'text' => '北側の面は日が当たりにくく、コケが多かったので、洗ってからよく乾かして塗りました。窓まわりは養生を二重にしました。' ) ), $refs ) );
t( '参考の記事がなければ何も返さない', array() === R::reference_findings( $draft, array() ) );
t( '種類の一覧に入っている', in_array( 'copy_reference', R::KINDS, true ) && in_array( 'reference_fact', R::KINDS, true ) );

echo "OK $ok / NG $ng\n";
exit( $ng > 0 ? 1 : 0 );
