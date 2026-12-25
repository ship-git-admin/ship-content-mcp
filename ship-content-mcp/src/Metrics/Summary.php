<?php
/**
 * 計測の記録（Work）から、記事ごとの数字を計算する（0.9.67）。WordPress の関数は使わない。
 *
 * - 制作にかかった時間（目安）：同じトークンの呼び出しの間を足す。IDLE 秒以上空いたら離席とみなして数えない。
 *   人が読んでいる時間と AI が考えている時間は分けられない。
 *   方針・元の記事・写真など、記事の番号が付かない呼び出しの時間は、次に保存・見直しをした記事に入れる。
 * - やり取りの往復（目安）：下書きができた後、ROUND_GAP 秒以上空いてからの保存、または直しの記録（record-fix）が付いた保存を1往復と数える。
 *   AI が自分で見直して続けて保存した分は数えない。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Metrics;

defined( 'ABSPATH' ) || exit;

final class Summary {

	public const IDLE      = 900;
	public const ROUND_GAP = 300;

	/** MCP の外の出来事（時間には入れない）。 */
	private const OUTSIDE = array( 'outside', 'publish' );

	/**
	 * @param list<array<string,mixed>> $rows Work::rows()（古い順）
	 * @return array<int,array<string,mixed>> 投稿 ID ごと（この版から後に MCP で作った記事だけ。作った順）
	 */
	public static function articles( array $rows ): array {
		$out     = array();
		$streams = array();
		foreach ( $rows as $r ) {
			$at    = (int) $r['at'];
			$id    = (int) $r['post_id'];
			$event = (string) $r['event'];
			if ( ! in_array( $event, self::OUTSIDE, true ) ) {
				$key = (string) $r['key_id'];
				$s   = $streams[ $key ] ?? array(
					'at'      => $at,
					'pending' => 0,
					'seen'    => array(),
					'last'    => 0,
				);
				$gap = max( 0, $at - $s['at'] );
				if ( $gap < self::IDLE ) {
					$s['pending'] += $gap;
				} else {
					$s['seen'] = array();
					$s['last'] = 0;
					if ( 'list-post-types' === $event ) {
						$s['pending'] = 0; // 新しい会話。前の会話の残りは入れない。
					}
				}
				$s['at'] = $at;
				if ( 'create-draft' === $event && $id > 0 && ! isset( $out[ $id ] ) ) {
					$out[ $id ] = array(
						'post_id'       => $id,
						'user_id'       => (int) $r['user_id'],
						'key_id'        => $key,
						'created'       => $at,
						'draft_seconds' => $s['pending'],
						'seconds'       => 0,
						'saves'         => 0,
						'rounds'        => 0,
						'fixes'         => 0,
						'outside'       => 0,
						'outside_times' => 0,
						'first_verdict' => '',
						'verdict'       => '',
						'published'     => 0,
						'mixed'         => false,
						'_last'         => $at,
						'_counted'      => true,
					);
				}
				if ( $id > 0 ) {
					if ( isset( $out[ $id ] ) ) {
						$out[ $id ]['seconds'] += $s['pending'];
					}
					$s['pending'] = 0;
					if ( $s['last'] !== $id && isset( $s['seen'][ $id ] ) ) {
						// 同じトークンで、続けて別の記事と行き来している：時間が混ざる。
						foreach ( array( $id, $s['last'] ) as $m ) {
							if ( isset( $out[ $m ] ) ) {
								$out[ $m ]['mixed'] = true;
							}
						}
					}
					$s['seen'][ $id ] = true;
					$s['last']        = $id;
				}
				$streams[ $key ] = $s;
			}
			if ( ! isset( $out[ $id ] ) ) {
				continue;
			}
			$a = &$out[ $id ];
			switch ( $event ) {
				case 'update-draft':
					++$a['saves'];
					$a['_counted'] = $at - $a['_last'] >= self::ROUND_GAP;
					$a['rounds']  += $a['_counted'] ? 1 : 0;
					break;
				case 'record-fix':
					$a['fixes'] += (int) $r['n'];
					if ( ! $a['_counted'] ) {
						++$a['rounds'];
						$a['_counted'] = true;
					}
					break;
				case 'record-verdict':
					$a['verdict'] = (string) $r['detail'];
					if ( '' === $a['first_verdict'] ) {
						$a['first_verdict'] = $a['verdict'];
					}
					break;
				case 'outside':
					$a['outside'] += (int) $r['n'];
					++$a['outside_times'];
					break;
				case 'publish':
					$a['published'] = 0 === $a['published'] ? $at : $a['published'];
					break;
			}
			if ( ! in_array( $event, self::OUTSIDE, true ) ) {
				$a['_last'] = $at;
			}
			unset( $a );
		}
		foreach ( $out as &$a ) {
			unset( $a['_last'], $a['_counted'] );
		}
		return $out;
	}

	/**
	 * 月ごとの平均（時間は、ほかの記事と混ざったものを除く）。
	 *
	 * @param array<int,array<string,mixed>> $articles
	 * @param callable                       $month function(int $time): string
	 * @return array<string,array<string,mixed>>
	 */
	public static function months( array $articles, callable $month ): array {
		$g = array();
		foreach ( $articles as $a ) {
			$g[ $month( (int) $a['created'] ) ][] = $a;
		}
		krsort( $g );
		$avg = static fn( array $v ) => array() === $v ? null : array_sum( $v ) / count( $v );
		$out = array();
		foreach ( $g as $m => $list ) {
			$verdicts = array( 'as_is' => 0, 'minor' => 0, 'major' => 0 );
			foreach ( $list as $a ) {
				if ( isset( $verdicts[ $a['first_verdict'] ] ) ) {
					++$verdicts[ $a['first_verdict'] ];
				}
			}
			$out[ $m ] = array(
				'count'      => count( $list ),
				'seconds'    => $avg( array_column( array_filter( $list, static fn( $a ) => ! $a['mixed'] ), 'seconds' ) ),
				'rounds'     => $avg( array_column( $list, 'rounds' ) ),
				'no_outside' => count( array_filter( $list, static fn( $a ) => 0 === $a['outside'] ) ),
				'verdicts'   => $verdicts,
			);
		}
		return $out;
	}
}
