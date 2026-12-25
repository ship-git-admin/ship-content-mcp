<?php
/**
 * 記事ごとの計測のもとになる記録（0.9.67）。
 *
 * - MCP のツールが呼ばれた時刻・記事・トークン、MCP の外（管理画面など）で変わった欄の数、公開した時刻、制作担当者の判定だけを残す。
 *   本文・指示の文・IP は書かない。
 * - 操作の記録（log）は90日で消えるので、別の表（work）に2年残す。
 * - 数字の計算は Summary、見せるのは Viewer（管理画面の「計測」タブ）。AI には数字を返さない。
 * - 計測に失敗しても、記事の保存は止めない。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Metrics;

use ShipContentMcp\Core\Installer;
use ShipContentMcp\Security\RequestContext;

defined( 'ABSPATH' ) || exit;

final class Work {

	public const KEEP_DAYS = 730;

	/** AI が最後に保存したときの、欄ごとの値の印（MCP の外で変わった欄を数えるため）。 */
	public const META_STATE = '_ship_content_mcp_saved_state';

	/** 制作担当者の判定。 */
	public const VERDICTS = array(
		'as_is' => 'そのまま出せる',
		'minor' => '少し直せば出せる',
		'major' => '大きく直す必要がある',
	);

	private const PURGE_OPTION = 'ship_content_mcp_work_purged';

	/** @var array<int,true> この要求の中で保存された投稿 */
	private static array $touched = array();

	public static function hooks(): void {
		add_action( 'save_post', array( self::class, 'on_save' ), 9999, 2 );
		add_action( 'transition_post_status', array( self::class, 'on_status' ), 10, 3 );
	}

	// ---- MCP のツール ---------------------------------------------------------

	/** update-draft の前：前に AI が保存した後、MCP の外で変わった欄を数えておく。 */
	public static function before( string $tool, int $post_id ): void {
		if ( 'update-draft' === self::short( $tool ) && $post_id > 0 && RequestContext::in_mcp_dispatch() ) {
			self::sync( $post_id );
		}
	}

	/**
	 * ツールが終わったとき。
	 *
	 * @param array<string,mixed> $data ツールの返事の data
	 */
	public static function after( string $tool, int $post_id, bool $ok, array $data = array() ): void {
		if ( ! RequestContext::in_mcp_dispatch() || RequestContext::is_cli() ) {
			return;
		}
		$name = self::short( $tool );
		if ( ! empty( $data['idempotent_replay'] ) ) {
			$name = 'replay';
		}
		$own = in_array( $name, array( 'create-draft', 'update-draft', 'review-draft', 'record-fix', 'record-verdict' ), true );
		$n   = 'record-fix' === $name && is_array( $data['recorded'] ?? null ) ? count( $data['recorded'] ) : 0;
		self::write( $ok ? $name : 'error', $own ? $post_id : 0, $n, 'record-verdict' === $name && $ok ? (string) ( $data['verdict'] ?? '' ) : '' );
		if ( $ok && in_array( $name, array( 'create-draft', 'update-draft' ), true ) && $post_id > 0 ) {
			self::save_state( $post_id );
		}
	}

	// ---- MCP の外の変更 ---------------------------------------------------------

	/**
	 * @param \WP_Post $post
	 */
	public static function on_save( int $post_id, $post ): void {
		if ( RequestContext::in_mcp_dispatch() || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || 'trash' === $post->post_status ) {
			return;
		}
		if ( array() === self::$touched ) {
			// 入力欄（ACF）の値まで全部保存された後に比べる。
			add_action( 'shutdown', array( self::class, 'on_shutdown' ) );
		}
		self::$touched[ $post_id ] = true;
	}

	public static function on_shutdown(): void {
		foreach ( array_keys( self::$touched ) as $id ) {
			self::sync( $id );
		}
		self::$touched = array();
	}

	/**
	 * @param string   $new
	 * @param string   $old
	 * @param \WP_Post $post
	 */
	public static function on_status( $new, $old, $post ): void {
		if ( 'publish' === $new && 'publish' !== $old && '' !== (string) get_post_meta( $post->ID, self::META_STATE, true ) ) {
			self::write( 'publish', (int) $post->ID );
		}
	}

	/** 前に AI が保存した値と比べ、変わった欄があれば1件残して、比べるもとを今の値にする。 */
	public static function sync( int $post_id ): int {
		$old = json_decode( (string) get_post_meta( $post_id, self::META_STATE, true ), true );
		if ( ! is_array( $old ) ) {
			return 0;
		}
		$new     = self::state( $post_id );
		$changed = self::changed( $old, $new );
		if ( array() !== $changed ) {
			self::write( 'outside', $post_id, count( $changed ) );
			self::put_state( $post_id, $new );
		}
		return count( $changed );
	}

	/**
	 * 変わった欄の名前（どちらかにしかない欄は、値が空でなければ変わったとみなす。state() は空の欄を入れない）。
	 *
	 * @param array<string,string> $old
	 * @param array<string,string> $new
	 * @return list<string>
	 */
	public static function changed( array $old, array $new ): array {
		$out = array();
		foreach ( array_keys( $old + $new ) as $k ) {
			if ( ( $old[ $k ] ?? '' ) !== ( $new[ $k ] ?? '' ) ) {
				$out[] = (string) $k;
			}
		}
		return $out;
	}

	/** 値の印（空・0 は空文字。改行の違いは同じとみなす）。 */
	public static function mark( $value ): string {
		$v = is_scalar( $value ) || null === $value ? (string) $value : (string) wp_json_encode( $value );
		$v = trim( str_replace( array( "\r\n", "\r" ), "\n", $v ) );
		return in_array( $v, array( '', '0', '[]', 'a:0:{}' ), true ) ? '' : hash( 'crc32b', $v );
	}

	/**
	 * @return array<string,string>
	 */
	private static function state( int $post_id ): array {
		wp_cache_delete( $post_id, 'post_meta' );
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		$all  = get_post_meta( $post_id );
		if ( ! $post || ! is_array( $all ) ) {
			return array();
		}
		$out = array(
			'post_title'    => self::mark( $post->post_title ),
			'post_content'  => self::mark( $post->post_content ),
			'_thumbnail_id' => self::mark( $all['_thumbnail_id'][0] ?? '' ),
		);
		foreach ( $all as $k => $v ) {
			// ACF の欄だけ（「_欄の名前」に field key が入っている）。閲覧数など、ほかのプラグインの値は数えない。
			if ( '_' !== substr( (string) $k, 0, 1 ) && 0 === strpos( (string) ( $all[ '_' . $k ][0] ?? '' ), 'field_' ) ) {
				$out[ $k ] = self::mark( $v[0] ?? '' );
			}
		}
		return array_filter( $out, static fn( $m ) => '' !== $m );
	}

	private static function save_state( int $post_id ): void {
		self::put_state( $post_id, self::state( $post_id ) );
	}

	/**
	 * @param array<string,string> $state
	 */
	private static function put_state( int $post_id, array $state ): void {
		update_post_meta( $post_id, self::META_STATE, wp_slash( (string) wp_json_encode( $state, JSON_UNESCAPED_UNICODE ) ) );
	}

	// ---- 表 -------------------------------------------------------------------

	private static function write( string $event, int $post_id, int $n = 0, string $detail = '' ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Installer::table( 'work' ),
			array(
				'at'      => time(),
				'post_id' => $post_id,
				'user_id' => get_current_user_id(),
				'key_id'  => substr( RequestContext::key_id(), 0, 40 ),
				'event'   => substr( $event, 0, 40 ),
				'n'       => $n,
				'detail'  => substr( $detail, 0, 40 ),
			)
		);
		if ( time() - (int) get_option( self::PURGE_OPTION, 0 ) > DAY_IN_SECONDS ) {
			update_option( self::PURGE_OPTION, time(), false );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Installer::table( 'work' ) . ' WHERE at < %d', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * @return list<array<string,mixed>> 古い順
	 */
	public static function rows(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT id,at,post_id,user_id,key_id,event,n,detail FROM ' . Installer::table( 'work' ) . ' ORDER BY id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		return is_array( $rows ) ? $rows : array();
	}

	/** 数え直す（コピーして作ったサイトで、コピー元の記録を消すときなど）。 */
	public static function reset(): int {
		global $wpdb;
		return (int) $wpdb->query( 'DELETE FROM ' . Installer::table( 'work' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	private static function short( string $tool ): string {
		return (string) preg_replace( '#^.*/#', '', $tool );
	}
}
