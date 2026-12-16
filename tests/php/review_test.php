<?php
/**
 * 下書きの通読（review-draft）の確かめごと（0.9.25）。WordPress は使わない。
 *   php tests/php/review_test.php
 * 文はどれも架空。確かめごとに、当たる例と当たらない例を並べる。
 */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['policy_option'] = array();
function get_option( $k, $d = false ) { return 'ship_content_mcp_policies' === $k ? $GLOBALS['policy_option'] : $d; }
function sanitize_textarea_field( $s ) { return (string) $s; }
function sanitize_key( $s ) { return (string) $s; }
require __DIR__ . '/../../ship-content-mcp/src/Content/DraftReview.php';
require __DIR__ . '/../../ship-content-mcp/src/Policy/Policies.php';
use ShipContentMcp\Content\DraftReview as R;
use ShipContentMcp\Policy\Policies;

$ok = 0; $ng = 0;
function t( $name, $cond, $note = '' ) { global $ok, $ng; if ( $cond ) { $ok++; } else { $ng++; echo "NG: $name $note\n"; } }
/** 欄の一覧から、その種類の指摘だけを返す。 */
function hits( array $fields, string $kind ): array {
	$reading = array();
	foreach ( $fields as $where => $text ) {
		$reading[] = array( 'where' => $where, 'text' => $text );
	}
	return array_values( array_filter( R::findings( $reading ), static fn( $f ) => $f['kind'] === $kind ) );
}
$pad = '近くの公園では、季節ごとに花が咲き、散歩する人の姿も見られます。工事の間は、通る方の安全にも気を配り、車の出入りには声をかけました。'; // 長い欄にするための、ほかと重ならない文
$pad2 = '足場の組み立ては朝の早い時間に行い、近所の方へは前の週にあいさつに伺いました。洗濯物を干す時間も聞いておきました。';
$pad3 = '雨の多い季節だったので、天気予報を毎朝見て、乾く時間を取れる日を選んで作業を進め、職人の数も日によって変えました。';

// ---- reading：view を画面の順にたどる ----
$view = array(
	'ファーストビューレイアウト' => 'ビフォーアフター（layout03）',
	'ビフォーアフター'           => array( '画像Before' => '#101（横1024×縦768）', '画像After' => '#102' ),
	'コンセプト'                 => '住まいの印象を明るくした塗り替え',
	'お客様からのご要望'         => "<p>外壁の色あせが気になっていました。<br />\n長く安心して住める家にしたいです。</p>\n<p>見積もりも分かりやすくお願いします。</p>",
	'概要'                       => array(
		array( 'ブロック' => '地域（Outline_Label_Area）', '地域' => '見本町' ),
		array( 'ブロック' => '工期（Outline_Label_Period）', '工期' => '約1週間' ),
	),
	'フォーマット'               => array(
		array(
			'ブロック'         => '施工前/施工中/施工後（EntryData_Label_Detail）',
			'施工前セクション' => array(
				array( 'ブロック' => 'ユニット（Unit）', 'レイアウト' => 'ラージ/PC2カラム（type-b）', '拡大機能' => 'はい', 'ユニット' => array( array( '画像' => '#103（横1024×縦768）', '説明' => '外壁の色あせ' ) ) ),
				array( 'ブロック' => 'テキスト（SubTitle）', '表示形式' => 'テキスト（03）', 'テキスト' => '日当たりの強い面から色あせが進んでいました。' ),
			),
		),
	),
	'監修者'                     => '#555',
	'数だけの欄'                 => '12',
	'選択肢（値のまま）'         => 'gaiheki,yane',
);
$reading = R::reading( $view, '見本町の外壁塗装', '' );
$where   = array_column( $reading, 'where' );
t( 'reading：題名から画面の順', array( '題名', 'コンセプト', 'お客様からのご要望', '概要（1番目） › 地域', '概要（2番目） › 工期', 'フォーマット › 施工前セクション（1番目） › ユニット › 説明', 'フォーマット › 施工前セクション（2番目） › テキスト' ) === $where, json_encode( $where, JSON_UNESCAPED_UNICODE ) );
t( 'reading：画像・選択肢・「はい」・ブロック・数だけの値は入れない', ! preg_match( '/#\d|type-b|layout03|はい|Outline|gaiheki|^12$/um', implode( "\n", array_column( $reading, 'text' ) ) ) );
t( 'reading：p・br は改行（段落は空行1つ）、タグは外す', "外壁の色あせが気になっていました。\n長く安心して住める家にしたいです。\n\n見積もりも分かりやすくお願いします。" === $reading[2]['text'], json_encode( $reading[2]['text'], JSON_UNESCAPED_UNICODE ) );
t( '設定の値の見分け', R::is_setting_value( '#1 #2（横10×縦20）' ) && R::is_setting_value( 'ミドル/PC3カラム（type-c）' ) && R::is_setting_value( 'サブタイトル+テキスト（01）' ) && ! R::is_setting_value( '外壁（北面・西面）' ) && ! R::is_setting_value( '下塗り材（シーラー）を塗りました。' ) );
t( '文の区切り：「」の中では分けない', array( '「きれいになった。」と言われました。', '次の文です。' ) === R::sentences( '「きれいになった。」と言われました。次の文です。' ) );

// ---- same_content：別の長い欄に、ほぼ同じ内容の文 ----
$a = '外壁全体を高圧洗浄し、長年付着した汚れやコケを落としてから塗装しました。' . $pad;
$b = $pad2 . '外壁全体を高圧洗浄して、長年付着した汚れやコケを落としてから塗装しました。屋根も同じ時期に点検しました。';
t( 'same_content：当たる', 1 === count( hits( array( '概要' => $a, '施工後' => $b ), 'same_content' ) ) );
t( 'same_content：短い欄（100字未満）とは比べない', array() === hits( array( '概要' => $a, 'キャッチ' => '外壁全体を高圧洗浄し、長年付着した汚れやコケを落としてから塗装しました。' ), 'same_content' ) );
t( 'same_content：中身の違う文は当たらない', array() === hits( array( '概要' => $a, '施工後' => $pad2 . '塗り替えで、外壁は落ち着いた色合いになりました。屋根も同じ時期に点検しました。雨樋の金具も締め直しました。' ), 'same_content' ) );
t( 'same_content：検索結果の説明文の欄とは比べない', array() === hits( array( '概要' => $a, 'ディスクリプション' => $b ), 'same_content' ) );

// ---- restate：別の長い欄に、同じ14字以上の言い回し ----
$ra = '塗膜には、外壁材を雨水や紫外線から守る役割があります。' . $pad . $pad3;
$rb = $pad2 . '新しい塗膜が、外壁材を雨水や紫外線から守ることで、建物が長持ちします。仕上がりも明るくなりました。';
t( '試験の文は長い欄', mb_strlen( $a ) >= 100 && mb_strlen( $b ) >= 100 && mb_strlen( $ra ) >= 100 && mb_strlen( $rb ) >= 100, mb_strlen( $a ) . '/' . mb_strlen( $b ) . '/' . mb_strlen( $ra ) . '/' . mb_strlen( $rb ) );
$hr = hits( array( '施工前' => $ra, '施工後' => $rb ), 'restate' );
t( 'restate：当たる（元の文の形で抜き出す）', 1 === count( $hr ) && '「外壁材を雨水や紫外線から守る」' === $hr[0]['excerpt'] && str_contains( $hr[0]['message'], '『施工前』『施工後』' ), json_encode( $hr, JSON_UNESCAPED_UNICODE ) );
$pa = '外壁にはミホンコートプレミアムシリコンを使いました。' . $pad;
$pb = $pad2 . '仕上げのミホンコートプレミアムシリコンは、つやの残る塗料です。色は落ち着いた灰色にしました。';
t( 'restate：商品名だけの一致は当たらない', array() === hits( array( 'ご提案' => $pa, '施工中' => $pb ), 'restate' ) );
$ca = $pad . '最後に丁寧に上塗りをしました。外壁が明るく見えるようになり、とても喜ばれました。';
$cb = $pad2 . '二度目は端から順に上塗りをしました。外壁が明るく、見違えるほどになりました。足場を外して完了です。';
t( 'restate：文の区切りをまたいだ一致は当たらない', array() === hits( array( '施工中' => $ca, '施工後' => $cb ), 'restate' ) );
$three = hits( array( '概要' => $ra, 'ご提案' => '屋根の点検もあわせてご提案しました。外壁材を雨水や紫外線から守る塗料を選び、色は見本を見ながら決めていただきました。足場代をまとめて抑える計画にしました。工事の期間と、毎日の作業の時間も、始める前に書面でお伝えしました。', '施工後' => $rb ), 'restate' );
t( 'restate：同じ言い回しは1件にまとめ、出た欄を並べる', 1 === count( $three ) && str_contains( $three[0]['message'], '3 つの欄' ), json_encode( $three, JSON_UNESCAPED_UNICODE ) );

// ---- hedge_many・hedge_double・stock_phrase ----
$h = array(
	'施工前' => '色あせが進むと、塗膜が弱くなっている可能性があります。ヒビ割れから水が入る場合があります。',
	'施工中' => '下地が傷んでいると、塗料がはがれるおそれがあります。汚れが残ると、密着しないことがあります。',
);
$hm = hits( $h, 'hedge_many' );
t( 'hedge_many：4回で当たり、欄ごとの回数を並べる', 1 === count( $hm ) && str_contains( $hm[0]['message'], '4 回' ) && str_contains( $hm[0]['message'], '『施工前』2回' ), json_encode( $hm, JSON_UNESCAPED_UNICODE ) );
t( 'hedge_many：3回は当たらない', array() === hits( array( '施工前' => $h['施工前'], '施工中' => '下地が傷んでいると、塗料がはがれるおそれがあります。' ), 'hedge_many' ) );
t( 'hedge_double：当たる', 1 === count( hits( array( '施工前' => '欠けた所は、雨水が入りやすくなる可能性があります。' ), 'hedge_double' ) ) && 1 === count( hits( array( '施工前' => 'そのままでは、錆が進みかねないおそれがあります。' ), 'hedge_double' ) ) );
t( 'hedge_double：一方だけなら当たらない', array() === hits( array( '施工前' => '欠けた所は、雨水が入りやすくなります。錆が進むおそれがあります。' ), 'hedge_double' ) );
t( 'stock_phrase：3回で当たる', 1 === count( hits( array( 'A' => '下地処理は重要です。', 'B' => '乾かす時間を守ることが大切です。養生も欠かせません。' ), 'stock_phrase' ) ) );
t( 'stock_phrase：2回は当たらない（「ことが重要です」は1回と数える）', array() === hits( array( 'A' => '下地処理をすることが重要です。', 'B' => '養生も欠かせません。' ), 'stock_phrase' ) );

// ---- line_per_sentence ----
t( 'line_per_sentence：1文ずつの改行が3行で当たる', 1 === count( hits( array( '声' => "きれいになりました。\n近所の方にもほめられました。\nまたお願いしたいです。" ), 'line_per_sentence' ) ) );
t( 'line_per_sentence：空行で分けた段落・2文の行・文でない行は当たらない', array() === hits( array( 'A' => "きれいになりました。\n\n近所の方にもほめられました。\n\nまたお願いしたいです。", 'B' => "きれいになりました。ほめられました。\n近所の方にも。\nまたお願いしたいです。", 'C' => "■外壁塗装\nシーラー（下塗り）\nシリコン塗料（上塗り）" ), 'line_per_sentence' ) );

// ---- word_repeat ----
$w = hits( array( '施工中' => '外壁の塗装の前に外壁を洗い、外壁の傷みを確かめました。' ), 'word_repeat' );
t( 'word_repeat：同じ語が3回で当たる', 1 === count( $w ) && str_contains( $w[0]['message'], '『外壁』が3回' ), json_encode( $w, JSON_UNESCAPED_UNICODE ) );
t( 'word_repeat：2回・語の並べ挙げは当たらない', array() === hits( array( 'A' => '外壁を洗い、外壁の傷みを確かめました。', 'B' => '外壁塗装・屋根塗装・付帯部塗装を行いました。' ), 'word_repeat' ) );

// ---- long_sentence ----
$s101 = str_repeat( 'あ', 100 ) . '。';
t( 'long_sentence：100字を超えると当たる', 1 === count( hits( array( 'A' => $s101 ), 'long_sentence' ) ) );
t( 'long_sentence：100字までは当たらない', array() === hits( array( 'A' => str_repeat( 'あ', 99 ) . '。' ), 'long_sentence' ) );

// ---- no_chain ----
t( 'no_chain：「の」が短い間に3回で当たる', 1 === count( hits( array( 'A' => '外壁の塗膜の剥がれの補修から始めました。' ), 'no_chain' ) ) );
t( 'no_chain：読点で区切った並べ挙げ・この/その・ので は当たらない', array() === hits( array( 'A' => '外壁の色、屋根の色、雨樋の色を合わせました。', 'B' => 'その外壁の色は、この家の印象を決めるので大事です。' ), 'no_chain' ) );

// ---- phrase_spread（0.9.26）：同じ言い回しが4つ以上の長い欄に（8字以上なら3つ） ----
$sp = '外壁はクリーム色と黒に塗り分けました。';
$fl = str_repeat( 'ア', 90 ) . '。'; // 長い欄にするための、ひらがなのない文（言い回しとしては数えない）
$f4 = array( '概要' => $fl . $sp, 'ご提案' => $fl . $sp, '施工中' => $fl . $sp, '施工後' => $fl . $sp );
$hs = hits( $f4, 'phrase_spread' );
t( 'phrase_spread：4つの欄で当たる（1件にまとめる）', 1 === count( $hs ) && str_contains( $hs[0]['message'], '4 つの欄' ) && str_contains( $hs[0]['excerpt'], 'クリーム色と黒' ), json_encode( $hs, JSON_UNESCAPED_UNICODE ) );
$f3 = array( '概要' => $fl . '外壁は黒にした。', 'ご提案' => $fl . '外壁は黒にした。', '施工後' => $fl . '外壁は黒にした。' );
t( 'phrase_spread：短い言い回し（8字未満）が3つの欄では当たらない', array() === hits( $f3, 'phrase_spread' ) );
t( 'phrase_spread：ひらがなのない言い回し（商品名）は当たらない', array() === hits( array( 'A' => $fl . 'ミホンコートプレミアムシリコン', 'B' => $fl . 'ミホンコートプレミアムシリコン', 'C' => $fl . 'ミホンコートプレミアムシリコン', 'D' => $fl . 'ミホンコートプレミアムシリコン' ), 'phrase_spread' ) );

// ---- word_overuse（0.9.26）：同じ評価の言葉を記事全体でくり返す ----
$wo = hits( array( '概要' => '外壁に統一感が出ました。', '施工中' => '雨樋も塗って一体感を出しました。', '施工後' => '家全体にまとまりが出て、統一感のある外観です。' ), 'word_overuse' );
t( 'word_overuse：近い言葉をまとめて数える', 1 === count( $wo ) && str_contains( $wo[0]['message'], '4 回' ), json_encode( $wo, JSON_UNESCAPED_UNICODE ) );
t( 'word_overuse：お客様の声・題名・説明文は数えない', array() === hits( array( '題名' => '統一感のある家', 'お客様からの声' => '統一感が出て、一体感もあって、まとまりがいいです。', 'ディスクリプション' => '統一感のある外観に。', '施工後' => '統一感が出ました。' ), 'word_overuse' ) );

// ---- off_role（0.9.26）：欄の役割からのはみ出し ----
$or = hits( array( '施工後セクション › テキスト' => '下塗り・中塗り・上塗りを重ね、外壁が明るくなりました。', '施工中セクション › テキスト' => '下塗りでは、細かなヒビ割れを埋めるように塗りました。' ), 'off_role' );
t( 'off_role：施工後に工程の話で当たり、施工中の工程は当たらない', 1 === count( $or ) && '施工後セクション › テキスト' === $or[0]['where'] && str_contains( $or[0]['message'], '下塗り・中塗り・上塗り' ), json_encode( $or, JSON_UNESCAPED_UNICODE ) );
t( 'off_role：施工前の点検のすすめ・直し方で当たる', 2 === count( hits( array( '施工前セクション › テキスト' => 'ヒビ割れが多いので、早めに点検しておくと安心です。そのため高圧洗浄で汚れを落とす必要がありました。' ), 'off_role' ) ) );
$long = 'フォーマット › 施工前/施工中/施工後 › 施工中セクション（3番目） › テキスト';
$ol  = hits( array( $long => '塗装の前に外壁全体を高圧洗浄し、表面の汚れを落としました。下塗りでは、つなぎの塗料を塗りました。' ), 'off_role' );
t( 'off_role：道筋のまとめの名前（施工前/施工中/施工後）には当たらない', array() === $ol, json_encode( $ol, JSON_UNESCAPED_UNICODE ) );
t( 'off_role：道筋が長くても「テキスト」のすぐ上で見分ける', 1 === count( hits( array( 'フォーマット › 施工前/施工中/施工後 › 施工後セクション（2番目） › テキスト' => '高圧洗浄のあとに3回塗りで仕上げ、外壁が明るくなりました。' ), 'off_role' ) ) );
t( 'off_role：スタッフのコメントの点検のすすめは当たらない', array() === hits( array( '担当スタッフ › コメント' => '10年ほどたったら、早めに点検してみてください。' ), 'off_role' ) );
t( 'off_role：スタッフのコメントで工程を並べ直すと当たる', 1 === count( hits( array( '担当スタッフ › コメント' => '高圧洗浄で汚れを落とし、3回塗りで仕上げました。明るい外壁になりました。' ), 'off_role' ) ) );

// ---- mismatch（0.9.27）：言葉の組み合わせのずれ ----
$mm = hits( array( '施工後セクション › テキスト' => 'くすんだグレーだった外壁は、クリーム色の落ち着いた外観に変わりました。外壁の色あせが取れ、明るくなりました。' ), 'mismatch' );
t( 'mismatch：「外壁は〜外観に変わりました」と「色あせが取れ」で当たる', 2 === count( $mm ) && str_contains( $mm[0]['message'], '主語と述語' ) && str_contains( $mm[1]['message'], '色あせ' ), json_encode( $mm, JSON_UNESCAPED_UNICODE ) );
t( 'mismatch：色・印象が外観になる形、外壁を外観にする形も当たる', 3 === count( hits( array( '概要' => '色あせた印象は、落ち着いた外観に変わりました。くすんだグレーは、クリーム色の外観になりました。' , '説明文' => 'くすんだグレーをクリーム色と黒の外観にしました。' ), 'mismatch' ) ) );
t( 'mismatch：修飾の中の「が」は主語と取らない', array() === hits( array( '概要' => '家全体は、付帯部まで色がそろった落ち着いた外観になりました。' ), 'mismatch' ) );
t( 'mismatch：主語が家・住まいなら当たらない', array() === hits( array( '概要' => 'あわせて雨樋も塗装し、コケの目立っていた住まいは、明るい外観に生まれ変わりました。家全体が明るい外観になりました。' ), 'mismatch' ) );
t( 'mismatch：汚れ・コケが落ちる、外壁が〜色になる、色あせが進んで性能が落ちるは当たらない', array() === hits( array( '施工後' => '高圧洗浄で汚れやコケが落ち、外壁はクリーム色になりました。色あせた外壁を塗り替えました。色あせが進んで防水性能が落ちていました。' ), 'mismatch' ) );

t( 'mismatch：コケ・汚れを塗り替えると当たり、落としてから塗り替えるは当たらない（0.9.28）', 1 === count( hits( array( '説明文' => '外壁全体の色あせと一部のコケを高圧洗浄後に塗り替えました。' ), 'mismatch' ) ) && array() === hits( array( '概要' => 'コケを高圧洗浄で落としてから塗り替えました。汚れを除去し、外壁を塗り直しました。' ), 'mismatch' ) );
t( 'mismatch：「剥がれ」の「が」は主語と取らない（0.9.28）', array() === hits( array( '題名' => '築30年、ヒビ割れ・剥がれを補修して雨漏りを防ぎ、エバーグリーンの外観に一新' ), 'mismatch' ) );

// ---- ほかの記事と比べる（0.9.28）：見本の写し・ほかの記事と同じ言い回し・段落の書き出し ----
$mk = static fn( array $fields ): array => array_map( static fn( $w, $t ) => array( 'where' => $w, 'text' => $t ), array_keys( $fields ), array_values( $fields ) );
// 比べる相手の記事に入れる、下書きと重ならない文（長い欄にするため）。
$e1 = '梅雨の前に工事を終えたいとのことで、日程を早めに組み、雨の日の予備日も二日ほど取っておく形で進めていきました。';
$e2 = '庭の植木には、塗料が飛ばないよう大きなシートを掛け、作業の終わりには毎日外して、日に当たるようにしておきました。';
$e3 = '駐車場の車は、工事の間だけ近くの月極めの場所に移していただき、鍵の受け渡しの時刻も前の日のうちに決めておきました。';
$ex_r  = $mk( array( '概要' => "築25年を迎え、外壁にはヒビ割れが目立っていました。\n\n" . $e1 . $e2, 'ご提案内容' => '塗り残しやムラが出ないよう細部まで確かめながら塗り重ねる施工内容をご提案しました。' . $e2 . $e3, '担当スタッフ › コメント' => '地域に密着した職人直営だからこそ、現地調査から施工まで自社で一貫して行います。' . $e3 . $e1 ) );
$oth   = array( array( 'id' => 900, 'title' => '見本の記事', 'exemplar' => true, 'reading' => $ex_r ) );
$draft = $mk( array( '概要' => "築30年を迎え、外壁の色あせが目立っていました。\n\n" . $pad3 . $pad2, 'ご提案内容' => '外壁は北面にコケが多かったため、塗り残しやムラが出ないよう細部まで確かめながら塗り重ねました。' . $pad, '担当スタッフ › コメント' => '地域に密着した職人直営だからこそ、現地調査から施工まで自社で一貫して行います。' . $pad2 ) );
$policy_txt = '- 結びの定型の文：地域に密着した職人直営だからこそ、現地調査から施工まで自社で一貫して行います。';
$cf = R::cross_findings( $draft, $oth, $policy_txt );
$ck = array_count_values( array_column( $cf, 'kind' ) );
t( 'cross：見本と同じ言い回し・同じ書き出しで当たる（数字は違ってもよい）', 1 === ( $ck['copy_exemplar'] ?? 0 ) && 1 === ( $ck['shared_opening'] ?? 0 ) && 2 === count( $cf ) && str_contains( $cf[0]['excerpt'], '確かめながら' ) && str_contains( $cf[0]['message'], 'ID 900' ), json_encode( $cf, JSON_UNESCAPED_UNICODE ) );
t( 'cross：方針に書いてある言い回し（結びの定型の文）は当たらない', array() === array_filter( $cf, static fn( $f ) => str_contains( $f['where'], 'スタッフ' ) ) );
t( 'cross：比べる記事がなければ何も返さない', array() === R::cross_findings( $draft, array(), $policy_txt ) );
$proc  = $mk( array( '施工中セクション › テキスト' => '下塗り・中塗り・上塗りの3回塗りで仕上げました。水性ケンエースとダイヤナチュラルウレタンを使いました。' . $pad ) );
$proc2 = $mk( array( '施工中セクション › テキスト' => '下塗り・中塗り・上塗りの3回塗りで仕上げました。水性ケンエースとダイヤナチュラルウレタンを使いました。' . $e1 ) );
t( 'cross：工程・材料の名前の並びと「使いました」だけの一致は当たらない', array() === R::cross_findings( $proc, array( array( 'id' => 901, 'title' => 'A', 'exemplar' => false, 'reading' => $proc2 ) ) ) );
$o1 = array( 'id' => 902, 'title' => '別の家', 'exemplar' => false, 'reading' => $mk( array( '概要' => "築20年を迎え、雨樋の傷みが目立っていました。\n\n" . $e2 . $e3 ) ) );
$o2 = array( 'id' => 903, 'title' => '別の家2', 'exemplar' => false, 'reading' => $mk( array( '概要' => "築40年を迎え、屋根の色あせが進んでいました。\n\n" . $e3 . $e1 ) ) );
$o3 = array( 'id' => 904, 'title' => '別の家3', 'exemplar' => false, 'reading' => $mk( array( '概要' => "西日の当たる面から色あせが進んでいました。\n\n" . $e1 . $e2 ) ) );
$op = static fn( array $others ): int => count( array_filter( R::cross_findings( $draft, $others ), static fn( $f ) => 'shared_opening' === $f['kind'] ) );
t( 'cross：書き出しは、見本でない記事なら2本以上と同じときだけ（比べる記事が1本なら1本）', 0 === $op( array( $o1, $o3 ) ) && 1 === $op( array( $o1, $o2, $o3 ) ) && 1 === $op( array( $o1 ) ) );
$sa = R::cross_findings( $draft, array( array( 'id' => 905, 'title' => '外壁塗装の家', 'exemplar' => false, 'reading' => $ex_r ) ), $policy_txt );
t( 'cross：見本でない記事との一致は same_as_other（工程の事実なら同じ言葉でよいと伝える）', 1 === count( array_filter( $sa, static fn( $f ) => 'same_as_other' === $f['kind'] && str_contains( $f['message'], 'ID 905' ) && str_contains( $f['message'], '同じ言葉でかまいません' ) ) ), json_encode( $sa, JSON_UNESCAPED_UNICODE ) );
t( 'cross：お客様の声・説明文は比べない', array() === R::cross_findings( $mk( array( 'お客様からの声' => '塗り残しやムラが出ないよう細部まで確かめながら塗り重ねてくれました。' . $pad, 'ディスクリプション' => '塗り残しやムラが出ないよう細部まで確かめながら塗り重ねた施工事例です。' . $pad2 ) ), $oth ) );

// ---- 書き出しは地名を伏せて比べる（0.9.29） ----
$ex_p  = array( array( 'id' => 910, 'title' => '見本の記事', 'exemplar' => true, 'reading' => $mk( array( '概要' => "若葉市にある築30年のお住まいです。外壁には色あせが目立っていました。\n\n" . $e1 . $e2 ) ) ) );
$open  = static fn( array $r, array $o, string $p = '' ): array => array_values( array_filter( R::cross_findings( $r, $o, $p ), static fn( $f ) => 'shared_opening' === $f['kind'] ) );
$dr_p  = $mk( array( '概要' => "青葉市にある築25年のお住まいです。外壁の各所にヒビ割れが出ていました。\n\n" . $pad3 . $pad2 ) );
$dr_p2 = $mk( array( '概要' => "石川県野々市市にある築25年のお住まいです。外壁の各所にヒビ割れが出ていました。\n\n" . $pad3 . $pad2 ) );
$dr_q  = $mk( array( '概要' => "青葉市で、築25年のモルタル外壁にヒビ割れが出ていました。\n\n" . $pad3 . $pad2 ) );
$op_p  = $open( $dr_p, $ex_p );
t( 'cross：地名だけが違う書き出し（青葉市にある築25年／若葉市にある築30年）は同じ書き出しとして当たる（0.9.29）', 1 === count( $op_p ) && str_contains( $op_p[0]['message'], '地名' ) && 1 === count( $open( $dr_p2, $ex_p ) ), json_encode( $op_p, JSON_UNESCAPED_UNICODE ) );
t( 'cross：地名の後が違う書き出しは当たらない（0.9.29）', array() === $open( $dr_q, $ex_p ) );
t( 'cross：方針に書いてある書き出しは、地名が違っても当たらない（0.9.29）', array() === $open( $dr_p, $ex_p, '- 概要の書き出しの例：若葉市にある築30年のお住まいです。' ) );

// ---- 全体：数・保存の返事の1行 ----
$all = R::findings( array( array( 'where' => 'A', 'text' => '外壁の塗膜の剥がれの補修から始めました。' ) ) );
t( 'counts：0 の種類も入れる', 1 === R::counts( $all )['no_chain'] && 0 === R::counts( $all )['same_content'] && count( R::KINDS ) === count( R::counts( $all ) ) );
t( '返事の形（where・kind・message・excerpt だけ）', array() === array_diff( array_keys( $all[0] ), array( 'where', 'kind', 'message', 'excerpt' ) ) && 4 === count( $all[0] ) );
t( 'same_content の中の印は返事に出さない', array() === array_filter( R::findings( array( array( 'where' => '概要', 'text' => $a ), array( 'where' => '施工後', 'text' => $b ) ) ), static fn( $f ) => count( $f ) !== 4 ) );
t( '保存の返事の1行', '文の確かめ：気になる所が 3 件あります。review-draft で記事を頭から読み、欄ごとに直してください。' === R::save_warning( 3 ) );
t( 'きれいな文は何も当たらない', array() === R::findings( R::reading( array( '概要' => '日当たりの強い面から色あせが進んでいたため、下地を整えてから3回塗りで仕上げました。' ), '見本町の外壁塗装' ) ) );

// ---- checklist：制作方針の節 ----
$policy = "# 守る決まり\n- 決まり A\n# 保存の前の確かめ\n- 項目 1\n## 細かい確かめ\n- 項目 2\n# このサイトの設定\n- 会社名";
t( 'checklist：「役割」の節も（0.9.26）', "# 欄の役割
- 施工後は見た目" === Policies::sections( "# 書き方
- 目安
# 欄の役割
- 施工後は見た目
# 写真
- 写真", Policies::REVIEW_HEADINGS ) );
t( 'checklist：見出しの節を、下の見出しごと取り出す', "# 保存の前の確かめ\n- 項目 1\n## 細かい確かめ\n- 項目 2" === Policies::sections( $policy, Policies::REVIEW_HEADINGS ), json_encode( Policies::sections( $policy, Policies::REVIEW_HEADINGS ), JSON_UNESCAPED_UNICODE ) );
t( 'checklist：「通読」の節も・2つあれば両方', "## 通読\n- 声に出して読む\n\n# 保存の前の確かめ\n- 項目" === Policies::sections( "# 書き方\n- 目安\n## 通読\n- 声に出して読む\n## 写真\n- 写真\n# 保存の前の確かめ\n- 項目", Policies::REVIEW_HEADINGS ) );
t( 'checklist：なければ空', '' === Policies::sections( "# 守る決まり\n- 決まり", Policies::REVIEW_HEADINGS ) && '' === Policies::sections( '', Policies::REVIEW_HEADINGS ) );
$GLOBALS['policy_option'] = array( 'revision' => 3, 'site' => array( 'text' => "# 書いた後に\n## 通読\n- サイト共通の通読" ), 'types' => array( 'works' => array( 'text' => "# 保存の前の確かめ\n- 施工事例の確かめ" ), 'blog' => array( 'text' => "# 書き方\n- 目安" ) ) );
t( 'checklist：投稿タイプの方針が先、なければサイト共通', "# 保存の前の確かめ\n- 施工事例の確かめ" === Policies::review_checklist( 'works' ) && "## 通読\n- サイト共通の通読" === Policies::review_checklist( 'blog' ) && "## 通読\n- サイト共通の通読" === Policies::review_checklist( 'faq' ) );

// ---- 0.9.37：サイト共通の「事実の書き方」「日本語」・気をつける言葉・大げさな言葉・青空の設定 ----
$GLOBALS['policy_option'] = array( 'revision' => 4, 'site' => array( 'text' => "# 事実の書き方\n- 資料にない工程は足さない\n# 日本語\n- 1文に1つの話\n# 写真\n- 写真の決まり\n# このサイトの設定\n- 気をつける言葉（使うときは、何をしたかと一緒に）：整える、心がけました\n- 青空への置き換え・電線消し：しない（気になる写真は報告で知らせる）" ), 'types' => array( 'works' => array( 'text' => "# 保存の前の確かめ\n- 施工事例の確かめ" ) ) );
t( 'checklist：投稿タイプの節の後に、サイト共通の「事実の書き方」「日本語」（0.9.37）', "# 保存の前の確かめ\n- 施工事例の確かめ\n\n# 事実の書き方\n- 資料にない工程は足さない\n\n# 日本語\n- 1文に1つの話" === Policies::review_checklist( 'works' ), json_encode( Policies::review_checklist( 'works' ), JSON_UNESCAPED_UNICODE ) );
t( '気をつける言葉：サイト共通の行から読む', array( '整える', '心がけました' ) === Policies::caution_words( 'works' ), json_encode( Policies::caution_words( 'works' ), JSON_UNESCAPED_UNICODE ) );
t( '青空：「しない」なら false', false === Policies::sky_enabled() && str_starts_with( Policies::site_setting( '青空への置き換え' ), 'しない' ) );
$GLOBALS['policy_option']['site']['text'] = "# このサイトの設定\n- 青空への置き換え・電線消し：する（完成後の写真だけ）";
t( '青空：「する」なら true', true === Policies::sky_enabled() );
$GLOBALS['policy_option']['site']['text'] = "# このサイトの設定\n- 青空への置き換え・電線消し：【する・しない】";
t( '青空：ひな形のまま（【】）・行がなければ false', false === Policies::sky_enabled() && '' === Policies::site_setting( '会社名' ) );
$rd = array(
	array( 'where' => '施工後 › テキスト', 'text' => "外壁を塗り替え、新築のような外観によみがえりました。\n表面を整えてから塗りました。ひび割れを整えました。" ),
	array( 'where' => 'お客様からの声', 'text' => '新築みたいに生まれ変わって、整えてもらえてよかったです。完璧です。' ),
);
$ex = array_values( array_filter( R::findings( $rd ), static fn( $f ) => 'exaggeration' === $f['kind'] ) );
t( '大げさな言葉：文ごとに1件・お客様の声は見ない（0.9.37）', 1 === count( $ex ) && '施工後 › テキスト' === $ex[0]['where'] && str_contains( $ex[0]['message'], '新築のよう' ), json_encode( $ex, JSON_UNESCAPED_UNICODE ) );
$cw = R::caution_findings( $rd, array( '整える', '心がけました' ) );
t( '気をつける言葉：「整える」は「整えて」「整えました」にも当たる・お客様の声は見ない', 2 === count( $cw ) && str_contains( $cw[0]['message'], '「整える」' ) && array() === array_filter( $cw, static fn( $f ) => 'caution_word' !== $f['kind'] || 'お客様からの声' === $f['where'] ), json_encode( $cw, JSON_UNESCAPED_UNICODE ) );
$many = array( array( 'where' => '施工中 › テキスト', 'text' => str_repeat( '壁を整えました。', 8 ) ) );
t( '気をつける言葉：1つの言葉は ' . R::CAUTION_PER_WORD . ' 件まで', R::CAUTION_PER_WORD === count( R::caution_findings( $many, array( '整える' ) ) ) );
t( '種類の一覧に exaggeration・caution_word', in_array( 'exaggeration', R::KINDS, true ) && in_array( 'caution_word', R::KINDS, true ) && 0 === R::counts( array() )['caution_word'] );

// ---- 0.9.39：写真の並べ方・見本にあって空の欄（架空の view） ----
$unit = static fn( int $n, string $layout = 'ラージ/PC2カラム（type-b）' ) => array( 'ブロック' => '中のユニット（Unit）', 'レイアウト' => $layout, 'ユニット' => array_map( static fn( $i ) => array( '画像' => '#' . ( 900 + $i ) . '（横800×縦600）', '説明' => '写真' . $i ), range( 1, $n ) ) );
$head = static fn( string $s ) => array( 'ブロック' => '中の見出し（Sub）', '表示形式' => 'サブタイトル（02）', 'サブタイトル' => $s );
$txt  = static fn( string $s ) => array( 'ブロック' => '中の見出し（Sub）', '表示形式' => 'テキスト（03）', 'テキスト' => $s );
$lv   = static fn( array $mae, array $chu, array $go ) => array( 'フォーマット' => array( array( 'ブロック' => '前中後（Detail）', '前中後' => array( '前セクション' => $mae, '中セクション' => $chu, '後セクション' => $go ) ) ) );
$kinds = static fn( array $f ) => array_map( static fn( $x ) => $x['kind'], $f );
$many  = array();
foreach ( array( '洗浄', '下塗り', '中塗り', '上塗り', '軒天' ) as $w ) { $many[] = $head( $w ); $many[] = $unit( 1 ); $many[] = $txt( $w . 'をしました。' ); }
$f = R::layout_findings( $lv( array( $unit( 3 ) ), $many, array( $unit( 2 ) ) ) );
t( '並べ方：写真1枚のまとまりが5つ → many_single_photo', array( 'many_single_photo' ) === $kinds( $f ) && str_contains( $f[0]['where'], '中セクション' ), json_encode( $f, JSON_UNESCAPED_UNICODE ) );
$fine = array( $head( '洗浄' ), $unit( 2 ), $head( '補修' ), $unit( 1 ), $head( '外壁塗装' ), $unit( 3 ), $head( '屋根' ), $unit( 1 ), $head( '付帯部' ), $unit( 2 ) );
t( '並べ方：見本のように1枚が5つのうち2つなら出ない', array() === R::layout_findings( $lv( array( $unit( 3 ) ), $fine, array( $unit( 1, 'フル/PC1カラム（type-a）' ) ) ) ) );
$f = R::layout_findings( $lv( array( $unit( 2, 'ミドル/PC3カラム（type-c）' ) ), array( $head( 'a' ), $unit( 3, 'ミドル/PC3カラム（type-c）' ) ), array( $unit( 1 ) ) ) );
t( '並べ方：3カラムに写真2枚 → columns_over_photos（3枚なら出ない）', array( 'columns_over_photos' ) === $kinds( $f ) && str_contains( $f[0]['where'], '前セクション' ) && str_contains( $f[0]['message'], '2 枚' ), json_encode( $f, JSON_UNESCAPED_UNICODE ) );
t( '並べ方：2カラムに写真1枚は出ない', array() === R::layout_findings( $lv( array( $unit( 1 ) ), array( $unit( 1 ) ), array( $unit( 1 ) ) ) ) );
$f = R::layout_findings( $lv( array( $unit( 2 ) ), array( $head( '撤去' ), $txt( '壁を撤去しました。' ) ), array( $unit( 2 ) ) ) );
t( '並べ方：写真のない中セクションに文 → section_no_photo', array( 'section_no_photo' ) === $kinds( $f ) && str_ends_with( $f[0]['where'], '中セクション' ), json_encode( $f, JSON_UNESCAPED_UNICODE ) );
t( '並べ方：写真のある並びが1つだけなら出ない（概要の表など）', array() === R::layout_findings( array( '概要' => array( array( 'ブロック' => '地域（Area）', '地域' => '見本町' ) ), 'フォーマット' => array( array( 'ブロック' => 'x', 'u' => array( $unit( 2 ) ) ) ) ) ) );
$f = R::empty_field_findings( array( 'コンセプト' => 30 ), array( 'コンセプト' => 30, 'ご提案内容' => 60, 'お客様からのご要望' => 60, 'お客様からの声' => 80, 'ディスクリプション' => 90, '短い欄' => 5 ) );
t( '空の欄：見本にあって空 → empty_field（声・説明文・短い欄・ご要望は見ない。0.9.40）', array( 'empty_field' ) === $kinds( $f ) && 'ご提案内容' === $f[0]['where'] && str_contains( $f[0]['message'], '60 字' ), json_encode( $f, JSON_UNESCAPED_UNICODE ) );
t( '種類の一覧に 0.9.39 の4つ', array() === array_diff( array( 'many_single_photo', 'columns_over_photos', 'section_no_photo', 'empty_field' ), R::KINDS ) );

// ---- 0.9.40：元の記事の理由・工程の役割・工事の目的の抜け（架空の元の記事） ----
$src = "施工事例\n\n## 【見本町】雨漏りを防ぐ塗装工事｜見本の家\n\n### 劣化した外壁を補修し、防水性・耐久性を回復\n\n## 工事の概要\n\n工期 ｜ 約1週間\n\n## 施工前の様子\n\n[写真 1] 【塗膜の剥がれ】剥がれ部分から雨水が直接侵入し、内部腐食の原因となるリスクがあります。\n\n【塗膜の剥がれ】剥がれ部分から雨水が直接侵入し、内部腐食の原因となるリスクがあります。\n\n## 施工中の様子\n\n[写真 2] 【外壁下塗り】\n\n【外壁下塗り】\n\n下地と塗料の密着を高める接着面となります。\n\n未施工の場合、塗膜が剥がれやすくなります。\n\n【外壁中塗り】\n\n塗料に厚みを出すことで、防水性能と耐久性を向上させます。\n\n## 施工後の様子\n\n外壁のヒビ割れが解消され、防水性が向上しました。\n";
$u = R::source_reason_units( $src );
t( '元の記事の理由：見出しの目的・施工前のリスク・施工中の役割を取り出す（施工後・概要・写真の行は読まない）', 2 === count( array_filter( $u, static fn( $x ) => 'heading' === $x['section'] ) ) && 1 === count( array_filter( $u, static fn( $x ) => 'before' === $x['section'] ) ) && 3 === count( array_filter( $u, static fn( $x ) => 'during' === $x['section'] ) ) && '外壁下塗り' === $u[3]['label'], json_encode( $u, JSON_UNESCAPED_UNICODE ) );
$thin = array( array( 'where' => '施工中 › テキスト', 'text' => '下塗り・中塗り・上塗りの順に塗り重ねました。' ) );
$f = R::source_reason_findings( $thin, $src );
t( '元の記事の理由：落ちていれば source_reason（目的・施工前・施工中の3件）', array( 'source_reason', 'source_reason', 'source_reason' ) === $kinds( $f ) && str_contains( $f[2]['message'], '【外壁下塗り】' ) && str_contains( $f[2]['message'], '（2 文）' ), json_encode( $f, JSON_UNESCAPED_UNICODE ) );
$full = array(
	array( 'where' => 'コンセプト説明文', 'text' => 'ヒビ割れを補修し、防水性と耐久性を回復させ、雨漏りを防ぐ工事です。' ),
	array( 'where' => '施工前 › テキスト', 'text' => '塗膜の剥がれた所から雨水が浸入し、内部の腐食の原因になるおそれがありました。' ),
	array( 'where' => '施工中 › テキスト', 'text' => "下塗りは、下地と塗料の密着を高める接着の役割です。下塗りをしないと塗膜が剥がれやすくなります。\n中塗りで塗料に厚みを出し、防水性と耐久性を高めました。" ),
);
t( '元の記事の理由：言い方が違っても入っていれば出ない（侵入・浸入をそろえる）', array() === R::source_reason_findings( $full, $src ), json_encode( R::source_reason_findings( $full, $src ), JSON_UNESCAPED_UNICODE ) );
t( '元の記事の理由：元の記事の文がなければ出ない', array() === R::source_reason_findings( $thin, null ) && array() === R::source_reason_findings( $thin, "メモだけ\n外壁を塗りました。" ) && in_array( 'source_reason', R::KINDS, true ) );

// ---- 0.9.41：ご要望のきっかけ・ご提案の判断の筋・見出しと写真の並び（架空の元の記事） ----
$src2 = "## 【見本町】外壁塗装・板金工事｜見本の家\n\n### 見本の家の外壁を改修\n\n見本町のお客様から、外壁の色あせによる不安からご相談をいただきました。\n\n外壁の状態を考慮し、北面には塗装、南面には板金を採用しました。\n\n## 工事の概要\n\n施工箇所 ｜ 外壁\n\n## 施工前の様子\n\n【剥がれ】すべてを塗装で対応するのではなく、面ごとに工法を選ぶことが必要でした。\n\n下地の状態を確かめることが重要です。\n\n## 施工後の様子\n\n既存の外壁を活かし、全面板金にせず改修できました。\n\n## お客様の声\n\n板金を選んで正解でした。\n\n## 担当したスタッフより\n\nお気軽にご相談ください。\n";
$rd = array(
	array( 'where' => 'コンセプト説明文', 'text' => '外壁を改修しました。' ),
	array( 'where' => 'ご提案内容', 'text' => '北面は塗装、南面は板金で改修します。' ),
);
$f = R::source_request_findings( $rd, $src2 );
t( 'ご要望：空で、元の記事に相談のきっかけ → source_request（呼びかけの「ご相談ください」は拾わない）', array( 'source_request' ) === $kinds( $f ) && str_contains( $f[0]['message'], '不安からご相談' ) && ! str_contains( $f[0]['message'], 'お気軽' ), json_encode( $f, JSON_UNESCAPED_UNICODE ) );
t( 'ご要望：欄に文があれば出ない', array() === R::source_request_findings( array_merge( $rd, array( array( 'where' => 'お客様からのご要望', 'text' => '色あせが気になっていました。' ) ) ), $src2 ) );
$f = R::source_judgment_findings( $rd, $src2 );
t( 'ご提案：工事の一覧だけなら、元の記事の判断の文が source_judgment（工事の言葉が重なる文は入っているとみる）', array( 'source_judgment' ) === $kinds( $f ) && 'ご提案内容' === $f[0]['where'] && str_contains( $f[0]['message'], '（1 文）' ) && str_contains( $f[0]['message'], 'ではなく' ), json_encode( $f, JSON_UNESCAPED_UNICODE ) );
$f = R::source_judgment_findings( array( array( 'where' => 'ご提案内容', 'text' => '外壁を直しました。' ) ), $src2 );
t( 'ご提案：一般の助言・お客様の声・相談の文は数えない', array( 'source_judgment' ) === $kinds( $f ) && str_contains( $f[0]['message'], '（3 文）' ) && str_contains( $f[0]['message'], '全面板金にせず' ) && ! str_contains( $f[0]['message'], '重要です' ) && ! str_contains( $f[0]['message'], '正解' ) && ! str_contains( $f[0]['message'], 'ご相談' ), json_encode( $f, JSON_UNESCAPED_UNICODE ) );
$rd2 = array( array( 'where' => 'ご提案内容', 'text' => '外壁の状態を見て、すべてを塗装にするのではなく面ごとに工法を選ぶことにし、北面は塗装、南面は板金を採用しました。既存の外壁を活かし、全面板金にせずに改修する考え方です。' ) );
t( 'ご提案：判断の筋が書けていれば出ない', array() === R::source_judgment_findings( $rd2, $src2 ), json_encode( R::source_judgment_findings( $rd2, $src2 ), JSON_UNESCAPED_UNICODE ) );
$hd = static fn( $s ) => array( 'ブロック' => '施工中サブタイトル/テキスト（x）', '表示形式' => 'サブタイトル（02）', 'サブタイトル' => $s );
$ht = static fn( $s ) => array( 'ブロック' => '施工中サブタイトル/テキスト（x）', '表示形式' => 'サブタイトル+テキスト（01）', 'サブタイトル' => $s, 'テキスト' => '文。' );
$tx = static fn() => array( 'ブロック' => '施工中サブタイトル/テキスト（x）', '表示形式' => 'テキスト（03）', 'テキスト' => '文。' );
$un = static fn() => array( 'ブロック' => '施工中メインユニット（x）', 'ユニット' => array( array( '画像' => '#1（横800×縦600）' ) ) );
$bv = static fn( $list ) => array( 'フォーマット' => array( array( 'ブロック' => 'f', '施工前/施工中/施工後' => array( '施工中セクション' => $list ) ) ) );
$base = $bv( array( $hd( '洗浄' ), $un(), $tx(), $hd( '塗装' ), $un(), $tx() ) );
$f = R::block_order_findings( $bv( array( $un(), $ht( '洗浄' ), $un(), $ht( '塗装' ) ) ), $base );
t( '並び：見本は見出し→写真なのに、写真が先 → block_order', array( 'block_order' ) === $kinds( $f ) && str_ends_with( $f[0]['where'], '施工中セクション' ) && str_contains( $f[0]['message'], 'サブタイトル（02）' ), json_encode( $f, JSON_UNESCAPED_UNICODE ) );
t( '並び：見本と同じなら出ない', array() === R::block_order_findings( $bv( array( $hd( '洗浄' ), $un(), $tx() ) ), $base ) );
t( '種類の一覧に 0.9.41 の3つ', array() === array_diff( array( 'source_judgment', 'source_request', 'block_order' ), R::KINDS ) );

// ---- ヒアリング（0.9.62）----
$h = R::hearing( array( 'ご提案' => 300, '施工後の文' => 60 ), array( 'ご提案', '施工後の文', 'お客様の声', 'ディスクリプション', 'ご提案' ), 500 );
t( 'ヒアリング：空の欄（お客様の声も）', array( 'お客様の声' ) === $h['empty_fields'], json_encode( $h['empty_fields'], JSON_UNESCAPED_UNICODE ) );
t( 'ヒアリング：短い欄と字数', array( array( 'field' => '施工後の文', 'chars' => 60 ) ) === $h['short_fields'] );
t( 'ヒアリング：検索結果の説明文の欄は見ない', ! in_array( 'ディスクリプション', $h['empty_fields'], true ) );
t( 'ヒアリング：元の記事が少ないと thin_source', true === $h['thin_source'] && 500 === $h['source_chars'] );
$h2 = R::hearing( array( 'ご提案' => 300 ), array( 'ご提案' ), null );
t( 'ヒアリング：元の記事が分からないときは thin_source にしない', false === $h2['thin_source'] && null === $h2['source_chars'] && array() === $h2['empty_fields'] && array() === $h2['short_fields'] );
t( 'ヒアリング：決まりの文に数の上限と「保存を待たない」', false !== mb_strpos( $h['how'], (string) R::HEARING_MAX ) && false !== mb_strpos( $h['how'], '待たない' ) && R::HEARING_MAX === $h['max'] );

echo $ng ? "NG {$ng} 件（OK {$ok} 件）\n" : "OK {$ok} 件\n";
exit( $ng ? 1 : 0 );
