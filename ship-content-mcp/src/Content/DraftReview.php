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
	/** 返す指摘の上限（多すぎると AI が読み切れない。数は counts で全部返す）。 */
	public const MAX_FINDINGS = 100;

	/** 指摘の種類（この順で返す。記事全体の話が先、欄ごとの話は記事の順）。 */
	public const KINDS = array( 'same_content', 'restate', 'hedge_many', 'stock_phrase', 'hedge_double', 'line_per_sentence', 'word_repeat', 'long_sentence', 'no_chain' );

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
		$out  = array_merge( $same, $restate, self::article_counts( $reading ) );
		foreach ( $reading as $r ) {
			$out = array_merge( $out, self::hedge_double( $r ), self::line_per_sentence( $r ), self::word_repeat( $r ), self::long_sentence( $r ), self::no_chain( $r ) );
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
