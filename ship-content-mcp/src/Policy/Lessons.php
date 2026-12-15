<?php
/**
 * 直しの記録と、そこから学んだルール（0.9.56）。
 *
 * 制作担当者が AI に「ここを直して」と言った直しを、AI が record-fix で記録する。記録に付いた「どの記事にも使える形の1文」
 * （lesson）は、記録したときからルールとして有効になり、次の記事から AI に渡る（0.9.61。0.9.60 までは管理者の採用が要った）。
 * 合わないルールは、管理画面で止める・消す・文を直す。
 *
 * - 毎回、方針（制作方針の文）を自動で書き換えない。書き換えが重なると方針が膨らみ、決まり同士がぶつかり、1件の好みが
 *   全部の記事の決まりになるため（2026-11〜12 の試験で実際に起きた）。方針の文は人が直す（update-policy も人の指示のときだけ）。
 * - AI に渡すのは、関係のあるルールだけを、字数の上限（BUDGET_*）の中で。全部を毎回読ませると、方針の大事な行が埋もれる。
 * - 初期のルール（BUILTIN）は、プラグインに入れた汎用のルール。文はサイトで書き換えられない（オン・オフだけ）。
 *   どのサイトでも同じ文にして、プラグインの更新で直していけるようにするため。サイトで足したルールは書き換えられる。
 * - 制作方針と食い違うときは、制作方針に従う（AI への注意に書く）。
 *
 * WordPress を使わない部分（select・normalize・clean_lesson・merge_rules）は手元の試験からも呼ぶ。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Policy;

defined( 'ABSPATH' ) || exit;

final class Lessons {

	public const OPTION = 'ship_content_mcp_lessons';

	/** 1つのルールの文の上限（字）。 */
	public const RULE_MAX = 120;
	/** サイトのルール（有効・止めた）の数の上限。見送ったものは数えない。 */
	public const MAX_SITE_RULES = 60;
	/** 直しの記録を残す数（古いものから消す）。 */
	public const LOG_MAX = 300;
	/** 1回の record-fix で送れる直しの数。 */
	public const FIXES_MAX = 20;
	/** 別々の記事で、この数以上出た直し（管理画面で「よく出る」と示す）。 */
	public const RECOMMEND_POSTS = 2;

	/** AI に1回で渡すルールの字数の上限（最初の list-post-types・review-draft・get-learned-rules）。 */
	public const BUDGET_FIRST  = 1500;
	public const BUDGET_REVIEW = 800;
	public const BUDGET_GET    = 3000;

	/**
	 * 最初の返事で AI に渡す「決まり」（制作方針・会社・サイト固有の情報・学んだルール）の合計の目安（0.9.57）。
	 * 制作方針の文は切らない（途中で切ると決まりが黙って抜けるため）。超えたときは、学んだルールを先に減らし、
	 * それでも超えるなら管理画面と返事で知らせる。
	 */
	public const READ_TARGET = 20000;
	/** 参考の記事を1回に返す字数の上限（0.9.57）。 */
	public const REFERENCES_BUDGET = 9000;

	/** 直しの種類。 */
	public const KINDS = array(
		'layout'   => '並べ方・欄の使い方',
		'format'   => '書き方の形',
		'fact'     => '事実',
		'japanese' => '日本語',
		'photo'    => '写真',
		'other'    => 'そのほか',
	);

	/** AI への注意（ルールを渡す返事の notice）。 */
	public const NOTICE = 'これまでの制作担当者の直しから記録した注意です。記事を書く・直すときに守ってください。制作方針と食い違うときは制作方針に従います。制作担当者に言われて直したら、record-fix で記録してください。';

	/**
	 * 初期のルール（汎用。会社名・商品名・地名・数字を入れない）。文はサイトで書き換えない（オン・オフだけ）。
	 * fields は、そのルールが関係する欄の名前に含まれる言葉（空ならどの欄にも）。
	 *
	 * 2026-12 の試験で、制作担当者・確認役が AI の下書きに出した直しから作った。
	 *
	 * @var array<string,array{text:string,kind:string,fields:list<string>}>
	 */
	public const BUILTIN = array(
		'b01' => array( 'kind' => 'layout', 'fields' => array( '写真', '施工前', '施工中', '施工後' ), 'text' => '写真の並べ方は、その段の写真の枚数と向きを数えてから決める。ほかの段の設定を写さない。' ),
		'b02' => array( 'kind' => 'layout', 'fields' => array( '施主', '名前', '名' ), 'text' => '一覧やカードに出る名前の欄（施主様名など）は空にしない。資料にある地域と、資料で公開されている呼び方だけを入れる。' ),
		'b03' => array( 'kind' => 'format', 'fields' => array( '商材', '建材', '使用' ), 'text' => '使用商材の欄は、部位ごとのまとまりと商品の行の2段で書き、仕様やリンクは商品の行の下に置く。' ),
		'b04' => array( 'kind' => 'format', 'fields' => array( '声' ), 'text' => 'お客様の声は言葉を変えず、話題の変わり目で段落を分ける。1文ごとに改行しない。' ),
		'b05' => array( 'kind' => 'format', 'fields' => array( '紹介', '説明', '特徴' ), 'text' => '商品紹介などの説明の欄は、元の記事の同じ説明の長さを大きく超えない。資料にない性能・効果を足さない。' ),
		'b06' => array( 'kind' => 'fact', 'fields' => array(), 'text' => '元の記事で別々の部材・効果として書かれている事を、1つの文に混ぜない。' ),
		'b07' => array( 'kind' => 'fact', 'fields' => array(), 'text' => '元の記事にある言葉・数字・効果は、一般論に見えても消さない。消す前に元の記事を読み直す。' ),
		'b08' => array( 'kind' => 'fact', 'fields' => array( '商材', '紹介', '商品' ), 'text' => '製品の名前が変わっているときは、施工当時の名前を主に書き、今の名前は1か所で補う。' ),
		'b09' => array( 'kind' => 'fact', 'fields' => array(), 'text' => '校正の指摘は元の記事と照らしてから当てる。指摘の直し案にしかない事実を持ち込まない。' ),
		'b10' => array( 'kind' => 'japanese', 'fields' => array( 'コンセプト', 'タイトル', '見出し' ), 'text' => 'コンセプトや見出しには、記事の主な工事をすべて入れる。1つだけ抜けないようにする。' ),
		'b11' => array( 'kind' => 'japanese', 'fields' => array(), 'text' => '隣り合う欄で、同じ悩み・同じ流れを言い直さない。要約の欄は短くし、詳しい経緯はその話の欄に任せる。' ),
		'b12' => array( 'kind' => 'japanese', 'fields' => array( '提案' ), 'text' => 'ご提案の欄は提案の形（ご提案しました・おすすめしました）で書き、施工の報告の形にしない。' ),
		'b13' => array( 'kind' => 'japanese', 'fields' => array(), 'text' => 'お客様から聞いた話（伝聞）を続けて並べない。1文にまとめるか、お客様の声の欄に任せる。' ),
		'b14' => array( 'kind' => 'japanese', 'fields' => array(), 'text' => '専門の言葉は、意味を説明する欄より前の欄では使わず、ふだんの言葉で書く。' ),
		'b15' => array( 'kind' => 'japanese', 'fields' => array(), 'text' => '時制をそろえる。済んだ工事は過去の形、製品の特徴は今の形で書く。' ),
		'b16' => array( 'kind' => 'other', 'fields' => array(), 'text' => '直しを当てたら記事を頭から通して読み、直しで生まれた重なり・ねじれがないか確かめる。' ),
		'b17' => array( 'kind' => 'photo', 'fields' => array( '写真', '施工後' ), 'text' => '施工後の写真は、ほかの写真と明るさがそろっているかを見る。暗いときは中間の明るさを上げる。' ),
	);

	// ---- 読み書き ----------------------------------------------------------------

	/**
	 * @return array{rev:int,off:list<string>,rules:list<array<string,mixed>>,log:list<array<string,mixed>>,next_rule:int,next_log:int}
	 */
	public static function get(): array {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'rev'       => max( 0, (int) ( $s['rev'] ?? 0 ) ),
			'off'       => array_values( array_filter( is_array( $s['off'] ?? null ) ? $s['off'] : array(), static fn( $id ) => isset( self::BUILTIN[ $id ] ) ) ),
			'rules'     => array_values( array_filter( is_array( $s['rules'] ?? null ) ? $s['rules'] : array(), 'is_array' ) ),
			'log'       => array_values( array_filter( is_array( $s['log'] ?? null ) ? $s['log'] : array(), 'is_array' ) ),
			'next_rule' => max( 1, (int) ( $s['next_rule'] ?? 1 ) ),
			'next_log'  => max( 1, (int) ( $s['next_log'] ?? 1 ) ),
			// 初期のルールを当てる投稿タイプ（0.9.58）。null は「まだ選んでいない」＝ DEFAULT_BUILTIN_TYPES。
			'builtin_types' => is_array( $s['builtin_types'] ?? null ) ? array_values( array_map( 'strval', $s['builtin_types'] ) ) : null,
		);
	}

	/** 初期のルール（施工事例の記事向け）を、管理者が選ぶ前に当てる投稿タイプ（0.9.58）。 */
	public const DEFAULT_BUILTIN_TYPES = array( 'works' );

	/**
	 * 初期のルールを当てる投稿タイプ。
	 *
	 * @param list<string> $allowed AI が使える投稿タイプ
	 * @return list<string>
	 */
	public static function builtin_types( array $allowed ): array {
		$chosen = self::get()['builtin_types'];
		if ( null === $chosen ) {
			$chosen = array_values( array_intersect( self::DEFAULT_BUILTIN_TYPES, $allowed ) );
			// 使える投稿タイプが1つだけなら、それに当てる（サイトによって施工事例の投稿タイプの名前が違うため）。
			if ( array() === $chosen && 1 === count( $allowed ) ) {
				$chosen = $allowed;
			}
		}
		return array_values( array_intersect( $chosen, $allowed ) );
	}

	/** @param list<string> $types */
	public static function set_builtin_types( array $types ): void {
		$s                  = self::get();
		$s['builtin_types'] = array_values( array_unique( array_map( 'sanitize_key', $types ) ) );
		self::put( $s );
	}

	/** @param array<string,mixed> $s */
	private static function put( array $s ): void {
		$s['rev'] = (int) $s['rev'] + 1;
		update_option( self::OPTION, $s, false );
	}

	/**
	 * 初期のルールとサイトのルールを1つの一覧にする（WordPress を使わない）。
	 *
	 * @param list<string>               $off   止めた初期のルールの id
	 * @param list<array<string,mixed>>  $site  サイトのルール
	 * @return list<array{id:string,text:string,kind:string,fields:list<string>,post_type:string,status:string,origin:string,posts:int}>
	 */
	public static function merge_rules( array $off, array $site, ?array $builtin_types = null ): array {
		$out = array();
		foreach ( self::BUILTIN as $id => $r ) {
			$out[] = array(
				'id'        => $id,
				'text'      => $r['text'],
				'kind'      => $r['kind'],
				'fields'    => $r['fields'],
				'post_type' => '',
				// 初期のルールを当てる投稿タイプ（0.9.58。null はどれにも）。
				'types'     => $builtin_types,
				'status'    => in_array( $id, $off, true ) ? 'off' : 'active',
				'origin'    => 'builtin',
				'posts'     => 0,
			);
		}
		foreach ( $site as $r ) {
			$out[] = array(
				'id'        => (string) ( $r['id'] ?? '' ),
				'text'      => (string) ( $r['text'] ?? '' ),
				'kind'      => isset( self::KINDS[ $r['kind'] ?? '' ] ) ? (string) $r['kind'] : 'other',
				'fields'    => array_values( array_map( 'strval', is_array( $r['fields'] ?? null ) ? $r['fields'] : array() ) ),
				'post_type' => (string) ( $r['post_type'] ?? '' ),
				// 0.9.60 までの「候補」は、記録したときから有効にする形に合わせて有効として扱う（0.9.61）。
				'status'    => 'candidate' === (string) ( $r['status'] ?? 'active' ) ? 'active' : (string) ( $r['status'] ?? 'active' ),
				'origin'    => (string) ( $r['origin'] ?? 'ai' ),
				'posts'     => count( is_array( $r['posts'] ?? null ) ? $r['posts'] : array() ),
			);
		}
		return $out;
	}

	/** @return list<array<string,mixed>> 全部のルール（初期・サイト）。 */
	public static function all(): array {
		$s = self::get();
		return self::merge_rules( $s['off'], $s['rules'], function_exists( 'get_post_types' ) ? self::builtin_types( \ShipContentMcp\Content\PostTypes::allowed() ) : null );
	}

	/**
	 * AI に渡すルールを、関係の深い順に、字数の上限まで選ぶ（WordPress を使わない）。
	 *
	 * 順番：その欄に関係するルール → サイトで採用したルール（別々の記事で多く出た順）→ 初期のルール（決めた順）。
	 *
	 * @param list<array<string,mixed>> $rules merge_rules の形
	 * @return array{rules:list<array{id:string,kind:string,text:string}>,omitted:int,chars:int}
	 */
	public static function select( array $rules, string $post_type, int $budget, string $field = '', string $kind = '' ): array {
		$cands = array();
		foreach ( $rules as $i => $r ) {
			if ( 'active' !== $r['status'] ) {
				continue;
			}
			if ( '' !== $r['post_type'] && '' !== $post_type && $r['post_type'] !== $post_type ) {
				continue;
			}
			if ( is_array( $r['types'] ?? null ) && ( '' === $post_type || ! in_array( $post_type, $r['types'], true ) ) ) {
				continue;
			}
			if ( '' !== $kind && $r['kind'] !== $kind ) {
				continue;
			}
			$hit = false;
			if ( '' !== $field ) {
				foreach ( $r['fields'] as $w ) {
					if ( '' !== $w && false !== mb_strpos( $field, $w ) ) {
						$hit = true;
						break;
					}
				}
				// 欄を指定したときは、その欄の言葉が付いたルールと、どの欄にも当てはまるルールだけ。
				if ( ! $hit && array() !== $r['fields'] ) {
					continue;
				}
			}
			$score   = ( $hit ? 1000000 : 0 ) + ( 'builtin' !== $r['origin'] ? 100000 + 100 * (int) $r['posts'] : 0 ) - $i;
			$cands[] = array( $score, $r );
		}
		usort( $cands, static fn( $a, $b ) => $b[0] <=> $a[0] );
		$out     = array();
		$chars   = 0;
		$omitted = 0;
		foreach ( $cands as $c ) {
			$r   = $c[1];
			$len = mb_strlen( $r['text'] ) + 8; // id と区切りの分
			if ( $chars + $len > $budget ) {
				$omitted++;
				continue;
			}
			$chars += $len;
			$out[]  = array(
				'id'   => $r['id'],
				'kind' => $r['kind'],
				'text' => $r['text'],
			);
		}
		return array(
			'rules'   => $out,
			'omitted' => $omitted,
			'chars'   => $chars,
		);
	}

	/**
	 * 最初の返事で学んだルールに使える字数（WordPress を使わない）。制作方針などの字数を引いた残りで、BUDGET_FIRST まで。
	 */
	public static function first_budget( int $policy_chars ): int {
		return max( 0, min( self::BUDGET_FIRST, self::READ_TARGET - $policy_chars ) );
	}

	/**
	 * 返事に付ける形。
	 *
	 * @return array<string,mixed>
	 */
	public static function for_ai( string $post_type, int $budget, string $field = '', string $kind = '' ): array {
		$sel = self::select( self::all(), $post_type, $budget, $field, $kind );
		$out = array(
			'rules'  => $sel['rules'],
			'notice' => self::NOTICE,
		);
		if ( $sel['omitted'] > 0 ) {
			$out['omitted'] = $sel['omitted'] . '件は字数の上限で省きました。欄ごとのルールは get-learned-rules（field に欄の名前）で読めます。';
		}
		return $out;
	}

	/**
	 * 参考の記事を字数の上限に収める（WordPress を使わない）。fields は [{name, text}] の並び（References::parse の形）。
	 *
	 * @param list<array<string,mixed>> $items
	 * @return array{0:list<array<string,mixed>>,1:string}
	 */
	public static function fit_references( array $items, int $budget ): array {
		$size = static function ( array $it ): int {
			$n = mb_strlen( (string) ( $it['name'] ?? '' ) );
			foreach ( (array) ( $it['good'] ?? array() ) as $g ) {
				$n += mb_strlen( (string) $g );
			}
			foreach ( (array) ( $it['fields'] ?? array() ) as $f ) {
				$n += mb_strlen( (string) ( $f['name'] ?? '' ) ) + mb_strlen( (string) ( $f['text'] ?? '' ) );
			}
			return $n;
		};
		$out  = array();
		$used = 0;
		$left = array();
		$cut  = false;
		foreach ( $items as $it ) {
			$n = $size( $it );
			if ( $used + $n <= $budget ) {
				$out[] = $it;
				$used += $n;
				continue;
			}
			if ( array() === $out ) {
				// 1本目だけで上限を超える：欄を順に入れ、入りきらない欄の途中で切り、それより後ろの欄は返さない。
				$room = $budget - ( $n - array_sum( array_map( static fn( $f ) => mb_strlen( (string) ( $f['name'] ?? '' ) ) + mb_strlen( (string) ( $f['text'] ?? '' ) ), (array) ( $it['fields'] ?? array() ) ) ) );
				$keep = array();
				foreach ( (array) ( $it['fields'] ?? array() ) as $f ) {
					$len = mb_strlen( (string) ( $f['name'] ?? '' ) ) + mb_strlen( (string) ( $f['text'] ?? '' ) );
					if ( $len > $room ) {
						if ( $room > 50 ) {
							$f['text'] = mb_substr( (string) $f['text'], 0, $room - mb_strlen( (string) ( $f['name'] ?? '' ) ) ) . '…（字数の上限で切りました）';
							$keep[]    = $f;
						}
						break;
					}
					$keep[] = $f;
					$room  -= $len;
				}
				$it['fields'] = $keep;
				$out[]        = $it;
				$cut          = true;
				$used         = $budget;
				continue;
			}
			$left[] = (int) ( $it['n'] ?? 0 );
		}
		$note = $cut ? '参考の記事が長いので、1回に返す上限（' . $budget . '字）で後ろの欄を切りました。' : '';
		if ( array() !== $left ) {
			$note .= '字数の上限（' . $budget . '字）で、' . implode( '・', $left ) . '番は返していません。読むときは numbers に番号を1つだけ入れて呼んでください。';
		}
		return array( $out, $note );
	}

	// ---- 記録 --------------------------------------------------------------------

	/** 比べるための形（空白・句読点・記号を除く。WordPress を使わない）。 */
	public static function normalize( string $s ): string {
		$s = mb_strtolower( $s );
		return (string) preg_replace( '/[\s\p{P}\p{S}]+/u', '', $s );
	}

	/** 記事ごとの数字（字数・年数・金額・寸法など）があるか。「1つ」「1文」のような数え方は除く（WordPress を使わない）。 */
	public static function has_specific_number( string $s ): bool {
		return (bool) preg_match( '/[0-9０-９]{2,}|[0-9０-９]+\s*(字|文字|年|円|万|％|%|cm|mm|ｍ|m|㎡|坪|日|か月|ヶ月|行|枚|件|回)/u', $s );
	}

	/** lesson・ルールの文を整える（タグ・URL・改行を除き、上限で切る。WordPress を使わない）。 */
	public static function clean_lesson( string $s ): string {
		$s = strip_tags( $s );
		$s = (string) preg_replace( '#https?://\S+#u', '', $s );
		$s = (string) preg_replace( '/\s+/u', ' ', $s );
		return mb_substr( trim( $s ), 0, self::RULE_MAX );
	}

	private static function short( $v, int $max ): string {
		$v = is_string( $v ) ? $v : '';
		$v = (string) preg_replace( '/\s+/u', ' ', strip_tags( $v ) );
		return mb_substr( trim( $v ), 0, $max );
	}

	/**
	 * 直しを記録し、lesson をルールの候補にする（record-fix）。
	 *
	 * @param list<array<string,mixed>> $fixes
	 * @return array{recorded:list<array<string,mixed>>,warnings:list<string>}
	 */
	public static function record( string $post_type, int $post_id, int $user_id, array $fixes ): array {
		$s        = self::get();
		$rules    = self::merge_rules( $s['off'], $s['rules'] );
		$ids      = array_column( $rules, 'id' );
		$now      = time();
		$recorded = array();
		$warnings = array();
		foreach ( array_slice( $fixes, 0, self::FIXES_MAX ) as $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			$kind   = isset( self::KINDS[ $f['kind'] ?? '' ] ) ? (string) $f['kind'] : 'other';
			$field  = self::short( $f['field'] ?? '', 60 );
			$lesson = self::clean_lesson( is_string( $f['lesson'] ?? null ) ? $f['lesson'] : '' );
			$same   = is_string( $f['same_as'] ?? null ) ? $f['same_as'] : '';
			$entry  = array(
				'id'          => $s['next_log']++,
				'at'          => $now,
				'user'        => $user_id,
				'post_type'   => $post_type,
				'post_id'     => $post_id,
				'field'       => $field,
				'kind'        => $kind,
				'instruction' => self::short( $f['instruction'] ?? '', 200 ),
				'before'      => self::short( $f['before'] ?? '', 200 ),
				'after'       => self::short( $f['after'] ?? '', 200 ),
				'lesson'      => $lesson,
				'rule'        => '',
			);
			$rule_id = '';
			if ( '' !== $same && in_array( $same, $ids, true ) ) {
				$rule_id = $same;
			} elseif ( '' !== $lesson ) {
				// 同じ文の候補・ルールがあれば、それに数える。
				$n = self::normalize( $lesson );
				foreach ( $rules as $r ) {
					if ( self::normalize( $r['text'] ) === $n ) {
						$rule_id = $r['id'];
						break;
					}
				}
				if ( '' === $rule_id ) {
					$open = count( array_filter( $s['rules'], static fn( $r ) => 'rejected' !== ( $r['status'] ?? '' ) ) );
					if ( $open >= self::MAX_SITE_RULES ) {
						$warnings[] = 'ルールが上限（' . self::MAX_SITE_RULES . '件）に達しているので、lesson はルールにしませんでした（直しは記録しました）。サイト管理者に、古いルールの整理（止める・消す）を頼んでください。';
					} else {
						$rule_id      = 's' . $s['next_rule']++;
						$s['rules'][] = array(
							'id'         => $rule_id,
							'text'       => $lesson,
							'kind'       => $kind,
							'fields'     => array(),
							'post_type'  => $post_type,
							'status'     => 'active',
							'origin'     => 'ai',
							'posts'      => array(),
							'created'    => $now,
							'decided'    => $now,
							'decided_by' => $user_id,
						);
						$rules = self::merge_rules( $s['off'], $s['rules'] );
						$ids[] = $rule_id;
					}
				}
				if ( self::has_specific_number( $lesson ) ) {
					$warnings[] = 'lesson「' . mb_substr( $lesson, 0, 30 ) . '…」に数字があります。どの記事にも使える形（会社名・商品名・地名・数字なし）か見直してください。';
				}
			}
			// サイトのルールなら、この記事を数える（別々の記事の数。よく出る直しを管理画面で示す）。
			if ( '' !== $rule_id ) {
				foreach ( $s['rules'] as $k => $r ) {
					if ( ( $r['id'] ?? '' ) === $rule_id ) {
						$posts                   = is_array( $r['posts'] ?? null ) ? $r['posts'] : array();
						$posts[]                 = $post_id;
						$s['rules'][ $k ]['posts'] = array_values( array_slice( array_unique( $posts ), -50 ) );
					}
				}
			}
			$entry['rule'] = $rule_id;
			$s['log'][]    = $entry;
			$recorded[]    = array(
				'log_id' => $entry['id'],
				'rule'   => $rule_id,
			);
		}
		$s['log'] = array_slice( $s['log'], -self::LOG_MAX );
		self::put( $s );
		return array(
			'recorded' => $recorded,
			'warnings' => array_values( array_unique( $warnings ) ),
		);
	}

	// ---- 管理（サイト管理者） ------------------------------------------------------

	/**
	 * ルールの操作。approve・reject・off・on・delete・edit。
	 *
	 * @return bool 変えたか
	 */
	public static function act( string $id, string $action, int $user_id, string $text = '', ?string $kind = null, ?array $fields = null ): bool {
		$s = self::get();
		if ( isset( self::BUILTIN[ $id ] ) ) {
			// 初期のルールは、オン・オフだけ（文は書き換えない）。
			if ( 'off' === $action && ! in_array( $id, $s['off'], true ) ) {
				$s['off'][] = $id;
			} elseif ( 'on' === $action && in_array( $id, $s['off'], true ) ) {
				$s['off'] = array_values( array_diff( $s['off'], array( $id ) ) );
			} else {
				return false;
			}
			self::put( $s );
			return true;
		}
		foreach ( $s['rules'] as $k => $r ) {
			if ( ( $r['id'] ?? '' ) !== $id ) {
				continue;
			}
			if ( 'delete' === $action ) {
				unset( $s['rules'][ $k ] );
				$s['rules'] = array_values( $s['rules'] );
				self::put( $s );
				return true;
			}
			$status = array(
				'approve' => 'active',
				'on'      => 'active',
				'reject'  => 'rejected',
				'off'     => 'off',
			)[ $action ] ?? null;
			if ( null !== $status ) {
				$s['rules'][ $k ]['status'] = $status;
			}
			if ( '' !== trim( $text ) ) {
				$s['rules'][ $k ]['text'] = self::clean_lesson( $text );
			}
			if ( null !== $kind && isset( self::KINDS[ $kind ] ) ) {
				$s['rules'][ $k ]['kind'] = $kind;
			}
			if ( null !== $fields ) {
				$s['rules'][ $k ]['fields'] = array_values( array_filter( array_map( static fn( $w ) => mb_substr( trim( (string) $w ), 0, 20 ), $fields ) ) );
			}
			$s['rules'][ $k ]['decided']    = time();
			$s['rules'][ $k ]['decided_by'] = $user_id;
			self::put( $s );
			return true;
		}
		return false;
	}

	/** 管理者がルールを足す（採用済みで入る）。 */
	public static function add( string $text, string $kind, array $fields, string $post_type, int $user_id ): string {
		$text = self::clean_lesson( $text );
		if ( '' === $text ) {
			return '';
		}
		$s            = self::get();
		$id           = 's' . $s['next_rule']++;
		$s['rules'][] = array(
			'id'         => $id,
			'text'       => $text,
			'kind'       => isset( self::KINDS[ $kind ] ) ? $kind : 'other',
			'fields'     => array_values( array_filter( array_map( static fn( $w ) => mb_substr( trim( (string) $w ), 0, 20 ), $fields ) ) ),
			'post_type'  => sanitize_key( $post_type ),
			'status'     => 'active',
			'origin'     => 'admin',
			'posts'      => array(),
			'created'    => time(),
			'decided'    => time(),
			'decided_by' => $user_id,
		);
		self::put( $s );
		return $id;
	}

	/**
	 * サイトのルールを当てる投稿タイプを変える（0.9.60）。空はすべての投稿タイプ。初期のルールは変えない（当てる投稿タイプは set_builtin_types）。
	 */
	public static function set_post_type( string $id, string $post_type ): bool {
		$s = self::get();
		foreach ( $s['rules'] as $i => $r ) {
			if ( $r['id'] === $id ) {
				$pt = sanitize_key( $post_type );
				if ( $pt === (string) ( $r['post_type'] ?? '' ) ) {
					return false;
				}
				$s['rules'][ $i ]['post_type'] = $pt;
				self::put( $s );
				return true;
			}
		}
		return false;
	}

	/** 直しの記録を消す（ルールは残す）。 */
	public static function clear_log(): void {
		$s        = self::get();
		$s['log'] = array();
		self::put( $s );
	}

	/** 有効なルールの字数（管理画面の目安）。 */
	public static function active_chars( string $post_type = '' ): int {
		$n = 0;
		foreach ( self::all() as $r ) {
			if ( 'active' === $r['status'] && ( '' === $post_type || '' === $r['post_type'] || $r['post_type'] === $post_type ) ) {
				$n += mb_strlen( $r['text'] ) + 8;
			}
		}
		return $n;
	}
}
