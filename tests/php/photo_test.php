<?php
/**
 * 写真の区画・仕上げの曲線・元の記事の読み取り（0.9.36）。WordPress は使わない。
 *   php tests/php/photo_test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../../ship-content-mcp/src/Media/PhotoGeometry.php';
require __DIR__ . '/../../ship-content-mcp/src/Media/PhotoTone.php';
require __DIR__ . '/../../ship-content-mcp/src/Content/SourceReader.php';
use ShipContentMcp\Media\PhotoGeometry as G;
use ShipContentMcp\Media\PhotoTone as T;
use ShipContentMcp\Content\SourceReader as S;

$ok = 0; $ng = 0;
function t( $name, $cond, $note = '' ) { global $ok, $ng; if ( $cond ) { $ok++; } else { $ng++; echo "NG: $name $note\n"; } }

// ---- 区画 ----
$g = G::grid( 2048, 1536 );
t( '区画の数（2048×1536 → 3×2）', 3 === $g['cols'] && 2 === $g['rows'] && 6 === count( $g['tiles'] ), json_encode( $g ) );
t( '区画の名前', 'A1' === $g['tiles'][0]['name'] && 'C2' === $g['tiles'][5]['name'] );
$max = 0;
foreach ( $g['tiles'] as $tile ) { $max = max( $max, $tile['w'], $tile['h'] ); }
t( '1区画の長辺は 800px 以下', $max <= 800, (string) $max );
$sumw = 0;
foreach ( $g['tiles'] as $tile ) { if ( 0 === $tile['y'] ) { $sumw += $tile['w']; } }
t( '区画で写真を隙間なく覆う', 2048 === $sumw );
t( '小さい写真は1区画', 1 === count( G::grid( 640, 480 )['tiles'] ) );
t( '全角の区画名も読む', null !== G::tile( $g, 'Ｂ２' ) && 'B2' === G::tile( $g, 'Ｂ２' )['name'] );
t( 'ない区画は null', null === G::tile( $g, 'D1' ) && null === G::tile( $g, 'A3' ) );
$b2 = G::tile( $g, 'B2' );
$r  = G::area_px( array( 'tile' => 'B2', 'x' => 50, 'y' => 50, 'w' => 10, 'h' => 10 ), 2048, 1536, $g );
t( '区画の中の割合 → 写真の画素', $r['x'] === (int) round( $b2['x'] + $b2['w'] * 0.5 ) && $r['y'] === (int) round( $b2['y'] + $b2['h'] * 0.5 ), json_encode( $r ) );
$r2 = G::area_px( array( 'x' => 90, 'y' => 90, 'w' => 30, 'h' => 30 ), 2048, 1536, $g );
t( '写真の外にはみ出した分は切る', $r2['x'] + $r2['w'] <= 2048 && $r2['y'] + $r2['h'] <= 1536, json_encode( $r2 ) );
t( '区画の名前の誤りは null', null === G::area_px( array( 'tile' => 'Z9', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10 ), 2048, 1536, $g ) );
t( '小さすぎる範囲は null', null === G::area_px( array( 'x' => 10, 'y' => 10, 'w' => 0.01, 'h' => 0.01 ), 2048, 1536, $g ) );
$touch = G::touching( array( 'x' => 600, 'y' => 700, 'w' => 200, 'h' => 200 ), $g );
t( '範囲がかかる区画', array( 'A1', 'B1', 'A2', 'B2' ) === $touch, json_encode( $touch ) );
t( '長辺に合わせる', array( 2048, 1536 ) === G::fit_long( 1024, 768, 2048 ) && array( 1536, 2048 ) === G::fit_long( 768, 1024, 2048 ) );

// ---- 仕上げの曲線 ----
$p = T::params( array() );
t( '初期は after', 'after' === $p['preset'] && abs( $p['contrast'] - 0.20 ) < 1e-9 );
$d = T::params( array( 'preset' => 'after_dark', 'contrast' => 9, 'exposure' => -5 ) );
t( '範囲の外は端に寄せる', 'after_dark' === $d['preset'] && 0.5 === $d['contrast'] && -1.0 === $d['exposure'] );
t( '露光量 0 は変えない', abs( T::exposure( 0.5, 0 ) - 0.5 ) < 1e-3 );
t( '露光量 + は明るく、白は 1 を超えない', T::exposure( 0.5, 0.3 ) > 0.5 && T::exposure( 1.0, 1.5 ) <= 1.0 );
$samples = array();
for ( $i = 0; $i < 1000; $i++ ) { $samples[] = 0.1 + 0.8 * $i / 999; }
[ $lo, $hi ] = T::levels( $samples, $p );
$lut = T::tone_lut( $p, $lo, $hi );
$mono = true;
for ( $i = 1; $i < count( $lut ); $i++ ) { if ( $lut[ $i ] < $lut[ $i - 1 ] - 1e-9 ) { $mono = false; } }
t( '明るさの曲線は右上がり', $mono );
t( '中間は明るくなる（after）', T::tone( 0.45, $p, $lo, $hi ) > 0.45 );
t( 'ほぼ同じ明るさの写真は端をそろえない', array( 0.0, 1.0 ) === T::levels( array_fill( 0, 500, 0.5 ), $p ) );
$a = T::chroma_lut( $p, false );
t( '無彩色は無彩色のまま', abs( $a[ (int) ( ( T::LUT_SIZE - 1 ) / 2 ) ] - 0.5 ) < 0.002 );
$mid = 0.5 + 20 / 255;
$i   = (int) round( $mid * ( T::LUT_SIZE - 1 ) );
t( '薄い色は少し濃く', $a[ $i ] > $i / ( T::LUT_SIZE - 1 ) );
$bl = T::chroma_lut( $p, true );
$j  = (int) round( ( 0.5 - 30 / 255 ) * ( T::LUT_SIZE - 1 ) );
t( '青（b が負）は少し深く', $bl[ $j ] < $a[ $j ] );
$pgm = T::pgm( array( 0.0, 0.5, 1.0 ) );
t( 'PGM の形', str_starts_with( $pgm, "P5\n3 1\n65535\n" ) && 6 === strlen( substr( $pgm, strlen( "P5\n3 1\n65535\n" ) ) ) );
$warm = array();
for ( $i = 0; $i < 100; $i++ ) { $warm[] = array( 0.63, 0.6, 0.57 ); }
$gain = T::wb_gain( $warm, 1.0 );
t( 'ホワイトバランスは黄みを弱める（0.94〜1.06）', $gain[0] < 1 && $gain[2] > 1 && $gain[0] >= 0.94 && $gain[2] <= 1.06, json_encode( $gain ) );
t( '灰色が少なければ変えない', array( 1.0, 1.0, 1.0 ) === T::wb_gain( array_slice( $warm, 0, 10 ), 1.0 ) );

// ---- 元の記事の読み取り（架空のページ） ----
$html = <<<HTML
<!DOCTYPE html><html><head><title>サイト名</title><meta property="og:title" content="【見本市】外壁塗装の事例"></head><body>
<header class="header"><nav><a href="/">トップ</a></nav></header>
<main>
<h1>【見本市】外壁塗装の事例</h1>
<section><h2>施工前</h2>
<p><img src="/wp-content/uploads/2020/01/before-1-1024x768.jpg" alt="外壁のヒビ割れ&#10;細かな説明" width="1024" height="768">外壁に細かなヒビ割れがありました。</p>
<table><tr><th>工期</th><td>約2週間</td></tr></table>
</section>
<section><h2>施工後</h2>
<img src="/wp-content/uploads/2020/01/after-1-1024x768.jpg" srcset="/wp-content/uploads/2020/01/after-1-1024x768.jpg 1024w, /wp-content/uploads/2020/01/after-1.jpg 2048w" alt="施工後の外観">
<div class="mfp-hide"><img src="/wp-content/uploads/2020/01/after-1.jpg" alt="施工後の外観"></div>
<img src="/wp-content/themes/x/images/icon-arrow.png" width="16" height="16">
<p>明るい外観になりました。</p>
</section>
<div class="other sub-page"><h3>ほかの事例</h3><img src="/wp-content/uploads/2020/02/other-1-1024x768.jpg"><p>別の事例の文。</p></div>
</main>
<footer class="footer"><p>会社の住所</p></footer>
</body></html>
HTML;
$o = S::parse( $html, 'https://example.com/works/sample/' );
t( '題名は og:title', '【見本市】外壁塗装の事例' === $o['title'], $o['title'] );
t( '写真は本文の2枚だけ（関連・ポップアップの重なり・アイコンを除く）', 2 === count( $o['images'] ), json_encode( array_column( $o['images'], 'url' ) ) );
t( '写真の URL は絶対', 'https://example.com/wp-content/uploads/2020/01/before-1-1024x768.jpg' === ( $o['images'][0]['url'] ?? '' ) || str_contains( (string) ( $o['images'][0]['candidates'][0] ?? '' ), 'example.com' ) );
t( '写真の説明は alt の1行目', '外壁のヒビ割れ' === ( $o['images'][0]['caption'] ?? '' ), (string) ( $o['images'][0]['caption'] ?? '' ) );
t( '写真の節', '施工前' === ( $o['images'][0]['section'] ?? '' ) && '施工後' === ( $o['images'][1]['section'] ?? '' ) );
t( '文に見出し・本文・表', str_contains( $o['text'], '## 施工前' ) && str_contains( $o['text'], '外壁に細かなヒビ割れがありました。' ) && str_contains( $o['text'], '工期 ｜ 約2週間' ), $o['text'] );
t( '文に写真の位置', str_contains( $o['text'], '[写真 1]' ) && str_contains( $o['text'], '[写真 2]' ) );
t( '関連の事例・ヘッダー・フッターは読まない', ! str_contains( $o['text'], '別の事例の文' ) && ! str_contains( $o['text'], '会社の住所' ) && ! str_contains( $o['text'], 'トップ' ) );
t( '大きい版の候補', array( 'https://example.com/a/p-scaled.jpg', 'https://example.com/a/p.jpg' ) === S::larger_guesses( 'https://example.com/a/p-1024x768.jpg' ) && array() === S::larger_guesses( 'https://example.com/a/p.jpg' ) );
t( '大きさ違いは同じ写真', S::image_key( 'https://example.com/a/p-1024x768.jpg' ) === S::image_key( 'http://example.com/a/p.jpg' ) && S::image_key( 'https://example.com/a/p-scaled.jpg' ) === S::image_key( 'https://example.com/a/p.jpg' ) );

echo $ng ? "NG {$ng} 件（OK {$ok} 件）\n" : "OK {$ok} 件\n";
exit( $ng ? 1 : 0 );
