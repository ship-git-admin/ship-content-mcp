<?php
/**
 * 写真の分割転送（prepare-upload → upload-chunk × N → finish-upload）。
 *
 * 安全の決まり：
 * - JPEG・PNG・WebP だけ。拡張子・申告の MIME・先頭の印・getimagesize・finfo がすべて合うこと。大きさは設定の上限まで。
 * - 分割は 512 KiB（最後だけ残り）。大きさとハッシュ（SHA-256）を確かめる。同じ番号に違う中身が来たら拒否、同じ中身なら受け付ける（送り直し）。
 * - 分割の途中は DB に base64 のまま置く（公開の場所に置かない）。2時間で期限切れ。1人の転送中は10件まで。
 * - 仕上げで全体のハッシュ・大きさを確かめ、位置情報などのメタデータを消してから、WordPress のメディアに登録する（media_handle_sideload）。
 * - URL からの取得はしない（SSRF を防ぐ）。ほかのユーザーの転送は見えない・使えない。
 * - 同じ写真（同じハッシュ）がすでに MCP で登録されていれば、その添付 ID を返す（同じ写真を2回登録しない）。
 * - メディアの画像は、下書きのままでも URL を知っていれば見られる（WordPress の仕組み）。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Media;

use ShipContentMcp\Content\DraftService;
use ShipContentMcp\Content\PostTypes;
use ShipContentMcp\Core\DomainError;
use ShipContentMcp\Core\Installer;
use ShipContentMcp\Core\Settings;
use ShipContentMcp\Security\RequestContext;

defined( 'ABSPATH' ) || exit;

final class UploadService {

	public const TTL        = 7200;
	public const MAX_OPEN   = 10;
	public const MAX_PIXELS = 60000000;
	public const MAX_SIDE   = 15000;

	public const META_UPLOADED = '_ship_content_mcp_uploaded';
	public const META_SHA256   = '_ship_content_mcp_sha256';

	private const PURGE_OPTION = 'ship_content_mcp_upload_purged';

	public const PUBLIC_NOTICE = 'メディアに登録した写真は、記事が下書きのままでも、URL を知っていれば誰でも見られます（WordPress の仕組み）。公開してよい写真だけを登録してください。';

	/**
	 * @param array<string,mixed> $in post_type, filename, mime_type, size_bytes, sha256
	 * @return array{data:array<string,mixed>,warnings:list<string>}
	 * @throws DomainError
	 */
	public function prepare( array $in ): array {
		self::maybe_purge();
		$post_type = (string) ( $in['post_type'] ?? '' );
		PostTypes::assert_writable( $post_type );
		$name = (string) ( $in['filename'] ?? '' );
		$mime = (string) ( $in['mime_type'] ?? '' );
		$size = (int) ( $in['size_bytes'] ?? 0 );
		$sha  = strtolower( (string) ( $in['sha256'] ?? '' ) );
		$max  = (int) Settings::get()['media_max_mb'] * 1024 * 1024;
		$safe = sanitize_file_name( wp_basename( $name ) );
		$ext_mime = ImageSniff::mime_for_name( $safe );
		if ( '' === $safe || null === $ext_mime || $ext_mime !== $mime ) {
			throw new DomainError( 'MEDIA-002', 'extension/mime not allowed or mismatch: ' . $mime );
		}
		if ( $size <= 0 || $size > $max ) {
			throw new DomainError( 'MEDIA-002', 'size out of range: ' . $size, false, '写真の大きさが上限（' . (int) Settings::get()['media_max_mb'] . 'MB）を超えています' );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $sha ) ) {
			throw new DomainError( 'INPUT-001', 'bad sha256', false, 'sha256 はファイル全体の SHA-256（16進の小文字64文字）にしてください' );
		}
		$existing = self::find_existing( $sha );
		if ( $existing > 0 ) {
			return array(
				'data'     => array( 'already_uploaded' => true ) + self::attachment_info( $existing ),
				'warnings' => array( '同じ写真がすでに登録されているので、その添付 ID を返しました（転送は不要です）。' ),
			);
		}
		global $wpdb;
		$t    = Installer::table( 'uploads' );
		$user = get_current_user_id();
		$open = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE user_id = %d AND status = 'open' AND expires_at > %d", $user, time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( $open >= self::MAX_OPEN ) {
			throw new DomainError( 'MEDIA-001', 'too many open sessions', true, '転送中の写真が多すぎます。いまの転送を仕上げてから、もう一度お試しください' );
		}
		$id     = bin2hex( random_bytes( 16 ) );
		$chunks = ImageSniff::chunks_for( $size );
		$ok     = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$t,
			array(
				'session_id' => $id,
				'user_id'    => $user,
				'post_type'  => $post_type,
				'filename'   => mb_substr( $safe, 0, 200 ),
				'mime'       => $mime,
				'size'       => $size,
				'sha256'     => $sha,
				'chunk_size' => ImageSniff::CHUNK_SIZE,
				'chunks'     => $chunks,
				'status'     => 'open',
				'created_at' => time(),
				'expires_at' => time() + self::TTL,
			)
		);
		if ( ! $ok ) {
			throw new DomainError( 'SYS-001', 'upload session insert failed', true );
		}
		return array(
			'data'     => array(
				'already_uploaded'  => false,
				'upload_session_id' => $id,
				'chunk_size'        => ImageSniff::CHUNK_SIZE,
				'chunks'            => $chunks,
				'expires_at'        => gmdate( 'c', time() + self::TTL ),
				'how_to_send'       => self::how_to_send( $chunks ),
			),
			'warnings' => array( self::PUBLIC_NOTICE ),
		);
	}

	/**
	 * 分割の送り方（prepare-upload の返事）。AI が写真の base64 を自分で書き写さずに済むように、分割ごとのコマンドを渡す（0.9.7）。
	 *
	 * Codex などのコードの中でツールを呼べる AI は、1つのスクリプトの中でコマンドの出力をそのまま upload-chunk に渡せる
	 * （試験で、約21万字の base64 も欠けずに渡せた）。AI が自分の返事として base64 を書くと、長くて渡せない・間違える。
	 *
	 * @return array<string,mixed>
	 */
	public static function how_to_send( int $chunks ): array {
		$rows = array();
		for ( $i = 0; $i < $chunks; $i++ ) {
			$dd     = "dd if='<写真のファイルのパス>' bs=" . ImageSniff::CHUNK_SIZE . ' skip=' . $i . ' count=1 2>/dev/null';
			$rows[] = array(
				'index'          => $i,
				'base64_command' => $dd . " | base64 | tr -d '\\n'",
				'sha256_command' => $dd . ' | shasum -a 256 | cut -c1-64',
			);
		}
		return array(
			'note'   => '写真のデータ（base64）は、自分で書き写さないでください（長くて渡せない・間違える）。分割ごとに base64_command と sha256_command を実行し、その出力をそのまま upload-chunk の content_base64 と chunk_sha256 に渡します。コードの中でツールを呼べる AI（Codex の exec など）は、1つのスクリプトの中で、コマンドの出力を変数に入れて upload-chunk を呼び、最後に finish-upload を呼びます。<写真のファイルのパス> は手元の写真のパスに置き換えます。写真に誰でも開ける URL があるなら import-image-url、シェルでネットワークにつなげるなら get-upload-url（curl 1回）の方が簡単です。',
			'chunks' => $rows,
		);
	}

	/**
	 * 写真の URL から取り込む（import-image-url）。誰でも開ける http(s) の URL だけ（0.9.7）。
	 *
	 * - WordPress の wp_safe_remote_get で読む（このサーバーの中・内側のネットワークの宛先・変わったポートは断る。転送先も同じく確かめる）。
	 * - 読む大きさは写真の上限まで。JPEG・PNG・WebP だけ（中身で判定）。あとは get-upload-url・finish-upload と同じ登録（メタデータを消す）。
	 * - 誤りの記録には URL のホスト名だけを残す（URL に鍵が入っていることがあるため）。
	 *
	 * @param array<string,mixed> $in post_type, url, filename?, title?, alt?, attach_to_post_id?
	 * @return array{data:array<string,mixed>,warnings:list<string>,log:array<string,mixed>}
	 * @throws DomainError
	 */
	public function import_url( array $in ): array {
		$post_type = (string) ( $in['post_type'] ?? '' );
		PostTypes::assert_writable( $post_type );
		$url    = trim( (string) ( $in['url'] ?? '' ) );
		$parts  = wp_parse_url( $url );
		$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
		$host   = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || isset( $parts['user'] ) || isset( $parts['pass'] ) || false === wp_http_validate_url( $url ) ) {
			throw new DomainError( 'MEDIA-003', 'url not allowed: ' . $host, false, '取り込めない URL です（誰でも開ける http・https の URL だけ。このサーバーの中や社内のネットワークの宛先は読みません）' );
		}
		$parent = self::check_parent( (int) ( $in['attach_to_post_id'] ?? 0 ), $post_type );
		$max    = (int) Settings::get()['media_max_mb'] * 1024 * 1024;
		$res    = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 20,
				'redirection'         => 3,
				'limit_response_size' => $max + 1,
				'user-agent'          => 'ShipContentMCP/' . SHIP_CONTENT_MCP_VERSION . '; ' . home_url( '/' ),
				'headers'             => array( 'Accept' => 'image/jpeg, image/png, image/webp' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			throw new DomainError( 'MEDIA-003', 'fetch failed (' . $host . '): ' . $res->get_error_code(), true, '写真の URL を読めませんでした（' . $res->get_error_code() . '）。手元に写真があるなら get-upload-url で送ってください' );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			throw new DomainError( 'MEDIA-003', 'fetch http ' . $code . ' (' . $host . ')', 429 === $code || $code >= 500, '写真の URL が ' . $code . ' を返しました' . ( in_array( $code, array( 401, 403 ), true ) ? '（ログインが要る URL は読めません。写真を手元に保存して get-upload-url で送ってください）' : '' ) );
		}
		$body = (string) wp_remote_retrieve_body( $res );
		if ( '' === $body || strlen( $body ) > $max ) {
			throw new DomainError( 'MEDIA-002', 'size out of range: ' . strlen( $body ), false, '写真が空か、上限（' . (int) Settings::get()['media_max_mb'] . 'MB）を超えています' );
		}
		$mime = ImageSniff::sniff( substr( $body, 0, 16 ) );
		if ( null === $mime ) {
			throw new DomainError( 'MEDIA-002', 'not an allowed image (' . $host . ')', false, 'その URL の中身は JPEG・PNG・WebP の画像ではありません（写真のページではなく、写真そのものの URL を渡してください）' );
		}
		$ext  = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
		)[ $mime ];
		$base = (string) ( $in['filename'] ?? '' );
		if ( '' === $base ) {
			$base = rawurldecode( wp_basename( (string) ( $parts['path'] ?? '' ) ) );
		}
		$base     = sanitize_file_name( (string) pathinfo( $base, PATHINFO_FILENAME ) );
		$filename = ( '' !== $base ? mb_substr( $base, 0, 150 ) : 'photo' ) . '.' . $ext;
		$sha      = hash( 'sha256', $body );
		$existing = self::find_existing( $sha );
		if ( $existing > 0 ) {
			return array(
				'data'     => array( 'already_uploaded' => true ) + self::attachment_info( $existing ),
				'warnings' => array( '同じ写真がすでに登録されているので、その添付 ID を返しました。' ),
				'log'      => array( 'post_id' => $existing ),
			);
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = (string) wp_tempnam( $filename );
		try {
			if ( '' === $tmp || false === file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				throw new DomainError( 'SYS-001', 'could not write temp file', true );
			}
			$stored = $this->store( $tmp, $filename, $mime, $post_type, $parent, $in, $sha );
			$tmp    = '';
		} finally {
			if ( '' !== $tmp && file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
		return array(
			'data'     => $stored['data'] + array( 'source_host' => $host ),
			'warnings' => $stored['warnings'],
			'log'      => array( 'post_id' => $stored['id'] ),
		);
	}

	/**
	 * @param array<string,mixed> $in upload_session_id, index, content_base64, chunk_sha256
	 * @return array{data:array<string,mixed>,warnings:list<string>}
	 * @throws DomainError
	 */
	public function chunk( array $in ): array {
		$s     = self::session( (string) ( $in['upload_session_id'] ?? '' ) );
		$index = (int) ( $in['index'] ?? -1 );
		$want  = ImageSniff::expected_length( (int) $s['size'], $index );
		if ( $want < 0 || (int) $s['chunks'] !== ImageSniff::chunks_for( (int) $s['size'] ) ) {
			throw new DomainError( 'MEDIA-001', 'index out of range: ' . $index, false, '分割の番号が範囲外です（0〜' . ( (int) $s['chunks'] - 1 ) . '）' );
		}
		$b64 = (string) ( $in['content_base64'] ?? '' );
		$raw = ImageSniff::decode_base64( $b64 );
		if ( null === $raw ) {
			throw new DomainError( 'MEDIA-001', 'bad base64', false, 'content_base64 が base64 として読めません' );
		}
		if ( strlen( $raw ) !== $want ) {
			throw new DomainError( 'MEDIA-001', 'chunk length ' . strlen( $raw ) . ' != ' . $want, false, '分割の大きさが違います（この番号は ' . $want . ' バイト）' );
		}
		$sha = strtolower( (string) ( $in['chunk_sha256'] ?? '' ) );
		if ( ! hash_equals( hash( 'sha256', $raw ), $sha ) ) {
			throw new DomainError( 'MEDIA-001', 'chunk hash mismatch', true, '分割の SHA-256 が合いません（届く途中で壊れた可能性があります。送り直してください）' );
		}
		if ( 0 === $index && ImageSniff::sniff( $raw ) !== $s['mime'] ) {
			throw new DomainError( 'MEDIA-002', 'magic bytes do not match declared mime' );
		}
		global $wpdb;
		$t        = Installer::table( 'chunks' );
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$t} (session_id, idx, sha256, data, created_at) VALUES (%s, %d, %s, %s, %d)", $s['session_id'], $index, $sha, $b64, time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$warnings = array();
		if ( 1 !== $inserted ) {
			$prev = (string) $wpdb->get_var( $wpdb->prepare( "SELECT sha256 FROM {$t} WHERE session_id = %s AND idx = %d", $s['session_id'], $index ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			if ( '' === $prev ) {
				throw new DomainError( 'SYS-001', 'chunk insert failed', true );
			}
			if ( ! hash_equals( $prev, $sha ) ) {
				throw new DomainError( 'MEDIA-001', 'same index, different content', false, 'この番号には、別の中身がすでに届いています' );
			}
			$warnings[] = 'この番号はすでに届いています（同じ中身なので、そのまま受け付けました）。';
		}
		return array(
			'data'     => self::progress( $s ),
			'warnings' => $warnings,
		);
	}

	/**
	 * @param array<string,mixed> $in upload_session_id, title?, alt?, attach_to_post_id?
	 * @return array{data:array<string,mixed>,warnings:list<string>,log:array<string,mixed>}
	 * @throws DomainError
	 */
	public function finish( array $in ): array {
		global $wpdb;
		$s = self::session( (string) ( $in['upload_session_id'] ?? '' ), true );
		if ( 'done' === $s['status'] ) {
			$prev = json_decode( (string) $s['result'], true );
			return array(
				'data'     => is_array( $prev ) ? $prev + array( 'idempotent_replay' => true ) : array( 'attachment_id' => (int) $s['attachment_id'] ),
				'warnings' => array( 'この転送はすでに仕上げ済みです（同じ添付 ID を返しました）。' ),
				'log'      => array( 'post_id' => (int) $s['attachment_id'] ),
			);
		}
		$progress = self::progress( $s );
		if ( ! $progress['complete'] ) {
			throw new DomainError( 'MEDIA-001', 'chunks missing', true, 'まだ届いていない分割があります：' . implode( ', ', $progress['missing'] ) );
		}
		$parent = self::check_parent( (int) ( $in['attach_to_post_id'] ?? 0 ), (string) $s['post_type'] );

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( (string) $s['filename'] );
		try {
			$fh = ( '' !== (string) $tmp ) ? fopen( $tmp, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $fh ) {
				throw new DomainError( 'SYS-001', 'could not open temp file', true );
			}
			$t = Installer::table( 'chunks' );
			for ( $i = 0; $i < (int) $s['chunks']; $i++ ) {
				$b64 = (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$t} WHERE session_id = %s AND idx = %d", $s['session_id'], $i ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
				fwrite( $fh, (string) base64_decode( $b64, true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			clearstatcache( true, $tmp );
			if ( filesize( $tmp ) !== (int) $s['size'] || ! hash_equals( (string) $s['sha256'], (string) hash_file( 'sha256', $tmp ) ) ) {
				throw new DomainError( 'MEDIA-001', 'whole file size/hash mismatch', false, '写真全体の大きさか SHA-256 が、最初に申告したものと合いません' );
			}
			$stored = $this->store( $tmp, (string) $s['filename'], (string) $s['mime'], (string) $s['post_type'], $parent, $in, (string) $s['sha256'] );
			$tmp    = '';
		} finally {
			if ( '' !== $tmp && file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
		$wpdb->update( Installer::table( 'uploads' ), array( 'status' => 'done', 'attachment_id' => $stored['id'], 'result' => (string) wp_json_encode( $stored['data'] ) ), array( 'session_id' => $s['session_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( Installer::table( 'chunks' ), array( 'session_id' => $s['session_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array(
			'data'     => $stored['data'],
			'warnings' => $stored['warnings'],
			'log'      => array( 'post_id' => $stored['id'] ),
		);
	}

	/**
	 * 添付先（任意）が、同じ投稿タイプの書き込める下書きか。
	 *
	 * @throws DomainError
	 */
	public static function check_parent( int $parent, string $post_type ): int {
		if ( $parent <= 0 ) {
			return 0;
		}
		$p = get_post( $parent );
		if ( ! $p instanceof \WP_Post || 'draft' !== $p->post_status || $p->post_type !== $post_type || ! PostTypes::writable( $p->post_type ) ) {
			throw new DomainError( 'POST-001', 'attach_to_post_id not an editable draft', false, 'attach_to_post_id は、同じ投稿タイプの下書きにしてください' );
		}
		return $parent;
	}

	/**
	 * 一時ファイルの写真を確かめ、メタデータを消して、メディアに登録する（転送の仕上げと、アップロード用 URL の両方から使う）。
	 * 成功したら一時ファイルは WordPress が移す。失敗したら呼び出し側で消す。
	 *
	 * @param array<string,mixed> $in title?, alt?
	 * @return array{id:int,data:array<string,mixed>,warnings:list<string>}
	 * @throws DomainError
	 */
	public function store( string $tmp, string $filename, string $mime, string $post_type, int $parent, array $in, string $sha ): array {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		self::inspect( $tmp, $mime );
		$strip    = array(
			'gps_found' => false,
			'removed'   => false,
			'engine'    => '',
		);
		$warnings = array( self::PUBLIC_NOTICE );
		if ( Settings::get()['strip_metadata'] ) {
			$strip = MetadataStripper::strip( $tmp, $mime );
		} elseif ( MetadataStripper::has_gps( $tmp, $mime ) ) {
			$warnings[] = 'この写真には位置情報（GPS）が入っています（設定でメタデータを消さないことになっています）。';
		}
		$title = isset( $in['title'] ) ? mb_substr( sanitize_text_field( (string) $in['title'] ), 0, 200 ) : '';
		$id    = media_handle_sideload(
			array(
				'name'     => $filename,
				'tmp_name' => $tmp,
			),
			$parent,
			'' !== $title ? $title : null,
			array( 'post_author' => get_current_user_id() )
		);
		if ( is_wp_error( $id ) ) {
			throw new DomainError( 'MEDIA-001', 'media_handle_sideload: ' . $id->get_error_code(), false, '写真をメディアに登録できませんでした（' . $id->get_error_message() . '）' );
		}
		$id = (int) $id;
		if ( isset( $in['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', mb_substr( sanitize_text_field( (string) $in['alt'] ), 0, 300 ) );
		}
		update_post_meta(
			$id,
			self::META_UPLOADED,
			(string) wp_json_encode(
				array(
					'user_id'    => get_current_user_id(),
					'key_id'     => RequestContext::key_id(),
					'request_id' => RequestContext::request_id(),
					'at'         => gmdate( 'c' ),
				)
			)
		);
		update_post_meta( $id, self::META_SHA256, $sha );
		$test = PostTypes::testing( $post_type );
		if ( $test ) {
			update_post_meta( $id, DraftService::META_TEST, '1' );
		}
		if ( $strip['gps_found'] && $strip['removed'] ) {
			$warnings[] = '写真に入っていた位置情報（GPS）を消しました。';
		}
		return array(
			'id'       => $id,
			'data'     => self::attachment_info( $id ) + array(
				'metadata_removed'  => $strip['removed'],
				'gps_removed'       => $strip['gps_found'] && $strip['removed'],
				'attached_to'       => $parent,
				'test_marked'       => $test,
				'idempotent_replay' => false,
			),
			'warnings' => $warnings,
		);
	}

	/** 同じ写真（SHA-256）がすでに MCP で登録されていれば、その添付 ID（なければ 0）。 */
	public static function existing( string $sha ): int {
		return self::find_existing( $sha );
	}

	/**
	 * 登録した写真の情報（ID・形式・大きさ・URL）。URL は公開されている（下書きでも見られる）。
	 *
	 * @return array<string,mixed>
	 */
	public static function attachment_info( int $id ): array {
		$meta  = wp_get_attachment_metadata( $id );
		$file  = (string) get_attached_file( $id );
		$large = wp_get_attachment_image_src( $id, 'large' );
		return array(
			'attachment_id'  => $id,
			'mime_type'      => (string) get_post_mime_type( $id ),
			'width'          => (int) ( $meta['width'] ?? 0 ),
			'height'         => (int) ( $meta['height'] ?? 0 ),
			'filesize'       => is_file( $file ) ? (int) filesize( $file ) : 0,
			'url'            => (string) wp_get_attachment_url( $id ),
			'url_large'      => is_array( $large ) ? (string) $large[0] : '',
			'admin_edit_url' => admin_url( 'post.php?post=' . $id . '&action=edit' ),
		);
	}

	/**
	 * 中身が本当にその形式の画像か（getimagesize・finfo・先頭の印・大きさ）。
	 *
	 * @return array{width:int,height:int}
	 * @throws DomainError
	 */
	private static function inspect( string $path, string $mime ): array {
		$head = (string) file_get_contents( $path, false, null, 0, 16 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ImageSniff::sniff( $head ) !== $mime ) {
			throw new DomainError( 'MEDIA-002', 'magic bytes mismatch' );
		}
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $info ) || ( $info['mime'] ?? '' ) !== $mime ) {
			throw new DomainError( 'MEDIA-002', 'getimagesize failed or mime mismatch' );
		}
		[ $w, $h ] = $info;
		if ( $w < 1 || $h < 1 || $w > self::MAX_SIDE || $h > self::MAX_SIDE || $w * $h > self::MAX_PIXELS ) {
			throw new DomainError( 'MEDIA-002', 'dimensions out of range: ' . $w . 'x' . $h, false, '写真の縦横の大きさが範囲外です（' . $w . '×' . $h . '）' );
		}
		if ( function_exists( 'finfo_open' ) ) {
			$f = finfo_open( FILEINFO_MIME_TYPE );
			$m = $f ? (string) finfo_file( $f, $path ) : '';
			if ( $f && PHP_VERSION_ID < 80100 ) {
				finfo_close( $f ); // 8.1 からは要らず、8.5 で非推奨の警告が返事の頭に混ざる（0.9.25）
			}
			if ( '' !== $m && $m !== $mime ) {
				throw new DomainError( 'MEDIA-002', 'finfo mime mismatch: ' . $m );
			}
		}
		return array(
			'width'  => (int) $w,
			'height' => (int) $h,
		);
	}

	/**
	 * いまのユーザーの転送（ほかのユーザーの転送は「ない」と同じに扱う）。
	 *
	 * @return array<string,mixed>
	 * @throws DomainError
	 */
	private static function session( string $id, bool $allow_done = false ): array {
		global $wpdb;
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $id ) ) {
			throw new DomainError( 'MEDIA-001', 'bad session id', false, 'upload_session_id が違います' );
		}
		$t   = Installer::table( 'uploads' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE session_id = %s AND user_id = %d", $id, get_current_user_id() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $row ) ) {
			throw new DomainError( 'MEDIA-001', 'session not found', false, 'その転送は見つかりません（期限切れの可能性があります。prepare-upload からやり直してください）' );
		}
		if ( 'done' === $row['status'] && ! $allow_done ) {
			throw new DomainError( 'MEDIA-001', 'session already finished', false, 'この転送は仕上げ済みです' );
		}
		if ( 'open' === $row['status'] && (int) $row['expires_at'] < time() ) {
			throw new DomainError( 'MEDIA-001', 'session expired', false, 'この転送は期限切れです。prepare-upload からやり直してください' );
		}
		return $row;
	}

	/**
	 * @param array<string,mixed> $s
	 * @return array{received:int,chunks:int,complete:bool,missing:list<int>}
	 */
	private static function progress( array $s ): array {
		global $wpdb;
		$t    = Installer::table( 'chunks' );
		$have = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT idx FROM {$t} WHERE session_id = %s", $s['session_id'] ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$missing = array_values( array_diff( range( 0, (int) $s['chunks'] - 1 ), $have ) );
		return array(
			'received' => count( $have ),
			'chunks'   => (int) $s['chunks'],
			'complete' => array() === $missing,
			'missing'  => array_slice( $missing, 0, 20 ),
		);
	}

	private static function find_existing( string $sha ): int {
		$ids = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'meta_key'         => self::META_SHA256, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => $sha, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'suppress_filters' => true,
			)
		);
		return array() !== $ids ? (int) $ids[0] : 0;
	}

	/**
	 * 「試験中」の投稿タイプの、仕上げていない転送を消す（cleanup-tests から呼ぶ。試験のデータなので）。
	 *
	 * @param list<string> $post_types
	 */
	public static function purge_open_for( array $post_types ): int {
		global $wpdb;
		if ( array() === $post_types ) {
			return 0;
		}
		$u     = Installer::table( 'uploads' );
		$c     = Installer::table( 'chunks' );
		$holes = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$ids   = (array) $wpdb->get_col( $wpdb->prepare( "SELECT session_id FROM {$u} WHERE status = 'open' AND post_type IN ({$holes})", $post_types ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders
		foreach ( $ids as $id ) {
			$wpdb->delete( $c, array( 'session_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $u, array( 'session_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return count( $ids );
	}

	/**
	 * 期限切れの転送と、古い仕上げ済みの記録を消す（リクエストのついでに。WP-Cron に頼らない）。
	 */
	public static function maybe_purge( bool $force = false ): int {
		global $wpdb;
		$last = (int) get_option( self::PURGE_OPTION, 0 );
		if ( ! $force && time() - $last < 600 ) {
			return 0;
		}
		update_option( self::PURGE_OPTION, time(), false );
		$u   = Installer::table( 'uploads' );
		$c   = Installer::table( 'chunks' );
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT session_id FROM {$u} WHERE ( status = 'open' AND expires_at < %d ) OR ( status = 'done' AND created_at < %d )", time(), time() - DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		foreach ( $ids as $id ) {
			$wpdb->delete( $c, array( 'session_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $u, array( 'session_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return count( $ids );
	}
}
