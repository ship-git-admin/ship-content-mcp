<?php
/**
 * 下書きを頭から通して読み、日本語の気になる所を返す（review-draft。0.9.25）。WordPress を使わない（手元の試験からも呼ぶ）。
 *
 * AI に記事を書かせると、1文ごとの誤りより、欄をまたいだ同じ話の繰り返し・1文ずつの改行・ぼかし（〜可能性があります）の多用・
 * 決まり文句（重要です・大切です）・1文に同じ言葉が何度も出る・長すぎる文で、日本語が不自然になる。AI は保存の後の見直しを
 * 飛ばしがちなので、機械で見つけられるものはここで見つけて返し、どの AI でも同じように直せるようにする。
 *
 * - どれも止めずに知らせるだけ。誤検知を減らすため、しきい値は控えめにしている（当たらないものは AI が理由を添えて残してよい）。
 * - 読むのは get-post の view（画面に出る値だけ）。画像の参照・選択肢の値（レイアウト・表示形式）・「はい」・「ブロック」は入れない。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Content;

defined( 'ABSPATH' ) || exit;

final class DraftReview {

	/** 長い欄（全体の字数）。同じ内容・言い直しは、これ以上の欄どうしだけで比べる（タイトル・説明文・キャッチなどの短い欄は比べない）。 */
	public const LONG_FIELD = 100;
	/** 同じ内容：比べる文の最小の字数と、文字2-gram の Jaccard のしきい値。 */
	public const SAME_MIN     = 20;
	public const SAME_JACCARD = 0.55;
	/** 言い直し：別の長い欄に出る、同じ文字列の最小の字数（句読点を除く）。 */
	public const RESTATE_MIN = 14;
	/** 言い直し：一致にひらがながこの字数以上あるときだけ（商品名・作業名に助詞が付いただけの一致は数えない）。 */
	public const RESTATE_KANA = 3;
	/** ぼかし・決まり文句：記事全体でこの回数以上なら知らせる。 */
	public const HEDGE_MANY = 4;
	public const STOCK_MANY = 3;
	/** 1文だけの行が、空行をはさまずにこの行数以上続く。 */
	public const LINES_RUN = 3;
	/** 1つの文に同じ語（漢字・カタカナ 2字以上）がこの回数以上。 */
	public const WORD_TIMES = 3;
	/** この字数を超える文。 */
	public const LONG_SENTENCE = 100;
	/** 「の」の連続：間の字数の上限と回数。 */
	public const NO_GAP   = 6;
	public const NO_TIMES = 3;
	/** 同じ言い回しが散らばる（0.9.26）：6字以上の言い回しが4つ以上の長い欄に、または8字以上の言い回しが3つの長い欄に出る。 */
	public const SPREAD_MIN    = 6;
	public const SPREAD_FIELDS = 4;
	public const SPREAD_MIN3   = 8;
	/** 使いすぎの言葉：記事全体でこの回数以上（0.9.26）。 */
	public const OVERUSE_MANY = 4;
	/** 返す指摘の上限（多すぎると AI が読み切れない。数は counts で全部返す）。 */
	public const MAX_FINDINGS = 100;
	/**
	 * ほかの記事と比べる（0.9.28）。見本の記事・ほかの記事と同じ言い回しの最小の字数（句読点を除き、数字は1字に数える）と、
	 * その中のひらがなの最小の字数（商品名・工程名だけの一致は数えない）。
	 */
	public const COPY_MIN  = 12;
	public const COPY_KANA = 3;
	/** 段落の書き出しを比べる字数（句読点を除き、数字は1字に数える）。 */
	public const OPEN_LEN = 6;
	/** 段落の書き出しが、見本の記事でない記事のこの本数以上と同じなら知らせる（比べる記事がそれより少なければ1本）。見本の記事と同じなら1本で知らせる。 */
	public const OPEN_POSTS = 2;
	/** 比べるほかの記事の本数（更新の新しい順。見本の記事は別に足す）と、返す指摘の上限。 */
	public const CROSS_POSTS    = 10;
	public const CROSS_KIND_MAX = 5;

	/** 指摘の種類（この順で返す。記事全体の話が先、欄ごとの話は記事の順）。 */
	public const KINDS = array( 'same_content', 'restate', 'phrase_spread', 'word_overuse', 'hedge_many', 'stock_phrase', 'copy_exemplar', 'same_as_other', 'shared_opening', 'copy_reference', 'reference_fact', 'source_reason', 'source_judgment', 'source_request', 'block_order', 'off_role', 'mismatch', 'hedge_double', 'line_per_sentence', 'word_repeat', 'long_sentence', 'no_chain', 'no_photo', 'photo_unchecked', 'source_photo_unused', 'thin_text', 'many_single_photo', 'columns_over_photos', 'section_no_photo', 'empty_field', 'exaggeration', 'caution_word' );

	/**
	 * 使いすぎの言葉（0.9.26）。AI が欄ごとに同じ評価・同じ動詞をくり返し、通して読むとくどくなるもの。[ 見出し, 正規表現, 回数 ]。
	 * 意味の近い言葉はまとめて数える。
	 */
	private const OVERUSE = array(
		array( 'まとまり（統一感・一体感・まとまり）', '/統一感|一体感|まとまり/u', 4 ),
		array( 'そろえる', '/そろえ|揃え|そろっ|揃っ|そろう|揃う|そろい|揃い/u', 5 ),
		array( '守る', '/守[らりるれろっ]/u', 5 ),
		array( '確かめる・確認', '/確かめ|確認/u', 5 ),
		array( '把握', '/把握/u', 3 ),
		array( '安心', '/安心/u', 4 ),
		array( '長持ち・長く', '/長持ち|長く/u', 4 ),
		array( '美観・きれい', '/美観|きれい|綺麗/u', 5 ),
		array( '生まれ変わる・一新・見違える', '/生まれ変わ|一新|見違え/u', 3 ),
		array( '整える', '/整え|整っ|整い/u', 3 ),
		array( 'しっかり・丁寧', '/しっかり|丁寧/u', 3 ),
		array( '〜やすい・〜にくい', '/(?<=[\p{Han}\p{Hiragana}])(?:やす[いくかけ]|にく[いくかけ])/u', 6 ),
		array( '大きな（大きな不具合・大きな劣化 など）', '/大きな/u', 4 ),
	);

	/**
	 * 欄の役割からはみ出しやすい言葉（0.9.26）。施工事例の会社標準の入力欄の名前（施工前・施工中・施工後のテキスト、コンセプト説明文）で見分ける。
	 * 欄の道筋には「施工前/施工中/施工後」というまとめの名前も入るので、「テキスト」のすぐ上の名前だけを見る。
	 * スタッフのコメントに工程を並べ直すのも、見本の記事を含めて読み手が言い直しと読んだので知らせる。
	 * [ 欄の名前の正規表現, 言葉の正規表現, 知らせる文 ]。
	 */
	private const ROLE = array(
		array( '/施工後[^›\/]*› テキスト(?:（\d+番目）)?$/u', '/下塗り|中塗り|上塗り|高圧洗浄|養生|ケレン|打ち替え|打ち増し|シーラー|フィラー|プライマー|回塗り|塗り重ね/u', '施工後の欄に工程の話（%s）があります。施工後は、見た目がどう変わったかと工事で良くなったことだけにし、工程は施工中の欄に1回書いてください。' ),
		array( '/施工前[^›\/]*› テキスト(?:（\d+番目）)?$/u', '/高圧洗浄|下塗り|中塗り|上塗り|塗り替える必要|塗り替えが必要|塗り替えま|塗り直|補修し|補修を|打ち替え|ご提案|必要があり/u', '施工前の欄に直し方の話（%s）があります。施工前は、症状ごとに何が起きていて建物にどう響くかだけにし、直し方はご提案・施工中の欄に書いてください。' ),
		array( '/施工中[^›\/]*› テキスト(?:（\d+番目）)?$/u', '/仕上がりました|生まれ変わ|一新|見違え|統一感|一体感|まとまりのある/u', '施工中の欄に仕上がりの話（%s）があります。施工中は工程ごとの作業と目的にし、仕上がりは施工後の欄に書いてください。' ),
		array( '/スタッフ[^›\/]*› コメント(?:（\d+番目）)?$|担当スタッフ(?:（\d+番目）)?$/u', '/高圧洗浄|下塗り|中塗り|上塗り|回塗り|養生|ケレン|打ち替え/u', 'スタッフのコメントに工程の話（%s）があります。工程は施工中の欄に書いてあるので、スタッフのコメントでは並べ直さず、お施主様が気にされていた所がどうなったかをひと言で書いてください。' ),
		array( '/施工[前中後][^›\/]*› テキスト(?:（\d+番目）)?$|コンセプト説明/u', '/点検|後回し|ご相談|お気軽|早めの|早めに|早い段階/u', 'この欄に点検・相談のすすめ（%s）があります。点検や早めの手入れのすすめ・一般論は、担当スタッフのコメントに1回だけ書いてください。' ),
	);

	/**
	 * 言葉の組み合わせのずれ（0.9.27）。どの AI の下書きにも、読み手が「はっきりおかしい」と読んだ形。[ 正規表現, 知らせる文 ]。文ごと。
	 */
	private const MISMATCH = array(
		array( 'subject', '主語と述語がずれています（%s：外観になるのは家・住まいで、外壁・色・印象は外観になりません）。部位や色を主語にするなら「〜色になりました」「〜に塗り替わりました」、外観を言うなら主語を家・住まいにしてください。' ),
		array( '/(?:グレー|色|色あせ|印象|外壁|壁)を[^。、]{0,30}外観に(?:し|仕上げ|変え)/u', '言葉の組み合わせがずれています（%s：外壁・色を外観にする形）。「外壁を〜色に塗り替えました」か「〜の外観に仕上げました」の主語・目的語を家・住まいにしてください。' ),
		array( '/色あせ(?:[やと][^。、がをもで]{1,4})?(?:が|を|も)(?:取れ|落ち|落と|洗い|消え)/u', '症状と直し方が合っていません（%s）。色あせは洗っても取れず、塗り替えで直ります。洗って落ちるのは汚れ・コケ・カビです。' ),
		// 0.9.28：「色あせと一部のコケを高圧洗浄後に塗り替え」（Codex の下書き）。間に「落とし」「除去」などがあれば、洗ってから塗った話なので当てない。
		array( '/(?:コケ|苔|カビ|藻|汚れ|黒ずみ)を(?:(?!落と|除去|取り除|洗い流|取っ|取れ)[^。、])*?塗り(?:替え|直)/u', '症状と直し方が合っていません（%s）。コケ・カビ・汚れは洗って落とすもので、塗り替えるのは色あせた外壁（塗膜）です。「コケを落とし、色あせた外壁を塗り替え」のように分けてください。' ),
	);
	/** 「〜は（が）…外観に変わりました」の述語。 */
	private const APPEAR_RE = '/外観(?:に|へ)(?:と)?(?:変わ|な[りっ]|生まれ変わ|仕上が|一新)/u';
	/** 外観になってよい主語（語の終わり）。 */
	private const APPEAR_OK = '/(?:家|宅|建物|住宅|全体|外観|見た目|姿)$/u';

	/**
	 * 大げさに読める言葉（0.9.37）。確認役が「元の記事にあっても誇張」と直した形。お客様の声（お客様の言葉）は見ない。
	 * 0.9.36 までは制作方針に例を並べていた（例を書くと AI がなぞるので、方針からはずしてここで知らせる）。
	 */
	private const EXAGGERATION_RE = '/新築(?:時)?の(?:よう|ような|ように)|新築同様|新品同様|よみがえ|蘇|甦|徹底|最大限|飛躍的|劇的|完璧|万全|完全に|半永久|永久|一生/u';

	/** 1つの言葉について返す、気をつける言葉の指摘の上限（同じ言葉が多いときの返事の長さを抑える）。 */
	public const CAUTION_PER_WORD = 5;

	private const HEDGE_RE        = '/(?:可能性|場合|おそれ|恐れ|こと)(?:が|も)あります|かもしれません/u';
	private const HEDGE_DOUBLE_RE = '/(?:やすく|にくく)(?:なる|なって(?:しまう|いく))(?:可能性|おそれ|恐れ|場合|こと(?:が|も)あ)|かねない(?:可能性|おそれ|恐れ)|可能性が(?:ある|高い)(?:おそれ|恐れ|場合)|(?:おそれ|恐れ)がある(?:場合|可能性)/u';
	private const STOCK_RE        = '/ことが(?:重要|大切)(?:です)?|(?:重要|大切)(?:です|な工程)|欠かせません/u';
	/** 比べる前に外す記号（句読点・かっこ・空白）。長音の「ー」は語の一部なので外さない。 */
	private const PUNCT_RE = '/[\s　、。，．,.！？!?「」『』（）()【】〔〕［］\[\]・…‥：:；;"“”\'’]+/u';

	/**
	 * 記事を画面の順に並べた文の一覧。題名・本文（あれば）の後に、view を入れ子のまま順にたどる。
	 *
	 * @param array<string,mixed> $view get-post の data.view
	 * @return list<array{where:string,text:string}>
	 */
	public static function reading( array $view, string $title = '', string $content = '' ): array {
		$out = array();
		self::add_text( $out, '題名', $title );
		self::add_text( $out, '本文', $content );
		self::walk( $view, array(), $out );
		return $out;
	}

	/**
	 * 画面に出る順の全文（0.9.63）。reading を1つの文章にし、見出し（セクションの名前）を変わり目にだけ入れる。
	 * 短い値（表の行など）は「名前：値」、写真の説明は「（写真）」を付ける。AI が欄ごとの断片ではなく、ページとして通して読むため。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 */
	public static function page_text( array $reading ): string {
		$lines = array();
		$prev  = null;
		foreach ( $reading as $r ) {
			$parts = explode( ' › ', (string) $r['where'] );
			$last  = (string) preg_replace( '/（\d+番目）$/u', '', (string) array_pop( $parts ) );
			$sec   = array();
			$photo = false;
			foreach ( $parts as $p ) {
				$p = (string) preg_replace( '/（\d+番目）$/u', '', $p );
				if ( preg_match( '/(?:ユニット|写真|画像|ギャラリー)/u', $p ) ) {
					$photo = true;
					continue;
				}
				$sec[] = $p;
			}
			$head = array() === $sec ? $last : end( $sec );
			if ( $head !== $prev ) {
				$lines[] = ( array() === $lines ? '' : "\n" ) . '【' . $head . '】';
				$prev    = $head;
			}
			$t = (string) $r['text'];
			if ( $photo ) {
				$lines[] = '（写真）' . $t;
			} elseif ( array() !== $sec && mb_strlen( $t ) <= 40 && false === mb_strpos( $t, '。' ) && false === mb_strpos( $t, "\n" ) ) {
				$lines[] = $last . '：' . $t;
			} else {
				$lines[] = $t;
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * @param mixed                                   $v
	 * @param list<string>                            $path
	 * @param list<array{where:string,text:string}> $out
	 */
	private static function walk( $v, array $path, array &$out ): void {
		if ( is_array( $v ) ) {
			if ( array_is_list( $v ) ) {
				$n = count( $v );
				foreach ( $v as $i => $item ) {
					$p = $path;
					// 行が2つ以上あるときだけ「（3番目）」を付ける（同じラベルの欄を見分けるため）。
					if ( $n > 1 && array() !== $p ) {
						$p[ count( $p ) - 1 ] .= '（' . ( $i + 1 ) . '番目）';
					}
					self::walk( $item, $p, $out );
				}
				return;
			}
			foreach ( $v as $k => $item ) {
				if ( 'ブロック' === (string) $k ) {
					continue;
				}
				$p   = $path;
				$p[] = (string) $k;
				self::walk( $item, $p, $out );
			}
			return;
		}
		if ( is_string( $v ) && ! self::is_setting_value( $v ) ) {
			self::add_text( $out, implode( ' › ', $path ), $v );
		}
	}

	/**
	 * 人が読む文ではない値か（view の画像の参照「#123（横…×縦…）」・選択肢の「ラベル（値）」・true_false の「はい」）。
	 */
	public static function is_setting_value( string $s ): bool {
		$s = trim( $s );
		if ( '' === $s || 'はい' === $s ) {
			return true;
		}
		if ( preg_match( '/^#\d+(?:（横\d+×縦\d+）)?(?:\s+#\d+(?:（横\d+×縦\d+）)?)*$/u', $s ) ) {
			return true;
		}
		// 選択肢は、ラベルと値が違うとき「ラベル（値）」で出る（値は英数字と記号。例：ラージ/PC2カラム（type-b））。
		return 1 === preg_match( '/^[^\n。！？]{1,80}（[\x21-\x7E]+(?:[ ,][\x21-\x7E]+)*）$/u', $s );
	}

	/**
	 * @param list<array{where:string,text:string}> $out
	 */
	private static function add_text( array &$out, string $where, string $raw ): void {
		$t = self::plain( $raw );
		if ( '' === $t || ! preg_match( '/[\p{Hiragana}\p{Katakana}\p{Han}]/u', $t ) ) {
			return;
		}
		$out[] = array(
			'where' => '' !== $where ? $where : '（欄の名前なし）',
			'text'  => $t,
		);
	}

	/**
	 * HTML を文にする（p・br は改行、タグは外す）。段落の区切りは空行1つ。
	 */
	public static function plain( string $s ): string {
		$s = str_replace( array( "\r\n", "\r" ), "\n", $s );
		if ( false !== strpos( $s, '<' ) ) {
			$s = (string) preg_replace( '#<br\s*/?>[ \t]*\n?#i', "\n", $s );
			$s = (string) preg_replace( '#</p>\s*#i', "\n\n", $s );
			$s = (string) preg_replace( '#</(?:li|h[1-6]|div|blockquote|tr)>\s*#i', "\n", $s );
			$s = strip_tags( $s );
		}
		if ( false !== strpos( $s, '&' ) ) {
			$s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$s = implode( "\n", array_map( 'rtrim', explode( "\n", str_replace( "\u{00A0}", ' ', $s ) ) ) );
		$s = (string) preg_replace( "/\n{3,}/", "\n\n", $s );
		return trim( $s );
	}

	/**
	 * 文に分ける（行ごとに、。！？で。「」・『』・（）の中では分けない）。
	 *
	 * @return list<string>
	 */
	public static function sentences( string $text ): array {
		$out = array();
		foreach ( explode( "\n", $text ) as $line ) {
			foreach ( self::line_sentences( $line ) as $s ) {
				$out[] = $s;
			}
		}
		return $out;
	}

	/**
	 * @return list<string>
	 */
	private static function line_sentences( string $line ): array {
		$c     = self::chars( $line );
		$n     = count( $c );
		$out   = array();
		$buf   = '';
		$depth = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$buf .= $c[ $i ];
			if ( in_array( $c[ $i ], array( '「', '『', '（', '(' ), true ) ) {
				++$depth;
			} elseif ( in_array( $c[ $i ], array( '」', '』', '）', ')' ), true ) ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( 0 === $depth && in_array( $c[ $i ], array( '。', '！', '？' ), true ) ) {
				while ( $i + 1 < $n && in_array( $c[ $i + 1 ], array( '。', '！', '？' ), true ) ) {
					$buf .= $c[ ++$i ];
				}
				$t = trim( $buf );
				if ( '' !== $t ) {
					$out[] = $t;
				}
				$buf = '';
			}
		}
		$t = trim( $buf );
		if ( '' !== $t ) {
			$out[] = $t;
		}
		return $out;
	}

	/**
	 * 全部の確かめ。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function findings( array $reading ): array {
		$same    = self::same_content( $reading );
		$restate = self::restate( $reading, $same );
		// 中で使った印（_ で始まる鍵）は返事に出さない。
		$same = array_map( static fn( array $f ) => array_diff_key( $f, array_flip( array( '_a', '_sa', '_sb' ) ) ), $same );
		$out  = array_merge( $same, $restate, self::phrase_spread( $reading ), self::word_overuse( $reading ), self::article_counts( $reading ) );
		foreach ( $reading as $r ) {
			$out = array_merge( $out, self::off_role( $r ), self::mismatch( $r ), self::exaggeration( $r ), self::hedge_double( $r ), self::line_per_sentence( $r ), self::word_repeat( $r ), self::long_sentence( $r ), self::no_chain( $r ) );
		}
		return $out;
	}

	/**
	 * 種類ごとの数（0 の種類も入れる）。
	 *
	 * @param list<array{kind:string}> $findings
	 * @return array<string,int>
	 */
	public static function counts( array $findings ): array {
		$n = array_fill_keys( self::KINDS, 0 );
		foreach ( $findings as $f ) {
			$n[ $f['kind'] ] = ( $n[ $f['kind'] ] ?? 0 ) + 1;
		}
		return $n;
	}

	/** 保存の返事の warnings に足す1行（0件なら足さない）。 */
	public static function save_warning( int $n ): string {
		return '文の確かめ：気になる所が ' . $n . ' 件あります。review-draft で記事を頭から読み、欄ごとに直してください。';
	}

	// ---- 確かめごと ---------------------------------------------------------------

	/**
	 * 欄をまたいで比べる欄（全体が100字以上の長い欄。検索結果の説明文は記事の要約で、同じ言葉が入るのが自然なので外す）。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @return list<array{where:string,text:string}>
	 */
	private static function long_fields( array $reading ): array {
		$out = array();
		foreach ( $reading as $r ) {
			if ( mb_strlen( $r['text'] ) >= self::LONG_FIELD && ! self::is_summary_field( $r['where'] ) ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	/** 検索結果の説明文の欄か（ラベルの最後が「ディスクリプション」「description」「メタ説明」など）。 */
	public static function is_summary_field( string $where ): bool {
		$parts = explode( ' › ', $where );
		$last  = (string) preg_replace( '/（\d+番目）$/u', '', (string) end( $parts ) );
		return 1 === preg_match( '/ディスクリプション|description|メタ説明|検索結果/iu', $last );
	}

	/**
	 * 同じ内容：別の長い欄どうしで、ほぼ同じ内容の文（どちらも20字以上、文字2-gram の Jaccard 0.55 以上）。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @return list<array{where:string,kind:string,message:string,excerpt:string,_a:string,_sa:string,_sb:string}> _a は前の欄、_sa・_sb は比べた文（句読点を除く。restate で使い、返事には出さない）
	 */
	private static function same_content( array $reading ): array {
		$fields = array();
		foreach ( self::long_fields( $reading ) as $r ) {
			$rows = array();
			foreach ( self::sentences( $r['text'] ) as $s ) {
				if ( mb_strlen( $s ) >= self::SAME_MIN ) {
					$rows[] = array( $s, self::bigrams( self::norm( $s ) ) );
				}
			}
			$fields[] = array( $r['where'], $rows );
		}
		$out = array();
		$nf  = count( $fields );
		for ( $i = 0; $i < $nf; $i++ ) {
			for ( $j = $i + 1; $j < $nf; $j++ ) {
				if ( $fields[ $i ][0] === $fields[ $j ][0] ) {
					continue;
				}
				foreach ( $fields[ $i ][1] as [ $sa, $ba ] ) {
					foreach ( $fields[ $j ][1] as [ $sb, $bb ] ) {
						if ( self::jaccard_sets( $ba, $bb ) < self::SAME_JACCARD ) {
							continue;
						}
						$out[] = array(
							'where'   => $fields[ $j ][0],
							'kind'    => 'same_content',
							'message' => 'ほぼ同じ内容の文が『' . $fields[ $i ][0] . '』と『' . $fields[ $j ][0] . '』にあります。記事の中で1回にし、合う欄だけに残してください（もう一方の欄は、その欄にしかない話に書き直す）。',
							'excerpt' => '「' . self::cut( $sa, 50 ) . '」／「' . self::cut( $sb, 50 ) . '」',
							'_a'      => $fields[ $i ][0],
							'_sa'     => self::norm( $sa ),
							'_sb'     => self::norm( $sb ),
						);
					}
				}
			}
		}
		return $out;
	}

	/**
	 * 言い直し：別の長い欄（100字以上）どうしに、同じ14字以上の文字列（句読点を除く。文の区切りはまたがない。
	 * ひらがなが3字以上のものだけ＝商品名・作業名だけの一致は数えない）。同じ内容（same_content）で知らせた文の中の一致は、重ねて知らせない。
	 * 同じ言い回し（14字以上重なるものもまとめる）は1件にし、出た欄を並べる。
	 *
	 * @param list<array{where:string,text:string}>                   $reading
	 * @param list<array{where:string,_a:string,_sa:string,_sb:string}> $same
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function restate( array $reading, array $same ): array {
		$fields = self::long_fields( $reading );
		$found  = array();
		$nf     = count( $fields );
		for ( $i = 0; $i < $nf; $i++ ) {
			for ( $j = $i + 1; $j < $nf; $j++ ) {
				if ( $fields[ $i ]['where'] === $fields[ $j ]['where'] ) {
					continue;
				}
				// 文の終わりと改行は、欄ごとに違う印にする（一致が文をまたがないように）。
				$a = self::chars( self::norm( (string) preg_replace( '/[。！？\n]+/u', "\x01", $fields[ $i ]['text'] ) ) );
				$b = self::chars( self::norm( (string) preg_replace( '/[。！？\n]+/u', "\x02", $fields[ $j ]['text'] ) ) );
				foreach ( self::common_runs( $a, $b, self::RESTATE_MIN ) as $run ) {
					if ( preg_match_all( '/[ぁ-ゖ]/u', $run ) >= self::RESTATE_KANA && ! self::inside_same( $run, $fields[ $i ]['where'], $fields[ $j ]['where'], $same ) ) {
						$found[] = array( $run, $i, $j );
					}
				}
			}
		}
		// 短い言い回しから順に、14字以上重なるものを1つにまとめる。
		usort( $found, static fn( $x, $y ) => mb_strlen( $x[0] ) <=> mb_strlen( $y[0] ) );
		$groups = array();
		foreach ( $found as [ $run, $i, $j ] ) {
			$hit = null;
			foreach ( $groups as $g => $grp ) {
				if ( array() !== self::common_runs( self::chars( $run ), self::chars( $grp[0] ), self::RESTATE_MIN ) ) {
					$hit = $g;
					break;
				}
			}
			if ( null === $hit ) {
				$groups[] = array( $run, array() );
				$hit      = count( $groups ) - 1;
			}
			$groups[ $hit ][1][ $i ] = true;
			$groups[ $hit ][1][ $j ] = true;
		}
		// 記事の順（最初に出た欄、次に言い直した欄の順）に並べる。
		foreach ( $groups as &$grp ) {
			$grp[1] = array_keys( $grp[1] );
			sort( $grp[1] );
		}
		unset( $grp );
		usort( $groups, static fn( $x, $y ) => array( $x[1][0], $x[1][1] ) <=> array( $y[1][0], $y[1][1] ) );
		$out = array();
		foreach ( $groups as [ $run, $idx ] ) {
			$names = array_map( static fn( $k ) => '『' . $fields[ $k ]['where'] . '』', $idx );
			$out[] = array(
				'where'   => $fields[ $idx[1] ]['where'],
				'kind'    => 'restate',
				'message' => '同じ言い回しが ' . count( $idx ) . ' つの欄（' . implode( '', $names ) . '）に出ます。同じ話を言い直していないか確かめ、記事の中で1回にしてください（言い回しだけ替えて残さない）。',
				'excerpt' => '「' . self::cut( self::original_span( $fields[ $idx[0] ]['text'], $run ), 50 ) . '」',
			);
		}
		return $out;
	}

	/** 句読点を除いて見つけた言い回しを、元の文の形（句読点・かっこ入り）で返す。見つからなければそのまま。 */
	private static function original_span( string $text, string $run ): string {
		$re = implode( '[\\s　、，,・「」『』（）()【】：:；;"“”\'’]*', array_map( static fn( $c ) => preg_quote( $c, '/' ), self::chars( $run ) ) );
		return preg_match( '/' . $re . '/u', $text, $m ) ? $m[0] : $run;
	}

	/**
	 * その一致が、同じ欄の組で同じ内容（same_content）として知らせた文の中にあるか。
	 *
	 * @param list<array{where:string,_a:string,_sa:string,_sb:string}> $same
	 */
	private static function inside_same( string $run, string $wa, string $wb, array $same ): bool {
		foreach ( $same as $f ) {
			if ( $f['_a'] === $wa && $f['where'] === $wb && false !== mb_strpos( $f['_sa'], $run ) && false !== mb_strpos( $f['_sb'], $run ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 2つの文字の並びに共通する、min 字以上の一続きの文字列（重なりは長い方だけ）。
	 *
	 * @param list<string> $a
	 * @param list<string> $b
	 * @return list<string>
	 */
	private static function common_runs( array $a, array $b, int $min ): array {
		$na  = count( $a );
		$nb  = count( $b );
		$idx = array();
		for ( $j = 0; $j + $min <= $nb; $j++ ) {
			$idx[ implode( '', array_slice( $b, $j, $min ) ) ][] = $j;
		}
		$runs = array();
		$i    = 0;
		while ( $i + $min <= $na ) {
			$w = implode( '', array_slice( $a, $i, $min ) );
			if ( ! isset( $idx[ $w ] ) ) {
				++$i;
				continue;
			}
			$best = $min;
			foreach ( $idx[ $w ] as $j ) {
				$k = $min;
				while ( $i + $k < $na && $j + $k < $nb && $a[ $i + $k ] === $b[ $j + $k ] ) {
					++$k;
				}
				$best = max( $best, $k );
			}
			$runs[] = implode( '', array_slice( $a, $i, $best ) );
			$i     += $best;
		}
		return $runs;
	}

	/**
	 * 同じ言い回しが散らばる（0.9.26）：同じ言い回し（句読点を除く。漢字・カタカナ2字以上とひらがな1字以上を含む）が、
	 * 6字以上なら4つ以上、8字以上なら3つ以上の長い欄に出る。欄ごとに同じ話（色の取り合わせ・工程の並び・「大きな不具合が出る前に」など）を言い直している目印。
	 * 出る欄の多いものから、重なる言い回しは1件にまとめる。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function phrase_spread( array $reading ): array {
		$fields = self::long_fields( $reading );
		$nf     = count( $fields );
		$norm   = array();
		foreach ( $fields as $k => $f ) {
			$norm[ $k ] = self::norm( (string) preg_replace( '/[。！？\n]+/u', "\x01", $f['text'] ) );
		}
		$cand = array();
		for ( $i = 0; $i < $nf; $i++ ) {
			for ( $j = $i + 1; $j < $nf; $j++ ) {
				if ( $fields[ $i ]['where'] === $fields[ $j ]['where'] ) {
					continue;
				}
				foreach ( self::common_runs( self::chars( $norm[ $i ] ), self::chars( $norm[ $j ] ), self::SPREAD_MIN ) as $run ) {
					foreach ( explode( "\x01", $run ) as $piece ) {
						if ( mb_strlen( $piece ) >= self::SPREAD_MIN ) {
							$cand[ $piece ] = true;
						}
					}
				}
			}
		}
		$rows = array();
		foreach ( array_keys( $cand ) as $c ) {
			$c = (string) $c;
			// ひらがなは [ぁ-ゖ] で見る（\p{Hiragana} は長音「ー」にも当たるため）。
			if ( preg_match_all( '/[\p{Han}\p{Katakana}ー]/u', $c ) < 2 || ! preg_match( '/[ぁ-ゖ]/u', $c ) ) {
				continue;
			}
			$in = array();
			foreach ( $norm as $k => $t ) {
				if ( false !== mb_strpos( $t, $c ) && ! isset( $in[ $fields[ $k ]['where'] ] ) ) {
					$in[ $fields[ $k ]['where'] ] = $k;
				}
			}
			if ( count( $in ) >= self::SPREAD_FIELDS || ( count( $in ) >= self::SPREAD_FIELDS - 1 && mb_strlen( $c ) >= self::SPREAD_MIN3 ) ) {
				$rows[] = array( $c, array_values( $in ) );
			}
		}
		usort( $rows, static fn( $x, $y ) => array( count( $y[1] ), mb_strlen( $y[0] ) ) <=> array( count( $x[1] ), mb_strlen( $x[0] ) ) );
		$kept = array();
		foreach ( $rows as $row ) {
			foreach ( $kept as $k ) {
				if ( false !== mb_strpos( $k[0], $row[0] ) || false !== mb_strpos( $row[0], $k[0] ) || array() !== self::common_runs( self::chars( $row[0] ), self::chars( $k[0] ), self::SPREAD_MIN - 1 ) ) {
					continue 2;
				}
			}
			$kept[] = $row;
		}
		$out = array();
		foreach ( $kept as [ $c, $idx ] ) {
			sort( $idx );
			$names = array_map( static fn( $k ) => '『' . $fields[ $k ]['where'] . '』', $idx );
			$out[] = array(
				'where'   => '記事全体',
				'kind'    => 'phrase_spread',
				'message' => '同じ言い回しが ' . count( $idx ) . ' つの欄（' . implode( '', $names ) . '）に出ます。欄ごとに同じ話を言い直していないか確かめ、欄の役割に合う1つの欄に残して、ほかの欄はその欄にしかない話に書き直してください。',
				'excerpt' => '「' . self::cut( self::original_span( $fields[ $idx[0] ]['text'], $c ), 40 ) . '」',
			);
		}
		return $out;
	}

	/**
	 * 使いすぎの言葉（0.9.26）：OVERUSE の言葉が、記事全体（題名・検索結果の説明文・お客様の声を除く）で決まった回数以上。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function word_overuse( array $reading ): array {
		$out = array();
		foreach ( self::OVERUSE as [ $what, $re, $limit ] ) {
			$total = 0;
			$by    = array();
			$ex    = array();
			foreach ( $reading as $r ) {
				// 題名・検索結果の説明文（要約なので同じ言葉が入る）と、お客様の声（お客様の言葉）は数えない。
				if ( '題名' === $r['where'] || self::is_summary_field( $r['where'] ) || preg_match( '/(?:^|› )タイトル$|お客様(?:から)?の声/u', $r['where'] ) ) {
					continue;
				}
				foreach ( self::sentences( $r['text'] ) as $s ) {
					$n = (int) preg_match_all( $re, $s );
					if ( 0 === $n ) {
						continue;
					}
					$total            += $n;
					$by[ $r['where'] ] = ( $by[ $r['where'] ] ?? 0 ) + $n;
					if ( count( $ex ) < 3 ) {
						$ex[] = '「' . self::cut( $s, 30 ) . '」';
					}
				}
			}
			if ( $total < $limit ) {
				continue;
			}
			$list = array();
			foreach ( $by as $w => $n ) {
				$list[] = '『' . $w . '』' . $n . '回';
			}
			$out[] = array(
				'where'   => '記事全体',
				'kind'    => 'word_overuse',
				'message' => '「' . $what . '」が記事全体で ' . $total . ' 回あります（' . implode( '、', $list ) . '）。同じ評価や言葉をくり返さず、一番合う欄で1〜2回にし、ほかは具体的な中身（何が・どう変わったか）で書いてください。',
				'excerpt' => implode( '／', $ex ),
			);
		}
		return $out;
	}

	/**
	 * 欄の役割からのはみ出し（0.9.26）：ROLE の欄に、その欄に書かない話の言葉がある。欄ごと・種類ごとに1件。
	 *
	 * @param array{where:string,text:string} $r
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function off_role( array $r ): array {
		$out = array();
		foreach ( self::ROLE as [ $field_re, $word_re, $msg ] ) {
			if ( ! preg_match( $field_re, $r['where'] ) || ! preg_match_all( $word_re, $r['text'], $m ) ) {
				continue;
			}
			$words = array_values( array_unique( $m[0] ) );
			$ex    = '';
			foreach ( self::sentences( $r['text'] ) as $s ) {
				if ( preg_match( $word_re, $s ) ) {
					$ex = self::cut( $s, 60 );
					break;
				}
			}
			$out[] = array(
				'where'   => $r['where'],
				'kind'    => 'off_role',
				'message' => sprintf( $msg, implode( '・', array_slice( $words, 0, 5 ) ) ),
				'excerpt' => $ex,
			);
		}
		return $out;
	}

	/**
	 * 記事全体で数えるもの：ぼかし（4回以上）・決まり文句（3回以上）。どの欄に何回出るかを並べる。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function article_counts( array $reading ): array {
		$out   = array();
		$kinds = array(
			'hedge_many'   => array( self::HEDGE_RE, self::HEDGE_MANY, 'ぼかし（〜可能性があります・〜場合があります・〜おそれがあります など）', '言い切れることは言い切り、ぼかしは本当に起こりうる所だけに残してください（同じ欄で続けない）。' ),
			'stock_phrase' => array( self::STOCK_RE, self::STOCK_MANY, '決まり文句（重要です・大切です・欠かせません など）', 'なぜその作業をしたか・しないとどうなるかを具体的に書き、決まり文句は記事の中で1〜2回までにしてください。' ),
		);
		foreach ( $kinds as $kind => [ $re, $limit, $what, $fix ] ) {
			$total = 0;
			$by    = array();
			$ex    = array();
			foreach ( $reading as $r ) {
				foreach ( self::sentences( $r['text'] ) as $s ) {
					$n = (int) preg_match_all( $re, $s );
					if ( 0 === $n ) {
						continue;
					}
					$total           += $n;
					$by[ $r['where'] ] = ( $by[ $r['where'] ] ?? 0 ) + $n;
					if ( count( $ex ) < 3 ) {
						$ex[] = '「' . self::cut( $s, 40 ) . '」';
					}
				}
			}
			if ( $total < $limit ) {
				continue;
			}
			$list = array();
			foreach ( $by as $w => $n ) {
				$list[] = '『' . $w . '』' . $n . '回';
			}
			$out[] = array(
				'where'   => '記事全体',
				'kind'    => $kind,
				'message' => $what . 'が記事全体で ' . $total . ' 回あります（' . implode( '、', $list ) . '）。' . $fix,
				'excerpt' => implode( '／', $ex ),
			);
		}
		return $out;
	}

	/**
	 * 言葉の組み合わせのずれ（MISMATCH）。文ごと、1文に1件。
	 *
	 * @param array{where:string,text:string} $r
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function mismatch( array $r ): array {
		$out = array();
		foreach ( self::sentences( $r['text'] ) as $s ) {
			foreach ( self::MISMATCH as $rule ) {
				$hit = 'subject' === $rule[0] ? self::appear_subject( $s ) : ( preg_match( $rule[0], $s, $m ) ? $m[0] : '' );
				if ( '' !== $hit ) {
					$out[] = array(
						'where'   => $r['where'],
						'kind'    => 'mismatch',
						'message' => sprintf( $rule[1], '「' . self::cut( $hit, 40 ) . '」' ),
						'excerpt' => self::cut( $s, 80 ),
					);
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * 「Xは（が）…外観に変わりました」の X が家・住まいでなければ、X から述語までを返す（なければ空）。
	 * X は、述語の前にある最後の「漢字・カタカナの語＋は」（なければ「＋が」）。その後に「住まい・家・建物（は・が）」があれば主語が変わったと見て返さない。
	 */
	private static function appear_subject( string $s ): string {
		if ( ! preg_match( self::APPEAR_RE, $s, $p, PREG_OFFSET_CAPTURE ) ) {
			return '';
		}
		$before = substr( $s, 0, $p[0][1] );
		// 主題の「は」を先に見る（「色がそろった外観」のような修飾の中の「が」を主語と取らないため）。なければ「が」。
		// 「剥がれ」「広がり」の「が」は言葉の一部なので、後ろが「ら・り・る・れ・ろ・さ・し・す・せ・そ・っ」の「が」は主語と取らない（0.9.28）。
		if ( ! preg_match_all( '/([\p{Han}\p{Katakana}ー]+)は/u', $before, $m, PREG_OFFSET_CAPTURE ) && ! preg_match_all( '/([\p{Han}\p{Katakana}ー]+)が(?![らりるれろさしすせそっ])/u', $before, $m, PREG_OFFSET_CAPTURE ) ) {
			return '';
		}
		$last = end( $m[1] );
		$from = $last[1];
		$rest = substr( $before, $from + strlen( $last[0] ) );
		if ( preg_match( self::APPEAR_OK, $last[0] ) || preg_match( '/(?:住まい|家|建物|住宅|お宅)(?:は|が)/u', $rest ) ) {
			return '';
		}
		return substr( $s, $from, $p[0][1] + strlen( $p[0][0] ) - $from );
	}


	/** お客様の声の欄か（お客様の言葉なので、言い回しの指摘をしない）。 */
	public static function is_voice_field( string $where ): bool {
		return 1 === preg_match( '/お客様(?:から)?の声/u', $where );
	}

	/**
	 * 大げさに読める言葉（0.9.37）。文ごと。お客様の声は見ない。
	 *
	 * @param array{where:string,text:string} $r
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function exaggeration( array $r ): array {
		if ( self::is_voice_field( $r['where'] ) ) {
			return array();
		}
		$out = array();
		foreach ( self::sentences( $r['text'] ) as $s ) {
			if ( preg_match( self::EXAGGERATION_RE, $s, $m ) ) {
				$out[] = array(
					'where'   => $r['where'],
					'kind'    => 'exaggeration',
					'message' => '大げさに読める言葉です（「' . $m[0] . '」）。元の資料にあっても、効果を言い切らず、したことと見た目の変わり方をそのまま書いてください（お客様の声の言葉は変えません）。',
					'excerpt' => self::cut( $s, 80 ),
				);
			}
		}
		return $out;
	}

	/**
	 * 制作方針の「気をつける言葉」が出る文（0.9.37）。お客様の声は見ない。1つの言葉につき CAUTION_PER_WORD 件まで。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @param list<string>                          $words Policies::caution_words()
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function caution_findings( array $reading, array $words ): array {
		$out  = array();
		$seen = array();
		foreach ( $reading as $r ) {
			if ( self::is_voice_field( $r['where'] ) ) {
				continue;
			}
			foreach ( self::sentences( $r['text'] ) as $s ) {
				foreach ( $words as $w ) {
					if ( '' === $w || false === mb_strpos( $s, \ShipContentMcp\Policy\Policies::caution_stem( $w ) ) ) {
						continue;
					}
					$seen[ $w ] = ( $seen[ $w ] ?? 0 ) + 1;
					if ( $seen[ $w ] > self::CAUTION_PER_WORD ) {
						continue;
					}
					$out[] = array(
						'where'   => $r['where'],
						'kind'    => 'caution_word',
						'message' => '制作方針の「気をつける言葉」（「' . $w . '」）です。何をしたか（何を落とした・埋めた・塗ったか）がこの文で分かるか確かめ、ぼかしになっていれば作業の言葉で書いてください。',
						'excerpt' => self::cut( $s, 80 ),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * ぼかしが二重になった言い方（「〜やすくなる可能性があります」など）。文ごと。
	 *
	 * @param array{where:string,text:string} $r
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function hedge_double( array $r ): array {
		$out = array();
		foreach ( self::sentences( $r['text'] ) as $s ) {
			if ( preg_match( self::HEDGE_DOUBLE_RE, $s, $m ) ) {
				$out[] = array(
					'where'   => $r['where'],
					'kind'    => 'hedge_double',
					'message' => 'ぼかしが二重です（「' . $m[0] . '」）。「〜やすくなります」と言い切るか、「〜おそれがあります」の一方にしてください。',
					'excerpt' => self::cut( $s, 80 ),
				);
			}
		}
		return $out;
	}

	/**
	 * 1つの欄の中で、空行をはさまずに1文だけの行が3行以上続く（1文ずつ改行している）。
	 *
	 * @param array{where:string,text:string} $r
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function line_per_sentence( array $r ): array {
		$out   = array();
		$run   = array();
		$flush = static function () use ( &$run, &$out, $r ): void {
			if ( count( $run ) >= self::LINES_RUN ) {
				$out[] = array(
					'where'   => $r['where'],
					'kind'    => 'line_per_sentence',
					'message' => '1文ごとに改行した行が ' . count( $run ) . ' 行続いています。つながる文は同じ段落にまとめ、話が変わる所でだけ改行してください。',
					'excerpt' => self::cut( $run[0], 30 ) . ' ⏎ ' . self::cut( $run[1], 30 ) . ' ⏎ …',
				);
			}
			$run = array();
		};
		foreach ( explode( "\n", $r['text'] ) as $line ) {
			$l = trim( $line );
			if ( '' !== $l && preg_match( '/[。！？][」』）]*$/u', $l ) && 1 === count( self::line_sentences( $l ) ) ) {
				$run[] = $l;
				continue;
			}
			$flush();
		}
		$flush();
		return $out;
	}

	/**
	 * 1つの文に、同じ漢字・カタカナの語（2字以上）が3回以上（ほかの語の一部として出る分も数える）。
	 *
	 * @param array{where:string,text:string} $r
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function word_repeat( array $r ): array {
		$out = array();
		foreach ( self::sentences( $r['text'] ) as $s ) {
			if ( ! preg_match_all( '/[\p{Han}々〆ヶ]{2,}|[\p{Katakana}ー]{2,}/u', $s, $m ) ) {
				continue;
			}
			$hits = array();
			foreach ( array_unique( $m[0] ) as $w ) {
				$n = mb_substr_count( $s, $w );
				if ( $n >= self::WORD_TIMES ) {
					$hits[ $w ] = $n;
				}
			}
			// 「外壁」と「外壁全体」の両方が当たったら、短い方だけにする。
			foreach ( array_keys( $hits ) as $w ) {
				foreach ( array_keys( $hits ) as $x ) {
					if ( $w !== $x && false !== mb_strpos( $w, $x ) ) {
						unset( $hits[ $w ] );
						break;
					}
				}
			}
			if ( array() === $hits ) {
				continue;
			}
			$list = array();
			foreach ( $hits as $w => $n ) {
				$list[] = '『' . $w . '』が' . $n . '回';
			}
			$out[] = array(
				'where'   => $r['where'],
				'kind'    => 'word_repeat',
				'message' => '1つの文に' . implode( '、', $list ) . '出ます。2回目からは省くか、文を分けてください。',
				'excerpt' => self::cut( $s, 80 ),
			);
		}
		return $out;
	}

	/**
	 * 100字を超える文。
	 *
	 * @param array{where:string,text:string} $r
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function long_sentence( array $r ): array {
		$out = array();
		foreach ( self::sentences( $r['text'] ) as $s ) {
			$n = mb_strlen( $s );
			if ( $n > self::LONG_SENTENCE ) {
				$out[] = array(
					'where'   => $r['where'],
					'kind'    => 'long_sentence',
					'message' => $n . '字の長い文です。2つに分けるか、同じことの言い直しを削ってください。',
					'excerpt' => self::cut( $s, 40 ),
				);
			}
		}
		return $out;
	}

	/**
	 * 「の」が短い間（間が6字以内、読点・かっこをはさまない）に3回以上続く。
	 * 「この・その・あの・どの・もの」「ので・のに」の「の」は数えない。
	 *
	 * @param array{where:string,text:string} $r
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function no_chain( array $r ): array {
		$out = array();
		foreach ( self::sentences( $r['text'] ) as $s ) {
			$c   = self::chars( $s );
			$n   = count( $c );
			$pos = array();
			for ( $i = 0; $i < $n; $i++ ) {
				if ( 'の' !== $c[ $i ] || ( $i > 0 && in_array( $c[ $i - 1 ], array( 'こ', 'そ', 'あ', 'ど', 'も' ), true ) ) || ( $i + 1 < $n && in_array( $c[ $i + 1 ], array( 'で', 'に' ), true ) ) ) {
					continue;
				}
				$pos[] = $i;
			}
			$best  = array();
			$chain = array();
			foreach ( $pos as $p ) {
				$last = end( $chain );
				if ( false !== $last ) {
					$gap = implode( '', array_slice( $c, $last + 1, $p - $last - 1 ) );
					if ( '' === $gap || mb_strlen( $gap ) > self::NO_GAP || preg_match( '/[\s　、，,・「」『』（）()。]/u', $gap ) ) {
						$chain = array();
					}
				}
				$chain[] = $p;
				if ( count( $chain ) > count( $best ) ) {
					$best = $chain;
				}
			}
			if ( count( $best ) < self::NO_TIMES ) {
				continue;
			}
			$from  = max( 0, $best[0] - 4 );
			$to    = min( $n, end( $best ) + 5 );
			$out[] = array(
				'where'   => $r['where'],
				'kind'    => 'no_chain',
				'message' => '「の」が短い間に ' . count( $best ) . ' 回続いています（「' . implode( '', array_slice( $c, $from, $to - $from ) ) . '」）。「〜にある」「〜による」などに言い換えるか、省ける語を省いてください。',
				'excerpt' => self::cut( $s, 80 ),
			);
		}
		return $out;
	}

	// ---- ほかの記事と比べる（0.9.28） -----------------------------------------------

	/**
	 * ほかの記事と比べる（0.9.28）。
	 *
	 * 見本の記事を読ませると、AI は組み立てだけでなく言い回しも寄せる。何本も作ると、書き出し（「築○年を迎え」「塗装にあたっては、」）や
	 * 評価の言葉（「確かめながら」「外観になりました」）が全部の記事にそろう（制作中のサイトで、人が後から1本ずつ直していた）。
	 * 1本ずつ見ていても気づけないので、同じ投稿タイプの記事と比べて知らせる。組み立て（欄の並び・写真の置き方・表記）はそろってよく、
	 * 制作方針に書いてある言い回し（結びの定型の文・表記・工程の名前）は知らせない。
	 *
	 * @param list<array{where:string,text:string}>                                                $reading 下書き
	 * @param list<array{id:int,title:string,exemplar:bool,reading:list<array{where:string,text:string}>}> $others  比べる記事（見本の記事は exemplar）
	 * @param string                                                                               $allowed 制作方針の文（ここにある言い回しは知らせない）
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function cross_findings( array $reading, array $others, string $allowed = '' ): array {
		if ( array() === $others ) {
			return array();
		}
		$policy = self::policy_grams( $allowed );
		$mine   = self::cross_fields( $reading );
		$theirs = array();
		foreach ( $others as $k => $o ) {
			$theirs[ $k ] = self::cross_fields( (array) $o['reading'] );
		}
		$copy = self::copy_runs( $mine, $others, $theirs, $policy );
		$out  = array();
		// 種類ごとに CROSS_KIND_MAX 件まで（一つの種類で埋まって、ほかの種類が返らないことがないように）。
		foreach ( array(
			array_values( array_filter( $copy, static fn( $x ) => 'copy_exemplar' === $x['kind'] ) ),
			array_values( array_filter( $copy, static fn( $x ) => 'same_as_other' === $x['kind'] ) ),
			self::shared_openings( $mine, $others, $theirs, $policy ),
		) as $list ) {
			$out = array_merge( $out, array_slice( $list, 0, self::CROSS_KIND_MAX ) );
		}
		return $out;
	}

	/**
	 * 参考の記事と比べる（0.9.38）。参考の記事は書き方の参考なので、同じ言い回し（COPY_MIN 字以上）を copy_reference で知らせる。
	 *
	 * @param list<array{where:string,text:string}>                              $reading 下書き
	 * @param list<array{name:string,reading:list<array{where:string,text:string}>}> $refs    参考の記事（References::reading の形）
	 * @param string                                                             $allowed 制作方針の文（ここにある言い回しは知らせない）
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function reference_findings( array $reading, array $refs, string $allowed = '' ): array {
		if ( array() === $refs ) {
			return array();
		}
		$policy = self::policy_grams( $allowed );
		// 施工中の工程ごとの文は短いことが多いので、ほかの記事との比べ（LONG_FIELD 字以上）より短い欄も見る。
		$mine = array();
		foreach ( $reading as $r ) {
			$where = (string) $r['where'];
			if ( mb_strlen( (string) $r['text'] ) < self::COPY_MIN * 2 || self::is_summary_field( $where ) || preg_match( '/お客様(?:から)?の声|題名|タイトル/u', $where ) ) {
				continue;
			}
			$mine[] = array(
				'where' => $where,
				'role'  => (string) preg_replace( '/（\d+番目）/u', '', $where ),
				'text'  => (string) $r['text'],
				'n'     => self::cross_norm( (string) $r['text'] ),
			);
		}
		$others = array();
		$theirs = array();
		foreach ( $refs as $k => $r ) {
			$others[ $k ] = array(
				'id'        => 0,
				'title'     => (string) $r['name'],
				'exemplar'  => false,
				'reference' => true,
			);
			$fields       = array();
			foreach ( (array) $r['reading'] as $x ) {
				$fields[] = array(
					'where' => (string) $x['where'],
					'role'  => (string) $x['where'],
					'text'  => (string) $x['text'],
					'n'     => self::cross_norm( (string) $x['text'] ),
				);
			}
			$theirs[ $k ] = $fields;
		}
		return array_slice( self::copy_runs( $mine, $others, $theirs, $policy ), 0, self::CROSS_KIND_MAX );
	}

	/** 元の記事の理由の文：この字数以上の言葉（漢字・カタカナ）が、下書きの近い2文の中にこの割合以上あれば「入っている」とみる。 */
	public const REASON_COVER = 0.5;
	/** 1つの知らせに並べる、元の記事の文の数。 */
	public const REASON_LIST = 8;
	/** 理由・役割・目的の文の目印。 */
	private const REASON_RE = '/未施工|しないと|しなければ|ないと|不十分|行われていない|残したまま|放置|原因|つなが|招|防[ぎぐげ止]|守[るりれ]|役割|ため|目的|高め|向上|回復|保護|リスク|おそれ|恐れ|可能性|弱くな|やすくな/u';
	/** どの文にも出る言葉（数えない）。 */
	private const REASON_STOP = array( '未施工', '場合', '施工', '工程', '作業', '必要', '重要', '可能性', '可能', '状態', '部分', '今回', '外壁', '塗装', '工事', '施工事例', '事例', '効果', '性能' );

	/**
	 * 元の記事の理由・工程の役割・工事の目的が、下書きに入っているか（0.9.40）。
	 *
	 * 2026-12-09、制作方針に「元の記事の理由と工事の目的は削らない」と書いても、AI は施工中を短くまとめ、元の記事の
	 * 工程ごとの「役割」「しないと起きること」を落とした。元の記事（read-source で読んだ文）の施工前・施工中の節から、
	 * 理由の目印のある文を取り出し、その文の言葉の半分以上が下書きの近い2文に出ていなければ、落ちたとみて知らせる。
	 * 言い換えで書けていれば当たらないこともある（AI は確かめて、入れない文は理由を報告に書く）。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function source_reason_findings( array $reading, ?string $source ): array {
		if ( null === $source || '' === trim( $source ) ) {
			return array();
		}
		$units = self::source_reason_units( $source );
		if ( array() === $units ) {
			return array();
		}
		$windows = array();
		foreach ( $reading as $r ) {
			if ( '題名' === $r['where'] || self::is_voice_field( $r['where'] ) ) {
				continue;
			}
			$ss = self::sentences( $r['text'] );
			$n  = count( $ss );
			for ( $i = 0; $i < $n; $i++ ) {
				$windows[] = self::reason_norm( $ss[ $i ] . ( $i + 1 < $n ? $ss[ $i + 1 ] : '' ) );
			}
		}
		if ( array() === $windows ) {
			return array();
		}
		$missing = array();
		foreach ( $units as $u ) {
			$tokens = self::reason_tokens( $u['text'] );
			if ( count( $tokens ) < ( 'heading' === $u['section'] ? 1 : 2 ) ) {
				continue;
			}
			$best = 0.0;
			foreach ( $windows as $w ) {
				$hit = 0;
				foreach ( $tokens as $tk ) {
					if ( self::token_in( $tk, $w ) ) {
						++$hit;
					}
				}
				$best = max( $best, $hit / count( $tokens ) );
				if ( $best >= self::REASON_COVER ) {
					break;
				}
			}
			if ( $best < self::REASON_COVER ) {
				$missing[ $u['section'] ][] = ( '' !== $u['label'] ? '【' . $u['label'] . '】' : '' ) . '「' . self::cut( $u['text'], 70 ) . '」';
			}
		}
		$names = array(
			'heading' => '元の記事のタイトル・見出しにある工事の目的',
			'before'  => '元の記事の施工前にある、症状をそのままにしたときのリスク',
			'during'  => '元の記事の施工中にある、工程ごとの役割・しないと起きること',
		);
		$where = array(
			'heading' => 'コンセプト説明文',
			'before'  => '施工前',
			'during'  => '施工中',
		);
		$out = array();
		foreach ( array( 'heading', 'before', 'during' ) as $sec ) {
			if ( empty( $missing[ $sec ] ) ) {
				continue;
			}
			$list = $missing[ $sec ];
			$more = count( $list ) > self::REASON_LIST ? '（ほか ' . ( count( $list ) - self::REASON_LIST ) . ' 文）' : '';
			$out[] = array(
				'where'   => $where[ $sec ],
				'kind'    => 'source_reason',
				'message' => $names[ $sec ] . 'が、下書きに見当たりません（' . count( $list ) . ' 文）：' . implode( '、', array_slice( $list, 0, self::REASON_LIST ) ) . $more . '。その工程・症状の欄に、この家の話として入れてください（言葉は活かしてよく、文の形はこの記事に合わせる。施工中は、まとまりの中で工程ごとに書く）。別の言い方で書けているなら、そのままでかまいません。入れない文は理由を報告に書きます。',
				'excerpt' => '',
			);
		}
		return $out;
	}

	/** 判断の文の目印（なぜその工法・範囲にしたか・何を活かしたか。0.9.41）。 */
	private const JUDGE_RE = '/採用|選択|選び|選ん|使い分|ではなく|活か|にせず|せずに|ことにし|バランス|ぎりぎり|遅ければ|間に合/u';
	/** 一般の助言の文の終わり（判断の文として数えない）。 */
	private const GENERAL_END_RE = '/(必要があります|重要です|大切です|欠かせません|になります|できます)。?$/u';
	/** 相談のきっかけ・ご希望の文の目印（0.9.41。「ご相談ください」のような呼びかけは入れない）。 */
	private const REQUEST_RE = '/ご相談をいただ|ご相談いただきまし|ご相談を受け|ご依頼をいただ|ご依頼いただきまし|ご希望|ご要望|希望は|希望され|たいとのご|たいとのこと/u';

	/**
	 * 元の記事の判断（なぜその工法・範囲にしたか・何を活かしたか）が、ご提案内容・コンセプト説明文にあるか（0.9.41）。
	 *
	 * 2026-12-09、施工中に元の記事の理由が入るようになった後も、伏せた読み手は「施工中以外の欄が同じ工事の一覧をくり返すだけで、
	 * なぜ面ごとに塗装と板金を分けたのかが書かれていない」とした。元の記事の判断の文（導入・ご提案・施工前・施工中・施工後のどこにあっても）
	 * の言葉の半分以上が、ご提案内容かコンセプト説明文の近い2文に出ていなければ知らせる。元の記事にご提案の節があれば、その節の文は全部見る。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function source_judgment_findings( array $reading, ?string $source ): array {
		if ( null === $source || '' === trim( $source ) ) {
			return array();
		}
		$windows = array();
		$where   = '';
		foreach ( $reading as $r ) {
			if ( 1 !== preg_match( '/提案|コンセプト説明/u', $r['where'] ) ) {
				continue;
			}
			if ( '' === $where && 1 === preg_match( '/提案/u', $r['where'] ) ) {
				$where = $r['where'];
			}
			$ss = self::sentences( $r['text'] );
			$n  = count( $ss );
			for ( $i = 0; $i < $n; $i++ ) {
				$windows[] = self::reason_norm( $ss[ $i ] . ( $i + 1 < $n ? $ss[ $i + 1 ] : '' ) );
			}
		}
		$missing = array();
		$seen    = array();
		foreach ( self::source_sections( $source ) as $u ) {
			if ( ! in_array( $u['section'], array( 'lead', 'proposal', 'before', 'during', 'after' ), true ) ) {
				continue;
			}
			$s = $u['text'];
			if ( 1 === preg_match( self::REQUEST_RE, $s ) || isset( $seen[ $s ] ) ) {
				continue;
			}
			if ( 'proposal' !== $u['section'] && ( 1 !== preg_match( self::JUDGE_RE, $s ) || 1 === preg_match( self::GENERAL_END_RE, $s ) ) ) {
				continue;
			}
			$seen[ $s ] = true;
			$tokens     = self::reason_tokens( $s );
			if ( count( $tokens ) < 2 ) {
				continue;
			}
			$best = 0.0;
			foreach ( $windows as $w ) {
				$hit = 0;
				foreach ( $tokens as $tk ) {
					if ( self::token_in( $tk, $w ) ) {
						++$hit;
					}
				}
				$best = max( $best, $hit / count( $tokens ) );
				if ( $best >= self::REASON_COVER ) {
					break;
				}
			}
			if ( $best < self::REASON_COVER ) {
				$missing[] = '「' . self::cut( $s, 70 ) . '」';
			}
		}
		if ( array() === $missing ) {
			return array();
		}
		$more = count( $missing ) > self::REASON_LIST ? '（ほか ' . ( count( $missing ) - self::REASON_LIST ) . ' 文）' : '';
		return array(
			array(
				'where'   => '' !== $where ? $where : 'ご提案内容',
				'kind'    => 'source_judgment',
				'message' => '元の記事にある判断（なぜその工法・範囲・材料にしたか、何を活かしたか）が、ご提案内容・コンセプト説明文に見当たりません（' . count( $missing ) . ' 文）：' . implode( '、', array_slice( $missing, 0, self::REASON_LIST ) ) . $more . '。ご提案内容に、この家の判断の筋として入れてください（工事の一覧をくり返すのではなく、なぜその分け方・材料にしたかを書く。言葉は活かしてよく、文の形はこの記事に合わせる）。別の言い方で書けているなら、そのままでかまいません。',
				'excerpt' => '',
			),
		);
	}

	/**
	 * ご要望が空なのに、元の記事に相談のきっかけ・ご希望がある（0.9.41）。
	 *
	 * 2026-12-09、制作方針に「資料にご要望がないときは作らずに空にする」と書いたら、元の記事に「経年劣化による不安からご相談を
	 * いただきました」があるのに、AI がご要望を空にした。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function source_request_findings( array $reading, ?string $source ): array {
		if ( null === $source || '' === trim( $source ) ) {
			return array();
		}
		foreach ( $reading as $r ) {
			if ( 1 === preg_match( '/要望/u', $r['where'] ) && '' !== trim( $r['text'] ) ) {
				return array();
			}
		}
		$found = array();
		foreach ( self::source_sections( $source ) as $u ) {
			if ( 'request' === $u['section'] || ( in_array( $u['section'], array( 'lead', 'proposal', 'before' ), true ) && 1 === preg_match( self::REQUEST_RE, $u['text'] ) ) ) {
				foreach ( array_keys( $found ) as $k ) {
					if ( false !== mb_strpos( (string) $k, $u['text'] ) || false !== mb_strpos( $u['text'], (string) $k ) ) {
						continue 2;
					}
				}
				$found[ $u['text'] ] = '「' . self::cut( $u['text'], 70 ) . '」';
			}
		}
		if ( array() === $found ) {
			return array();
		}
		return array(
			array(
				'where'   => 'お客様からのご要望',
				'kind'    => 'source_request',
				'message' => 'ご要望の欄が空ですが、元の記事に相談のきっかけ・ご希望があります：' . implode( '、', array_slice( array_values( $found ), 0, 3 ) ) . '。これをご要望の欄に、お客様の立場の文で書いてください（元の記事にある事実だけで、気持ちや希望の言葉を足さない）。',
				'excerpt' => '',
			),
		);
	}

	/**
	 * 元の記事の文を、節ごとの文に分ける（0.9.41）。節：lead（タイトルの後、最初の節の前）・request（ご要望）・proposal（ご提案）・
	 * before・during・after・other（概要の表・お客様の声・スタッフ・監修者など）。「[写真 n]」の行と、節の中の「### 【〜方へ】」の呼びかけは読まない。
	 *
	 * @return list<array{section:string,text:string}>
	 */
	public static function source_sections( string $source ): array {
		$out = array();
		$sec = 'lead';
		foreach ( preg_split( '/\R/u', $source ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' === $line || preg_match( '/^\[写真 \d+\]/u', $line ) || preg_match( '/^タイトル[：:]/u', $line ) ) {
				continue;
			}
			if ( preg_match( '/^(#{1,3})\s*(.+)$/u', $line, $m ) ) {
				$head = trim( $m[2] );
				if ( preg_match( '/要望/u', $head ) ) {
					$sec = 'request';
				} elseif ( preg_match( '/提案/u', $head ) ) {
					$sec = 'proposal';
				} elseif ( preg_match( '/施工前|工事前|ビフォー|before/iu', $head ) ) {
					$sec = 'before';
				} elseif ( preg_match( '/施工中|工事中|施工の様子|工程|作業の様子/u', $head ) ) {
					$sec = 'during';
				} elseif ( preg_match( '/施工後|工事後|完成|アフター|after/iu', $head ) ) {
					$sec = 'after';
				} elseif ( preg_match( '/お客様|声|スタッフ|監修|概要|施工概要|工事の概要|プロフィール/u', $head ) ) {
					$sec = 'other';
				}
				// それ以外の見出し（タイトル・リード・呼びかけ）は節を変えない。
				continue;
			}
			if ( 'other' === $sec || preg_match( '/^\S{1,12}\s*[｜|]\s*\S/u', $line ) ) {
				continue;
			}
			$line = (string) preg_replace( '/^【[^】]*】\s*/u', '', $line );
			foreach ( self::sentences( $line ) as $s ) {
				$out[] = array(
					'section' => $sec,
					'text'    => $s,
				);
			}
		}
		return $out;
	}

	/**
	 * 写真と見出しの並びが、見本と逆（0.9.41）。見本の同じ段階（施工中など）が「見出し → 写真 → 文」なのに、下書きは見出しより先に写真がある。
	 *
	 * 2026-12-09、ある下書きの施工中が「写真 → サブタイトル+テキスト」の並びになり、見出しが写真の下に出た。
	 *
	 * @param array<string,mixed> $mine 下書きの view
	 * @param array<string,mixed> $base 見本の view
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function block_order_findings( array $mine, array $base ): array {
		$a   = array();
		$b   = array();
		self::block_lists( $mine, array(), $a );
		self::block_lists( $base, array(), $b );
		$out = array();
		foreach ( $a as $path => $list ) {
			if ( ! isset( $b[ $path ] ) ) {
				continue;
			}
			$hb = self::first_of( $b[ $path ], 'heading' );
			$pb = self::first_of( $b[ $path ], 'photo' );
			$ha = self::first_of( $list, 'heading' );
			$pa = self::first_of( $list, 'photo' );
			if ( null === $hb || null === $pb || $hb > $pb || null === $pa ) {
				continue;
			}
			if ( null === $ha || $pa < $ha ) {
				$fmt   = (string) ( $b[ $path ][ $hb ]['表示形式'] ?? '' );
				$out[] = array(
					'where'   => $path,
					'kind'    => 'block_order',
					'message' => '見本のこの段階は「見出し' . ( '' !== $fmt ? '（' . $fmt . '）' : '' ) . ' → 写真のまとまり → 文」の順ですが、この下書きは見出しより先に写真があります（画面では見出しが写真の下に出ます）。見本の view と同じ並び・表示形式にしてください。',
					'excerpt' => '',
				);
			}
		}
		return $out;
	}

	/**
	 * view の中のブロックの一覧（「ブロック」を持つ行の list）を、道のり（「フォーマット › … › 施工中セクション」）ごとに集める。
	 *
	 * @param mixed                            $v
	 * @param list<string>                     $path
	 * @param array<string,list<array>>        $out
	 */
	private static function block_lists( $v, array $path, array &$out ): void {
		if ( ! is_array( $v ) ) {
			return;
		}
		if ( array_is_list( $v ) ) {
			if ( self::is_block_list( $v ) && array() !== $path && ! isset( $out[ implode( ' › ', $path ) ] ) ) {
				$out[ implode( ' › ', $path ) ] = $v;
			}
			foreach ( $v as $item ) {
				self::block_lists( $item, $path, $out );
			}
			return;
		}
		foreach ( $v as $k => $item ) {
			if ( 'ブロック' !== (string) $k ) {
				self::block_lists( $item, array_merge( $path, array( (string) $k ) ), $out );
			}
		}
	}

	/** 一覧の中で最初の見出し（サブタイトルに文がある）か、最初の写真のまとまりの位置。 */
	private static function first_of( array $list, string $what ): ?int {
		foreach ( $list as $i => $blk ) {
			if ( 'photo' === $what && self::count_images( $blk ) > 0 ) {
				return (int) $i;
			}
			if ( 'heading' === $what && is_array( $blk ) && '' !== trim( (string) ( $blk['サブタイトル'] ?? '' ) ) ) {
				return (int) $i;
			}
		}
		return null;
	}

	/**
	 * 元の記事の文から、理由の文を取り出す。read-source の文（「## 見出し」「【ラベル】本文」「[写真 n] …」の形）を読む。
	 *
	 * @return list<array{section:string,label:string,text:string}>
	 */
	public static function source_reason_units( string $source ): array {
		$units = array();
		$sec   = '';
		$label = '';
		$seen  = array();
		$first = true;
		foreach ( preg_split( '/\R/u', $source ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( preg_match( '/^(#{2,3})\s*(.+)$/u', $line, $m ) ) {
				$head  = trim( $m[2] );
				$label = '';
				if ( preg_match( '/施工前|工事前|ビフォー|before/iu', $head ) ) {
					$sec = 'before';
				} elseif ( preg_match( '/施工中|工事中|施工の様子|工程|作業の様子/u', $head ) ) {
					$sec = 'during';
				} elseif ( preg_match( '/施工後|工事後|完成|アフター|お客様|スタッフ|概要|after/iu', $head ) ) {
					$sec = '';
				} elseif ( '' === $sec || $first ) {
					// 記事のタイトル・見出し：工事の目的（〜を防ぐ・〜を回復）の所だけ。
					foreach ( preg_split( '/[｜|]/u', $head ) ?: array() as $part ) {
						if ( preg_match( '/防[ぎぐ止]|守[るり]|回復|改善|長持ち/u', $part ) ) {
							$units[] = array(
								'section' => 'heading',
								'label'   => '',
								'text'    => trim( $part ),
							);
						}
					}
					$sec = '';
				}
				$first = false;
				continue;
			}
			if ( '' === $sec || preg_match( '/^\[写真 \d+\]/u', $line ) ) {
				continue;
			}
			if ( preg_match( '/^【([^】]*)】?(.*)$/u', $line, $m ) && false !== mb_strpos( $line, '】' ) ) {
				$label = trim( (string) preg_replace( '/[｜|].*$/u', '', $m[1] ) );
				$line  = trim( $m[2] );
				if ( '' === $line ) {
					continue;
				}
			}
			foreach ( self::sentences( $line ) as $s ) {
				if ( 1 !== preg_match( self::REASON_RE, $s ) || isset( $seen[ $s ] ) ) {
					continue;
				}
				$seen[ $s ] = true;
				$units[]    = array(
					'section' => $sec,
					'label'   => $label,
					'text'    => $s,
				);
			}
		}
		return $units;
	}

	/**
	 * 文の言葉（漢字・カタカナの2字以上のつながり。どの文にも出る言葉は除く）。
	 *
	 * @return list<string>
	 */
	private static function reason_tokens( string $s ): array {
		// 句読点・記号は切れ目にする（PCRE の \p{Han} は「、」も含むため。0.9.41）。
		$s = (string) preg_replace( '/[\p{P}\p{S}]/u', ' ', self::reason_norm( $s ) );
		preg_match_all( '/[\p{Han}\x{30A0}-\x{30FF}ー]{2,}/u', $s, $m );
		$out = array();
		foreach ( $m[0] as $tk ) {
			if ( ! in_array( $tk, self::REASON_STOP, true ) ) {
				$out[ $tk ] = true;
			}
		}
		return array_keys( $out );
	}

	/** 同じ物の言い方の違いをそろえる（クラック・ヒビ割れ、侵入・浸入、サビ・錆）。 */
	private static function reason_norm( string $s ): string {
		return (string) preg_replace(
			array( '/クラック|ヒビ割れ|ひび割れ|ひびわれ|亀裂/u', '/侵入|入り込/u', '/サビ|さび/u', '/(?<![\p{Han}])雨漏/u' ),
			array( 'ヒビ', '浸入', '錆', '雨漏' ),
			$s
		);
	}

	/** 言葉が文にあるか（3字以上の言葉は、頭か終わりの2字があればよい。防水性能 と 防水性 など）。 */
	private static function token_in( string $tk, string $w ): bool {
		if ( false !== mb_strpos( $w, $tk ) ) {
			return true;
		}
		if ( mb_strlen( $tk ) >= 3 ) {
			return false !== mb_strpos( $w, mb_substr( $tk, 0, 2 ) ) || false !== mb_strpos( $w, mb_substr( $tk, -2 ) );
		}
		return false;
	}

	/**
	 * 参考の記事にしかない事実の言葉（0.9.38）。参考の記事の商品名・カタカナの言葉（References::terms）が下書きにあり、
	 * 元の資料（read-source で読んだ元の記事の文）にない。元の資料が分からないとき（メモ・写真から作った）は商品名だけを見る。
	 * 制作方針の文にある言葉は知らせない。言葉ごとに1件、CROSS_KIND_MAX 件まで。
	 *
	 * @param list<array{where:string,text:string}>  $reading 下書き
	 * @param array<string,array{0:string,1:bool}>   $terms   言葉 => [ 参考の記事の名前, 商品名か ]
	 * @param string|null                            $source  元の資料の文（分からなければ null）
	 * @param string                                 $allowed 制作方針の文
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function reference_fact_findings( array $reading, array $terms, ?string $source, string $allowed = '' ): array {
		$out  = array();
		$src  = null === $source ? null : (string) preg_replace( '/\s+/u', '', $source );
		$pol  = (string) preg_replace( '/\s+/u', '', $allowed );
		$seen = array();
		foreach ( $reading as $r ) {
			$text = (string) preg_replace( '/\s+/u', '', (string) $r['text'] );
			foreach ( $terms as $term => $info ) {
				$term = (string) $term;
				if ( isset( $seen[ $term ] ) || false === mb_strpos( $text, $term ) || ( '' !== $pol && false !== mb_strpos( $pol, $term ) ) ) {
					continue;
				}
				if ( null === $src ? ! $info[1] : false !== mb_strpos( $src, $term ) ) {
					continue;
				}
				$seen[ $term ] = true;
				$out[]         = array(
					'where'   => (string) $r['where'],
					'kind'    => 'reference_fact',
					'message' => null === $src
						? '「' . $term . '」は参考の記事「' . $info[0] . '」の商品名です。参考の記事は書き方の参考で、事実の資料ではありません。この家の資料（メモ・写真の文字）にあるときだけ使い、あれば報告にどこにあったかを書いてください。'
						: '「' . $term . '」は参考の記事「' . $info[0] . '」にあり、元の記事にはない言葉です。参考の記事は書き方の参考で、事実の資料ではありません。資料（元の記事・写真の文字・制作担当者の指示）にない工程・材料・商品名なら消し、あるならどこにあったかを報告に書いてください。',
					'excerpt' => '「' . self::cut( self::sentence_with( (string) $r['text'], $term ), 60 ) . '」',
				);
				if ( count( $out ) >= self::CROSS_KIND_MAX ) {
					return $out;
				}
			}
		}
		return $out;
	}

	/**
	 * 比べる欄（長い欄。検索結果の説明文とお客様の声は除く＝説明文は要約、声はお客様の言葉）。where・役割（番号を外した欄の名前）・比べる形の文。
	 *
	 * @param list<array{where:string,text:string}> $reading
	 * @return list<array{where:string,role:string,text:string,n:string}>
	 */
	private static function cross_fields( array $reading ): array {
		$out = array();
		foreach ( self::long_fields( $reading ) as $r ) {
			if ( preg_match( '/お客様(?:から)?の声|お客様からの声/u', $r['where'] ) ) {
				continue;
			}
			$out[] = array(
				'where' => $r['where'],
				'role'  => (string) preg_replace( '/（\d+番目）/u', '', $r['where'] ),
				'text'  => $r['text'],
				'n'     => self::cross_norm( $r['text'] ),
			);
		}
		return $out;
	}

	/** 比べる形：文の終わりと改行は \x01、句読点を除き、数字のつながりは # の1字にする（築25年と築30年を同じに見る）。 */
	private static function cross_norm( string $text ): string {
		$t = (string) preg_replace( '/[。！？\n]+/u', "\x01", $text );
		$t = self::norm( $t );
		return (string) preg_replace( '/[0-9０-９]+(?:[.．][0-9０-９]+)?/u', '#', $t );
	}

	/**
	 * 制作方針の文の COPY_MIN 字のつながりの集まり（方針に書いてある言い回しを除くため）。
	 *
	 * @return array<string,bool>
	 */
	private static function policy_grams( string $allowed ): array {
		$set = array();
		foreach ( explode( "\x01", self::cross_norm( $allowed ) ) as $piece ) {
			$c = self::chars( $piece );
			for ( $i = 0, $n = count( $c ); $i + self::COPY_MIN <= $n; $i++ ) {
				$set[ implode( '', array_slice( $c, $i, self::COPY_MIN ) ) ] = true;
			}
		}
		return $set;
	}

	/**
	 * 方針の言い回しにかかる字を、ほかと一致しない印に替える（$m は側ごとに違う印。文の終わりの \x01 も側ごとに替える）。
	 *
	 * @param array<string,bool> $policy
	 * @return list<string>
	 */
	private static function masked( string $n, array $policy, string $m ): array {
		$c     = self::chars( $n );
		$cnt   = count( $c );
		$cover = array();
		if ( array() !== $policy ) {
			for ( $i = 0; $i + self::COPY_MIN <= $cnt; $i++ ) {
				if ( isset( $policy[ implode( '', array_slice( $c, $i, self::COPY_MIN ) ) ] ) ) {
					for ( $k = $i; $k < $i + self::COPY_MIN; $k++ ) {
						$cover[ $k ] = true;
					}
				}
			}
		}
		foreach ( $c as $i => $ch ) {
			if ( isset( $cover[ $i ] ) || "\x01" === $ch ) {
				$c[ $i ] = $m;
			}
		}
		return $c;
	}

	/**
	 * 言い回しとして数える一致か（漢字・カタカナ2字以上と、つなぎのひらがな COPY_KANA 字以上）。
	 * つなぎのひらがなは、漢字・カタカナの言葉のすぐ後の1字（送り仮名・助詞）を除いて数える。「下塗り・中塗り・上塗りの3回塗り」
	 * 「外壁全体を高圧洗浄し」のような工程・部位の名前の並びは、どの記事にも出て当然なので数えない。
	 */
	private static function is_phrase_run( string $run ): bool {
		return preg_match_all( '/[\p{Han}\p{Katakana}ー]/u', $run ) >= 2 && self::joint_kana( $run ) >= self::COPY_KANA;
	}

	/**
	 * つなぎのひらがなの字数（漢字・カタカナの言葉と、そのすぐ後の1字、文の終わりの「ました・ます・です」を除いたひらがな）。
	 * 「水性ケンエースとダイヤナチュラルウレタンを使いました」のように、同じ材料を使った事実の文は数えない。
	 */
	private static function joint_kana( string $run ): int {
		$t = (string) preg_replace( '/(?:ました|ます|でした|です)/u', '', $run );
		return (int) preg_match_all( '/[ぁ-ゖ]/u', (string) preg_replace( '/[\p{Han}\p{Katakana}ー#]+[ぁ-ゖ]?/u', '', $t ) );
	}

	/**
	 * 見本の記事・ほかの記事と同じ言い回し（COPY_MIN 字以上）。下書きの欄と相手の記事の組ごとに1件（一番長い一致）。
	 *
	 * @param list<array{where:string,role:string,text:string,n:string}>       $mine
	 * @param list<array{id:int,title:string,exemplar:bool}>                     $others
	 * @param array<int,list<array{where:string,role:string,text:string,n:string}>> $theirs
	 * @param array<string,bool>                                                $policy
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function copy_runs( array $mine, array $others, array $theirs, array $policy ): array {
		$out = array();
		foreach ( $mine as $f ) {
			$a    = self::masked( $f['n'], $policy, "\x03" );
			$hits = array();
			foreach ( $others as $k => $o ) {
				$best = '';
				$bw   = '';
				foreach ( $theirs[ $k ] as $g ) {
					foreach ( self::common_runs( $a, self::masked( $g['n'], $policy, "\x04" ), self::COPY_MIN ) as $run ) {
						if ( mb_strlen( $run ) > mb_strlen( $best ) && self::is_phrase_run( $run ) ) {
							$best = $run;
							$bw   = $g['where'];
						}
					}
				}
				if ( '' !== $best ) {
					$hits[] = array( $best, $k, $bw );
				}
			}
			// 同じ言い回し（COPY_MIN 字以上重なるもの）は1件にまとめ、出た記事を並べる。
			usort( $hits, static fn( $x, $y ) => mb_strlen( $y[0] ) <=> mb_strlen( $x[0] ) );
			$groups = array();
			foreach ( $hits as $h ) {
				foreach ( $groups as &$grp ) {
					if ( array() !== self::common_runs( self::chars( $h[0] ), self::chars( $grp[0] ), self::COPY_MIN ) ) {
						$grp[1][] = $h;
						continue 2;
					}
				}
				unset( $grp );
				$groups[] = array( $h[0], array( $h ) );
			}
			unset( $grp );
			foreach ( $groups as [ $run, $list ] ) {
				$ex   = array_values( array_filter( $list, static fn( $h ) => ! empty( $others[ $h[1] ]['exemplar'] ) ) );
				$rest = array_values( array_filter( $list, static fn( $h ) => empty( $others[ $h[1] ]['exemplar'] ) ) );
				$names = array();
				if ( array() !== $ex ) {
					$names[] = '見本の記事（ID ' . (int) $others[ $ex[0][1] ]['id'] . '）の『' . $ex[0][2] . '』';
				}
				if ( array() !== $rest ) {
					$names[] = 'ほかの記事 ' . count( $rest ) . ' 本（ID ' . implode( '・', array_map( static fn( $h ) => (int) $others[ $h[1] ]['id'], $rest ) ) . '）';
				}
				$refs = array_values( array_filter( $list, static fn( $h ) => ! empty( $others[ $h[1] ]['reference'] ) ) );
				if ( array() !== $refs ) {
					// 参考の記事（0.9.38）：比べる相手は参考の記事だけで呼ぶ（reference_findings）。
					$out[] = array(
						'where'   => $f['where'],
						'kind'    => 'copy_reference',
						'message' => '参考の記事「' . $others[ $refs[0][1] ]['title'] . '」の『' . $refs[0][2] . '』と同じ言い回しです。参考の記事からは、欄ごとに何をどの順番で、どこまで深く書くかだけを見て、文はこの家の資料の事実で書いてください（言い回し・書き出し・結びは写さない）。',
						'excerpt' => '「' . self::cut( self::cross_span( $f['text'], $run ), 50 ) . '」',
					);
					continue;
				}
				$out[] = array(
					'where'   => $f['where'],
					'kind'    => array() !== $ex ? 'copy_exemplar' : 'same_as_other',
					'message' => implode( 'と、', $names ) . 'と同じ言い回しです。' . ( array() !== $ex
						? '見本からは組み立てだけを見て、文はこの家の事実で書いてください（見本の文をなぞらない。地名・築年数・数字だけを入れ替えた文も、見本の文をなぞったものです）。'
						: '工程・材料の事実が同じなら同じ言葉でかまいません。評価・説明・一般論の言い回しなら、何本も並ぶと型に見えるので、この家の事実で書き直してください。' ),
					'excerpt' => '「' . self::cut( self::cross_span( $f['text'], $run ), 50 ) . '」',
				);
			}
		}
		return $out;
	}

	/**
	 * 段落の書き出し（OPEN_LEN 字）が、見本の記事、またはほかの記事 OPEN_POSTS 本以上の同じ欄の段落の書き出しと同じ。
	 * 施工中の欄は工程の話で書き出しが似るのが自然なので比べない。
	 *
	 * @param list<array{where:string,role:string,text:string,n:string}>       $mine
	 * @param list<array{id:int,title:string,exemplar:bool}>                     $others
	 * @param array<int,list<array{where:string,role:string,text:string,n:string}>> $theirs
	 * @param array<string,bool>                                                $policy
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	private static function shared_openings( array $mine, array $others, array $theirs, array $policy ): array {
		$open = static function ( array $f ): array {
			$res = array();
			if ( preg_match( '/施工中/u', $f['where'] ) ) {
				return $res;
			}
			foreach ( preg_split( "/\n\s*\n/u", $f['text'] ) ?: array() as $para ) {
				$n = self::place_mask( str_replace( "\x01", '', self::cross_norm( $para ) ) );
				if ( mb_strlen( $n ) >= self::OPEN_LEN ) {
					$res[ mb_substr( $n, 0, self::OPEN_LEN ) ] = trim( $para );
				}
			}
			return $res;
		};
		$pol_text = self::place_mask( implode( "\x01", array_keys( $policy ) ) );
		$plain    = count( array_filter( $others, static fn( $o ) => empty( $o['exemplar'] ) ) );
		$need     = max( 1, min( self::OPEN_POSTS, $plain ) );
		$heads    = array();
		foreach ( $others as $k => $o ) {
			foreach ( $theirs[ $k ] as $g ) {
				foreach ( array_keys( $open( $g ) ) as $h ) {
					$heads[ $g['role'] ][ (string) $h ][ $k ] = true;
				}
			}
		}
		$out = array();
		foreach ( $mine as $f ) {
			foreach ( $open( $f ) as $head => $para ) {
				$head = (string) $head;
				if ( ! preg_match( '/[ぁ-ゖ]/u', $head ) || false !== mb_strpos( $pol_text, $head ) ) {
					continue;
				}
				$ids = array();
				$ex  = false;
				foreach ( array_keys( $heads[ $f['role'] ][ $head ] ?? array() ) as $k ) {
					$ids[] = (int) $others[ $k ]['id'] . ( ! empty( $others[ $k ]['exemplar'] ) ? '（見本）' : '' );
					$ex    = $ex || ! empty( $others[ $k ]['exemplar'] );
				}
				if ( array() === $ids || ( ! $ex && count( $ids ) < $need ) ) {
					continue;
				}
				$out[] = array(
					'where'   => $f['where'],
					'kind'    => 'shared_opening',
					'message' => '段落の書き出しが、ほかの記事 ' . count( $ids ) . ' 本（ID ' . implode( '・', $ids ) . '）の同じ欄と同じ形です（地名・数字は除いて比べています）。地名・築年数を入れ替えただけの事実の文でも、何本も並ぶと書き出しがそろって見えます。この記事で目立った症状・場所・お客様の気持ちなどから書き出してください（地名・築年数は文の中に入れればよい）。',
					'excerpt' => '「' . self::cut( $para, 30 ) . '」',
				);
			}
		}
		return $out;
	}

	/**
	 * 書き出しを比べる形で、地名（漢字のつながりで、最後が府・県・郡・市・区・町・村。「石川県野々市市」も1つ）を ◎ の1字にする（0.9.29）。
	 * 「青葉市にある築30年のお住まいです」と見本の「若葉市にある築30年のお住まいです」を同じ書き出しと見る（地名だけが違うので先頭の字が合わなかった）。
	 * 書き出しの比べだけに使う（「都市部」「地区」も伏せるが、書き出しが少し合いやすくなるだけ）。
	 */
	private static function place_mask( string $n ): string {
		return (string) preg_replace( '/[\p{Han}々]+[府県郡市区町村]/u', '◎', $n );
	}

	/** 比べる形で見つけた言い回しを、元の文の形で返す（# は数字のつながりに戻す）。 */
	private static function cross_span( string $text, string $run ): string {
		$parts = array();
		foreach ( self::chars( $run ) as $c ) {
			$parts[] = '#' === $c ? '[0-9０-９]+(?:[.．][0-9０-９]+)?' : preg_quote( $c, '/' );
		}
		$re = implode( '[\\s　、，,・「」『』（）()【】：:；;"“”\'’。！？]*', $parts );
		return preg_match( '/' . $re . '/u', $text, $m ) ? $m[0] : $run;
	}

	/** その言葉を含む文（なければ言葉そのもの）。 */
	private static function sentence_with( string $text, string $word ): string {
		foreach ( self::sentences( $text ) as $sn ) {
			if ( false !== mb_strpos( (string) $sn, $word ) ) {
				return (string) $sn;
			}
		}
		return $word;
	}

	// ---- 写真の並べ方と空の欄（0.9.39） ----------------------------------------------------

	/**
	 * 写真の並べ方の確かめ（0.9.39）。view を入れ子のままたどり、ブロックの一覧（「ブロック」を持つ行の list）ごとに見る。
	 * - many_single_photo：写真のまとまりが SINGLE_BLOCKS 以上あり、その SINGLE_SHARE 以上が写真1枚（工程を細かく分けすぎ）。
	 * - columns_over_photos：並べ方が3カラム以上なのに、写真が2枚以下。
	 * - section_no_photo：文はあるのに写真が1枚もない一覧（同じ親のほかの一覧の2つ以上には写真がある）。
	 *
	 * 2026-12-08、AI が工程ごと（下塗り・中塗り・上塗り、軒天・雨樋…）に見出しと写真1枚を並べ、写真2枚を3カラムに置き、
	 * 写真のない施工中を見出しと文だけで作った。
	 *
	 * @param array<string,mixed> $view get-post の data.view
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function layout_findings( array $view ): array {
		$out = array();
		self::walk_layout( $view, array(), $out );
		return $out;
	}

	/**
	 * 見本の記事にあって、この下書きで空の欄（0.9.39）。お客様の声は、資料にない言葉を作ることになるので見ない。
	 *
	 * @param array<string,int> $mine 欄ごとの文字数（この下書き）
	 * @param array<string,int> $base 欄ごとの文字数（見本）
	 * @return list<array{where:string,kind:string,message:string,excerpt:string}>
	 */
	public static function empty_field_findings( array $mine, array $base ): array {
		$out = array();
		foreach ( $base as $sec => $n ) {
			if ( $n < self::EMPTY_MIN || ( $mine[ $sec ] ?? 0 ) > 0 || self::is_voice_field( (string) $sec ) || self::is_summary_field( (string) $sec ) || 1 === preg_match( '/ご要望|要望/u', (string) $sec ) ) {
				// ご要望は、資料にないときは作らずに空にして聞く（0.9.40。作ったご要望が事実の形になり、読み手が作り話と読んだ）。
				continue;
			}
			$out[] = array(
				'where'   => (string) $sec,
				'kind'    => 'empty_field',
				'message' => 'この欄が空です（見本の記事では ' . $n . ' 字）。資料（元の記事・写真・メモ）から分かる事実で、この欄の役割に合う文を書いてください。資料から分からない希望・数字・言葉は作りません。どうしても書けないときは、理由を報告に書きます。',
				'excerpt' => '',
			);
		}
		return $out;
	}

	/** ヒアリング：文を書く欄が、この字数より短ければ「短い欄」として知らせる（0.9.62）。 */
	public const HEARING_SHORT = 120;

	/** ヒアリング：元の記事の文が、この字数より少なければ「資料が薄い」と知らせる。 */
	public const HEARING_THIN_SOURCE = 800;

	/** ヒアリング：質問の数の上限。 */
	public const HEARING_MAX = 7;

	/** ヒアリングの決まり（review-draft の meta.hearing.how。0.9.62）。 */
	public const HEARING_HOW = '報告の最後に「ヒアリング」として、制作担当者への質問を並べる。聞くのは、資料（元の記事・メモ・写真）になく、分かれば記事を厚くできる「この家の事実」。① 質問は多くて ' . self::HEARING_MAX . ' つまで、記事が良くなる順に、番号を付ける（番号で答えられるように）。② 1問は1〜2行で答えられる形にし、はい・いいえで済む確かめは1問にまとめる。③ 質問ごとに、答えをどの欄に使うかを添える。④ empty_fields（空の欄）・short_fields（短い欄）に効く事実を先に聞く：工事の前に困っていたことの原因と経緯、現場で分かったこと・工夫したこと、その工事・商品を選んだ理由、工事の後の暮らしの変化、お客様の言葉、担当の言葉、写真や資料だけでは決められないこと（材料・範囲・したかどうか）。⑤ 資料や写真から分かることは聞かない。一般的な知識で足りることも聞かない。⑥ 質問のために保存や報告を待たない（下書きは先に保存する）。⑦ 答えが返ったら、その答えを資料として関係する欄を通して書き直し、update-draft → review-draft。聞くことがなければ「ヒアリング：なし」と書く。';

	/**
	 * ヒアリングの材料（0.9.62）。資料が薄いと記事も薄くなるので、足せる事実を制作担当者に聞かせる。
	 * 欄の名前は入力欄のラベルをそのまま使い、決め打ちしない。お客様の声・ご要望も、空なら聞く対象にする。
	 *
	 * @param array<string,int> $lengths       上の階層の欄 => 文字数（空の欄は入っていない）
	 * @param list<string>      $prose_labels  文を書く入力欄のラベル（一番上の階層の textarea・wysiwyg）
	 * @param int|null          $source_chars  元の記事の文の字数（分からなければ null）
	 * @return array{how:string,max:int,empty_fields:list<string>,short_fields:list<array{field:string,chars:int}>,source_chars:int|null,thin_source:bool}
	 */
	public static function hearing( array $lengths, array $prose_labels, ?int $source_chars ): array {
		$empty = array();
		$short = array();
		foreach ( array_values( array_unique( $prose_labels ) ) as $label ) {
			if ( self::is_summary_field( $label ) ) {
				continue;
			}
			$n = (int) ( $lengths[ $label ] ?? 0 );
			if ( 0 === $n ) {
				$empty[] = $label;
			} elseif ( $n < self::HEARING_SHORT ) {
				$short[] = array( 'field' => $label, 'chars' => $n );
			}
		}
		return array(
			'how'          => self::HEARING_HOW,
			'max'          => self::HEARING_MAX,
			'empty_fields' => $empty,
			'short_fields' => $short,
			'source_chars' => $source_chars,
			'thin_source'  => null !== $source_chars && $source_chars < self::HEARING_THIN_SOURCE,
		);
	}

	/** 写真のまとまりが多いと見る数。 */
	public const SINGLE_BLOCKS = 5;

	/** そのうち写真1枚のまとまりの割合。 */
	public const SINGLE_SHARE = 0.6;

	/** 見本で、この字数以上ある欄が空なら知らせる。 */
	public const EMPTY_MIN = 20;

	/**
	 * @param mixed                                                                $v
	 * @param list<string>                                                         $path
	 * @param list<array{where:string,kind:string,message:string,excerpt:string}> $out
	 */
	private static function walk_layout( $v, array $path, array &$out ): void {
		if ( ! is_array( $v ) ) {
			return;
		}
		if ( array_is_list( $v ) ) {
			if ( self::is_block_list( $v ) ) {
				self::check_block_list( $v, $path, $out );
			}
			foreach ( $v as $item ) {
				self::walk_layout( $item, $path, $out );
			}
			return;
		}
		// 同じ親の下のブロックの一覧どうしを比べる（写真のない一覧）。
		$lists = array();
		foreach ( $v as $k => $item ) {
			if ( is_array( $item ) && array_is_list( $item ) && self::is_block_list( $item ) ) {
				$lists[ (string) $k ] = array(
					'images' => self::count_images( $item ),
					'texts'  => self::has_text( $item ),
				);
			}
		}
		$with = count( array_filter( $lists, static fn( $l ) => $l['images'] > 0 ) );
		if ( $with >= 2 ) {
			foreach ( $lists as $k => $l ) {
				if ( 0 === $l['images'] && $l['texts'] ) {
					$out[] = array(
						'where'   => implode( ' › ', array_merge( $path, array( $k ) ) ),
						'kind'    => 'section_no_photo',
						'message' => '写真が1枚もないのに、見出しや文があります（同じ並びのほかのまとまりには写真があります）。資料にこの段階の写真がないなら、このまとまりは作らず、そこに書いた工程の話は制作方針に従ってほかの欄に書いてください。',
						'excerpt' => '',
					);
				}
			}
		}
		foreach ( $v as $k => $item ) {
			if ( 'ブロック' === (string) $k ) {
				continue;
			}
			self::walk_layout( $item, array_merge( $path, array( (string) $k ) ), $out );
		}
	}

	/**
	 * @param list<mixed>                                                          $list
	 * @param list<string>                                                         $path
	 * @param list<array{where:string,kind:string,message:string,excerpt:string}> $out
	 */
	private static function check_block_list( array $list, array $path, array &$out ): void {
		$where  = implode( ' › ', $path );
		$blocks = 0;
		$single = 0;
		$n      = count( $list );
		foreach ( $list as $i => $b ) {
			$imgs = self::count_images( $b );
			if ( 0 === $imgs ) {
				continue;
			}
			++$blocks;
			$single += 1 === $imgs ? 1 : 0;
			$cols    = self::columns_of( (array) $b );
			if ( $cols >= 3 && $imgs <= 2 ) {
				$out[] = array(
					'where'   => $where . ( $n > 1 && array() !== $path ? '（' . ( $i + 1 ) . '番目）' : '' ),
					'kind'    => 'columns_over_photos',
					'message' => 'このまとまりは ' . $cols . 'カラムの並べ方ですが、写真は ' . $imgs . ' 枚です。写真が2枚以下なら、縦長の写真でも2カラム以下の並べ方にしてください（3カラムは写真が3枚以上のときだけ）。',
					'excerpt' => '',
				);
			}
		}
		if ( $blocks >= self::SINGLE_BLOCKS && $single >= self::SINGLE_SHARE * $blocks ) {
			$out[] = array(
				'where'   => $where,
				'kind'    => 'many_single_photo',
				'message' => '写真1枚だけのまとまりが多いです（写真のまとまり ' . $blocks . ' のうち ' . $single . ' が1枚）。工程を細かく分けすぎていないかを見てください。同じ面に重ねる作業、同じ作業を別の部位にするもの、小さな部位の同じ作業は、1つの見出しと1つの写真のまとまりにまとめます（部位や回数は写真の説明で分けます）。',
				'excerpt' => '',
			);
		}
	}

	/** ブロックの一覧か（行が「ブロック」を持つ list）。 */
	private static function is_block_list( array $list ): bool {
		if ( array() === $list ) {
			return false;
		}
		foreach ( $list as $item ) {
			if ( ! is_array( $item ) || array_is_list( $item ) || ! isset( $item['ブロック'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** 中にある写真の数（view の「#123（横…×縦…）」）。 */
	private static function count_images( $v ): int {
		$n = 0;
		if ( is_array( $v ) ) {
			array_walk_recursive(
				$v,
				static function ( $s ) use ( &$n ) {
					if ( is_string( $s ) ) {
						$n += (int) preg_match_all( '/#\d+（横\d+×縦\d+）/u', $s );
					}
				}
			);
		}
		return $n;
	}

	/** 人が読む文があるか。 */
	private static function has_text( array $list ): bool {
		$found = false;
		array_walk_recursive(
			$list,
			static function ( $s, $k ) use ( &$found ) {
				if ( ! $found && is_string( $s ) && 'ブロック' !== (string) $k && ! self::is_setting_value( $s ) && preg_match( '/[\p{Hiragana}\p{Katakana}\p{Han}]/u', $s ) ) {
					$found = true;
				}
			}
		);
		return $found;
	}

	/** ブロックの並べ方の列の数（選択肢の「…PC3カラム（type-c）」から。分からなければ 0）。 */
	private static function columns_of( array $block ): int {
		foreach ( $block as $k => $s ) {
			if ( 'ブロック' !== (string) $k && is_string( $s ) && preg_match( '/(\d)\s*カラム/u', $s, $m ) ) {
				return (int) $m[1];
			}
		}
		return 0;
	}

	// ---- 部品 ---------------------------------------------------------------------

	/** 2つの文の近さ（文字2-gram の Jaccard。句読点・空白を除いて比べる）。 */
	public static function jaccard( string $a, string $b ): float {
		return self::jaccard_sets( self::bigrams( self::norm( $a ) ), self::bigrams( self::norm( $b ) ) );
	}

	/**
	 * @param array<string,bool> $x
	 * @param array<string,bool> $y
	 */
	private static function jaccard_sets( array $x, array $y ): float {
		if ( array() === $x || array() === $y ) {
			return 0.0;
		}
		$inter = count( array_intersect_key( $x, $y ) );
		return $inter / ( count( $x ) + count( $y ) - $inter );
	}

	/**
	 * @return array<string,bool>
	 */
	private static function bigrams( string $s ): array {
		$c   = self::chars( $s );
		$set = array();
		for ( $i = 0, $n = count( $c ); $i + 1 < $n; $i++ ) {
			$set[ $c[ $i ] . $c[ $i + 1 ] ] = true;
		}
		return $set;
	}

	private static function norm( string $s ): string {
		return (string) preg_replace( self::PUNCT_RE, '', $s );
	}

	/**
	 * @return list<string>
	 */
	private static function chars( string $s ): array {
		return preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
	}

	private static function cut( string $s, int $max ): string {
		$s = str_replace( "\n", ' ', $s );
		return mb_strlen( $s ) > $max ? mb_substr( $s, 0, $max ) . '…' : $s;
	}
}
