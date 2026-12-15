<?php
/**
 * 制作方針を、チャットの AI から行ごとに直す（0.9.59）。
 *
 * - 制作担当者が「方針もこう変えて」と言ったときだけ使う（ツールの説明と手順に書く）。直しのたびに自動で書き換えない。
 * - 1回目（confirm_token なし）は保存せず、変わる行の前と後と確認の印（confirm_token）を返す。
 *   制作担当者が「それで」と言ったら、同じ changes と confirm_token で呼んで保存する。
 * - 直し方は行単位の3つだけ（add・replace・delete）。全文の置き換えはさせない（知らないうちに行が消えるのを防ぐ）。
 * - 保存は Policies::save（版が上がり、前の文は履歴に残る。管理画面から戻せる）。
 * - どこを直せるかは基本設定の ai_policy_edit（off・types・all。初期は types＝会社・サイト固有の情報と投稿タイプの方針）。
 *
 * このクラスの apply は WordPress を使わない（tests/php/policy_edit_test.php）。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Policy;

defined( 'ABSPATH' ) || exit;

final class PolicyEdit {

	public const SCOPES      = array( 'site_context', 'type', 'site' );
	public const OPS         = array( 'add', 'replace', 'delete' );
	public const MAX_CHANGES = 20;
	public const TEXT_MAX    = 1000;

	/** 基本設定 ai_policy_edit の値と、直せる場所。 */
	public const MODES = array(
		'off'   => array(),
		'types' => array( 'site_context', 'type' ),
		'all'   => array( 'site_context', 'type', 'site' ),
	);

	public static function allowed( string $mode, string $scope ): bool {
		return in_array( $scope, self::MODES[ $mode ] ?? array(), true );
	}

	/**
	 * 行ごとの直しを当てる。合わない指定は \InvalidArgumentException（message は AI 向けの日本語、details を code に入れない）。
	 *
	 * @param list<array<string,mixed>> $changes
	 * @return array{text:string,diff:list<array<string,mixed>>}
	 */
	public static function apply( string $text, array $changes, int $max_length ): array {
		if ( array() === $changes ) {
			throw new \InvalidArgumentException( 'changes が空です。' );
		}
		if ( count( $changes ) > self::MAX_CHANGES ) {
			throw new \InvalidArgumentException( '一度に直せるのは ' . self::MAX_CHANGES . ' か所までです。' );
		}
		$lines = '' === $text ? array() : explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $text ) );
		$diff  = array();
		foreach ( array_values( $changes ) as $i => $c ) {
			$n    = $i + 1;
			$op   = (string) ( $c['op'] ?? '' );
			$new  = self::norm_text( (string) ( $c['text'] ?? '' ) );
			$line = trim( (string) ( $c['line'] ?? '' ) );
			if ( ! in_array( $op, self::OPS, true ) ) {
				throw new \InvalidArgumentException( "{$n} 番目の op は add・replace・delete のどれかにしてください。" );
			}
			if ( 'delete' !== $op && '' === $new ) {
				throw new \InvalidArgumentException( "{$n} 番目の text が空です（消すときは op を delete に）。" );
			}
			if ( mb_strlen( $new ) > self::TEXT_MAX ) {
				throw new \InvalidArgumentException( "{$n} 番目の text が長すぎます（" . self::TEXT_MAX . ' 字まで）。' );
			}
			if ( 'add' === $op ) {
				$after = trim( (string) ( $c['after'] ?? '' ) );
				$at    = '' === $after ? count( $lines ) : self::find( $lines, $after, $n, 'after' ) + 1;
				array_splice( $lines, $at, 0, explode( "\n", $new ) );
				$diff[] = array(
					'op'           => 'add',
					'insert_after' => '' === $after ? '（いちばん最後）' : $after,
					'added'        => $new,
				);
				continue;
			}
			if ( '' === $line ) {
				throw new \InvalidArgumentException( "{$n} 番目の line に、直す行の文をそのまま入れてください。" );
			}
			$at     = self::find( $lines, $line, $n, 'line' );
			$before = $lines[ $at ];
			if ( 'delete' === $op ) {
				array_splice( $lines, $at, 1 );
				$diff[] = array(
					'op'     => 'delete',
					'before' => $before,
				);
			} else {
				array_splice( $lines, $at, 1, explode( "\n", $new ) );
				$diff[] = array(
					'op'     => 'replace',
					'before' => $before,
					'after'  => $new,
				);
			}
		}
		$out = trim( implode( "\n", $lines ) );
		if ( mb_strlen( $out ) > $max_length ) {
			throw new \InvalidArgumentException( '直した後の方針が ' . $max_length . ' 字を超えます（' . mb_strlen( $out ) . ' 字）。ほかの行を削るか、制作担当者に相談してください。' );
		}
		return array(
			'text' => $out,
			'diff' => $diff,
		);
	}

	/** 確認の印：今の版・場所・直しの中身が同じときだけ一致する。 */
	public static function token( int $revision, string $scope, string $post_type, array $changes ): string {
		return substr( hash( 'sha256', $revision . '|' . $scope . '|' . $post_type . '|' . json_encode( array_values( $changes ), JSON_UNESCAPED_UNICODE ) ), 0, 16 );
	}

	/**
	 * @param list<string> $lines
	 */
	private static function find( array $lines, string $target, int $n, string $key ): int {
		$hits = array();
		foreach ( $lines as $i => $l ) {
			if ( trim( $l ) === $target ) {
				$hits[] = $i;
			}
		}
		if ( 1 === count( $hits ) ) {
			return $hits[0];
		}
		if ( count( $hits ) > 1 ) {
			throw new \InvalidArgumentException( "{$n} 番目の {$key} と同じ行が " . count( $hits ) . ' 行あります。前後の行を足すなどして1行に決まる指定にしてください。' );
		}
		$near = array();
		$head = mb_substr( $target, 0, 8 );
		foreach ( $lines as $l ) {
			if ( '' !== trim( $l ) && ( false !== mb_strpos( $l, $head ) || false !== mb_strpos( $target, mb_substr( trim( $l ), 0, 8 ) ) ) ) {
				$near[] = mb_substr( trim( $l ), 0, 80 );
			}
			if ( count( $near ) >= 3 ) {
				break;
			}
		}
		throw new \InvalidArgumentException( "{$n} 番目の {$key} の行が方針にありません。get-creation-policy で読み直し、行の文を1字も変えずに入れてください。" . ( $near ? ' 近い行：' . implode( ' ／ ', $near ) : '' ) );
	}

	private static function norm_text( string $t ): string {
		return trim( str_replace( array( "\r\n", "\r" ), "\n", $t ) );
	}
}
