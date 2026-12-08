<?php
/**
 * 誰でも開ける http・https の URL を読む（写真の取り込み・元の記事の読み込み。0.9.36 で import-image-url から分けた）。
 *
 * - WordPress の wp_safe_remote_get で読む（このサーバーの中・内側のネットワークの宛先・変わったポートは断る。転送先も同じく確かめる）。
 * - 読む大きさに上限を付ける。URL にユーザー名・パスワードが入ったものは断る。
 * - 誤りの記録には URL のホスト名だけを残す（URL に鍵が入っていることがあるため）。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Media;

use ShipContentMcp\Core\DomainError;

defined( 'ABSPATH' ) || exit;

final class RemoteFetch {

	/**
	 * URL の形を確かめる（読む前）。
	 *
	 * @return array{url:string,host:string,parts:array<string,mixed>}
	 * @throws DomainError
	 */
	public static function check_url( string $url, string $code = 'MEDIA-003' ): array {
		$url    = trim( $url );
		$parts  = wp_parse_url( $url );
		$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
		$host   = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || isset( $parts['user'] ) || isset( $parts['pass'] ) || false === wp_http_validate_url( $url ) ) {
			throw new DomainError( $code, 'url not allowed: ' . $host, false, '読めない URL です（誰でも開ける http・https の URL だけ。このサーバーの中や社内のネットワークの宛先は読みません）' );
		}
		return array(
			'url'   => $url,
			'host'  => $host,
			'parts' => (array) $parts,
		);
	}

	/**
	 * URL を読む。
	 *
	 * @return array{body:string,host:string,parts:array<string,mixed>,content_type:string,final_url:string}
	 * @throws DomainError
	 */
	public static function get( string $url, int $max_bytes, string $accept, string $code = 'MEDIA-003', int $timeout = 20 ): array {
		$c   = self::check_url( $url, $code );
		$res = wp_safe_remote_get(
			$c['url'],
			array(
				'timeout'             => $timeout,
				'redirection'         => 3,
				'limit_response_size' => $max_bytes + 1,
				'user-agent'          => 'ShipContentMCP/' . SHIP_CONTENT_MCP_VERSION . '; ' . home_url( '/' ),
				'headers'             => array( 'Accept' => $accept ),
			)
		);
		if ( is_wp_error( $res ) ) {
			throw new DomainError( $code, 'fetch failed (' . $c['host'] . '): ' . $res->get_error_code(), true, 'URL を読めませんでした（' . $res->get_error_code() . '）' );
		}
		$status = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $status ) {
			throw new DomainError( $code, 'fetch http ' . $status . ' (' . $c['host'] . ')', 429 === $status || $status >= 500, 'URL が ' . $status . ' を返しました' . ( in_array( $status, array( 401, 403 ), true ) ? '（ログインが要る URL は読めません）' : '' ) );
		}
		$body = (string) wp_remote_retrieve_body( $res );
		if ( '' === $body || strlen( $body ) > $max_bytes ) {
			throw new DomainError( $code, 'size out of range: ' . strlen( $body ) . ' (' . $c['host'] . ')', false, '中身が空か、大きすぎます（上限 ' . (int) ceil( $max_bytes / 1048576 ) . 'MB）' );
		}
		$final = $c['url'];
		$hdr   = wp_remote_retrieve_header( $res, 'content-location' );
		if ( is_string( $hdr ) && '' !== $hdr && preg_match( '#^https?://#i', $hdr ) ) {
			$final = $hdr;
		}
		return array(
			'body'         => $body,
			'host'         => $c['host'],
			'parts'        => $c['parts'],
			'content_type' => strtolower( (string) wp_remote_retrieve_header( $res, 'content-type' ) ),
			'final_url'    => $final,
		);
	}
}
