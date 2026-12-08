<?php
/**
 * OAuth 2.1（MCP の標準の認可）：制作担当者は AI に入口の URL を教えるだけ。AI がブラウザを開き、制作担当者はサイトの画面に招待コードを入れて「許可」を押す。
 *
 * - 招待コード：管理者が発行する（1回だけ・初期 7日）。サイトには SHA-256 だけを置く（鍵の表の public_key に inv: を付けて）。
 * - 許可すると、その行が「OAuth の接続」になる（public_key は oau:、期限は初期 3か月）。止める・最後に使った日時は鍵の表のまま使う。
 * - AI の登録（Dynamic Client Registration）、認可コード（PKCE S256 だけ。10分・1回だけ）、アクセストークン（接続の期限まで）、
 *   更新トークン（接続の期限まで。使うたびに入れ替える）。トークン類は oauth_tokens の表に SHA-256 だけを置く。
 *   アクセストークンを接続の期限までにしたのは、トークンを延長しない AI のアプリ（Codex など）でも、許可した期間はつながるようにするため（0.9.4）。
 *   使うたびに接続（鍵の表の行）を確かめるので、管理者が止めればその場で使えなくなる。
 * - 戻り先は、このパソコンの中（127.0.0.1・localhost・[::1]）と、アプリ専用の形（cursor:// など）だけ。
 *   https の戻り先（Claude の Web 版など、AI の会社のサーバーからつなぐもの）は、設定で許したときだけ。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Security;

use ShipContentMcp\Core\Installer;
use ShipContentMcp\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class OAuth {

	public const INVITE_MARK    = 'inv:';
	public const GRANT_MARK     = 'oau:';
	public const ACCESS_PREFIX  = 'smcpo_';
	public const REFRESH_PREFIX = 'smcpr_';
	public const CODE_TTL       = 600;

	/** 招待コードの文字（見間違えやすい I・O・0・1 を使わない。32文字）。 */
	public const INVITE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	public const INVITE_LENGTH   = 20;

	/** 戻り先に使えないアプリ専用の形（ブラウザの中で動くもの・危ないもの）。 */
	private const BAD_SCHEMES = array( 'http', 'https', 'javascript', 'data', 'file', 'vbscript', 'about', 'blob', 'ftp', 'ws', 'wss', 'mailto', 'tel', 'sms', 'filesystem', 'view-source', 'chrome', 'intent' );

	/**
	 * パソコンの中で動く AI のアプリで、戻り先が https のページのもの（0.9.34）。戻り先 => アプリの名前。
	 *
	 * このページは、許可した後の認可コードを画面に出すだけで、制作担当者がそのコードを手元のアプリに貼る。
	 * 鍵の受け取りは手元のアプリが PKCE（アプリだけが持つ合言葉）で行い、AI の会社のサーバーからはつながない。
	 * そのため「Web 版の AI からの接続も許す」（oauth_remote_clients）がオフでも受け付ける（決まった URL だけ）。
	 * Antigravity（アプリ・IDE・CLI）は、AI の登録（DCR）でこの戻り先を名乗る（Google の資料と、Antigravity CLI 1.5 で確かめた）。
	 */
	public const LOCAL_APP_REDIRECTS = array(
		'https://antigravity.google/oauth-callback' => 'Antigravity',
	);

	// ---- 招待コード ------------------------------------------------------------

	public static function new_invite_code(): string {
		$raw  = random_bytes( self::INVITE_LENGTH );
		$code = '';
		for ( $i = 0; $i < self::INVITE_LENGTH; $i++ ) {
			$code .= self::INVITE_ALPHABET[ ord( $raw[ $i ] ) & 31 ];
		}
		return implode( '-', str_split( $code, 4 ) );
	}

	/** 入力された招待コードを比べる形にする（形が違えば ''）。 */
	public static function normalize_invite( string $input ): string {
		$s = strtoupper( (string) preg_replace( '/[\s\-‐－ー_]+/u', '', $input ) );
		if ( strlen( $s ) !== self::INVITE_LENGTH || strspn( $s, self::INVITE_ALPHABET ) !== self::INVITE_LENGTH ) {
			return '';
		}
		return $s;
	}

	public static function invite_hash( string $normalized ): string {
		return self::INVITE_MARK . base64_encode( hash( 'sha256', $normalized, true ) );
	}

	/** 鍵の表の行の種類：invite（招待コード）・oauth（OAuth の接続）・token（トークン）・key（端末の鍵）。 */
	public static function kind( array $row ): string {
		$pk = (string) ( $row['public_key'] ?? '' );
		if ( str_starts_with( $pk, self::INVITE_MARK ) ) {
			return 'invite';
		}
		if ( str_starts_with( $pk, self::GRANT_MARK ) ) {
			return 'oauth';
		}
		return str_starts_with( $pk, DeviceKeys::TOKEN_MARK ) ? 'token' : 'key';
	}

	public static function expired( array $row, ?int $now = null ): bool {
		$exp = (string) ( $row['expires_at'] ?? '' );
		if ( '' === $exp ) {
			return false;
		}
		return strtotime( $exp . ' UTC' ) <= ( $now ?? time() );
	}

	/** 接続の期限「無期限」の印（鍵の表の grant_days に入れる値。止めるか、公開の前に片付けるまで使える）。 */
	public const GRANT_UNLIMITED = 65535;

	/** 接続の期限の選択肢（日 => 表示。招待コードを発行するときに選ぶ。0.9.17）。 */
	public const GRANT_CHOICES = array(
		7                     => '1週間',
		30                    => '1か月（30日）',
		90                    => '3か月（90日）',
		180                   => '6か月（180日）',
		365                   => '1年（365日）',
		self::GRANT_UNLIMITED => '無期限（止めるまで）',
	);

	/** 無期限の接続のトークンの期限（秒。止めればその場で使えなくなる）。 */
	private const UNLIMITED_TOKEN_TTL = 315360000; // 3650 日

	/** 接続の期限の日数（0 や空は基本設定の値。1〜365 日か、無期限の印）。 */
	public static function grant_days( ?int $days = null ): int {
		$days = (int) ( $days ?? 0 );
		if ( self::GRANT_UNLIMITED === $days ) {
			return self::GRANT_UNLIMITED;
		}
		return max( 1, min( 365, $days > 0 ? $days : (int) Settings::get()['oauth_grant_days'] ) );
	}

	/**
	 * 発行の画面の選択肢（基本設定の値が選択肢にないときは、それも足す）。
	 *
	 * @return array<int,string>
	 */
	public static function grant_choices(): array {
		$out = self::GRANT_CHOICES;
		$def = self::grant_days();
		if ( ! isset( $out[ $def ] ) ) {
			$out[ $def ] = $def . '日';
			ksort( $out );
		}
		return $out;
	}

	/** 接続の期限の表示（例：3か月（90日）・無期限（止めるまで））。 */
	public static function grant_label( int $days ): string {
		return self::GRANT_CHOICES[ $days ] ?? ( $days . '日' );
	}

	/**
	 * 招待コードを発行する（コードはここでしか手に入らない）。
	 *
	 * @param int|null $days       招待コードを使える日数（空は基本設定）
	 * @param int|null $grant_days 許可したあと接続が使える日数（空は基本設定。0.9.17）
	 * @return array{key_id:string,code:string,expires_at:string,grant_days:int}
	 * @throws \InvalidArgumentException 登録できないとき
	 */
	public static function issue_invite( int $user_id, string $label, int $by, ?int $days = null, ?int $grant_days = null ): array {
		global $wpdb;
		$days    = max( 1, min( 90, $days ?? (int) Settings::get()['oauth_invite_days'] ) );
		$grant   = self::grant_days( $grant_days );
		$code    = self::new_invite_code();
		$key_id  = 'k' . bin2hex( random_bytes( 8 ) );
		$expires = gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );
		$ok      = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Installer::table( 'keys' ),
			array(
				'key_id'     => $key_id,
				'user_id'    => $user_id,
				'label'      => mb_substr( sanitize_text_field( '' === trim( $label ) ? '招待コード' : $label ), 0, 100 ),
				'public_key' => self::invite_hash( self::normalize_invite( $code ) ),
				'created_at' => current_time( 'mysql', true ),
				'created_by' => $by,
				'expires_at' => $expires,
				'grant_days' => $grant,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%d' )
		);
		if ( ! $ok ) {
			throw new \InvalidArgumentException( '招待コードを登録できませんでした（表が古い可能性があります。プラグインを一度無効にして有効にし直してください）' );
		}
		return array(
			'key_id'     => $key_id,
			'code'       => $code,
			'expires_at' => $expires,
			'grant_days' => $grant,
		);
	}

	/**
	 * 招待コードを使って、OAuth の接続にする（1回だけ。同時に2回押されても1回しか通らない）。
	 *
	 * @param array<string,mixed> $client
	 * @return array{key_id:string,user_id:int,expires:int}|string 成功、または失敗の理由
	 */
	public static function consume_invite( string $input, array $client ) {
		global $wpdb;
		$norm = self::normalize_invite( $input );
		if ( '' === $norm ) {
			return 'bad_format';
		}
		$t    = Installer::table( 'keys' );
		$hash = self::invite_hash( $norm );
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE public_key = %s", $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $row ) ) {
			return false !== get_transient( self::used_key( $hash ) ) ? 'used' : 'unknown';
		}
		if ( ! empty( $row['revoked_at'] ) ) {
			return 'revoked';
		}
		if ( self::expired( $row ) ) {
			return 'expired';
		}
		$user_id = (int) $row['user_id'];
		if ( $user_id <= 0 || ! get_userdata( $user_id ) || '' !== AccessGate::user_problem( $user_id ) ) {
			return 'user_not_allowed';
		}
		$days      = self::grant_days( (int) ( $row['grant_days'] ?? 0 ) ); // 発行のときに選んだ期間（0.9.16 までの招待コードは基本設定の値）。
		$unlimited = self::GRANT_UNLIMITED === $days;
		$expires   = $unlimited ? 0 : time() + $days * DAY_IN_SECONDS; // 無期限は 0（表の expires_at は空）。
		$filler    = self::GRANT_MARK . base64_encode( hash( 'sha256', random_bytes( 32 ), true ) );
		$client_nm = mb_substr( (string) ( $client['client_name'] ?? '' ), 0, 100 );
		$done      = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$unlimited
				? $wpdb->prepare(
					"UPDATE {$t} SET public_key = %s, expires_at = NULL, client = %s WHERE key_id = %s AND public_key = %s AND revoked_at IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$filler,
					$client_nm,
					(string) $row['key_id'],
					$hash
				)
				: $wpdb->prepare(
					"UPDATE {$t} SET public_key = %s, expires_at = %s, client = %s WHERE key_id = %s AND public_key = %s AND revoked_at IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$filler,
					gmdate( 'Y-m-d H:i:s', $expires ),
					$client_nm,
					(string) $row['key_id'],
					$hash
				)
		);
		if ( 1 !== (int) $done ) {
			return 'used';
		}
		set_transient( self::used_key( $hash ), 1, 90 * DAY_IN_SECONDS ); // 「使用済み」と案内するためだけ（コードそのものは残さない）。
		$wpdb->update( Installer::table( 'oauth_clients' ), array( 'used_at' => time() ), array( 'client_id' => (string) $client['client_id'] ), array( '%d' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array(
			'key_id'  => (string) $row['key_id'],
			'user_id' => $user_id,
			'expires' => $expires,
		);
	}

	// ---- AI（クライアント）の登録 -------------------------------------------------

	/** 戻り先がこのパソコンの中（ループバック）か。 */
	public static function is_loopback( string $uri ): bool {
		$p = wp_parse_url( $uri );
		if ( ! is_array( $p ) || 'http' !== strtolower( (string) ( $p['scheme'] ?? '' ) ) || isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['fragment'] ) ) {
			return false;
		}
		return in_array( strtolower( (string) ( $p['host'] ?? '' ) ), array( '127.0.0.1', 'localhost', '[::1]', '::1' ), true );
	}

	/** 戻り先が、認可コードを画面に出すアプリのページ（LOCAL_APP_REDIRECTS）なら、そのアプリの名前。違えば空。 */
	public static function local_app( string $uri ): string {
		return self::LOCAL_APP_REDIRECTS[ $uri ] ?? '';
	}

	/** 戻り先として受け付けるか。 */
	public static function valid_redirect( string $uri, bool $allow_remote ): bool {
		if ( '' === $uri || strlen( $uri ) > 500 || 1 === preg_match( '/[\s<>"\'\\\\]/', $uri ) ) {
			return false;
		}
		if ( self::is_loopback( $uri ) || '' !== self::local_app( $uri ) ) {
			return true;
		}
		if ( 1 !== preg_match( '#^([a-zA-Z][a-zA-Z0-9+.\-]*):#', $uri, $m ) || str_contains( $uri, '#' ) ) {
			return false;
		}
		$scheme = strtolower( $m[1] );
		if ( 'https' === $scheme ) {
			$p = wp_parse_url( $uri );
			return $allow_remote && is_array( $p ) && '' !== (string) ( $p['host'] ?? '' ) && ! isset( $p['user'] ) && ! isset( $p['pass'] );
		}
		return ! in_array( $scheme, self::BAD_SCHEMES, true );
	}

	/** 認可のときの戻り先が、登録した戻り先と合うか（ループバックはポートを問わない：RFC 8252 7.3）。 */
	public static function redirect_matches( string $given, array $registered ): bool {
		foreach ( $registered as $r ) {
			$r = (string) $r;
			if ( $given === $r ) {
				return true;
			}
			if ( self::is_loopback( $given ) && self::is_loopback( $r ) ) {
				$a = wp_parse_url( $given );
				$b = wp_parse_url( $r );
				if ( strtolower( (string) $a['host'] ) === strtolower( (string) $b['host'] ) && (string) ( $a['path'] ?? '' ) === (string) ( $b['path'] ?? '' ) && (string) ( $a['query'] ?? '' ) === (string) ( $b['query'] ?? '' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * AI を登録する（RFC 7591）。
	 *
	 * @param array<string,mixed> $meta
	 * @return array<string,mixed>|array{error:string,error_description:string}
	 */
	public static function register_client( array $meta ): array {
		global $wpdb;
		$allow_remote = (bool) Settings::get()['oauth_remote_clients'];
		$uris         = $meta['redirect_uris'] ?? null;
		if ( ! is_array( $uris ) || array() === $uris || count( $uris ) > 10 ) {
			return self::err( 'invalid_redirect_uri', 'redirect_uris が要ります（10個まで）' );
		}
		$clean = array();
		foreach ( $uris as $u ) {
			if ( ! is_string( $u ) || ! self::valid_redirect( $u, $allow_remote ) ) {
				return self::err( 'invalid_redirect_uri', $allow_remote ? '使えない戻り先です' : 'このサイトでは、このパソコンの中（127.0.0.1・localhost）かアプリ専用の戻り先だけを使えます' );
			}
			$clean[] = $u;
		}
		$grant_types = isset( $meta['grant_types'] ) && is_array( $meta['grant_types'] ) ? array_values( array_map( 'strval', $meta['grant_types'] ) ) : array( 'authorization_code', 'refresh_token' );
		if ( ! in_array( 'authorization_code', $grant_types, true ) ) {
			return self::err( 'invalid_client_metadata', 'authorization_code だけを使えます' );
		}
		$name      = mb_substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) ( $meta['client_name'] ?? '' ) ) ), 0, 100 );
		$client_id = 'c' . bin2hex( random_bytes( 12 ) );
		$now       = time();
		$ok        = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Installer::table( 'oauth_clients' ),
			array(
				'client_id'     => $client_id,
				'client_name'   => '' === $name ? '（名前なし）' : $name,
				'redirect_uris' => (string) wp_json_encode( array_values( array_unique( $clean ) ) ),
				'created_at'    => $now,
				'ip'            => IpRules::remote_addr(),
				'used_at'       => 0,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%d' )
		);
		if ( ! $ok ) {
			return self::err( 'server_error', '登録できませんでした' );
		}
		return array(
			'client_id'                  => $client_id,
			'client_id_issued_at'        => $now,
			'client_name'                => '' === $name ? '（名前なし）' : $name,
			'redirect_uris'              => array_values( array_unique( $clean ) ),
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => 'none',
		);
	}

	/**
	 * @return array{client_id:string,client_name:string,redirect_uris:list<string>}|null
	 */
	public static function find_client( string $client_id ): ?array {
		global $wpdb;
		if ( 1 !== preg_match( '/^c[0-9a-f]{24}$/', $client_id ) ) {
			return null;
		}
		$t   = Installer::table( 'oauth_clients' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE client_id = %s", $client_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $row ) ) {
			return null;
		}
		$uris = json_decode( (string) $row['redirect_uris'], true );
		return array(
			'client_id'     => (string) $row['client_id'],
			'client_name'   => (string) $row['client_name'],
			'redirect_uris' => is_array( $uris ) ? array_values( array_map( 'strval', $uris ) ) : array(),
		);
	}

	// ---- 認可コード・トークン ------------------------------------------------------

	public static function pkce_ok( string $verifier, string $challenge ): bool {
		if ( 1 !== preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $verifier ) || '' === $challenge ) {
			return false;
		}
		$calc = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		return hash_equals( $challenge, $calc );
	}

	/**
	 * 認可コードを作る（10分・1回だけ）。
	 *
	 * @param array<string,string> $req redirect_uri, code_challenge, resource
	 */
	public static function new_code( string $key_id, string $client_id, array $req ): string {
		$code = self::random_secret();
		self::store( $code, 'code', $key_id, $client_id, time() + self::CODE_TTL, $req );
		return $code;
	}

	/**
	 * 認可コードをトークンに引き換える。
	 *
	 * @return array<string,mixed>|array{error:string,error_description:string}
	 */
	public static function exchange_code( string $code, string $client_id, string $redirect_uri, string $verifier ): array {
		global $wpdb;
		$row = self::find_token( $code, 'code' );
		if ( null === $row || (string) $row['client_id'] !== $client_id ) {
			return self::err( 'invalid_grant', '認可コードが違います' );
		}
		if ( (int) $row['used_at'] > 0 ) {
			// 同じコードの2回目：盗まれた可能性があるので、この接続を止める（RFC 6749 4.1.2）。
			DeviceKeys::revoke( (string) $row['key_id'], 0 );
			AuditLog::write( 'oauth', 'denied', 'MCP-002', 'authorization code reused: grant revoked', array( 'key_id' => (string) $row['key_id'], 'auth' => 'oauth' ) );
			return self::err( 'invalid_grant', '認可コードは使用済みです' );
		}
		if ( (int) $row['expires_at'] <= time() ) {
			return self::err( 'invalid_grant', '認可コードの期限が切れました' );
		}
		$data = json_decode( (string) $row['data'], true );
		$data = is_array( $data ) ? $data : array();
		if ( (string) ( $data['redirect_uri'] ?? '' ) !== $redirect_uri ) {
			return self::err( 'invalid_grant', 'redirect_uri が認可のときと違います' );
		}
		if ( ! self::pkce_ok( $verifier, (string) ( $data['code_challenge'] ?? '' ) ) ) {
			return self::err( 'invalid_grant', 'code_verifier が合いません' );
		}
		$t    = Installer::table( 'oauth_tokens' );
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET used_at = %d WHERE token_hash = %s AND used_at = 0", time(), (string) $row['token_hash'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $done ) {
			return self::err( 'invalid_grant', '認可コードは使用済みです' );
		}
		return self::issue_tokens( (string) $row['key_id'], $client_id );
	}

	/**
	 * 更新トークンで、新しいアクセストークンと更新トークンを出す（古い更新トークンは使えなくなる）。
	 *
	 * @return array<string,mixed>|array{error:string,error_description:string}
	 */
	public static function refresh( string $refresh_token, string $client_id ): array {
		global $wpdb;
		$row = self::find_token( $refresh_token, 'refresh' );
		if ( null === $row || (string) $row['client_id'] !== $client_id || (int) $row['used_at'] > 0 || (int) $row['expires_at'] <= time() ) {
			return self::err( 'invalid_grant', '更新トークンが使えません（期限切れ・使用済み・別の AI のもの）' );
		}
		$t    = Installer::table( 'oauth_tokens' );
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET used_at = %d WHERE token_hash = %s AND used_at = 0", time(), (string) $row['token_hash'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $done ) {
			return self::err( 'invalid_grant', '更新トークンは使用済みです' );
		}
		return self::issue_tokens( (string) $row['key_id'], $client_id );
	}

	// ---- ブラウザの許可から、AI がコマンドで鍵を受け取る（0.9.30。https のサイトの Claude Code も 0.9.31） ----
	//
	// Claude Code などは、https でない窓口には認可コードの引き換え（トークンの受け取り）を送らない。
	// https でも Claude Code の /mcp の認証は AI から始められず、制作担当者に /mcp・ターミナルを使わせるので、同じ形にした（0.9.31）。
	// 許可の画面（招待コード）はそのまま使い、受け取りだけを AI がコマンドで行って、ヘッダーで登録する。
	// 1. AI が手元で秘密 V と申し込みの番号 D を作り、ブラウザで /oauth/approve?r=D.S256(V) を開く
	//    （URL に & を入れない。AI が会話に URL を書くとき & を &amp; に変えることがあるため）
	// 2. 制作担当者が招待コードを入れて許可すると、D に接続が結び付く（10分）
	// 3. AI が /oauth/token に D と V を送って、トークンを受け取る（V を知らなければ受け取れない。1回だけ）

	public const DEVICE_GRANT = 'urn:ietf:params:oauth:grant-type:device_code';

	/** AI に貼る文の1つ目で、AI が書き写したスクリプト（とトークンのファイル）が文と違ったときに出す文（0.9.33。シェルの二重引用符の中に置くので $ ` " \\ ! を使わない）。 */
	public const COPY_NG = 'コマンドの写し間違いがあります（作ったファイルは消しました）。囲みの中を、1字も変えずに、もう一度そのまま実行してください';

	/** 申し込みの番号の形（手元で作る乱数。英数字・-・_ の 32〜128 字）。 */
	public static function valid_device_code( string $d ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{32,128}$/', $d );
	}

	/** PKCE の S256 の値の形（43 字）。 */
	public static function valid_challenge( string $c ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $c );
	}

	/**
	 * 許可の画面の URL の値から、申し込みの番号と S256 の値を取り出す（r=D.C。d・c に分けた形と、& が &amp; になった形も読む）。
	 *
	 * @param callable(string):string $get
	 * @return array{0:string,1:string}
	 */
	public static function device_params( callable $get ): array {
		$r = $get( 'r' );
		if ( 1 === preg_match( '/^([A-Za-z0-9_-]{32,128})\.([A-Za-z0-9_-]{43})$/', $r, $m ) ) {
			return array( $m[1], $m[2] );
		}
		$d = $get( 'd' );
		$c = '' !== $get( 'c' ) ? $get( 'c' ) : $get( 'amp;c' );
		return array( $d, $c );
	}

	/** この申し込みは、もう許可・取りやめ・受け取りが済んでいるか。 */
	public static function device_used( string $d ): bool {
		return null !== self::find_token( $d, 'device' );
	}

	/** 申し込みの AI を登録する（戻り先なし）。 */
	public static function device_client( string $name ): string {
		global $wpdb;
		$name      = mb_substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $name ) ), 0, 60 );
		$client_id = 'c' . bin2hex( random_bytes( 12 ) );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Installer::table( 'oauth_clients' ),
			array(
				'client_id'     => $client_id,
				'client_name'   => '' === $name ? '（名前なし）' : $name,
				'redirect_uris' => '[]',
				'created_at'    => time(),
				'ip'            => IpRules::remote_addr(),
				'used_at'       => 0,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%d' )
		);
		return $client_id;
	}

	/** 許可した申し込みを記録する（10分のうちに受け取る）。 */
	public static function approve_device( string $d, string $challenge, string $key_id, string $client_id ): void {
		self::store( $d, 'device', $key_id, $client_id, time() + self::CODE_TTL, array( 'code_challenge' => $challenge ) );
	}

	/** 取りやめた申し込みを記録する。 */
	public static function deny_device( string $d ): void {
		self::store( $d, 'device', '', '', time() + self::CODE_TTL, array( 'denied' => '1' ) );
	}

	/**
	 * 申し込みの番号と秘密で、トークンを受け取る（RFC 8628 の返事の形）。
	 *
	 * @return array<string,mixed>|array{error:string,error_description:string}
	 */
	public static function exchange_device( string $d, string $verifier ): array {
		global $wpdb;
		if ( ! self::valid_device_code( $d ) ) {
			return self::err( 'invalid_request', 'device_code の形が違います' );
		}
		$row = self::find_token( $d, 'device' );
		if ( null === $row ) {
			return self::err( 'authorization_pending', 'まだ許可されていません。ブラウザの「接続の許可」の画面で、招待コードを入れて「許可する」を押してください' );
		}
		$data = json_decode( (string) $row['data'], true );
		$data = is_array( $data ) ? $data : array();
		if ( ! empty( $data['denied'] ) ) {
			return self::err( 'access_denied', '許可されませんでした（「やめる」が押されました）' );
		}
		if ( (int) $row['used_at'] > 0 ) {
			return self::err( 'invalid_grant', 'この申し込みは、もう受け取り済みです。はじめからやり直してください' );
		}
		if ( (int) $row['expires_at'] <= time() ) {
			return self::err( 'expired_token', '許可してから10分が過ぎました。はじめからやり直してください（招待コードは使用済みなので、新しいものが要ります）' );
		}
		if ( ! self::pkce_ok( $verifier, (string) ( $data['code_challenge'] ?? '' ) ) ) {
			return self::err( 'invalid_grant', 'code_verifier が合いません（1つ目のコマンドで作った値を使ってください）' );
		}
		$t    = Installer::table( 'oauth_tokens' );
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET used_at = %d WHERE token_hash = %s AND used_at = 0", time(), (string) $row['token_hash'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $done ) {
			return self::err( 'invalid_grant', 'この申し込みは、もう受け取り済みです' );
		}
		return self::issue_tokens( (string) $row['key_id'], (string) $row['client_id'] );
	}

	/**
	 * @return array<string,mixed>|array{error:string,error_description:string}
	 */
	private static function issue_tokens( string $key_id, string $client_id ): array {
		$grant = DeviceKeys::find( $key_id );
		$why   = self::grant_problem( $grant );
		if ( '' !== $why ) {
			return self::err( 'invalid_grant', 'この接続は使えません（' . $why . '）。管理者から新しい招待コードをもらってください' );
		}
		$grant_exp = self::grant_expiry( $grant );
		$access    = self::ACCESS_PREFIX . self::random_secret();
		$refresh   = self::REFRESH_PREFIX . self::random_secret();
		$access_to = $grant_exp; // 接続の期限まで（延長しない AI のため。止めればその場で使えなくなる）。
		self::store( $access, 'access', $key_id, $client_id, $access_to );
		self::store( $refresh, 'refresh', $key_id, $client_id, $grant_exp );
		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => max( 1, $access_to - time() ),
			'refresh_token' => $refresh,
		);
	}

	/**
	 * アクセストークンを確かめる（MCP の入口で使う）。
	 *
	 * @return array{user_id:int,key_id:string}|string 成功、または失敗の理由
	 */
	public static function verify_access( string $token ) {
		if ( 1 !== preg_match( '/^smcpo_[A-Za-z0-9_-]{43}$/', $token ) ) {
			return 'bad_format';
		}
		$row = self::find_token( $token, 'access' );
		if ( null === $row ) {
			return 'unknown_token';
		}
		if ( (int) $row['used_at'] > 0 ) {
			return 'revoked';
		}
		if ( (int) $row['expires_at'] <= time() ) {
			return 'expired';
		}
		$grant = DeviceKeys::find( (string) $row['key_id'] );
		$why   = self::grant_problem( $grant );
		if ( '' !== $why ) {
			return $why;
		}
		$user_id = (int) $grant['user_id'];
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return 'user_missing';
		}
		DeviceKeys::touch( (string) $row['key_id'] );
		return array(
			'user_id' => $user_id,
			'key_id'  => (string) $row['key_id'],
		);
	}

	/** トークンを取り消す（RFC 7009。知らないトークンでも成功として扱う）。 */
	public static function revoke_token( string $token ): void {
		global $wpdb;
		$t = Installer::table( 'oauth_tokens' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET used_at = %d WHERE token_hash = %s AND kind IN ('access','refresh') AND used_at = 0", time(), hash( 'sha256', $token ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/** トークンの期限に使う、接続の期限（UNIX 秒）。無期限の接続は、いまから 10 年（止めればその場で使えなくなる）。 */
	public static function grant_expiry( array $grant ): int {
		$exp = (string) ( $grant['expires_at'] ?? '' );
		return '' === $exp ? time() + self::UNLIMITED_TOKEN_TTL : (int) strtotime( $exp . ' UTC' );
	}

	/** 接続（鍵の表の行）が使えない理由（使えるなら ''）。 */
	public static function grant_problem( ?array $grant ): string {
		if ( null === $grant || 'oauth' !== self::kind( $grant ) ) {
			return 'unknown_grant';
		}
		if ( ! empty( $grant['revoked_at'] ) ) {
			return 'revoked';
		}
		if ( self::expired( $grant ) ) {
			return 'grant_expired';
		}
		return '';
	}

	/** 期限の切れたトークン・使われなかった AI の登録を消す（ときどき呼ぶ）。 */
	public static function cleanup(): void {
		global $wpdb;
		$now = time();
		$t   = Installer::table( 'oauth_tokens' );
		$c   = Installer::table( 'oauth_clients' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE expires_at < %d LIMIT 500", $now - DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$c} WHERE used_at = 0 AND created_at < %d LIMIT 500", $now - DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	// ---- 制作担当者に渡す文 ------------------------------------------------------------

	/** 入口が http か（公開前の確認用 URL など）。 */
	public static function is_http_url( string $url ): bool {
		return 'http' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	}

	/**
	 * AI に貼る文（秘密は入れない。招待コードは制作担当者がブラウザの画面に入れる）。
	 *
	 * 0.9.32：制作担当者は IT に詳しくない前提で、AI がコマンドでつなぐところから、その会話のまま記事を作れるところまでを自分で進める。
	 * 会話の途中で登録した MCP サーバーのツールは、その会話には出ないアプリが多い（Claude Code 2.1.328 で確かめた）ので、
	 * 手元の呼び出し（~/.ship-mcp/名前.sh）で同じツールを呼べるようにし、次の会話からはアプリに登録したツールを使う。
	 */
	public static function pm_prompt( string $name, string $url ): string {
		$name = self::safe_name( $name );
		$url  = self::safe_url( $url );
		$head = array(
			'あなた（AI）が、次の WordPress のサイトにつないで、この会話のまま記事の下書きを作れる状態にしてください。私（制作担当者）は、パソコンやシステムに詳しくありません。あなたがコマンドでできることは、私に頼まずに最後まで進めてください。',
			'- 名前：' . $name,
			'- 入口（MCP サーバー・streamable HTTP）：' . $url,
			'',
			'私に頼んでよいのは、次の3つだけです。',
			'1. ブラウザに出る「接続の許可」の画面で、招待コードを入れて「許可する」を押す（サイトの ID とパスワードを聞かれたら、それも入れる）。招待コードは私が持っています。会話には貼らないので、聞かないでください。',
			'2. このアプリが「このコマンドを実行してよいか」と聞いてきたら、許可を押す。',
			'3. 押し終わったら、あなたに「許可した」と伝える。',
			'ターミナル・設定ファイル・/mcp の操作・アプリの開き直し・新しい会話にすることは、私に頼まないでください。',
			'',
		);
		return implode( "\n", array_merge( $head, self::sandbox_notes( $name ), array( '' ), self::agent_steps( $name, $url ), self::same_chat_notes( $name, $url, true ), self::troubleshooting( $url, true, $name ) ) );
	}

	/**
	 * トークンで直接つなぐときの AI に貼る文（0.9.33）。招待コードの文と同じく、AI が手元の呼び出し（~/.ship-mcp/名前.sh）を作り、
	 * アプリに登録して、その会話のまま記事を作れるところまで進める。トークン（と Basic 認証）は 1つ目のコマンドで鍵のファイルに書き、ほかに出さない。
	 *
	 * @param array<string,string> $headers 付けるヘッダー（X-Ship-MCP-Token と、あれば Authorization: Basic）
	 */
	public static function token_prompt( string $name, string $url, array $headers ): string {
		$name = self::safe_name( $name );
		$url  = self::safe_url( $url );
		$head = array(
			'あなた（AI）が、次の WordPress のサイトにつないで、この会話のまま記事の下書きを作れる状態にしてください。私（制作担当者）は、パソコンやシステムに詳しくありません。あなたがコマンドでできることは、私に頼まずに最後まで進めてください。',
			'- 名前：' . $name,
			'- 入口（MCP サーバー・streamable HTTP）：' . $url,
			'',
			'私に頼んでよいのは、このアプリが「このコマンドを実行してよいか」と聞いてきたときに、許可を押すことだけです。ターミナル・設定ファイル・/mcp の操作・アプリの開き直し・新しい会話にすることは、私に頼まないでください。',
			'この文には、サイトにつなぐトークン（合鍵）が入っています。下の1つ目のコマンドの中だけで使い、ほかのファイルに書き出したり、画面や会話に表示したりしないでください。',
			'',
		);
		return implode( "\n", array_merge( $head, self::sandbox_notes( $name ), array( '' ), self::token_steps( $name, $url, $headers ), self::same_chat_notes( $name, $url, false ), self::troubleshooting( $url, false, $name ) ) );
	}

	/**
	 * アプリのサンドボックス（ネットワーク・作業フォルダの外への書き込みを止める）への対し方（0.9.33）。
	 * Codex の初期の設定（workspace-write・ネットワークなし・on-request）では、どのコマンドもそのままでは止まるので、最初から外で実行する許可を求めさせる。
	 *
	 * @return list<string>
	 */
	public static function sandbox_notes( string $name ): array {
		$name = self::safe_name( $name );
		return array(
			'■ アプリのサンドボックス（安全のための制限）について',
			'- このあとのコマンド（1つ目・2つ目と、sh ~/.ship-mcp/' . $name . '.sh …）は、このサイトへのネットワークと、作業フォルダの外（~/.ship-mcp と、アプリの設定 ~/.claude.json・~/.codex/config.toml）への書き込みを使います。サンドボックスのあるアプリ（Codex など）では、どちらも止められていることが多いので、最初からサンドボックスの外で実行する許可を求めて実行してください（Codex なら sandbox_permissions を require_escalated にし、justification に「WordPress のサイトにつないで記事の下書きを作るため」と書く。Claude Code なら dangerouslyDisableSandbox）。許可の確認が出たら、私が押します。',
			'- sh ~/.ship-mcp/' . $name . '.sh は記事を作るあいだ何度も使うので、許可を求めるときは、同じ形のコマンドをいつも許可できる形にしてください（Codex なら prefix_rule を ["sh", "~/.ship-mcp/' . $name . '.sh の絶対パス"] にし、コマンドもその絶対パスで書く。絶対パスは、1つ目のコマンドと同じ $HOME を展開したもの。分からなければ echo "$HOME" で確かめる）。',
			'- 返事のファイル（~/.ship-mcp/' . $name . '-out の中）を sed・cat・python などで読むだけのコマンドは、サンドボックスの中で実行してください（読むことは止められていないので、許可は要りません）。私が押す回数を増やさないためです。',
			'- サンドボックスの中で実行して「Could not resolve host」「HTTP 000」「サイトにつながりません」「Operation not permitted」「Read-only file system」などで止まったら、サイトやネットワークの故障ではありません。同じコマンドを、許可を求めてそのまま実行し直してください。私に設定ファイルの書き換え・アプリの開き直し・新しい会話を頼まないでください。',
			'- アプリに許可を求める仕組みがない・使えないときだけ、私に、アプリの権限の切り替え（ネットワークと作業フォルダの外を使ってよい設定）を、画面のどこを押すか1つずつ案内してください。切り替えたら、同じコマンドを実行し直してください。',
		);
	}

	/**
	 * つないだ会話のまま、手元の呼び出しでツールを使う案内と、チャットだけのアプリの案内。
	 *
	 * @param bool $oauth true：招待コードの文、false：トークンの文
	 * @return list<string>
	 */
	public static function same_chat_notes( string $name, string $url, bool $oauth ): array {
		$name = self::safe_name( $name );
		$url  = self::safe_url( $url );
		$http = self::is_http_url( $url );
		$sh   = '"$HOME/.ship-mcp/' . $name . '.sh"';
		if ( ! $oauth ) {
			$chat = '- この入口には、トークンのヘッダーが要るので、チャットだけのアプリではつなげません。私に「コマンドを実行できる AI（Claude Code・Codex など）に、この文を貼り直してください」と伝えてください。';
		} elseif ( $http ) {
			$chat = '- この入口は http なので、チャットだけのアプリではつなげません。私に「コマンドを実行できる AI（Claude Code・Codex など）に、この文を貼り直してください」と伝えてください。';
		} else {
			$chat = '- あなたからはつなげません。そのアプリに「コネクタ（リモート MCP サーバー）の追加」があれば、画面のどこを押すかを1つずつ私に案内し、上の入口の URL を入れてもらって、出た「接続の許可」の画面で招待コードを入れてもらってください。なければ、私に「コマンドを実行できる AI（Claude Code・Codex など）に、この文を貼り直してください」と伝えてください。';
		}
		return array(
			'',
			'■ この会話でツールを使うとき',
			'- このサイトのツール（ship-content-…）が見えていれば、それを使ってください。',
			'- 見えなければ（つないだばかりの会話では、たいてい見えません）、同じツールを次のコマンドで呼んでください。私に新しい会話やアプリの開き直しを頼む必要はありません。',
			'    sh ' . $sh . ' ツール名 引数のJSONのファイル',
			'  - ツール名は list-post-types・get-acf-schema・get-post・validate-draft・create-draft・update-draft・review-draft・get-upload-url など（頭の ship-content- は付けなくてよい）。引数は JSON をファイルに書いて、そのパスを渡します（引数がなければ省く）。',
			'  - 引数の名前と形は、最初に sh ' . $sh . ' tools で一覧を見てください（ツールごとの引数の名前・必須か。くわしい形は ~/.ship-mcp/' . $name . '-out/tools.json）。名前を推測して呼ばないでください。',
			'  - 返事は画面に出ます。長いときは ~/.ship-mcp/' . $name . '-out/ツール名.json に保存されるので、少しずつ読んでください。',
			'  - 写真は、get-upload-url の返事にある curl をそのまま実行します（import-image-url・prepare-upload なども同じコマンドで呼べます）。',
			'- 次の会話からは、2つ目で登録したツールがそのまま使えます（見えなければ、同じコマンドで呼ぶ）。',
			'',
			'■ コマンドを実行できないアプリ（チャットだけのアプリ）',
			$chat,
			'',
			'つながったら、list-post-types を呼んで、使える投稿タイプと、このまま記事を作れることを短く伝えてください。記事を作るときは、list-post-types の返事の制作方針と手順に従ってください。',
		);
	}

	/** 接続の名前（ファイル名・コマンドに入るので、英数字と . _ - だけ）。 */
	public static function safe_name( string $name ): string {
		$name = (string) preg_replace( '/[^A-Za-z0-9._-]/', '', $name );
		return '' === trim( $name, '.' ) ? 'ship-site' : $name;
	}

	/** コマンドに入れる URL（引用符・空白・バックスラッシュ・$ を入れない）。 */
	private static function safe_url( string $url ): string {
		return (string) preg_replace( '/[\s\'"\\\\`$]/', '', $url );
	}

	/**
	 * コマンドを実行できる AI の手順（ブラウザの許可は同じ。鍵の受け取り・保存・アプリへの登録・つながったかの確かめを AI がコマンドで行う）。
	 * http の入口では、Claude Code は https でない窓口に鍵の受け取りを送らないので、/mcp の認証では最後まで進めない（0.9.30）。
	 * https の入口でも同じ手順にする（0.9.31）。Codex も同じ手順にする（0.9.32）：codex mcp add はログインを始めて待ったままになり、AI からは最後まで進められないため。
	 *
	 * @return list<string>
	 */
	public static function agent_steps( string $name, string $url ): array {
		$name  = self::safe_name( $name );
		$url   = self::safe_url( $url );
		$sh    = '"$HOME/.ship-mcp/' . $name . '.sh"';
		$hash  = hash( 'sha256', self::helper_script( $name, $url ) . "\n" );
		$why   = 'あなたからは最後まで進められず、私に画面やターミナルの操作を頼むことになるため' . ( self::is_http_url( $url ) ? '。また、この URL は http なので、Claude Code は鍵の受け取りを送らず「Needs authentication」のまま終わります' : '' );
		$step1 = array_merge(
			array(
				'```sh',
				'mkdir -p "$HOME/.ship-mcp" && chmod 700 "$HOME/.ship-mcp" && cat > ' . $sh . " <<'SHIP_MCP_END'",
			),
			explode( "\n", self::helper_script( $name, $url ) ),
			array(
				'SHIP_MCP_END',
				'if [ "$(openssl dgst -sha256 < ' . $sh . ' | sed \'s/^.*= *//\')" = "' . $hash . '" ]; then chmod 700 ' . $sh . ' && sh ' . $sh . ' start; else rm -f ' . $sh . '; echo "' . self::COPY_NG . '"; fi',
				'```',
			)
		);
		return array_merge(
			array(
				'■ コマンドを実行できるアプリ（Claude Code・Codex など）は、次の手順で、あなたがつなぎます。',
				'- /mcp の認証（claude mcp login）・codex mcp add・codex mcp login のログインは使わないでください（' . $why . '）。',
				'- コマンドは書き換えずに実行してください（Mac・Linux・Windows の Git Bash の例。sh がないときは、同じ流れを PowerShell で行う）。サンドボックスのあるアプリでは、上の「サンドボックスについて」のとおり、最初から外で実行する許可を求めてください。',
				'- 鍵は ~/.ship-mcp/' . $name . '.key に置かれます（この PC の中だけ）。鍵の値は画面にも会話にも出さないでください（cat で表示しない・claude mcp get を使わない）。',
				'- 1つ目（つなぐための小さなスクリプト ~/.ship-mcp/' . $name . '.sh を作り、ブラウザで「接続の許可」の画面を開く）。囲みの中を、1字も変えずに、そのまま1回で実行してください。囲みの中には \\ と ` と ${ を使っていないので、JavaScript のテンプレート文字列などに入れて実行するときも、エスケープや置き換え（String.raw など）は要りません（最後に、写し間違いがないかを確かめます。「写し間違いがあります」と出たら、同じ囲みの中を、もう一度そのまま実行してください）：',
			),
			$step1,
			array(
				'- ブラウザが開いたら、私に「ブラウザの画面に招待コードを入れて『許可する』を押してください。押したら『許可した』と教えてください」と伝えてください。開かなければ、出た URL をそのまま私に見せて、開いてもらってください。許可の画面は私が操作します。あなたがブラウザや画面操作の道具（Computer Use など）で、その画面を開いたり、見にいったり、押したりしないでください。',
				'- 2つ目（私が「許可した」と言ったら実行。鍵を受け取って保存し、このアプリに登録して、つながったかを確かめる）。最後の claude は、Codex なら codex、そのほかのアプリなら other にします：',
				'    sh ' . $sh . ' connect claude',
				'- 「つながりました」と出たら、この会話のまま続けられます。「まだつながりません：…authorization_pending」なら、許可が済んでから2つ目をもう一度。「expired_token」「invalid_grant」「access_denied」なら1つ目からやり直します（招待コードは使用済みになるので新しいものが要ります。私が持っていなければ「管理者に送る文」を作ってください）。',
				'- other のアプリ：次の会話から使えるように、そのアプリの MCP の設定に、上の入口の URL と、~/.ship-mcp/' . $name . '.key の行（Authorization: Bearer …のヘッダー）を、鍵を画面に出さずに登録してもかまいません。',
			)
		);
	}

	/**
	 * トークンで直接つなぐときの、コマンドを実行できる AI の手順（0.9.33）。ブラウザの許可はなく、1つ目でトークンを鍵のファイルに書き、2つ目で登録と確かめ。
	 *
	 * @param array<string,string> $headers
	 * @return list<string>
	 */
	public static function token_steps( string $name, string $url, array $headers ): array {
		$name  = self::safe_name( $name );
		$url   = self::safe_url( $url );
		$sh    = '"$HOME/.ship-mcp/' . $name . '.sh"';
		$key   = '"$HOME/.ship-mcp/' . $name . '.key"';
		$lines = array();
		foreach ( $headers as $k => $v ) {
			$k = (string) preg_replace( '/[^A-Za-z0-9-]/', '', (string) $k );
			$v = (string) preg_replace( '/[\x00-\x1f\x7f]/', '', (string) $v );
			if ( '' !== $k && '' !== $v ) {
				$lines[] = $k . ': ' . $v;
			}
		}
		$hash  = hash( 'sha256', self::helper_script( $name, $url, 'token' ) . "\n" . implode( "\n", $lines ) . "\n" );
		$step1 = array_merge(
			array(
				'```sh',
				'umask 077 && mkdir -p "$HOME/.ship-mcp" && chmod 700 "$HOME/.ship-mcp" && cat > ' . $sh . " <<'SHIP_MCP_END'",
			),
			explode( "\n", self::helper_script( $name, $url, 'token' ) ),
			array(
				'SHIP_MCP_END',
				'chmod 700 ' . $sh . ' && cat > ' . $key . " <<'SHIP_MCP_KEY'",
			),
			$lines,
			array(
				'SHIP_MCP_KEY',
				'chmod 600 ' . $key . ' && if [ "$(cat ' . $sh . ' ' . $key . ' | openssl dgst -sha256 | sed \'s/^.*= *//\')" = "' . $hash . '" ]; then echo "準備ができました。続けて2つ目のコマンドを実行してください"; else rm -f ' . $sh . ' ' . $key . '; echo "' . self::COPY_NG . '"; fi',
				'```',
			)
		);
		return array_merge(
			array(
				'■ コマンドを実行できるアプリ（Claude Code・Codex など）は、次の手順で、あなたがつなぎます。',
				'- claude mcp add・codex mcp add で直接登録したり、設定ファイルを手で書き換えたりしないでください（2つ目のコマンドが、登録とつながったかの確かめまで行います）。',
				'- コマンドは書き換えずに実行してください（Mac・Linux・Windows の Git Bash の例。sh がないときは、同じ流れを PowerShell で行う）。サンドボックスのあるアプリでは、上の「サンドボックスについて」のとおり、最初から外で実行する許可を求めてください。',
				'- トークンは ~/.ship-mcp/' . $name . '.key に置かれます（この PC の中だけ）。中身を画面にも会話にも出さないでください（cat で表示しない・claude mcp get を使わない）。',
				'- 1つ目（つなぐための小さなスクリプト ~/.ship-mcp/' . $name . '.sh と、トークンのファイルを作る）。囲みの中を、1字も変えずに、そのまま1回で実行してください。囲みの中には \\ と ` と ${ を使っていないので、JavaScript のテンプレート文字列などに入れて実行するときも、エスケープや置き換え（String.raw など）は要りません（最後に、写し間違いがないかを確かめます。「写し間違いがあります」と出たら、同じ囲みの中を、もう一度そのまま実行してください）：',
			),
			$step1,
			array(
				'- 2つ目（1つ目で「準備ができました」と出たら続けて実行。このアプリに登録して、つながったかを確かめる）。最後の claude は、Codex なら codex、そのほかのアプリなら other にします：',
				'    sh ' . $sh . ' connect claude',
				'- 「つながりました」と出たら、この会話のまま続けられます。',
				'- other のアプリ：次の会話から使えるように、そのアプリの MCP の設定に、上の入口の URL と、~/.ship-mcp/' . $name . '.key の各行（ヘッダー）を、値を画面に出さずに登録してもかまいません。',
			)
		);
	}

	/**
	 * AI が手元に作る呼び出しのスクリプト（POSIX sh・curl・openssl。返事を読みやすくするのに perl があれば使う）。
	 *   start：申し込みの番号と秘密を作り、ブラウザで許可の画面を開く
	 *   connect claude|codex|other：鍵を受け取って保存し、アプリに登録し、list-post-types でつながったかを確かめる
	 *   ツール名 [引数の JSON のファイル]：MCP のツールを呼ぶ（セッションは使い回し、切れていたら初期化し直す）
	 * 鍵は画面に出さない。Codex には設定ファイル（config.toml）の http_headers で登録する（codex mcp add はログインを始めて待ったままになるため）。
	 * スクリプトには \ ・ ` ・ ${ を使わない（0.9.33。Codex はコマンドを JavaScript の文字列に入れて実行し、AI がこの3つを書き換えるときに写し間違えたため）。rm の対象は、上で決まった値を入れた変数だけにする。
	 * 0.9.33：鍵のファイルは「ヘッダー: 値」の行（招待コードは Authorization: Bearer …、トークンは X-Ship-MCP-Token: … と、あれば Authorization: Basic …）。
	 * curl は -H @鍵のファイル で読み、Claude Code・Codex には行ごとのヘッダーで登録する。トークン（kind=token）は 1つ目のコマンドが鍵のファイルを書くので、connect は受け取りをしない。
	 * サンドボックスでネットワークが止められたときは、そのことと、外で実行する許可を求めてやり直すことを出す。
	 *
	 * @param string $kind oauth（招待コード）か token
	 */
	public static function helper_script( string $name, string $url, string $kind = 'oauth' ): string {
		$name = self::safe_name( $name );
		$url  = self::safe_url( $url );
		$kind = 'token' === $kind ? 'token' : 'oauth';
		$base = (string) preg_replace( '#/mcp/?$#', '', $url ) . '/oauth';
		$tpl  = <<<'SHIP_HELPER_TPL'
#!/bin/sh
# Ship Content MCP の手元の呼び出し（__N__）。sh このファイル start ／ connect claude|codex|other ／ tools ／ ツール名 [引数の JSON のファイル]
# 鍵（~/.ship-mcp/__N__.key）は、この PC の中だけで使い、画面・会話に出さない。
# AI がそのまま書き写せるよう、バックスラッシュ・バッククォート・ドル記号と波かっこの組み合わせを使わない。
N='__N__'; U='__U__'; B='__B__'; KIND='__K__'
H="$HOME/.ship-mcp"; K="$H/$N.key"; P="$H/$N.pending"; O="$H/$N-out"; umask 077
NET="サイトにつながりません（名前が引けない・時間切れ）。アプリのサンドボックスでネットワークが止められているなら、サイトの故障ではありません。サンドボックスの外で実行する許可を求めて、同じコマンドをもう一度実行してください。そうでなければ、ネットワークと URL を確かめてください"
mkdir -p "$O" || { echo "~/.ship-mcp に書けません（Operation not permitted など）。アプリのサンドボックスで止められているなら、サンドボックスの外で実行する許可を求めて、同じコマンドをもう一度実行してください"; exit 1; }
if [ "$1" = start ]; then
  V=$(openssl rand -base64 48 | tr '+/' '-_' | tr -d '=[:space:]'); D=$(openssl rand -hex 24)
  C=$(printf %s "$V" | openssl dgst -sha256 -binary | openssl base64 -A | tr '+/' '-_' | tr -d '=')
  echo "$D $V" > "$P"; L="$B/approve?r=$D.$C"; echo "$L"
  (open "$L" || xdg-open "$L" || start "$L") >/dev/null 2>&1; exit 0
fi
if [ "$1" = connect ]; then
  APP=$2
  if [ "$KIND" = oauth ] && [ -f "$P" ] && { [ ! -s "$K" ] || [ "$P" -nt "$K" ]; }; then
    read D V < "$P"; i=0
    while :; do
      R=$(curl -sS -X POST "$B/token" --data-urlencode 'grant_type=__G__' --data-urlencode "device_code=$D" --data-urlencode "code_verifier=$V")
      case "$R" in *authorization_pending*) i=$((i+1)); if [ $i -lt 20 ]; then sleep 4; continue; fi ;; esac
      break
    done
    [ -n "$R" ] || { echo "$NET"; exit 1; }
    A=$(printf %s "$R" | sed -n 's/.*"access_token": *"//p' | sed 's/".*//')
    if [ -z "$A" ]; then
      E=$(printf %s "$R" | perl -MJSON::PP -e 'local $/; my $e = eval { JSON::PP->new->utf8->decode(<STDIN>) } || {}; binmode STDOUT, ":utf8"; print join(" ", grep { defined && length } $e->{error}, $e->{error_description});' 2>/dev/null)
      [ -n "$E" ] || E=$(printf %s "$R" | sed 's/"[a-z_]*token":"[^"]*"//g' | head -c 500)
      echo "まだつながりません：$E"; exit 1
    fi
    echo "Authorization: Bearer $A" > "$K" || exit 1
  fi
  [ -s "$K" ] || { echo "準備ができていません。1つ目のコマンドからやり直してください"; exit 1; }
  rm -f "$P" "$H/$N.sid"
  if [ "$APP" = claude ]; then
    CL=$(command -v claude || printf %s "$CLAUDE_CODE_EXECPATH")
    if [ -n "$CL" ]; then
      set --; while IFS= read -r l; do [ -n "$l" ] && set -- "$@" --header "$l"; done < "$K"
      "$CL" mcp remove "$N" -s user >/dev/null 2>&1
      if "$CL" mcp add --transport http --scope user "$N" "$U" "$@" >/dev/null 2>&1; then echo "Claude Code に登録しました（次の会話からは、ツールがそのまま使えます）"; else echo "Claude Code への登録ができませんでした（サンドボックスで ~/.claude.json に書けないなら、外で実行する許可を求めて、同じコマンドをもう一度）。この会話は、このまま使えます"; fi
    fi
  fi
  if [ "$APP" = codex ]; then
    X="$HOME/.codex/config.toml"; if [ -n "$CODEX_HOME" ]; then X="$CODEX_HOME/config.toml"; fi
    J=$(awk 'BEGIN { q = sprintf("%c", 34) } { i = index($0, ": "); if (i > 1) printf "%s%s%s%s = %s%s%s", (n++ ? ", " : ""), q, substr($0, 1, i - 1), q, q, substr($0, i + 2), q }' "$K")
    if mkdir -p "$(dirname "$X")" 2>/dev/null && touch "$X" 2>/dev/null && awk -v h="[mcp_servers.$N" 'BEGIN { tb = sprintf("%c", 9) } { t = $0; while (substr(t, 1, 1) == " " || substr(t, 1, 1) == tb) t = substr(t, 2) } substr(t, 1, 1) == "[" { s = (index(t, h "]") == 1 || index(t, h ".") == 1) } !s' "$X" > "$X.ship" && cat "$X.ship" > "$X" && { echo; echo "[mcp_servers.$N]"; printf 'url = "%s"' "$U"; echo; printf 'http_headers = { %s }' "$J"; echo; } >> "$X"; then echo "Codex に登録しました（次の会話からは、ツールがそのまま使えます）"; else echo "Codex の設定（$X）に書けませんでした（サンドボックスで止められているなら、外で実行する許可を求めて、同じコマンドをもう一度）。この会話は、このまま使えます"; fi
    rm -f "$X.ship"
  fi
  set -- check
fi
T=$(printf %s "$1" | sed 's/^ship-content-//')
if [ -z "$T" ]; then echo "使い方：sh '$0' ツール名 [引数の JSON のファイル]（例：sh '$0' list-post-types。ツールと引数の一覧：sh '$0' tools）"; exit 1; fi
if [ ! -s "$K" ]; then echo "まだつながっていません。1つ目のコマンドからやり直してください"; exit 1; fi
M=$T; [ "$T" = check ] && M=list-post-types
Q="$O/.request.$$"; S="$O/.headers.$$"; W="$O/$M.raw"; F="$O/$M.json"; trap 'rm -f "$Q" "$S"' EXIT; : > "$W"
if [ "$T" = tools ]; then printf '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}' > "$Q"; else
{ printf '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"ship-content-%s","arguments":' "$M"
  if [ -z "$2" ]; then printf '{}'; elif [ "$2" = - ]; then cat; elif [ -f "$2" ]; then cat "$2"; else printf '%s' "$2"; fi
  printf '}}'; } > "$Q"; fi
c() { curl -sS -o "$W" -D "$S" -w '%{http_code}' -X POST "$U" -H @"$K" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' "$@"; }
I=$(cat "$H/$N.sid" 2>/dev/null); Z=
[ -n "$I" ] && Z=$(c -H "Mcp-Session-Id: $I" --data-binary @"$Q")
if [ -z "$I" ] || [ "$Z" = 404 ] || [ "$Z" = 400 ]; then
  Z=$(c --data '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"ship-mcp-sh","version":"1"}}}')
  I=$(sed -n 's/[[:cntrl:]]*$//; s/^[Mm][Cc][Pp]-[Ss][Ee][Ss][Ss][Ii][Oo][Nn]-[Ii][Dd]: *//p' "$S")
  if [ "$Z" = 200 ] && [ -n "$I" ]; then
    echo "$I" > "$H/$N.sid"
    c -H "Mcp-Session-Id: $I" --data '{"jsonrpc":"2.0","method":"notifications/initialized"}' >/dev/null
    Z=$(c -H "Mcp-Session-Id: $I" --data-binary @"$Q")
  fi
fi
perl -MJSON::PP -e 'local $/; my $raw = <STDIN>; my $o = JSON::PP->new->utf8->canonical->pretty; my $r = eval { JSON::PP->new->utf8->decode($raw) }; if (ref $r ne "HASH") { print $raw; exit 0 } my $x = exists $r->{error} ? { error => $r->{error} } : exists $r->{result} ? $r->{result} : $r; if (ref $x eq "HASH" && ref $x->{content} eq "ARRAY" && defined $x->{content}[0]{text}) { my $t = $x->{content}[0]{text}; my $i = eval { JSON::PP->new->decode($t) }; if (ref $i) { $x = $i } else { binmode STDOUT, ":utf8"; print $t, chr(10); exit 0 } } print $o->encode($x);' < "$W" > "$F" 2>/dev/null || cp "$W" "$F"
case "$Z" in
  200) ;;
  401) if grep -qi '^www-authenticate: *basic' "$S"; then echo "サイトの確認用の ID とパスワード（Basic 認証）で断られました（管理者の設定。この文の値が違う・古い、または AI が呼ぶ道の例外がない）"
       elif [ "$KIND" = token ]; then echo "トークンが使えません（管理者が止めた・違う）。管理者に、新しい「AI に貼る文」を頼んでください"
       else echo "鍵が使えません（接続の期限が切れた・管理者が止めた）。新しい招待コードで、1つ目のコマンドからつなぎ直してください"; fi; exit 1 ;;
  000|'') echo "$NET"; exit 1 ;;
  *) echo "サイトの返事が HTTP $Z でした："; head -c 3000 "$F"; echo; exit 1 ;;
esac
if [ "$T" = check ]; then
  L=$(perl -Mutf8 -MJSON::PP -e 'local $/; my $d = eval { JSON::PP->new->utf8->decode(<STDIN>) } || {}; binmode STDOUT, ":utf8"; print join("、", map { "$_->{label}（$_->{name}）" } @{ ($d->{data} || {})->{post_types} || [] });' < "$F" 2>/dev/null)
  [ -n "$L" ] || L="（$F を見てください）"
  echo "つながりました。この会話のまま使えます（ツールは sh '$0' ツール名 で呼べます。引数の名前は sh '$0' tools）。使える投稿タイプ：$L"; exit 0
fi
if [ "$T" = tools ]; then
  perl -Mutf8 -MJSON::PP -e 'local $/; my $d = eval { JSON::PP->new->utf8->decode(<STDIN>) } || {}; binmode STDOUT, ":utf8"; for my $t (@{ $d->{tools} || [] }) { my $s = $t->{inputSchema} || {}; my %r = map { $_ => 1 } @{ $s->{required} || [] }; my @a = map { my $p = $s->{properties}{$_} || {}; $_ . "（" . ( ref $p->{type} ? join("|", @{ $p->{type} }) : ( $p->{type} || "?" ) ) . ( $r{$_} ? "・必須" : "" ) . "）" } sort keys %{ $s->{properties} || {} }; ( my $n = $t->{name} ) =~ s/^ship-content-//; print "$n：", ( @a ? join("、", @a) : "引数なし" ), chr(10); }' < "$F" 2>/dev/null
  echo "（引数のくわしい形と説明：$F）"; exit 0
fi
Y=$(wc -c < "$F" | tr -d ' ')
if [ "$Y" -le 30000 ]; then cat "$F"; else echo "返事が長いので、ファイルに保存しました。少しずつ読んでください（例として sed -n 1,400p で頭から400行）。ファイル：$F（$Y バイト）"; fi
SHIP_HELPER_TPL;
		return strtr(
			$tpl,
			array(
				'__N__' => $name,
				'__U__' => $url,
				'__B__' => $base,
				'__K__' => $kind,
				'__G__' => self::DEVICE_GRANT,
			)
		);
	}

	/**
	 * つながらないときに、AI が原因を見分けて、管理者に送るか制作担当者が直すかを案内するための文（秘密は入れない）。
	 *
	 * @param bool   $oauth true：ブラウザで許可する接続、false：トークン
	 * @param string $name  接続の名前（ブラウザで許可する接続のとき。手元の呼び出し ~/.ship-mcp/名前.sh の案内に使う）
	 * @return list<string>
	 */
	public static function troubleshooting( string $url, bool $oauth, string $name = '' ): array {
		$sh = '' === $name ? '' : 'sh "$HOME/.ship-mcp/' . self::safe_name( $name ) . '.sh"';
		$p      = wp_parse_url( $url );
		$origin = ( is_array( $p ) ? (string) ( $p['scheme'] ?? 'https' ) . '://' . (string) ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) : '' );
		$lines  = array( '', 'うまくつながらないとき（登録・ログイン・最初の確認のどこかで止まったとき）は、次の順で原因を見分けてください。' );
		if ( $oauth ) {
			$lines[] = '1. あなたがコマンド（curl など）で ' . $origin . '/.well-known/oauth-protected-resource を開き、HTTP の状態を見る。';
			$lines[] = '   - 200：サイトの準備はできている（2. へ）';
			$lines[] = '   - 401 で WWW-Authenticate が Basic：管理者の設定（サーバーの Basic 認証に、AI が呼ぶ道の例外がない）';
			$lines[] = '   - 404：管理者の設定（MCP か「ブラウザで許可してつなぐ」が止まっている、またはプラグインが入っていない）';
			$lines[] = '   - つながらない（名前が引けない・時間切れ・HTTP 000）：まずアプリのサンドボックス（上の「サンドボックスについて」のとおり、外で実行する許可を求めてやり直す）。外で実行しても同じなら、制作担当者のネットワークと URL の写し間違い。ほかのサイトは開けるのに、ここだけ開けないなら管理者';
			$lines[] = '2. ブラウザの「接続の許可」の画面に出た言葉で見分ける（制作担当者に聞く）。';
			$lines[] = '   - 「招待コードが違います」「間違いが続いた」：制作担当者（届いたコードをそのまま貼り直す。続けて間違えたら15分待つ）';
			$lines[] = '   - 「使用済み」「期限が切れています」「止められています」「このユーザーは、いま MCP を使えません」「ブラウザで許可する接続を使っていません」：管理者（新しい招待コード・設定）';
			$lines[] = '   - 「この画面の URL が欠けています」「この画面は、もう使われました」「AI の登録が見つかりません」「戻り先が登録と違います」：あなた（1つ目のコマンドからやり直す）';
			$lines[] = '   - ブラウザで ID とパスワードを聞かれて通れない：制作担当者（サイトの確認用の ID とパスワード。分からなければ管理者）';
			$lines[] = '3. 許可できて「つながりました」と出たのに、ツールが見えない：ふつうのこと（会話の途中で登録したツールは、その会話には出ないアプリが多い）。' . ( '' === $sh ? '新しい会話で使う。' : '上の「この会話でツールを使うとき」のとおり、' . $sh . ' ツール名 で呼んで続ける。制作担当者に新しい会話・アプリの開き直しを頼まない。' );
			$lines[] = '   - Claude Code が「Needs authentication」のまま、または「Refusing to send credentials to non-https token endpoint」：/mcp の認証（OAuth のログイン）でつなごうとしている。' . ( self::is_http_url( $url ) ? 'URL が http なので、Claude Code の OAuth のログインは使えない（Claude Code の決まり。サイトの誤りではない）。' : '' ) . '上の「コマンドを実行できるアプリ」の2つのコマンドの手順でつなぐ（文に手順がなければ、管理者に新しい「AI に貼る文」を頼む）';
			$lines[] = '4. 前は使えていたのに、ツールが見えなくなった・「認証が必要（Needs authentication・401・MCP-002）」で断られるようになった：接続が切れている（許可の期限切れ・管理者が止めた・アプリがトークンを延長できなかった）。つなぎ直す（あなたが上の1つ目・2つ目のコマンドをやり直す。' . ( '' === $sh ? '' : $sh . ' ツール名 が「鍵が使えません」と言ったときも同じ。' ) . 'ほかのアプリで OAuth のログインでつないでいるなら、そのアプリの手順でログインし直す）。許可の画面では新しい招待コードが要るので、制作担当者が持っていなければ「管理者に送る文」で新しい招待コードを頼む。';
		} else {
			$check   = '' === $sh ? 'あなたがコマンド（curl など）で、上の URL に上のヘッダーを付けて POST し（本文は {"jsonrpc":"2.0","id":1,"method":"ping"}、Content-Type と Accept は application/json）、HTTP の状態と返事を見る。ヘッダーの値は画面に出さない' : 'あなたが ' . $sh . ' check を（サンドボックスの外で）実行し、出た言葉を見る';
			$lines[] = '1. ' . $check . '。';
			$lines[] = '   - 「つながりました」（200）：サイトの準備はできている（2. へ）';
			$lines[] = '   - 「ID とパスワード（Basic 認証）で断られました」（401 で WWW-Authenticate が Basic）：管理者（Basic 認証の値が違う、または入っていない）';
			$lines[] = '   - 「トークンが使えません」（401 で MCP-002）：管理者（トークンが止められた・違う。制作担当者が文を書き換えていないなら、新しい「AI に貼る文」が要る）';
			$lines[] = '   - HTTP 404 か 503（MCP-001）：管理者の設定（MCP が止まっている、プラグインがない、URL が違う）';
			$lines[] = '   - 「サイトにつながりません」（名前が引けない・時間切れ・HTTP 000）：まずアプリのサンドボックス（上の「サンドボックスについて」のとおり、外で実行する許可を求めてやり直す）。外で実行しても同じなら、制作担当者のネットワークと URL の写し間違い。ほかのサイトは開けるのに、ここだけ開けないなら管理者';
			$lines[] = '2. 「つながりました」と出たのに、このサイトのツール（ship-content-…）が見えない：ふつうのこと（会話の途中で登録したツールは、その会話には出ないアプリが多い）。' . ( '' === $sh ? '新しい会話で使う。' : '上の「この会話でツールを使うとき」のとおり、' . $sh . ' ツール名 で呼んで続ける。制作担当者に新しい会話・アプリの開き直しを頼まない。' );
			$lines[] = '3. 前は使えていたのに、ツールが見えなくなった・401 で断られるようになった：1. で確かめる。「トークンが使えません」なら、トークンが止められている（管理者。「管理者に送る文」で新しい「AI に貼る文」を頼む）。';
		}
		$lines[] = ( $oauth ? '5' : '4' ) . '. ツールの返事が ok:false のときは、error.who_fixes（admin＝管理者・requester＝制作担当者・ai＝あなた）と error.next_step に従う。';
		$lines[] = '';
		$lines[] = 'ツールが使えないあいだも、WordPress の管理画面・サイトへのログイン・ブラウザの操作で代わりをしないでください（写真のアップロードも同じです）。下書きと写真は、この MCP サーバーのツールだけで扱います（写真は get-upload-url、コマンドを実行できなければ prepare-upload → upload-chunk → finish-upload。ツールが最初は見えないアプリでは、ツールの一覧を ship-content や upload で探し、なければ' . ( '' === $sh ? '新しい会話にしてください' : '手元の呼び出し（' . $sh . ' ツール名）で呼んでください' ) . '）。制作担当者に WordPress の ID・パスワードを聞く必要もありません。つながりを直してから続けてください。';
		$lines[] = '原因が管理者のときだけ、制作担当者に「管理者に送る文」を作って見せ、それをコピーして管理者に送るよう伝えてください。文には、サイトの入口の URL・いつ・何をしたか・出た言葉やコード・確かめた結果（上の状態など）・request_id（あれば）・使っている AI の名前を入れます。招待コード・トークン・パスワードは入れないでください。';
		$lines[] = '原因が制作担当者の側（パソコン・アプリ・入力の写し間違いなど）のときは、管理者には送らせず、何をどう直すかを短く伝えてください。どちらか分からないときは決めつけず、確かめた結果を制作担当者に見せて、もう一度一緒に確かめてください。';
		return $lines;
	}

	// ---- 内部 -----------------------------------------------------------------

	private static function used_key( string $invite_hash ): string {
		return 'ship_content_mcp_inv_used_' . substr( hash( 'sha256', $invite_hash ), 0, 32 );
	}

	private static function random_secret(): string {
		return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
	}

	/**
	 * @param array<string,string> $data
	 */
	private static function store( string $raw, string $kind, string $key_id, string $client_id, int $expires, array $data = array() ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Installer::table( 'oauth_tokens' ),
			array(
				'token_hash' => hash( 'sha256', $raw ),
				'kind'       => $kind,
				'key_id'     => $key_id,
				'client_id'  => $client_id,
				'data'       => array() === $data ? null : (string) wp_json_encode( $data ),
				'created_at' => time(),
				'expires_at' => $expires,
				'used_at'    => 0,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d' )
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function find_token( string $raw, string $kind ): ?array {
		global $wpdb;
		if ( '' === $raw || strlen( $raw ) > 200 ) {
			return null;
		}
		$t   = Installer::table( 'oauth_tokens' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE token_hash = %s AND kind = %s", hash( 'sha256', $raw ), $kind ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array{error:string,error_description:string}
	 */
	private static function err( string $code, string $desc ): array {
		return array(
			'error'             => $code,
			'error_description' => $desc,
		);
	}
}
