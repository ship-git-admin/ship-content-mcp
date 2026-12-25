<?php
/**
 * 記事ごとの計測（0.9.67）：時間・離席・往復・混ざり・判定・外で変えた欄・CSV。WordPress は使わない。
 *   php tests/php/metrics_test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
foreach ( array( 'Summary', 'Work', 'Xlsx' ) as $f ) { require __DIR__ . '/../../ship-content-mcp/src/Metrics/' . $f . '.php'; }
use ShipContentMcp\Metrics\Summary as S;
use ShipContentMcp\Metrics\Xlsx;
use ShipContentMcp\Metrics\Work;

$ok = 0; $ng = 0;
function t( $name, $cond, $note = '' ) { global $ok, $ng; if ( $cond ) { $ok++; } else { $ng++; echo "NG: $name $note\n"; } }
function r( $min, $event, $id = 0, $n = 0, $detail = '', $key = 'k1' ) { return array( 'at' => 1800000000 + (int) round( $min * 60 ), 'post_id' => $id, 'user_id' => 1, 'key_id' => $key, 'event' => $event, 'n' => $n, 'detail' => $detail ); }

// 1本：方針 → 写真 → 作成 → 自分の見直し →（人の指示）→ 直し・記録 →（離席）→ 直し → 判定 → 公開
$a = S::articles( array(
	r( 0, 'list-post-types' ), r( 4, 'stage-photo' ), r( 12, 'create-draft', 5 ), r( 12.5, 'review-draft', 5 ), r( 14, 'update-draft', 5 ),
	r( 24, 'update-draft', 5 ), r( 24.5, 'record-fix', 5, 2 ),
	r( 200, 'get-post' ), r( 203, 'update-draft', 5 ), r( 204, 'record-verdict', 5, 0, 'minor' ), r( 210, 'record-verdict', 5, 0, 'as_is' ),
	r( 230, 'outside', 5, 3, '', '' ), r( 231, 'publish', 5, 0, '', '' ),
) )[5];
t( '下書きまでの時間は、記事の番号がない呼び出しも入る', 12 * 60 === $a['draft_seconds'], (string) $a['draft_seconds'] );
t( '離席（15分以上）は数えない', (int) ( 34.5 * 60 ) === $a['seconds'], (string) $a['seconds'] );
t( '往復は2（自分の見直しは数えず、record-fix を二重に数えない）', 2 === $a['rounds'] && 3 === $a['saves'] && 2 === $a['fixes'], (string) $a['rounds'] );
t( '判定は最初と最後', 'minor' === $a['first_verdict'] && 'as_is' === $a['verdict'] );
t( '外で変えた欄と公開', 3 === $a['outside'] && 1 === $a['outside_times'] && $a['published'] > 0 && ! $a['mixed'] );

// すぐ直しても、record-fix が付けば人の指示
$b = S::articles( array( r( 0, 'create-draft', 6 ), r( 2, 'update-draft', 6 ), r( 2.2, 'record-fix', 6, 1 ) ) )[6];
t( 'record-fix が付いた保存は1往復', 1 === $b['rounds'] );

// 前の会話の残りは次の記事に入れない
$c = S::articles( array( r( 0, 'list-post-types' ), r( 10, 'read-source' ), r( 100, 'list-post-types' ), r( 105, 'create-draft', 7 ) ) )[7];
t( '新しい会話の前の残りは入れない', 300 === $c['seconds'] );

// 同じトークンで行き来したら混ざりの印、別のトークンなら混ざらない、続けて2本は混ざらない
$m = S::articles( array( r( 0, 'create-draft', 8 ), r( 1, 'create-draft', 9 ), r( 2, 'update-draft', 8 ) ) );
t( '行き来は混ざり', $m[8]['mixed'] && $m[9]['mixed'] );
$p = S::articles( array( r( 0, 'create-draft', 8 ), r( 1, 'create-draft', 9, 0, '', 'k2' ), r( 2, 'update-draft', 8 ), r( 3, 'update-draft', 9, 0, '', 'k2' ) ) );
t( '別のトークンは混ざらない', ! $p[8]['mixed'] && ! $p[9]['mixed'] && 120 === $p[8]['seconds'] && 120 === $p[9]['seconds'] );
$q = S::articles( array( r( 0, 'create-draft', 8 ), r( 1, 'update-draft', 8 ), r( 5, 'create-draft', 9 ) ) );
t( '続けて2本は混ざらない', ! $q[8]['mixed'] && ! $q[9]['mixed'] );
t( 'この版より前に作った記事は出さない', array() === S::articles( array( r( 0, 'update-draft', 3 ), r( 1, 'publish', 3 ) ) ) );

// 人の時間（推定）：一段落してから次に呼ぶまで
$h = S::articles( array(
	r( 0, 'create-draft', 5 ), r( 1, 'review-draft', 5 ), r( 3, 'update-draft', 5 ), r( 3.5, 'review-draft', 5 ), // 自分の見直し（人なし）
	r( 11.5, 'get-post' ), r( 14.5, 'update-draft', 5 ), r( 15, 'record-fix', 5, 1 ),                               // 人 8分 → AI 3分
	r( 17, 'get-post' ), r( 18, 'update-draft', 5 ), r( 18.5, 'record-fix', 5, 1 ),                               // 人 2分（すぐの指示も record-fix で分かる）
	r( 22.5, 'record-verdict', 5, 0, 'as_is' ),                                                                    // 人 4分
	r( 60, 'get-post' ), r( 62, 'update-draft', 5 ),                                                               // 離席は人にも入れない
) )[5];
t( '人の時間は 8+2+4 分', 14 * 60 === $h['human'], (string) ( $h['human'] / 60 ) );
t( '合計は人と AI の和（離席を除く）', (int) ( 24.5 * 60 ) === $h['seconds'], (string) ( $h['seconds'] / 60 ) );
$n = S::articles( array( r( 0, 'create-draft', 5 ), r( 1, 'review-draft', 5 ), r( 11, 'list-post-types' ), r( 15, 'create-draft', 6 ) ) );
t( '記事と記事の間の時間は次の記事に入れない', 240 === $n[6]['seconds'] && 0 === $n[6]['human'] && 60 === $n[5]['seconds'] );

$g = S::groups( $m + array( 5 => $a ), static fn( $x ) => '2027-01' );
t( '月の平均は混ざった時間を除く', 3 === $g['2027-01']['count'] && (float) $a['seconds'] === (float) $g['2027-01']['seconds'] && 1 === $g['2027-01']['verdicts']['minor'] && 2 === $g['2027-01']['no_outside'] );

t( '改行の違い・空と0は同じ値', Work::mark( "あ\r\nい" ) === Work::mark( "あ\nい\n" ) && '' === Work::mark( '0' ) && '' === Work::mark( null ) && '' !== Work::mark( 'あ' ) );
t( '変わった欄だけ数える', array( 'b', 'c' ) === Work::changed( array( 'a' => '1', 'b' => '2' ), array( 'a' => '1', 'b' => '3', 'c' => '4' ) ) );
// Excel：形が正しい XML で、数・日時・文字（式にならない）を分けて入れる
$f = tempnam( sys_get_temp_dir(), 'x' );
$w = Xlsx::write( $f, array( '月ごと' => array( array( '見出し', '数' ), array( "=1+1 <&\"'\x01", 12 ), array( new DateTimeImmutable( '2027-01-12 09:30', new DateTimeZone( 'Asia/Tokyo' ) ), 1.5 ) ), '空' => array( array( '見出し' ) ) ) );
$z = new ZipArchive(); $z->open( $f ); $bad = 0;
for ( $i = 0; $i < $z->numFiles; $i++ ) { $bad += false === @simplexml_load_string( $z->getFromIndex( $i ) ) ? 1 : 0; }
$x = (string) $z->getFromName( 'xl/worksheets/sheet1.xml' ); $z->close(); unlink( $f );
t( 'Excel の中身がすべて正しい XML', $w && 0 === $bad );
t( 'Excel の値：文字・数・日時', str_contains( $x, '>=1+1 &lt;&amp;&quot;&#039;</t>' ) || str_contains( $x, '>=1+1 &lt;&amp;&quot;&apos;</t>' ), $x );
t( 'Excel の日時はその土地の時刻', str_contains( $x, '<v>46399.3958333333</v>' ) && ! str_contains( $x, '<f>' ) && str_contains( $x, '<v>12</v>' ), $x );

echo ( 0 === $ng ? 'OK' : 'NG' ) . " $ok/" . ( $ok + $ng ) . "\n";
exit( $ng ? 1 : 0 );
