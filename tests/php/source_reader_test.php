<?php
/**
 * 元の記事を読む部品（SourceReader::parse）の試験。通信・保存はしない。
 *
 * サイト固有のクラス名に頼らずに読めることを確かめる（架空のクラス名・架空の内容だけを使う）：
 * - 本文のすぐ前の「記事のヘッダー」にある概要の表
 * - 担当者・お客様のコメントの欄（読者のコメント欄は読まない）
 * - 表のセルの中の箇条書きの区切り
 * - 監修者・筆者の紹介の中のリンクは、本文のリンクに数えない
 */

define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../../ship-content-mcp/src/Content/SourceReader.php';

use ShipContentMcp\Content\SourceReader as Reader;

$count = 0;
function page( string $html ): array {
	return Reader::parse( '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', 'https://example.com/test/' );
}
function ok( string $label, bool $cond ): void {
	global $count;
	if ( ! $cond ) {
		fwrite( STDERR, 'NG ' . $label . PHP_EOL );
		exit( 1 );
	}
	++$count;
}

// --- 本文のすぐ前の「記事のヘッダー」にある概要の表 ---
$table = '<header class="case-top"><h1>見本の題</h1><figure><img src="/main.jpg" alt=""></figure><div class="data-box"><table><tr><th>工事完了日</th><td>2017年6月12日</td></tr><tr><th>費用</th><td>8万円</td></tr><tr><th>施工場所</th><td><ul><li>庭</li>' . "\n    " . '<li>窓</li></ul><img src="/promo.jpg"></td></tr></table><div>補助事業使用前の価格です。</div></div></header>';
$body  = '<article class="case-body"><p>網戸のご相談</p><img src="/door.jpg"></article>';
$p     = page( '<nav>ナビの文字</nav>' . $table . '<script>js</script>' . $body );
ok( 'ヘッダーの概要の表を読む（あいだの script は飛ばす）', str_contains( $p['text'], '2017年6月12日' ) );
ok( '金額と、表のそばの注記', str_contains( $p['text'], '8万円' ) && str_contains( $p['text'], '補助事業使用前' ) );
ok( '表の中の箇条書きを区切る', str_contains( $p['text'], '庭 / 窓' ) );
ok( '表は本文より先に、1回だけ', 1 === substr_count( $p['text'], '8万円' ) && mb_strpos( $p['text'], '8万円' ) < mb_strpos( $p['text'], '網戸のご相談' ) );
ok( 'ヘッダーの写真・表の中の商品の画像は数えない', 1 === count( $p['images'] ) && str_ends_with( $p['images'][0]['url'], '/door.jpg' ) );
ok( 'ヘッダーの見出しは文に入れない・ナビは読まない', ! str_contains( $p['text'], '見本の題' ) && ! str_contains( $p['text'], 'ナビの文字' ) );
ok( 'クラス名が違っても同じ', str_contains( page( str_replace( array( 'case-top', 'data-box', 'case-body' ), array( 'xTop', 'yBox', 'zBody' ), $table . $body ) )['text'], '8万円' ) );
ok( 'あいだに別の要素があれば読まない', ! str_contains( page( $table . '<p>次の記事</p>' . $body )['text'], '8万円' ) );
ok( 'すぐ前のヘッダーだけを読む', ! str_contains( page( $table . str_replace( '8万円', '別の案件', $table ) . $body )['text'], '8万円' ) );
ok( 'main があるページでは、外のヘッダーを読まない', ! str_contains( page( $table . '<main>' . $body . '</main>' )['text'], '8万円' ) );
ok( 'ヘッダーの中のナビの表は読まない', ! str_contains( page( '<header><nav><table><tr><td>メニューの表</td></tr></table></nav></header>' . $body )['text'], 'メニューの表' ) );
ok( '本文でない所（メニューなど）の中の表は読まない', ! str_contains( page( '<header><div class="global-menu"><table><tr><td>メニューの表</td></tr></table></div></header>' . $body )['text'], 'メニューの表' ) );
ok( '表の中の script・style は読まない', ! str_contains( page( str_replace( '8万円', '8万円<script>電話</script><style>電話</style>', $table ) . $body )['text'], '電話' ) );
ok( '定義リストも読む', str_contains( page( '<header><dl><dt>工期</dt><dd>約2週間</dd></dl></header>' . $body )['text'], '約2週間' ) );

// --- 表のセルの中の箇条書き（どの表でも） ---
ok( '本文の表でも箇条書きを区切る', str_contains( page( '<main><table><tr><th>施工箇所</th><td><ul><li>玄関</li><li>窓</li></ul></td></tr></table></main>' )['text'], '玄関 / 窓' ) );

// --- 文字 ---
ok( '壊れたバイトがあっても後ろの日本語を読む', str_contains( page( '<main>配管調整<figure id="w-' . chr( 0xe6 ) . '1"><img src="/site.jpg" alt="施工中"></figure><p>隣室と高さを合わせました</p></main>' )['text'], '隣室と高さを合わせました' ) );
ok( '絵文字・機種依存文字', str_contains( page( '<main><p>外壁と軒天 ① 𠮷 🌸</p></main>' )['text'], '① 𠮷 🌸' ) );

// --- 担当者・お客様のコメントの欄と、読者のコメント欄 ---
$t = page(
	'<main>'
	. '<div class="staff-card"><div class="staff-card__info"><div class="staff-card__comment">外壁の劣化が進んでいました<br>早めの点検をおすすめします</div></div></div>'
	. '<div class="message voice-comment active">お客様の言葉です</div>'
	. '<div class="comment">一般の投稿です</div>'
	. '<div id="comments"><p>読者の声の一覧です</p></div>'
	. '<div class="post-comment">読者の投稿です</div>'
	. '<div class="banner staff-card__comment">広告の文です</div>'
	. '<div class="staff-card__comment-area">コメント欄の枠です</div>'
	. '<div class="staff-card__comment" id="comment-list">コメントの一覧です</div>'
	. '</main>'
)['text'];
ok( '担当者のコメントの欄を読む', str_contains( $t, '外壁の劣化が進んでいました' ) && str_contains( $t, '早めの点検をおすすめします' ) );
ok( 'ほかのクラスと一緒でも読む', str_contains( $t, 'お客様の言葉です' ) );
ok( '読者のコメント欄は読まない', ! str_contains( $t, '一般の投稿です' ) && ! str_contains( $t, '読者の声の一覧です' ) && ! str_contains( $t, '読者の投稿です' ) );
ok( '広告のクラスが付いていれば読まない', ! str_contains( $t, '広告の文です' ) );
ok( 'comment の後ろに語が続く名前・id のコメント欄は読まない', ! str_contains( $t, 'コメント欄の枠です' ) && ! str_contains( $t, 'コメントの一覧です' ) );

// --- 監修者・筆者の紹介の中のリンク ---
$l = page( '<main><p><a href="/menu/1/">商品のページ</a></p><div class="supervisor-profile"><a href="/staff/1/">監修者のページ</a></div><div class="author-box"><a href="/author/">筆者のページ</a></div></main>' )['links'];
ok( '紹介の中のリンクは本文のリンクに数えない', array( 'https://example.com/menu/1/' ) === array_column( $l, 'url' ) );

echo 'OK source reader ' . $count . ' 件' . PHP_EOL;
