<?php
/**
 * つなぎ方の表示に使う値（入口の URL の確かめ・短い名前・Basic 認証の形・AI ごとの設定の例）。0.9.36 で接続コードから分けた。
 *
 * つなぎ方はトークン（X-Ship-MCP-Token ヘッダー）と、Claude デスクトップアプリの拡張機能（中身はトークンで送る中継プログラム）だけ。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Security;

defined( 'ABSPATH' ) || exit;

final class ConnectionInfo {

	/**
	 * 入口の URL から、短い英字の名前を作る（例：https://www.example.co.jp/… → example）。AI に登録する名前・拡張機能の名前に使う。
	 */
	public static function default_name( string $url ): string {
		$host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$host  = (string) preg_replace( '/^www\./', '', $host );
		$parts = explode( '.', $host );
		$label = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $parts[0] ?? '' ), '-' );
		$label = substr( $label, 0, 40 );
		return '' === $label ? 'site' : $label;
	}

	/**
	 * 入口の URL を確かめる。管理者は、スキーム・ホスト・ポートだけ変えてよい（HTTPS の入口を渡すため）。パスとクエリは入口と同じであること。
	 *
	 * @return string 確かめた URL（違っていれば ''）
	 */
	public static function normalize_url( string $url, string $endpoint ): string {
		$url = trim( $url );
		$p   = wp_parse_url( $url );
		$e   = wp_parse_url( $endpoint );
		if ( ! is_array( $p ) || ! is_array( $e ) ) {
			return '';
		}
		if ( ! in_array( strtolower( (string) ( $p['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return '';
		}
		if ( isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['fragment'] ) || '' === (string) ( $p['host'] ?? '' ) ) {
			return '';
		}
		if ( (string) ( $p['path'] ?? '' ) !== (string) ( $e['path'] ?? '' ) || (string) ( $p['query'] ?? '' ) !== (string) ( $e['query'] ?? '' ) ) {
			return '';
		}
		return $url;
	}

	public static function valid_basic_auth( string $v ): bool {
		return '' === $v || ( str_contains( $v, ':' ) && 1 !== preg_match( '/[\x00-\x1f]/', $v ) && strlen( $v ) <= 256 );
	}

	/**
	 * トークンでつなぐための、AI ごとの設定（そのまま貼れる形）。WordPress に依存しない（試験からも使う）。
	 *
	 * - claude_code：ターミナルに貼って実行する1行（Claude Code）
	 * - codex：~/.codex/config.toml に足す行（Codex の CLI・IDE。ChatGPT のアプリの画面から足しても同じファイルに入る）
	 * - antigravity：~/.gemini/config/mcp_config.json の形（Antigravity。キーは serverUrl と headers）
	 * - antigravity_cli：Antigravity の CLI（agy）で登録する1行（同じ mcp_config.json に入るので、アプリ・IDE でも使える）
	 * - json：mcpServers の形（Cursor など）
	 *
	 * @return array{claude_code:string,codex:string,antigravity:string,antigravity_cli:string,json:string}
	 */
	public static function client_configs( string $name, string $url, string $token, string $basic_auth ): array {
		$headers = array( 'X-Ship-MCP-Token' => $token );
		if ( '' !== $basic_auth ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( $basic_auth );
		}
		$q      = static fn( string $v ): string => "'" . str_replace( "'", "'\\''", $v ) . "'";
		$claude = 'claude mcp add --transport http --scope user ' . $q( $name ) . ' ' . $q( $url );
		$agy_h  = '';
		$pairs  = array();
		foreach ( $headers as $k => $v ) {
			$claude .= ' --header ' . $q( $k . ': ' . $v );
			$agy_h  .= ' -H ' . $q( $k . ': ' . $v );
			$pairs[] = json_encode( $k, JSON_UNESCAPED_SLASHES ) . ' = ' . json_encode( $v, JSON_UNESCAPED_SLASHES );
		}
		$codex = '[mcp_servers.' . $name . "]\nurl = " . json_encode( $url, JSON_UNESCAPED_SLASHES ) . "\nhttp_headers = { " . implode( ', ', $pairs ) . ' }';
		$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		$agy   = (string) json_encode(
			array(
				'mcpServers' => array(
					$name => array(
						'serverUrl' => $url,
						'headers'   => $headers,
					),
				),
			),
			$flags
		);
		$json  = (string) json_encode(
			array(
				'mcpServers' => array(
					$name => array(
						'type'    => 'http',
						'url'     => $url,
						'headers' => $headers,
					),
				),
			),
			$flags
		);
		return array(
			'claude_code'     => $claude,
			'codex'           => $codex,
			'antigravity'     => $agy,
			// agy の CLI は、フラグを名前より前に置く（後ろに置くと断られる。1.5.25 で確かめた）。
			'antigravity_cli' => 'agy mcp add' . $agy_h . ' ' . $q( $name ) . ' ' . $q( $url ),
			'json'            => $json,
		);
	}
}
