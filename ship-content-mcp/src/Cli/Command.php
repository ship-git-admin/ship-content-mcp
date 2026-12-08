<?php
/**
 * WP-CLI：wp ship-content-mcp status|selftest|enable|disable|post-type <name> <status>|keys [list|invite|token|issue|add|revoke]|prelaunch [--yes]|cleanup-tests [--yes]
 *
 * selftest は読み取りが中心。書くのは、使い捨て番号の表への試験の行だけ（最後に消す）。ユーザー・投稿・鍵は作らない。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Cli;

use ShipContentMcp\ACF\SchemaReader;
use ShipContentMcp\Admin\Diagnostics;
use ShipContentMcp\Content\DraftReview;
use ShipContentMcp\Content\DraftService;
use ShipContentMcp\Content\PostTypes;
use ShipContentMcp\Content\StructureLock;
use ShipContentMcp\Content\TermService;
use ShipContentMcp\Core\Consts;
use ShipContentMcp\Core\Settings;
use ShipContentMcp\MCP\Abilities;
use ShipContentMcp\Media\UploadService;
use ShipContentMcp\Policy\Policies;
use ShipContentMcp\Security\AccessGate;
use ShipContentMcp\Security\AuditLog;
use ShipContentMcp\Security\ConnectionCode;
use ShipContentMcp\Security\DeviceKeys;
use ShipContentMcp\Security\IpRules;
use ShipContentMcp\Security\NonceStore;
use ShipContentMcp\Security\RequestContext;
use ShipContentMcp\Security\SignatureCodec;
use ShipContentMcp\Security\SiteKey;

defined( 'ABSPATH' ) || exit;

final class Command {

	/** @var list<array{0:string,1:bool,2:string}> */
	private array $results = array();

	/**
	 * 診断を表示する（書き込みなし）。
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table または json
	 * ---
	 * default: table
	 * ---
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function status( array $args, array $assoc ): void {
		unset( $args );
		$rows = Diagnostics::collect( false );
		\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'id', 'status', 'label', 'detail', 'remedy' ) );
	}

	/**
	 * 試験の印の付いた下書き・写真を消す（「試験中」の投稿タイプで MCP が作った下書きと、MCP で登録した写真だけ。公開済みは消さない）。
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : 付けたときだけ消す（付けなければ一覧を表示するだけ）
	 *
	 * @subcommand cleanup-tests
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function cleanup_tests( array $args, array $assoc ): void {
		unset( $args );
		$ids  = get_posts(
			array(
				'post_type'        => array_values( array_diff( get_post_types(), array( 'attachment', 'revision' ) ) ),
				'post_status'      => 'draft',
				'meta_key'         => DraftService::META_TEST, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => '1', // phpcs:ignore WordPress.DB.SlowDBQuery
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		$rows = array();
		foreach ( $ids as $id ) {
			if ( '' === (string) get_post_meta( $id, DraftService::META_CREATED, true ) ) {
				continue;
			}
			$rows[] = array(
				'ID'        => $id,
				'post_type' => get_post_type( $id ),
				'title'     => get_the_title( $id ),
			);
		}
		// 試験中に MCP で登録した写真（試験の印つき）。
		$media = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'meta_key'         => DraftService::META_TEST, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => '1', // phpcs:ignore WordPress.DB.SlowDBQuery
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		foreach ( $media as $id ) {
			if ( '' === (string) get_post_meta( $id, UploadService::META_UPLOADED, true ) ) {
				continue;
			}
			$rows[] = array(
				'ID'        => $id,
				'post_type' => 'attachment',
				'title'     => get_the_title( $id ),
			);
		}
		if ( ! empty( $assoc['yes'] ) ) {
			$testing = array_values( array_filter( PostTypes::allowed(), array( PostTypes::class, 'testing' ) ) );
			$purged  = UploadService::maybe_purge( true ) + UploadService::purge_open_for( $testing );
			if ( $purged > 0 ) {
				\WP_CLI::log( '写真の転送の記録（期限切れ・古い仕上げ済み・試験中の仕上げていないもの）を ' . $purged . ' 件消しました' );
			}
		}
		// 試験中に MCP で足した分類の語（試験の印つき。記事が付いていないものだけ消す）。
		$test_terms = get_terms(
			array(
				'taxonomy'   => array_values( get_taxonomies() ),
				'hide_empty' => false,
				'meta_key'   => TermService::META_TEST, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( is_array( $test_terms ) ? $test_terms : array() as $t ) {
			if ( $t instanceof \WP_Term && '' !== (string) get_term_meta( $t->term_id, TermService::META_AT, true ) ) {
				$rows[] = array(
					'ID'        => $t->term_id,
					'post_type' => 'term:' . $t->taxonomy,
					'title'     => $t->name,
				);
			}
		}
		if ( array() === $rows ) {
			\WP_CLI::success( '試験の下書き・写真・分類の語はありません' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'ID', 'post_type', 'title' ) );
		if ( empty( $assoc['yes'] ) ) {
			\WP_CLI::log( count( $rows ) . ' 件あります。--yes を付けると消します（分類の語は、試験でない記事が付いていないものだけ）。' );
			return;
		}
		$n = 0;
		foreach ( $rows as $r ) {
			if ( 'attachment' === $r['post_type'] ) {
				if ( wp_delete_attachment( (int) $r['ID'], true ) ) {
					++$n;
				}
			} elseif ( str_starts_with( (string) $r['post_type'], 'term:' ) ) {
				continue;
			} elseif ( 'draft' === get_post_status( $r['ID'] ) && wp_delete_post( (int) $r['ID'], true ) ) {
				++$n;
			}
		}
		// 試験の下書きを消した後で、記事が付いていない試験の語を消す。
		foreach ( TermService::test_terms_without_posts() as $t ) {
			if ( true === wp_delete_term( $t->term_id, $t->taxonomy ) ) {
				++$n;
			}
		}
		AuditLog::write( 'admin', 'ok', '', 'cleanup-tests deleted ' . $n . ' items', array( 'auth' => 'cli' ) );
		\WP_CLI::success( $n . ' 件の試験の下書き・写真・分類の語を消しました' );
	}

	/**
	 * 投稿タイプの使い方を変える（管理画面の基本設定の「使える投稿タイプ」と同じ）。
	 *
	 * 「試験合格」「稼働」にしたとき（または --reverify）は、いまの入力欄の構造を「確かめた構造」として記録する。
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : 投稿タイプの名前
	 *
	 * <status>
	 * : off（使わない）/ unverified / testing / tested / active
	 *
	 * [--reverify]
	 * : いまの構造を確かめ直したとして記録し直す
	 *
	 * @subcommand post-type
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function post_type( array $args, array $assoc ): void {
		[ $name, $status ] = array_pad( $args, 2, '' );
		if ( ! isset( PostTypes::candidates()[ $name ] ) ) {
			\WP_CLI::error( '使える候補の投稿タイプではありません：' . $name );
		}
		if ( 'off' !== $status && ! isset( Settings::STATUSES[ $status ] ) ) {
			\WP_CLI::error( 'status は off / ' . implode( ' / ', array_keys( Settings::STATUSES ) ) . ' のどれかにしてください' );
		}
		$before = Settings::get();
		$s      = $before;
		$row    = $s['post_types'][ $name ] ?? array( 'status' => 'unverified' );
		if ( 'off' === $status ) {
			$row['enabled'] = false;
		} else {
			$row['enabled']  = true;
			$row['status']   = $status;
			$row['verified'] = StructureLock::next_verified( $name, $status, $before, ! empty( $assoc['reverify'] ) );
		}
		$s['post_types'][ $name ] = $row;
		$after                    = Settings::save( $s );
		AuditLog::write( 'admin', 'ok', '', 'post-type ' . $name . ' => ' . $status . ' via cli', array( 'auth' => 'cli' ) );
		$v = $after['post_types'][ $name ]['verified']['groups'] ?? array();
		\WP_CLI::success( $name . '：' . ( 'off' === $status ? '使わない' : Settings::STATUSES[ $status ] ) . ( array() !== $v ? '（確かめた構造 ' . count( $v ) . 'グループ）' : '' ) );
	}

	/**
	 * MCP を受け付ける（管理画面の「MCP を受け付ける」と同じ）。
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function enable( array $args, array $assoc ): void {
		unset( $args, $assoc );
		$this->set_enabled( true );
	}

	/**
	 * MCP を止める。
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function disable( array $args, array $assoc ): void {
		unset( $args, $assoc );
		$this->set_enabled( false );
	}

	private function set_enabled( bool $on ): void {
		$s            = Settings::get();
		$s['enabled'] = $on;
		Settings::save( $s );
		AuditLog::write( 'admin', 'ok', '', ( $on ? 'enabled' : 'disabled' ) . ' via cli', array( 'auth' => 'cli' ) );
		\WP_CLI::success( $on ? 'MCP を受け付けます' : 'MCP を止めました' );
	}

	/**
	 * 公開の前に片付ける：発行したトークン・鍵をすべて止め、MCP を止める。そのあとプラグインを削除する（wp plugin delete ship-content-mcp mcp-adapter --deactivate）。
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : 確認なしで行う
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function prelaunch( array $args, array $assoc ): void {
		unset( $args );
		\WP_CLI::confirm( '発行したトークン・鍵をすべて止め、MCP を止めます。よろしいですか？', $assoc );
		$count        = DeviceKeys::revoke_all( get_current_user_id() );
		$s            = Settings::get();
		$s['enabled'] = false;
		Settings::save( $s );
		AuditLog::write( 'admin', 'ok', '', 'prelaunch cleanup via cli: revoked ' . $count . ', disabled', array( 'auth' => 'cli' ) );
		\WP_CLI::success( 'トークン・鍵を ' . $count . ' 件止め、MCP を止めました。続けて：wp plugin delete ship-content-mcp mcp-adapter --deactivate' );
	}

	/**
	 * 端末の鍵の一覧・登録・停止（公開鍵は指紋だけを表示。秘密鍵は受け付けない）。
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : list / invite / token / issue / add / revoke（invite は招待コード（ブラウザで許可する接続）、token はトークン、issue は接続コードの発行。どれもこの1回だけ表示する）
	 * ---
	 * default: list
	 * ---
	 *
	 * [--for-user=<id>]
	 * : invite・token・issue・add のとき：使うユーザーの ID（Content MCP Operator のユーザー。invite・token では new で MCP 用のユーザーを作る）
	 *
	 * [--label=<label>]
	 * : invite・token・issue・add のとき：制作担当者・端末の名前
	 *
	 * [--days=<n>]
	 * : invite のとき：招待コードの期限（日。既定は設定の値、初期 7）
	 *
	 * [--grant-days=<n>]
	 * : invite のとき：許可したあとの接続の期限（日。1〜365 か unlimited＝無期限。既定は設定の値、初期 90。画面の選択肢は 7・30・90・180・365・無期限）
	 *
	 * [--entry-url=<url>]
	 * : invite・token・issue のとき：コマンドに入れる入口（既定はこのサイトの入口。https の入口に変えるときに使う。パスは変えない。WP-CLI の --url とは別）
	 *
	 * [--basic-auth-stdin]
	 * : token・issue のとき：サーバーの Basic 認証（ID:パスワード）を標準入力から読んで、コマンド・コードに入れる（コマンドの履歴に残さないため。サーバーには保存しない）
	 *
	 * [--public-key=<base64>]
	 * : add のとき：中継プログラムの keygen が表示した公開鍵
	 *
	 * [--key-id=<id>]
	 * : revoke のとき：止める鍵の ID
	 *
	 * [--format=<format>]
	 * : list のとき：table / json / csv / yaml
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function keys( array $args, array $assoc ): void {
		$action = $args[0] ?? 'list';
		if ( 'invite' === $action ) {
			$user_id = $this->cli_user( (string) ( $assoc['for-user'] ?? '' ) );
			$endpoint = \ShipContentMcp\MCP\Server::endpoint();
			$url      = ConnectionCode::normalize_url( '' === (string) ( $assoc['entry-url'] ?? '' ) ? $endpoint : (string) $assoc['entry-url'], $endpoint );
			if ( '' === $url ) {
				\WP_CLI::error( '入口の URL が違います（パスは ' . (string) wp_parse_url( $endpoint, PHP_URL_PATH ) . ' のままにしてください）' );
			}
			try {
				$inv = \ShipContentMcp\Security\OAuth::issue_invite( $user_id, (string) ( $assoc['label'] ?? '' ), get_current_user_id(), isset( $assoc['days'] ) ? (int) $assoc['days'] : null, isset( $assoc['grant-days'] ) ? ( 'unlimited' === strtolower( (string) $assoc['grant-days'] ) ? \ShipContentMcp\Security\OAuth::GRANT_UNLIMITED : (int) $assoc['grant-days'] ) : null );
			} catch ( \InvalidArgumentException $e ) {
				\WP_CLI::error( $e->getMessage() );
			}
			AuditLog::write( 'admin', 'ok', '', 'invite issued via cli for user #' . $user_id . ' grant ' . $inv['grant_days'] . 'd', array( 'key_id' => $inv['key_id'], 'auth' => 'cli' ) );
			\WP_CLI::log( 'SHIP_MCP_KEY_ID=' . $inv['key_id'] );
			\WP_CLI::log( '接続の期限：' . ( \ShipContentMcp\Security\OAuth::GRANT_UNLIMITED === $inv['grant_days'] ? '無期限（止めるまで）' : '許可した日から ' . $inv['grant_days'] . ' 日' ) );
			\WP_CLI::log( '招待コード（この1回だけ表示。制作担当者はブラウザの「接続の許可」の画面に入れる。AI には貼らない。' . $inv['expires_at'] . ' UTC まで・1回だけ）：' );
			\WP_CLI::line( $inv['code'] );
			\WP_CLI::log( '--- AI に貼る文（秘密は入っていない） ---' );
			\WP_CLI::log( \ShipContentMcp\Security\OAuth::pm_prompt( 'ship-' . ConnectionCode::default_name( $url ), $url ) );
			\WP_CLI::success( '発行しました' );
			return;
		}
		if ( 'token' === $action ) {
			$who = (string) ( $assoc['for-user'] ?? '' );
			if ( 'new' === $who ) {
				$login = 'mcp-operator';
				for ( $i = 2; username_exists( $login ) && $i < 100; $i++ ) {
					$login = 'mcp-operator-' . $i;
				}
				$created = wp_insert_user(
					array(
						'user_login'   => $login,
						'user_pass'    => wp_generate_password( 40, true, true ),
						'display_name' => 'MCP 用ユーザー',
						'role'         => Consts::ROLE,
					)
				);
				if ( is_wp_error( $created ) ) {
					\WP_CLI::error( 'MCP 用のユーザーを作れませんでした：' . $created->get_error_message() );
				}
				$user_id = (int) $created;
				AuditLog::write( 'admin', 'ok', '', 'operator user created via cli: ' . $login, array( 'auth' => 'cli' ) );
				\WP_CLI::log( 'MCP 用のユーザーを作りました：' . $login . '（ID ' . $user_id . '）' );
			} else {
				$user_id = (int) $who;
			}
			$why = AccessGate::user_problem( $user_id );
			if ( '' !== $why ) {
				\WP_CLI::error( 'このユーザーは MCP を使えません：' . $why );
			}
			$endpoint = \ShipContentMcp\MCP\Server::endpoint();
			$url      = ConnectionCode::normalize_url( '' === (string) ( $assoc['entry-url'] ?? '' ) ? $endpoint : (string) $assoc['entry-url'], $endpoint );
			if ( '' === $url ) {
				\WP_CLI::error( '入口の URL が違います（パスは ' . (string) wp_parse_url( $endpoint, PHP_URL_PATH ) . ' のままにしてください）' );
			}
			$basic = isset( $assoc['basic-auth-stdin'] ) ? trim( (string) stream_get_contents( STDIN ) ) : '';
			if ( ! ConnectionCode::valid_basic_auth( $basic ) ) {
				\WP_CLI::error( 'Basic 認証は「ID:パスワード」の形にしてください' );
			}
			try {
				$t = DeviceKeys::add_token( $user_id, (string) ( $assoc['label'] ?? '' ), get_current_user_id() );
			} catch ( \InvalidArgumentException $e ) {
				\WP_CLI::error( $e->getMessage() );
			}
			AuditLog::write( 'admin', 'ok', '', 'token issued via cli for user #' . $user_id, array( 'key_id' => $t['key_id'], 'auth' => 'cli' ) );
			$cfg = ConnectionCode::client_configs( 'ship-' . ConnectionCode::default_name( $url ), $url, $t['token'], $basic );
			\WP_CLI::log( 'SHIP_MCP_KEY_ID=' . $t['key_id'] );
			\WP_CLI::log( 'トークン（この1回だけ表示。合鍵と同じなので、共有のチャンネルに貼らない）：' );
			\WP_CLI::line( $t['token'] );
			\WP_CLI::log( '--- AI に貼る文（Claude Code・Codex など） ---' );
			\WP_CLI::log( $cfg['prompt'] );
			\WP_CLI::log( '--- 自分で設定するとき：Claude Code ---' );
			\WP_CLI::log( $cfg['claude_code'] );
			\WP_CLI::log( '--- 自分で設定するとき：Codex ---' );
			\WP_CLI::log( $cfg['codex'] );
			\WP_CLI::success( '発行しました' );
			return;
		}
		if ( 'issue' === $action ) {
			$user_id = (int) ( $assoc['for-user'] ?? 0 );
			$why     = AccessGate::user_problem( $user_id );
			if ( '' !== $why ) {
				\WP_CLI::error( 'このユーザーは MCP を使えません：' . $why );
			}
			$basic = isset( $assoc['basic-auth-stdin'] ) ? trim( (string) stream_get_contents( STDIN ) ) : '';
			try {
				$r = ConnectionCode::issue( $user_id, (string) ( $assoc['label'] ?? '' ), (string) ( $assoc['entry-url'] ?? '' ), $basic, get_current_user_id() );
			} catch ( \InvalidArgumentException $e ) {
				\WP_CLI::error( $e->getMessage() );
			}
			AuditLog::write( 'admin', 'ok', '', 'connection code issued via cli for user #' . $user_id, array( 'key_id' => $r['key_id'], 'auth' => 'cli' ) );
			\WP_CLI::log( 'SHIP_MCP_KEY_ID=' . $r['key_id'] );
			\WP_CLI::log( '入口：' . $r['url'] . '（AI への登録の名前：ship-content-' . $r['name'] . '）' );
			\WP_CLI::log( '接続コード（この1回だけ表示。制作担当者に DM で渡す。合鍵と同じなので、共有のチャンネルに貼らない）：' );
			\WP_CLI::line( $r['code'] );
			\WP_CLI::success( '発行しました' );
			return;
		}
		if ( 'add' === $action ) {
			$user_id = (int) ( $assoc['for-user'] ?? 0 );
			$why     = AccessGate::user_problem( $user_id );
			if ( '' !== $why ) {
				\WP_CLI::error( 'このユーザーは MCP を使えません：' . $why );
			}
			try {
				$key_id = DeviceKeys::add( $user_id, (string) ( $assoc['label'] ?? '' ), (string) ( $assoc['public-key'] ?? '' ), get_current_user_id() );
			} catch ( \InvalidArgumentException $e ) {
				\WP_CLI::error( $e->getMessage() );
			}
			AuditLog::write( 'admin', 'ok', '', 'key added via cli for user #' . $user_id, array( 'key_id' => $key_id, 'auth' => 'cli' ) );
			\WP_CLI::log( 'SHIP_MCP_KEY_ID=' . $key_id );
			\WP_CLI::log( 'SHIP_MCP_SERVER_KEY=' . SiteKey::public_b64() );
			\WP_CLI::success( '登録しました' );
			return;
		}
		if ( 'revoke' === $action ) {
			$key_id = (string) ( $assoc['key-id'] ?? '' );
			$ok     = DeviceKeys::revoke( $key_id, get_current_user_id() );
			AuditLog::write( 'admin', $ok ? 'ok' : 'error', '', 'key revoked via cli', array( 'key_id' => $key_id, 'auth' => 'cli' ) );
			$ok ? \WP_CLI::success( '止めました：' . $key_id ) : \WP_CLI::error( '止められませんでした（ない鍵か、すでに止めた鍵）' );
			return;
		}
		if ( 'list' !== $action ) {
			\WP_CLI::error( 'list / invite / token / issue / add / revoke のどれかを指定してください' );
		}
		$rows = array();
		foreach ( DeviceKeys::all() as $r ) {
			$raw    = SignatureCodec::decode_public_key( (string) $r['public_key'] );
			$rows[] = array(
				'key_id'      => $r['key_id'],
				'user_id'     => $r['user_id'],
				'label'       => $r['label'],
				'type'        => \ShipContentMcp\Security\OAuth::kind( $r ),
				'fingerprint' => 'key' !== \ShipContentMcp\Security\OAuth::kind( $r ) ? '-' : ( null === $raw ? '?' : SignatureCodec::fingerprint( $raw ) ),
				'client'      => (string) ( $r['client'] ?? '' ),
				'expires_at'  => (string) ( $r['expires_at'] ?? '' ),
				'grant_days'  => 'invite' === \ShipContentMcp\Security\OAuth::kind( $r ) ? \ShipContentMcp\Security\OAuth::grant_label( \ShipContentMcp\Security\OAuth::grant_days( (int) ( $r['grant_days'] ?? 0 ) ) ) : '-',
				'created_at'  => $r['created_at'],
				'last_used'   => $r['last_used_at'] ?? '',
				'revoked_at'  => $r['revoked_at'] ?? '',
			);
		}
		\WP_CLI\Utils\format_items( in_array( (string) ( $assoc['format'] ?? 'table' ), array( 'table', 'json', 'csv', 'yaml' ), true ) ? (string) ( $assoc['format'] ?? 'table' ) : 'table', $rows, array( 'key_id', 'type', 'user_id', 'label', 'client', 'fingerprint', 'created_at', 'last_used', 'expires_at', 'grant_days', 'revoked_at' ) );
	}

	/** --for-user=<ID|new> のユーザー（new なら MCP 用のユーザーを作る）。使えなければ止める。 */
	private function cli_user( string $who ): int {
		if ( 'new' === $who ) {
			$login = 'mcp-operator';
			for ( $i = 2; username_exists( $login ) && $i < 100; $i++ ) {
				$login = 'mcp-operator-' . $i;
			}
			$created = wp_insert_user(
				array(
					'user_login'   => $login,
					'user_pass'    => wp_generate_password( 40, true, true ),
					'display_name' => 'MCP 用ユーザー',
					'role'         => Consts::ROLE,
				)
			);
			if ( is_wp_error( $created ) ) {
				\WP_CLI::error( 'MCP 用のユーザーを作れませんでした：' . $created->get_error_message() );
			}
			AuditLog::write( 'admin', 'ok', '', 'operator user created via cli: ' . $login, array( 'auth' => 'cli' ) );
			\WP_CLI::log( 'MCP 用のユーザーを作りました：' . $login . '（ID ' . (int) $created . '）' );
			return (int) $created;
		}
		$why = AccessGate::user_problem( (int) $who );
		if ( '' !== $why ) {
			\WP_CLI::error( 'このユーザーは MCP を使えません：' . $why );
		}
		return (int) $who;
	}

	/**
	 * 自己テスト（読み取り中心。ユーザー・投稿・鍵は作らない）。
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function selftest( array $args, array $assoc ): void {
		unset( $args, $assoc );
		$this->results = array();
		$settings      = Settings::get();
		AuditLog::mute( true );

		// --- 依存と登録 ---
		$this->check( 'T01 Abilities API がある', function_exists( 'wp_register_ability' ) );
		$this->check( 'T02 sodium がある', function_exists( 'sodium_crypto_sign_verify_detached' ) );
		foreach ( Abilities::TOOLS as $name ) {
			$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
			$meta    = $ability ? $ability->get_meta() : array();
			$this->check( 'T03 登録：' . $name, null !== $ability );
			$this->check( 'T04 非公開：' . $name, $ability && empty( $meta['public'] ) && empty( $meta['show_in_rest'] ) && isset( $meta['mcp']['public'] ) && false === $meta['mcp']['public'] );
		}
		$routes = rest_get_server()->get_routes();
		$this->check( 'T05 コアの REST に自作ツールが出ていない', ! self::abilities_in_rest( $routes ) );
		if ( $settings['disable_default_server'] ) {
			$this->check( 'T06 既定サーバーの入口がない', ! isset( $routes['/mcp/mcp-adapter-default-server'] ) );
		}
		if ( $settings['enabled'] && class_exists( '\\WP\\MCP\\Core\\McpAdapter' ) ) {
			$server = \WP\MCP\Core\McpAdapter::instance()->get_server( Consts::SERVER_ID );
			$this->check( 'T07 自作サーバーがある', null !== $server );
			$this->check( 'T08 入口がある ' . Consts::REST_ROUTE, isset( $routes[ Consts::REST_ROUTE ] ) );
			if ( $server ) {
				$this->check( 'T09 ツールは ' . count( Abilities::TOOLS ) . ' 件だけ', count( Abilities::TOOLS ) === $server->count_tools(), 'count=' . $server->count_tools() );
				foreach ( Abilities::TOOLS as $name ) {
					$this->check( 'T10 ツール名：' . str_replace( '/', '-', $name ), null !== $server->get_mcp_tool( str_replace( '/', '-', $name ) ) );
				}
				$this->check( 'T11 リソース・プロンプトはない', 0 === $server->count_resources() && 0 === $server->count_prompts() );
			}
		} else {
			\WP_CLI::log( '（MCP が停止中、または Adapter がないため、サーバーの試験 T07〜T11 は飛ばしました）' );
		}

		// --- 権限（HTTP から来たものとして） ---
		RequestContext::pretend_http_for_tests( true );
		$saved_user = get_current_user_id();
		wp_set_current_user( 0 );
		RequestContext::simulate_dispatch_for_tests( true );
		$this->check( 'T20 ログインなしは拒否', is_wp_error( AccessGate::ability() ) );
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		if ( array() !== $admins ) {
			wp_set_current_user( (int) $admins[0] );
			$this->check( 'T21 管理者（権限が強い）は拒否', '' !== AccessGate::user_problem( (int) $admins[0] ) && is_wp_error( AccessGate::ability() ) );
		}
		$subs = get_users(
			array(
				'role__in' => array( 'subscriber', 'reviewer' ),
				'number'   => 1,
				'fields'   => 'ID',
			)
		);
		if ( array() !== $subs ) {
			wp_set_current_user( (int) $subs[0] );
			$this->check( 'T22 専用の権限がないユーザーは拒否', 'no_access_cap' === AccessGate::user_problem( (int) $subs[0] ) && is_wp_error( AccessGate::ability() ) );
		}
		RequestContext::simulate_dispatch_for_tests( false );
		$ops = get_users(
			array(
				'capability' => Consts::CAP,
				'number'     => 1,
				'fields'     => 'ID',
			)
		);
		if ( array() !== $ops ) {
			wp_set_current_user( (int) $ops[0] );
			$this->check( 'T23 MCP の入口の外からは拒否（制作担当者のユーザーでも）', is_wp_error( AccessGate::ability() ) );
		}
		$this->check( 'T24 Cookie での接続は拒否', is_wp_error( AccessGate::transport() ) );
		wp_set_current_user( $saved_user );
		RequestContext::pretend_http_for_tests( false );
		RequestContext::reset_for_tests();

		// --- 入口の URL の判定 ---
		$this->route_tests();

		// --- 署名 ---
		$pair    = sodium_crypto_sign_keypair();
		$pk      = sodium_crypto_sign_publickey( $pair );
		$sk      = sodium_crypto_sign_secretkey( $pair );
		$ts      = (string) time();
		$msg     = SignatureCodec::canonical_request( 'POST', 'example.invalid', '/wp-json/ship-content/mcp', $ts, 'AAAAAAAAAAAAAAAAAAAAAA', 'k0123456789abcdef', '', '{"jsonrpc":"2.0"}' );
		$sig_raw = (string) base64_decode( SignatureCodec::sign( $msg, $sk ), true );
		$this->check( 'T30 正しい署名は通る', SignatureCodec::verify( $sig_raw, $msg, $pk ) );
		$tampered = SignatureCodec::canonical_request( 'POST', 'example.invalid', '/wp-json/ship-content/mcp', $ts, 'AAAAAAAAAAAAAAAAAAAAAA', 'k0123456789abcdef', '', '{"jsonrpc":"2.1"}' );
		$this->check( 'T31 本文を変えると通らない', $tampered !== $msg && ! SignatureCodec::verify( $sig_raw, $tampered, $pk ) );
		$this->check( 'T32 古い時刻は通らない', ! SignatureCodec::fresh( (string) ( time() - 301 ), time() ) && SignatureCodec::fresh( (string) ( time() - 299 ), time() ) );
		$test_key = 'k' . bin2hex( random_bytes( 8 ) );
		$nonce    = rtrim( strtr( base64_encode( random_bytes( 18 ) ), '+/', '-_' ), '=' );
		$first    = NonceStore::claim( $test_key, $nonce );
		$second   = NonceStore::claim( $test_key, $nonce );
		NonceStore::delete_for_key( $test_key );
		$this->check( 'T33 同じ番号は2回通らない', $first && ! $second );
		$site_pk = (string) base64_decode( SiteKey::public_b64(), true );
		$secret  = SiteKey::secret_raw();
		$res_msg = SignatureCodec::canonical_response( $nonce, 200, 'sess', '{}' );
		$this->check( 'T34 サイトの鍵で応答に署名できる', null !== $secret && '' !== $site_pk && SignatureCodec::verify( (string) base64_decode( SignatureCodec::sign( $res_msg, $secret ), true ), $res_msg, $site_pk ) );
		$pair35 = sodium_crypto_sign_keypair();
		$seed35 = substr( sodium_crypto_sign_secretkey( $pair35 ), 0, 32 );
		$code35 = ConnectionCode::encode( array( 'v' => 1, 'url' => \ShipContentMcp\MCP\Server::endpoint(), 'key_id' => 'k0123456789abcdef', 'seed' => base64_encode( $seed35 ), 'server_key' => $site_pk ? base64_encode( $site_pk ) : '' ) );
		$back35 = ConnectionCode::decode( "例\n" . $code35 . "\n" );
		$this->check( 'T35 接続コード：読み戻せて、種から同じ公開鍵ができる', is_array( $back35 ) && sodium_crypto_sign_publickey( sodium_crypto_sign_seed_keypair( (string) base64_decode( (string) $back35['seed'], true ) ) ) === sodium_crypto_sign_publickey( $pair35 ) && '' !== ConnectionCode::normalize_url( \ShipContentMcp\MCP\Server::endpoint(), \ShipContentMcp\MCP\Server::endpoint() ) );
		$t36 = 'smcp_k0123456789abcdef_' . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
		$p36 = DeviceKeys::parse_token( $t36 );
		$this->check( 'T36 トークン：形を読めて、ハッシュが64文字以内で、違う秘密では合わない', null !== $p36 && strlen( DeviceKeys::token_hash( $p36['secret'] ) ) <= 64 && ! hash_equals( DeviceKeys::token_hash( $p36['secret'] ), DeviceKeys::token_hash( $p36['secret'] . 'x' ) ) && 'bad_format' === DeviceKeys::verify_token( 'smcp_bad' ) && 'unknown_key' === DeviceKeys::verify_token( $t36 ) );
		$this->check( 'T37 写真のアップロード用 URL の入口がある', isset( rest_get_server()->get_routes()['/' . \ShipContentMcp\Core\Consts::NS . '/upload/(?P<ticket>[a-f0-9]{48})'] ) );
		$routes38 = rest_get_server()->get_routes();
		$inv38    = \ShipContentMcp\Security\OAuth::new_invite_code();
		$ver38    = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
		$ch38     = rtrim( strtr( base64_encode( hash( 'sha256', $ver38, true ) ), '+/', '-_' ), '=' );
		$as38     = \ShipContentMcp\Security\OAuthServer::authorization_server_metadata();
		$this->check(
			'T38 OAuth：入口があり、招待コード・PKCE・戻り先の判定が正しい',
			isset( $routes38['/' . \ShipContentMcp\Core\Consts::NS . '/oauth/token'], $routes38['/' . \ShipContentMcp\Core\Consts::NS . '/oauth/authorize'], $routes38['/' . \ShipContentMcp\Core\Consts::NS . '/oauth/register'] )
			&& '' !== \ShipContentMcp\Security\OAuth::normalize_invite( strtolower( $inv38 ) ) && '' === \ShipContentMcp\Security\OAuth::normalize_invite( 'ABCD' )
			&& strlen( \ShipContentMcp\Security\OAuth::invite_hash( 'X' ) ) <= 64
			&& \ShipContentMcp\Security\OAuth::pkce_ok( $ver38, $ch38 ) && ! \ShipContentMcp\Security\OAuth::pkce_ok( $ver38 . 'x', $ch38 )
			&& \ShipContentMcp\Security\OAuth::valid_redirect( 'http://127.0.0.1:53682/callback', false ) && ! \ShipContentMcp\Security\OAuth::valid_redirect( 'https://evil.example/cb', false ) && ! \ShipContentMcp\Security\OAuth::valid_redirect( 'javascript:alert(1)', false )
			&& \ShipContentMcp\Security\OAuth::valid_redirect( 'https://antigravity.google/oauth-callback', false ) && ! \ShipContentMcp\Security\OAuth::valid_redirect( 'https://antigravity.google/oauth-callback/x', false )
			&& \ShipContentMcp\Security\OAuth::redirect_matches( 'http://localhost:4000/cb', array( 'http://localhost:5000/cb' ) ) && ! \ShipContentMcp\Security\OAuth::redirect_matches( 'http://localhost:4000/other', array( 'http://localhost:5000/cb' ) )
			&& array( 'S256' ) === $as38['code_challenge_methods_supported'] && 'unknown_token' === \ShipContentMcp\Security\OAuth::verify_access( 'smcpo_' . $ver38 )
		);

		// --- 投稿タイプ・方針・ACF ---
		$this->check( 'T40 固定ページ・メディアは候補にならない', ! isset( PostTypes::candidates()['page'] ) && ! isset( PostTypes::candidates()['attachment'] ) );
		$allowed = PostTypes::allowed();
		$this->check( 'T41 使える投稿タイプがある', array() !== $allowed, implode( ',', $allowed ) );
		foreach ( $allowed as $pt ) {
			$p = Policies::for_output( $pt );
			$this->check( 'T42 制作方針の形：' . $pt, array( 'post_type', 'site_policy', 'type_policy', 'version', 'warnings' ) === array_keys( $p['data'] ) && $p['data']['version'] >= 1 );
			if ( ! function_exists( 'acf_get_field_groups' ) ) {
				continue;
			}
			$a = ( new SchemaReader() )->read( $pt );
			$b = ( new SchemaReader() )->read( $pt );
			$this->check( 'T43 構造の指紋が安定：' . $pt, $a['data']['schema_fingerprint'] === $b['data']['schema_fingerprint'], $a['data']['schema_fingerprint'] );
			$this->check( 'T44 新しい下書きの推定でグループが出る：' . $pt, count( $a['data']['field_groups'] ) > 0, count( $a['data']['field_groups'] ) . ' groups / ' . $a['data']['field_count'] . ' fields' );
			$recent = get_posts(
				array(
					'post_type'      => $pt,
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			);
			if ( array() !== $recent ) {
				$c = ( new SchemaReader() )->read( $pt, (int) $recent[0] );
				$this->check( 'T45 既存の投稿でグループが出る：' . $pt . ' #' . $recent[0], count( $c['data']['field_groups'] ) > 0, count( $c['data']['field_groups'] ) . ' groups, ' . $c['data']['schema_fingerprint'] );
			}
		}

		// --- ほかの操作を妨げない（管理者の REST はそのまま使える） ---
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		if ( array() !== $admins ) {
			$saved = get_current_user_id();
			wp_set_current_user( (int) $admins[0] );
			$r = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/types/post' ) );
			$this->check( 'T60 管理者の REST（/wp/v2/types）はそのまま使える', 200 === $r->get_status(), (string) $r->get_status() );
			wp_set_current_user( $saved );
		}
		foreach ( $allowed as $pt ) {
			if ( function_exists( 'acf_get_field_groups' ) ) {
				$a = StructureLock::current( $pt );
				$this->check( 'T61 構造の記録が安定：' . $pt, array() !== $a && StructureLock::current( $pt ) === $a, count( $a ) . ' groups' );
			}
			foreach ( PostTypes::taxonomies_with_terms( $pt ) as $tx ) {
				$ok = $tx['public'] || empty( $tx['can_add_terms'] );
				$this->check( 'T62 公開されない分類には、分類の語を足せない：' . $pt . '/' . $tx['name'], $ok, ! empty( $tx['can_add_terms'] ) ? '足せる' : '足せない（' . ( $tx['public'] ? '設定・状態' : '公開されない分類' ) . '）' );
			}
		}
		$this->check( 'T63 分類の語の名前の比べ方（全角・半角・空白・大文字小文字）', TermService::key( 'ＡＢＣ　市' ) === TermService::key( 'abc市' ) && TermService::key( 'ﾉﾉｲﾁ' ) === TermService::key( 'ノノイチ' ) );
		global $wpdb;
		$cols = (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . \ShipContentMcp\Core\Installer::table( 'keys' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$this->check( 'T64 招待コードごとの接続の期限（表の欄・選択肢・基本設定の値）', in_array( 'grant_days', $cols, true ) && \ShipContentMcp\Security\OAuth::grant_days() === max( 1, min( 365, (int) Settings::get()['oauth_grant_days'] ) ) && isset( \ShipContentMcp\Security\OAuth::grant_choices()[ \ShipContentMcp\Security\OAuth::grant_days() ] ) && 30 === \ShipContentMcp\Security\OAuth::grant_days( 30 ) && 365 === \ShipContentMcp\Security\OAuth::grant_days( 999 ), implode( ',', array_keys( \ShipContentMcp\Security\OAuth::grant_choices() ) ) );

		$np = Policies::parse_notation( "- そろえる表記：ヒビ割れ（「ひび割れ」と書かない）、破風板（「破風」）" );
		$this->check( 'T65 制作方針の「そろえる表記」の読み取りと数え方', 2 === count( $np ) && array( '「ひび割れ」1か所 → ヒビ割れ', '「破風」1か所 → 破風板' ) === Policies::notation_found( 'ひび割れと破風板と破風', $np ) && array() === Policies::parse_notation( '- そろえる表記：【例：ヒビ割れ（「ひび割れ」）】' ), count( Policies::notation_pairs() ) . ' 組（このサイトの方針）' );
		$this->check( 'T66 保存の返事の「次にすること」と手順の見直し', '' !== Abilities::NEXT_AFTER_SAVE && false !== mb_strpos( implode( '', Abilities::STEPS ), '保存の前の確かめ' ) && false !== mb_strpos( implode( '', Abilities::STEPS ), '加工' ) );

		// 下書きの通読（review-draft。0.9.25）：記事を作らずに、確かめの関数に文字列を渡して試す。
		$kinds = static function ( array $fields ): array {
			$reading = array();
			foreach ( $fields as $where => $text ) {
				$reading[] = array(
					'where' => $where,
					'text'  => $text,
				);
			}
			return array_count_values( array_column( DraftReview::findings( $reading ), 'kind' ) );
		};
		$pad_a = '近くの公園では、季節ごとに花が咲き、散歩する人の姿も見られます。工事の間は、通る方の安全にも気を配り、車の出入りには声をかけました。';
		$pad_b = '足場の組み立ては朝の早い時間に行い、近所の方へは前の週にあいさつに伺いました。洗濯物を干す時間も聞いておきました。';
		$rd    = DraftReview::reading(
			array(
				'ファーストビューレイアウト' => 'ビフォーアフター（layout03）',
				'画像'                       => '#101（横1024×縦768）',
				'ご要望'                     => "<p>色あせが気になっていました。<br />\n長く住める家にしたいです。</p>",
				'セクション'                 => array(
					array(
						'ブロック'   => 'ユニット（Unit）',
						'拡大機能'   => 'はい',
						'レイアウト' => 'ラージ/PC2カラム（type-b）',
					),
					array( 'テキスト' => '日当たりの強い面から色あせが進んでいました。' ),
				),
			),
			'見本町の外壁塗装'
		);
		$this->check( 'T67 通読の reading（画面の順・画像・選択肢・「はい」・ブロックを入れない・p と br は改行）', array( '題名', 'ご要望', 'セクション（2番目） › テキスト' ) === array_column( $rd, 'where' ) && "色あせが気になっていました。\n長く住める家にしたいです。" === $rd[1]['text'] );
		$k1 = $kinds(
			array(
				'概要'   => '外壁全体を高圧洗浄し、長年付着した汚れやコケを落としてから塗装しました。塗膜には、外壁材を雨水や紫外線から守る役割があります。' . $pad_a,
				'施工後' => $pad_b . '外壁全体を高圧洗浄して、長年付着した汚れやコケを落としてから塗装しました。新しい塗膜が、外壁材を雨水や紫外線から守ることで長持ちします。',
			)
		);
		$k2 = $kinds(
			array(
				'概要'     => '外壁にはミホンコートプレミアムシリコンを使いました。' . $pad_a,
				'キャッチ' => '外壁全体を高圧洗浄し、長年付着した汚れやコケを落としてから塗装しました。',
				'施工後'   => $pad_b . '仕上げのミホンコートプレミアムシリコンは、つやの残る塗料です。',
			)
		);
		$this->check( 'T68 通読の same_content・restate（別の長い欄の同じ文・言い回しは当たり、短い欄・商品名だけは当たらない）', 1 === ( $k1['same_content'] ?? 0 ) && 1 === ( $k1['restate'] ?? 0 ) && array() === $k2, wp_json_encode( array( $k1, $k2 ) ) );
		$k3 = $kinds(
			array(
				'施工前' => '色あせが進むと、塗膜が弱くなっている可能性があります。ヒビ割れから水が入る場合があります。欠けた所は、雨水が入りやすくなる可能性があります。汚れが残ると、密着しないことがあります。',
				'施工中' => '下地処理は重要です。乾かす時間を守ることが大切です。養生も欠かせません。',
			)
		);
		$k4 = $kinds(
			array(
				'施工前' => '色あせが進むと、塗膜が弱くなっているおそれがあります。欠けた所は、雨水が入りやすくなります。',
				'施工中' => '下地処理をすることが重要です。養生も欠かせません。',
			)
		);
		$this->check( 'T69 通読のぼかし・決まり文句（4回・二重・3回は当たり、少なければ当たらない）', 1 === ( $k3['hedge_many'] ?? 0 ) && 1 === ( $k3['hedge_double'] ?? 0 ) && 1 === ( $k3['stock_phrase'] ?? 0 ) && array() === $k4, wp_json_encode( array( $k3, $k4 ) ) );
		$k5 = $kinds(
			array(
				'声'     => "きれいになりました。\n近所の方にもほめられました。\nまたお願いしたいです。",
				'施工中' => '外壁の塗装の前に外壁を洗い、外壁の傷みを確かめました。外壁の塗膜の剥がれの補修から始めました。' . str_repeat( 'あ', 100 ) . '。',
			)
		);
		$k6 = $kinds(
			array(
				'声'     => "きれいになりました。\n\n近所の方にもほめられました。\n\nまたお願いしたいです。",
				'施工中' => '外壁塗装・屋根塗装・付帯部塗装を行いました。外壁の色、屋根の色、雨樋の色を合わせました。その外壁の色は、この家の印象を決めます。' . str_repeat( 'あ', 99 ) . '。',
			)
		);
		$this->check( 'T70 通読の1文ずつの改行・同じ語・長い文・「の」の連続（当たる例と当たらない例）', 1 === ( $k5['line_per_sentence'] ?? 0 ) && 1 === ( $k5['word_repeat'] ?? 0 ) && 1 === ( $k5['long_sentence'] ?? 0 ) && 1 === ( $k5['no_chain'] ?? 0 ) && array() === $k6, wp_json_encode( array( $k5, $k6 ) ) );
		$cl    = array();
		foreach ( PostTypes::allowed() as $pt ) {
			$cl[] = $pt . ' ' . mb_strlen( Policies::review_checklist( $pt ) ) . '字';
		}
		$this->check( 'T71 通読の checklist（制作方針の「保存の前の確かめ」「通読」の節を取り出す）', "# 保存の前の確かめ\n- 項目 1\n## 細かい確かめ\n- 項目 2" === Policies::sections( "# 守る決まり\n- 決まり\n# 保存の前の確かめ\n- 項目 1\n## 細かい確かめ\n- 項目 2\n# このサイトの設定\n- 設定", Policies::REVIEW_HEADINGS ) && '' === Policies::sections( "# 守る決まり\n- 決まり", Policies::REVIEW_HEADINGS ), 'このサイトの方針：' . implode( '、', $cl ) );
		$this->check( 'T72 保存の返事・手順・review-draft の返事が通読を案内する', false !== mb_strpos( Abilities::NEXT_AFTER_SAVE, 'review-draft' ) && false !== mb_strpos( implode( '', Abilities::STEPS ), 'review-draft' ) && false !== mb_strpos( Abilities::NEXT_AFTER_REVIEW, '1文だけの差し替えで済ませない' ) && in_array( Abilities::REVIEW_DRAFT, Abilities::TOOLS, true ) );

		$xr = static fn( string $t ): array => array( array( 'where' => 'ご提案内容', 'text' => $t ) );
		$xf = DraftReview::cross_findings( $xr( '北面にコケが多かったため、塗り残しやムラが出ないよう細部まで確かめながら塗り重ねました。' . $pad_a ), array( array( 'id' => 1, 'title' => '見本', 'exemplar' => true, 'reading' => $xr( '塗り残しやムラが出ないよう細部まで確かめながら塗り重ねる施工内容を、お客様にご提案しました。' . $pad_b ) ) ) );
		$this->check( 'T73 ほかの記事と比べる（見本の写しで当たり、比べる記事がなければ何も返さない）', 1 === count( $xf ) && 'copy_exemplar' === $xf[0]['kind'] && array() === DraftReview::cross_findings( $xr( $pad_a ), array() ) && in_array( 'shared_opening', DraftReview::KINDS, true ) && false !== mb_strpos( Abilities::NEXT_AFTER_REVIEW, 'copy_exemplar' ), wp_json_encode( $xf ) );

		$xo  = static fn( string $t ): array => array( array( 'where' => 'コンセプト説明文', 'text' => $t ) );
		$xso = array_values(
			array_filter(
				DraftReview::cross_findings( $xo( "青葉市にある築25年のお住まいです。外壁の各所にヒビ割れが出ていました。\n\n" . $pad_a ), array( array( 'id' => 1, 'title' => '見本', 'exemplar' => true, 'reading' => $xo( "若葉市にある築30年のお住まいです。外壁には色あせが目立っていました。\n\n" . $pad_b . '雨の日は作業を休み、乾くのを待ってから次の工程に進みました。' ) ) ) ),
				static fn( $f ) => 'shared_opening' === $f['kind']
			)
		);
		$this->check( 'T74 段落の書き出しは地名・数字を伏せて比べる（青葉市にある築25年／若葉市にある築30年）', 1 === count( $xso ) && false !== mb_strpos( $xso[0]['message'], '地名' ), wp_json_encode( $xso ) );

		// --- ブラウザの許可から、AI がコマンドで鍵を受け取り、その会話のまま使う（0.9.30〜0.9.32） ---
		$oa      = \ShipContentMcp\Security\OAuth::class;
		$p_http  = $oa::pm_prompt( 'ship-example', 'http://example.test/wp-json/ship-content/mcp' );
		$p_https = $oa::pm_prompt( 'ship-example', 'https://example.test/wp-json/ship-content/mcp' );
		$dv      = bin2hex( random_bytes( 24 ) );
		$pending = $oa::exchange_device( $dv, str_repeat( 'a', 43 ) );
		$oa::deny_device( $dv );
		$denied  = $oa::exchange_device( $dv, str_repeat( 'a', 43 ) );
		$ch      = str_repeat( 'B', 43 );
		$dp_r    = $oa::device_params( static fn( $k ) => array( 'r' => $dv . '.' . $ch )[ $k ] ?? '' );
		$dp_amp  = $oa::device_params( static fn( $k ) => array( 'd' => $dv, 'amp;c' => $ch )[ $k ] ?? '' );
		$wpdb_t  = $GLOBALS['wpdb'];
		$wpdb_t->delete( \ShipContentMcp\Core\Installer::table( 'oauth_tokens' ), array( 'token_hash' => hash( 'sha256', $dv ) ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$helper  = $oa::helper_script( 'ship-example', 'https://example.test/wp-json/ship-content/mcp' );
		$this->check(
			'T75 コマンドを実行できる AI は、手元の呼び出しを作って許可の画面を開き、鍵を受け取って登録し、その会話のまま使う（http も https も。/mcp の認証・codex mcp add を案内しない・URL の r=D.C と &amp; の形・まだ許可なし・取りやめ）',
			false !== strpos( $p_http, "B='http://example.test/wp-json/ship-content/oauth'" ) && false !== strpos( $p_http, '/approve?r=$D.$C' ) && false !== strpos( $p_http, $oa::DEVICE_GRANT ) && false !== strpos( $p_http, 'この URL は http なので' )
				&& false !== strpos( $p_https, "B='https://example.test/wp-json/ship-content/oauth'" ) && false !== strpos( $p_https, '/approve?r=$D.$C' ) && false !== strpos( $p_https, $oa::DEVICE_GRANT ) && false === strpos( $p_https, 'この URL は http なので' )
				&& false === strpos( $p_http . $p_https, '/mcp と打ち' ) && false === strpos( $p_http . $p_https, '/mcp → 登録した名前' ) && false === strpos( $p_https, 'codex mcp add ship-example' ) && false === strpos( $p_https, 'codex mcp login ship-example' )
				&& false !== strpos( $p_https, "<<'SHIP_MCP_END'" ) && false !== strpos( $p_https, "\nSHIP_MCP_END\n" ) && false !== strpos( $p_https, 'sh "$HOME/.ship-mcp/ship-example.sh" connect claude' ) && false !== strpos( $p_https, 'この会話でツールを使うとき' )
				&& false !== strpos( $helper, 'mcp add --transport http --scope user' ) && false !== strpos( $helper, 'echo "Authorization: Bearer $A" > "$K"' ) && ! preg_match( '/\\\\|`|\$\{/', $helper ) && false !== strpos( $helper, 'http_headers = { %s }' ) && false !== strpos( $helper, '-H @"$K"' ) && false !== strpos( $helper, 'Mcp-Session-Id' ) && false !== strpos( $helper, '"method":"tools/list"' ) && false !== strpos( $helper, 'Q="$O/.request.$$"' ) && false !== strpos( $helper, 'rm -f "$P" "$H/$N.sid"' ) && false === strpos( $helper, 'SHIP_MCP_END' )
				&& 'ship-examplerm' === $oa::safe_name( "ship-example'; rm" ) && false !== strpos( $oa::helper_script( "a'b", "https://x.test/wp-json/ship-content/mcp'\"" ), "N='ab'; U='https://x.test/wp-json/ship-content/mcp'; B='https://x.test/wp-json/ship-content/oauth'" )
				&& $oa::valid_device_code( $dv ) && ! $oa::valid_device_code( 'abc' ) && $oa::valid_challenge( str_repeat( 'A', 43 ) ) && ! $oa::valid_challenge( str_repeat( 'A', 42 ) )
				&& array( $dv, $ch ) === $dp_r && array( $dv, $ch ) === $dp_amp
				&& 'authorization_pending' === ( $pending['error'] ?? '' ) && 'access_denied' === ( $denied['error'] ?? '' ) && ! $oa::device_used( $dv ),
			( $pending['error'] ?? 'ok' ) . ' / ' . ( $denied['error'] ?? 'ok' )
		);

		// --- トークンの文も、AI が最後までつなぐ。サンドボックスでは外で実行する許可を求める（0.9.33） ---
		$t_tok = 'smcp_k0123456789abcdef_' . str_repeat( 'Q', 43 );
		$t_cfg = ConnectionCode::client_configs( 'ship-example', 'https://example.test/wp-json/ship-content/mcp', $t_tok, 'gate:pw' );
		$t_p   = $t_cfg['prompt'];
		$this->check(
			'T76 トークンの文も、手元の呼び出しとトークンのファイルを作って登録し、その会話のまま使う。両方の文に、サンドボックスの外で実行する許可を求める案内（設定の書き換え・開き直し・新しい会話を頼まない）',
			false !== strpos( $t_p, "KIND='token'" ) && false !== strpos( $t_p, "<<'SHIP_MCP_KEY'\nX-Ship-MCP-Token: " . $t_tok . "\nAuthorization: Basic " . base64_encode( 'gate:pw' ) . "\nSHIP_MCP_KEY\n" ) && 1 === substr_count( $t_p, $t_tok )
				&& false !== strpos( $t_p, 'sh "$HOME/.ship-mcp/ship-example.sh" connect claude' ) && false !== strpos( $t_p, 'この会話でツールを使うとき' ) && false === strpos( $t_p, '新しい会話にする・アプリを開き直す' )
				&& false !== strpos( $t_p, 'require_escalated' ) && false !== strpos( $p_https, 'require_escalated' ) && false !== strpos( $t_p, 'Could not resolve host' ) && false !== strpos( $p_https, 'Could not resolve host' )
				&& false !== strpos( $t_p, $oa::COPY_NG ) && false !== strpos( $p_https, $oa::COPY_NG ) && false !== strpos( $p_https, '" = "' . hash( 'sha256', $helper . "\n" ) . '" ]' ),
			''
		);

		// --- IP ---
		$this->check( 'T50 IP の判定', IpRules::allowed( '192.0.2.10', array( '192.0.2.0/24' ) ) && ! IpRules::allowed( '198.51.100.1', array( '192.0.2.0/24' ) ) && IpRules::allowed( '2001:db8::1', array( '2001:db8::/32' ) ) && IpRules::allowed( '203.0.113.5', array() ) && ! IpRules::is_valid_entry( '1.2.3.4/33' ) );

		AuditLog::mute( false );
		$fail = count( array_filter( $this->results, static fn( $r ) => ! $r[1] ) );
		foreach ( $this->results as [ $name, $ok, $note ] ) {
			\WP_CLI::log( ( $ok ? '[OK] ' : '[NG] ' ) . $name . ( '' !== $note ? '  (' . $note . ')' : '' ) );
		}
		if ( $fail > 0 ) {
			\WP_CLI::error( $fail . ' 件が不合格です（全 ' . count( $this->results ) . ' 件）' );
		}
		\WP_CLI::success( '全 ' . count( $this->results ) . ' 件が合格しました' );
	}

	private function route_tests(): void {
		$saved_uri  = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$saved_get  = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$home       = rtrim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' );
		$prefix     = '/' . trim( rest_get_url_prefix(), '/' );
		$cases      = array(
			array( $home . $prefix . '/ship-content/mcp', array(), true ),
			array( $home . $prefix . '/ship-content/mcp/', array(), true ),
			array( $home . '/index.php' . $prefix . '/ship-content/mcp', array(), true ),
			array( $home . '/?rest_route=/ship-content/mcp', array( 'rest_route' => '/ship-content/mcp' ), true ),
			array( $home . $prefix . '/wp/v2/posts', array(), false ),
			array( $home . $prefix . '/ship-content/mcp/../../wp/v2/posts', array(), false ),
			array( $home . $prefix . '/ship-content/mcpx', array(), false ),
			array( $home . '/?rest_route=/wp/v2/posts', array( 'rest_route' => '/wp/v2/posts' ), false ),
			array( $home . $prefix . '/ship-content/mcp?rest_route=/wp/v2/posts', array( 'rest_route' => '/wp/v2/posts' ), false ),
		);
		foreach ( $cases as [ $uri, $get, $expect ] ) {
			RequestContext::reset_for_tests();
			$_SERVER['REQUEST_URI'] = $uri;
			$_GET                   = $get;
			$_POST                  = array();
			$this->check( 'T12 入口の判定：' . $uri, $expect === RequestContext::is_mcp_url() );
		}
		RequestContext::reset_for_tests();
		if ( null === $saved_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $saved_uri;
		}
		$_GET  = $saved_get;
		$_POST = $saved_post;
	}

	/**
	 * @param array<string,mixed> $routes
	 */
	private static function abilities_in_rest( array $routes ): bool {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return false;
		}
		// コアの REST（wp-abilities/v1）が一覧に出すのは show_in_rest のものだけ。自作ツールの印を確かめる。
		foreach ( Abilities::TOOLS as $name ) {
			$ability = wp_get_ability( $name );
			if ( $ability && ! empty( $ability->get_meta()['show_in_rest'] ) ) {
				return true;
			}
		}
		unset( $routes );
		return false;
	}

	private function check( string $name, bool $ok, string $note = '' ): void {
		$this->results[] = array( $name, $ok, $note );
	}
}
