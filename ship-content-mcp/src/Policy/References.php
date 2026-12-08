<?php
/**
 * 参考の記事（0.9.38）：ほかのサイトの良い記事を、このサイトの入力欄の形に整えて、書き方の参考として AI に渡すデータ。
 *
 * - 制作方針と同じく、サイト管理者が管理画面で入れる（プラグインには記事を同梱しない。デモサイトに入れて、コピーしたサイトが引き継ぐ）。
 * - AI には get-reference-articles で、工事の内容に近いものを最大 MAX_RETURN 本だけ返す（最初の返事には本数だけ）。
 * - 書き方（欄ごとの中身の順番と深さ）の参考で、事実の資料ではない。review-draft で、参考の記事と同じ言い回し（copy_reference）と、
 *   参考の記事にしかない商品名・言葉（reference_fact）を知らせる。
 *
 * 文の形（投稿タイプごとに1つの文。記事は「=== 」の行で区切る）：
 *
 *   === 参考の記事
 *   名前: 外壁・屋根塗装（戸建て）
 *   工事: 外壁塗装, 屋根塗装, 付帯部塗装
 *   良い所:
 *   - 施工中を工程ごとに、なぜ要るか → 何をしたか → 気をつけたこと の順で書いている
 *
 *   ■ コンセプト説明文
 *   （欄の文）
 *   ■ 施工中：高圧洗浄
 *   写真の説明：外壁 高圧洗浄／屋根 高圧洗浄
 *   （欄の文）
 *
 * 欄の見出しは「■」と空白で始まる行（使用商材の「■外壁塗装」のように空白のない行は欄の文）。WordPress を使わない部分（parse・select・terms・reading）は手元の試験からも呼ぶ。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Policy;

defined( 'ABSPATH' ) || exit;

final class References {

	public const OPTION     = 'ship_content_mcp_references';
	public const MAX_LENGTH = 80000; // 投稿タイプごとの上限（字）。管理画面の入力欄の maxlength も同じ。
	public const MAX_RETURN = 3;     // get-reference-articles が1回に返す本数の上限。
	public const HISTORY    = 5;

	/** 事実の言葉として数えないカタカナの言葉（工程・材料・設備ではない、どの記事にも出る言葉）。 */
	private const GENERIC_KANA = array( 'メンテナンス', 'イメージ', 'デザイン', 'バランス', 'スタイリッシュ', 'ポイント', 'タイミング', 'スムーズ', 'メリット', 'デメリット', 'トラブル', 'リフォーム', 'サイクル', 'シルエット', 'アクセント', 'ナチュラル', 'シンプル', 'グレード', 'ライフスタイル', 'スケジュール', 'スペース', 'ダメージ', 'チェック', 'サポート', 'パターン', 'クオリティ', 'スタッフ', 'アドバイス', 'コミュニケーション', 'エクステリア', 'メーカー', 'オススメ', 'ワンランク', 'サンプル', 'ボロボロ' );

	/** 参考の記事の使い方（get-reference-articles の meta.notice・最初の手順と同じ考え）。 */
	public const NOTICE = array(
		'参考の記事は、ほかの会社の良い施工事例を、このサイトの入力欄の形に整えたもの。書き方の参考で、事実の資料ではない。',
		'見るのは、欄ごとに何をどの順番で書いているかと、どこまで深く書いているか（施工中なら工程ごとに、なぜその工程が要るか → 何をどうしたか → 気をつけたこと、など）。良い所（good_points）がその記事の見どころ。',
		'言い回し・書き出し・結びは写さない。文は、この家の資料（元の記事・メモ・写真の文字）の事実で書く。',
		'参考の記事にしかない工程・材料・商品名・数字・効果・お客様の言葉を、この記事に入れない（資料にあるときだけ使う）。',
		'欄の使い方・写真の並べ方・長さは、このサイトの制作方針と見本の記事に従う。参考の記事と方針が食い違う所は、方針に従う。',
	);

	/**
	 * @return array{revision:int,types:array<string,array{text:string,modified:int,modified_by:int}>,history:list<array<string,mixed>>}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$types  = array();
		foreach ( is_array( $stored['types'] ?? null ) ? $stored['types'] : array() as $k => $e ) {
			$types[ (string) $k ] = array(
				'text'        => is_array( $e ) ? (string) ( $e['text'] ?? '' ) : '',
				'modified'    => is_array( $e ) ? (int) ( $e['modified'] ?? 0 ) : 0,
				'modified_by' => is_array( $e ) ? (int) ( $e['modified_by'] ?? 0 ) : 0,
			);
		}
		return array(
			'revision' => max( 0, (int) ( $stored['revision'] ?? 0 ) ),
			'types'    => $types,
			'history'  => is_array( $stored['history'] ?? null ) ? array_slice( $stored['history'], 0, self::HISTORY ) : array(),
		);
	}

	/** その投稿タイプの参考の記事の文（なければ空）。 */
	public static function text( string $post_type ): string {
		return self::get()['types'][ $post_type ]['text'] ?? '';
	}

	/**
	 * @param array<string,string> $type_texts 投稿タイプ => 文
	 */
	public static function save( array $type_texts, int $user_id ): bool {
		$p       = self::get();
		$changed = false;
		$now     = time();
		$history = $p['history'];
		foreach ( $type_texts as $post_type => $text ) {
			$post_type = sanitize_key( (string) $post_type );
			$text      = self::clean( (string) $text );
			$old       = $p['types'][ $post_type ] ?? array( 'text' => '', 'modified' => 0, 'modified_by' => 0 );
			if ( $text === $old['text'] ) {
				continue;
			}
			array_unshift( $history, array( 'scope' => $post_type, 'text' => $old['text'], 'modified' => $old['modified'], 'modified_by' => $old['modified_by'] ) );
			$p['types'][ $post_type ] = array( 'text' => $text, 'modified' => $now, 'modified_by' => $user_id );
			$changed                  = true;
		}
		if ( ! $changed ) {
			return false;
		}
		$p['revision'] = $p['revision'] + 1;
		$p['history']  = array_slice( $history, 0, self::HISTORY );
		update_option( self::OPTION, $p, false );
		return true;
	}

	/**
	 * その投稿タイプの参考の記事（読み分けたもの）。
	 *
	 * @return list<array{n:int,name:string,work:list<string>,good:list<string>,fields:list<array{name:string,text:string}>,chars:int}>
	 */
	public static function for_type( string $post_type ): array {
		return self::parse( self::text( $post_type ) )['items'];
	}

	/**
	 * list-post-types の行に付ける要約（本数と工事の語）。
	 *
	 * @return array{count:int,work:list<string>}
	 */
	public static function summary( string $post_type ): array {
		$items = self::for_type( $post_type );
		$work  = array();
		foreach ( $items as $it ) {
			foreach ( $it['work'] as $w ) {
				$work[ $w ] = true;
			}
		}
		return array(
			'count' => count( $items ),
			'work'  => array_keys( $work ),
		);
	}

	/**
	 * 文を記事ごとに読み分ける（WordPress を使わない）。
	 *
	 * @return array{items:list<array{n:int,name:string,work:list<string>,good:list<string>,fields:list<array{name:string,text:string}>,chars:int}>,errors:list<string>}
	 */
	public static function parse( string $text ): array {
		$text   = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$blocks = preg_split( '/^===[^\n]*$/mu', $text ) ?: array();
		array_shift( $blocks ); // 最初の「===」より前（説明の行など）は読まない。
		$items  = array();
		$errors = array();
		foreach ( $blocks as $i => $block ) {
			$item = array(
				'n'      => count( $items ) + 1,
				'name'   => '',
				'work'   => array(),
				'good'   => array(),
				'fields' => array(),
				'chars'  => 0,
			);
			$cur  = null;
			$head = null;
			foreach ( explode( "\n", (string) $block ) as $line ) {
				if ( preg_match( '/^■[ 　]+(.+?)\s*$/u', $line, $m ) ) {
					if ( null !== $cur ) {
						$item['fields'][] = $cur;
					}
					$cur  = array( 'name' => $m[1], 'text' => '' );
					$head = null;
					continue;
				}
				if ( null !== $cur ) {
					$cur['text'] .= ( '' === $cur['text'] ? '' : "\n" ) . rtrim( $line );
					continue;
				}
				// 見出しの行（名前・工事・良い所）。
				if ( preg_match( '/^(名前|工事|良い所)\s*[:：]\s*(.*)$/u', $line, $m ) ) {
					$head = $m[1];
					$val  = trim( $m[2] );
					if ( '名前' === $head ) {
						$item['name'] = $val;
					} elseif ( '工事' === $head ) {
						$item['work'] = self::words( $val );
					} elseif ( '' !== $val ) {
						$item['good'][] = (string) preg_replace( '/^[-・]\s*/u', '', $val );
					}
					continue;
				}
				if ( '良い所' === $head && preg_match( '/^\s*[-・]\s*(.+)$/u', $line, $m ) ) {
					$item['good'][] = trim( $m[1] );
				}
			}
			if ( null !== $cur ) {
				$item['fields'][] = $cur;
			}
			$fields = array();
			foreach ( $item['fields'] as $f ) {
				$f['text'] = trim( (string) preg_replace( "/\n{3,}/u", "\n\n", $f['text'] ) );
				if ( '' !== $f['text'] ) {
					$fields[] = $f;
				}
			}
			$item['fields'] = $fields;
			if ( array() === $fields ) {
				$errors[] = ( $i + 1 ) . '本目' . ( '' !== $item['name'] ? '（' . $item['name'] . '）' : '' ) . '：欄（「■ 欄の名前」の行）がありません。';
				continue;
			}
			if ( '' === $item['name'] ) {
				$item['name'] = '参考の記事 ' . $item['n'];
			}
			$item['chars'] = array_sum( array_map( static fn( $f ) => mb_strlen( (string) preg_replace( '/\s+/u', '', $f['text'] ) ), $fields ) );
			$items[]       = $item;
		}
		return array(
			'items'  => $items,
			'errors' => $errors,
		);
	}

	/**
	 * 工事の内容に近い参考の記事を選ぶ（WordPress を使わない）。
	 * 渡された言葉（「外壁塗装 屋根塗装」など）と、記事の「工事」の語・名前を比べ、合う数の多い順に $limit 本。
	 * 言葉がなければ先頭から。どれにも合わなければ空（合わない記事を渡すと、違う工事の事実が入りやすい）。
	 *
	 * @param list<array<string,mixed>> $items
	 * @return list<array<string,mixed>>
	 */
	public static function select( array $items, string $work, int $limit ): array {
		$limit = max( 1, min( self::MAX_RETURN, $limit ) );
		$want  = self::words( $work );
		if ( array() === $want ) {
			return array_slice( $items, 0, $limit );
		}
		$scored = array();
		foreach ( $items as $it ) {
			$score = 0.0;
			foreach ( $want as $w ) {
				$hit = false;
				foreach ( (array) $it['work'] as $t ) {
					if ( false !== mb_strpos( (string) $t, $w ) || false !== mb_strpos( $w, (string) $t ) ) {
						$hit = true;
						break;
					}
				}
				if ( $hit ) {
					$score += 1.0;
				} elseif ( false !== mb_strpos( (string) $it['name'], $w ) ) {
					$score += 0.5;
				}
			}
			if ( $score > 0 ) {
				// 同じ点なら、頼まれていない工事の少ない記事（この工事に近い記事）を先に。
				$extra = 0;
				foreach ( (array) $it['work'] as $t ) {
					$used = false;
					foreach ( $want as $w ) {
						if ( false !== mb_strpos( (string) $t, $w ) || false !== mb_strpos( $w, (string) $t ) ) {
							$used = true;
							break;
						}
					}
					$extra += $used ? 0 : 1;
				}
				$scored[] = array( $score, $extra, (int) $it['n'], $it );
			}
		}
		usort( $scored, static fn( $a, $b ) => ( $b[0] <=> $a[0] ) ?: ( $a[1] <=> $b[1] ) ?: ( $a[2] <=> $b[2] ) );
		return array_map( static fn( $s ) => $s[3], array_slice( $scored, 0, $limit ) );
	}

	/**
	 * review-draft で比べる形（欄の名前と文。写真の説明の行は除く）。
	 *
	 * @param array<string,mixed> $item
	 * @return list<array{where:string,text:string}>
	 */
	public static function reading( array $item ): array {
		$out = array();
		foreach ( (array) $item['fields'] as $f ) {
			$lines = array_filter(
				explode( "\n", (string) $f['text'] ),
				static fn( $l ) => ! preg_match( '/^写真の説明[:：]/u', $l )
			);
			$text = trim( implode( "\n", $lines ) );
			if ( '' !== $text ) {
				$out[] = array(
					'where' => (string) $f['name'],
					'text'  => $text,
				);
			}
		}
		return $out;
	}

	/**
	 * 参考の記事の事実の言葉（WordPress を使わない）：使用商材の欄の商品名（「メーカー名｜商品名」の商品名）と、
	 * 4字以上のカタカナの言葉（タスペーサー・ガラスマットなど。お客様の声は除く）。言葉 => [ 記事の名前, 商品名か ]。
	 *
	 * @param list<array<string,mixed>> $items
	 * @return array<string,array{0:string,1:bool}>
	 */
	public static function terms( array $items ): array {
		$out = array();
		foreach ( $items as $it ) {
			foreach ( (array) $it['fields'] as $f ) {
				$name = (string) $f['name'];
				$text = (string) $f['text'];
				if ( false !== mb_strpos( $name, '商材' ) ) {
					foreach ( explode( "\n", $text ) as $line ) {
						if ( preg_match( '/[｜|]\s*(.+?)\s*$/u', $line, $m ) ) {
							$product = trim( (string) preg_replace( '/[（(][^）)]*[）)]\s*$/u', '', $m[1] ) );
							// 先に本文のカタカナとして拾った言葉でも、商品名とわかれば商品名にする。
							if ( mb_strlen( $product ) >= 3 && ( ! isset( $out[ $product ] ) || ! $out[ $product ][1] ) ) {
								$out[ $product ] = array( (string) $it['name'], true );
							}
						}
					}
					continue;
				}
				if ( preg_match( '/お客様(?:から)?の声/u', $name ) ) {
					continue;
				}
				// \p{Katakana} は PCRE2 10.40 から「、」「。」「・」「」」も含むので、範囲で書く。
				if ( preg_match_all( '/[ァ-ヺー]{4,}/u', $text, $m ) ) {
					foreach ( $m[0] as $w ) {
						$core = (string) preg_replace( '/^ー+|ー+$/u', '', $w );
						if ( ! isset( $out[ $w ] ) && mb_strlen( $core ) >= 4 && ! in_array( $w, self::GENERIC_KANA, true ) ) {
							$out[ $w ] = array( (string) $it['name'], false );
						}
					}
				}
			}
		}
		return $out;
	}

	/**
	 * 区切りの記号・空白で分けた言葉（2字以上）。
	 *
	 * @return list<string>
	 */
	private static function words( string $s ): array {
		$out = array();
		foreach ( preg_split( '/[\s,、，・\/／]+/u', $s ) ?: array() as $w ) {
			$w = trim( $w );
			if ( mb_strlen( $w ) >= 2 && ! in_array( $w, $out, true ) ) {
				$out[] = $w;
			}
		}
		return $out;
	}

	private static function clean( string $text ): string {
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = sanitize_textarea_field( $text );
		return mb_substr( $text, 0, self::MAX_LENGTH );
	}
}
