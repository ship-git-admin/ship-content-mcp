<?php
/**
 * 1回のツールの返事に、画像を2枚以上入れる（view-photo の area=check。0.9.36）。
 *
 * MCP Adapter は、1つのツールの返事を画像1枚の内容にしか組み立てない。そこで、1枚目の画像の _meta に印を付けて返し、
 * WordPress の REST の返事（rest_post_dispatch）で、その画像のすぐ後ろに残りの画像を足す。
 * 同じ PHP の処理の中だけで受け渡す（ファイル・DB に残さない）。足せなかった画像は返事に入らない。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\MCP;

use ShipContentMcp\Core\Consts;

defined( 'ABSPATH' ) || exit;

final class MoreImages {

	/** 1枚目の画像の _meta に付ける印の名前。 */
	public const KEY = 'ship-content/more-images';

	/** @var array<string,list<string>> 印 → 足す画像（JPEG のバイト列） */
	private static array $sets = array();

	public static function hooks(): void {
		add_filter( 'rest_post_dispatch', array( self::class, 'expand' ), 20, 3 );
	}

	/**
	 * 足す画像を預けて、印を返す。
	 *
	 * @param list<string> $images
	 */
	public static function put( array $images ): string {
		$token                  = bin2hex( random_bytes( 8 ) );
		self::$sets[ $token ] = $images;
		return $token;
	}

	/**
	 * MCP の入口の返事で、印の付いた画像の後ろに預けた画像を足す。
	 *
	 * @param mixed $result \WP_HTTP_Response など
	 * @param mixed $server
	 * @param mixed $request \WP_REST_Request
	 * @return mixed
	 */
	public static function expand( $result, $server, $request ) {
		if ( array() === self::$sets || ! $result instanceof \WP_HTTP_Response || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}
		if ( Consts::REST_ROUTE !== '/' . trim( (string) $request->get_route(), '/' ) ) {
			return $result;
		}
		$data = self::plain( $result->get_data() );
		if ( is_array( $data ) && array_is_list( $data ) ) {
			foreach ( $data as $i => $one ) {
				$data[ $i ] = self::one( $one );
			}
		} else {
			$data = self::one( $data );
		}
		$result->set_data( $data );
		self::$sets = array();
		return $result;
	}

	/**
	 * JSON-RPC の返事1つ（配列でも物でも）を直す。
	 *
	 * @param mixed $resp
	 * @return mixed
	 */
	private static function one( $resp ) {
		$res = self::get( $resp, 'result' );
		if ( null === $res ) {
			return $resp;
		}
		$content = self::get( $res, 'content' );
		if ( ! is_array( $content ) ) {
			return $resp;
		}
		$out     = array();
		$changed = false;
		foreach ( $content as $block ) {
			$meta  = self::get( $block, '_meta' );
			$token = null === $meta ? null : self::get( $meta, self::KEY );
			if ( ! is_string( $token ) || ! isset( self::$sets[ $token ] ) ) {
				$out[] = $block;
				continue;
			}
			$meta = self::without( $meta, self::KEY );
			if ( self::is_empty( $meta ) ) {
				$block = self::without( $block, '_meta' );
			} else {
				$block = self::with( $block, '_meta', $meta );
			}
			$out[] = $block;
			foreach ( self::$sets[ $token ] as $jpeg ) {
				$out[] = array(
					'type'     => 'image',
					'data'     => base64_encode( $jpeg ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'mimeType' => 'image/jpeg',
				);
			}
			unset( self::$sets[ $token ] );
			$changed = true;
		}
		if ( ! $changed ) {
			return $resp;
		}
		return self::with( $resp, 'result', self::with( $res, 'content', $out ) );
	}

	/**
	 * MCP Adapter の返事は、中が JsonSerializable の物（Record）のことがあるので、配列か stdClass にほどく。
	 *
	 * @param mixed $v
	 * @return mixed
	 */
	private static function plain( $v ) {
		for ( $i = 0; $i < 4 && $v instanceof \JsonSerializable; $i++ ) {
			$v = $v->jsonSerialize();
		}
		return $v;
	}

	/**
	 * @param mixed $v
	 * @return mixed
	 */
	private static function get( $v, string $k ) {
		$v = self::plain( $v );
		if ( is_array( $v ) ) {
			return $v[ $k ] ?? null;
		}
		if ( is_object( $v ) ) {
			return $v->{$k} ?? null;
		}
		return null;
	}

	/**
	 * @param mixed $v
	 * @param mixed $val
	 * @return mixed
	 */
	private static function with( $v, string $k, $val ) {
		$v = self::plain( $v );
		if ( is_array( $v ) ) {
			$v[ $k ] = $val;
		} elseif ( is_object( $v ) ) {
			$v       = clone $v;
			$v->{$k} = $val;
		}
		return $v;
	}

	/**
	 * @param mixed $v
	 * @return mixed
	 */
	private static function without( $v, string $k ) {
		$v = self::plain( $v );
		if ( is_array( $v ) ) {
			unset( $v[ $k ] );
		} elseif ( is_object( $v ) ) {
			$v = clone $v;
			unset( $v->{$k} );
		}
		return $v;
	}

	/**
	 * @param mixed $v
	 */
	private static function is_empty( $v ): bool {
		$v = self::plain( $v );
		return ( is_array( $v ) && array() === $v ) || ( is_object( $v ) && array() === get_object_vars( $v ) );
	}
}
