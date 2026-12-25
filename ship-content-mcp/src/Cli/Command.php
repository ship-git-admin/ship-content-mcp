<?php
/**
 * WP-CLI：wp ship-content-mcp status|selftest|enable|disable|post-type <name> <status>|keys [list|token|revoke]|references [show|import|clear]|lessons [show|approve|reject|on|off] <id>|prelaunch [--yes]|cleanup-tests [--yes]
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
use ShipContentMcp\Core\DomainError;
use ShipContentMcp\Core\Settings;
use ShipContentMcp\MCP\Abilities;
use ShipContentMcp\Media\PhotoGeometry;
use ShipContentMcp\Media\PhotoStage;
use ShipContentMcp\Media\UploadService;
use ShipContentMcp\Metrics\Summary;
use ShipContentMcp\Metrics\Viewer;
use ShipContentMcp\Metrics\Work;
use ShipContentMcp\Policy\Policies;
use ShipContentMcp\Policy\References;
use ShipContentMcp\Security\AccessGate;
use ShipContentMcp\Policy\Lessons;
use ShipContentMcp\Security\AuditLog;
use ShipContentMcp\Security\ConnectionInfo;
use ShipContentMcp\Security\DeviceKeys;
use ShipContentMcp\Security\IpRules;
use ShipContentMcp\Security\RequestContext;

defined( 'ABSPATH' ) || exit;

final class Command {

	/** @var list<array{0:string,1:bool,2:string}> */
	private array $results = array();

	/**
	 * 学んだルール（0.9.56）を見る・採用する・見送る・止める。
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : show（既定）・approve・reject・on・off・log
	 *
	 * [<id>]
	 * : ルールの id（b01・s3 など）
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function lessons( array $args, array $assoc ): void {
		unset( $assoc );
		$action = $args[0] ?? 'show';
		$id     = (string) ( $args[1] ?? '' );
		if ( in_array( $action, array( 'approve', 'reject', 'on', 'off' ), true ) ) {
			if ( ! preg_match( '/^[bs][0-9]+$/', $id ) ) {
				\WP_CLI::error( 'ルールの id を指定してください（例：s3）' );
			}
			$changed = Lessons::act( $id, $action, get_current_user_id() );
			if ( $changed ) {
				AuditLog::write( 'admin', 'ok', '', 'lessons ' . $action . ' ' . $id . ' via cli' );
			}
			\WP_CLI::success( $changed ? '保存しました' : '変更はありませんでした' );
			return;
		}
		if ( 'log' === $action ) {
			$rows = array();
			foreach ( array_reverse( Lessons::get()['log'] ) as $l ) {
				$rows[] = array(
					'id'          => $l['id'],
					'post'        => $l['post_id'],
					'field'       => $l['field'],
					'kind'        => $l['kind'],
					'instruction' => mb_substr( (string) $l['instruction'], 0, 40 ),
					'rule'        => $l['rule'],
				);
			}
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'post', 'field', 'kind', 'instruction', 'rule' ) );
			return;
		}
		$rows = array();
		foreach ( Lessons::all() as $r ) {
			$rows[] = array(
				'id'     => $r['id'],
				'status' => $r['status'],
				'origin' => $r['origin'],
				'kind'   => $r['kind'],
				'posts'  => $r['posts'],
				'text'   => $r['text'],
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'status', 'origin', 'kind', 'posts', 'text' ) );
		\WP_CLI::log( '有効なルールの字数：' . Lessons::active_chars() . '字（最初の返事は ' . Lessons::BUDGET_FIRST . '字まで）' );
	}

	/**
	 * 参考の記事（0.9.38）を見る・入れる・消す。
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : show（読み分けた結果）/ import（ファイルの文で置き換える）/ clear（空にする）
	 * ---
	 * default: show
	 * ---
	 *
	 * [<file>]
	 * : import のとき：参考の記事の文のファイル（UTF-8。形は管理画面「参考の記事」のタブ）
	 *
	 * [--post-type=<name>]
	 * : 投稿タイプ（既定 works）
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function references( array $args, array $assoc ): void {
		$action    = $args[0] ?? 'show';
		$post_type = sanitize_key( (string) ( $assoc['post-type'] ?? 'works' ) );
		if ( ! in_array( $post_type, PostTypes::allowed(), true ) ) {
			\WP_CLI::error( '使えない投稿タイプです：' . $post_type );
		}
		if ( 'import' === $action || 'clear' === $action ) {
			$text = '';
			if ( 'import' === $action ) {
				$file = (string) ( $args[1] ?? '' );
				if ( '' === $file || ! is_readable( $file ) ) {
					\WP_CLI::error( 'ファイルを読めません：' . $file );
				}
				$text   = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$parsed = References::parse( $text );
				foreach ( $parsed['errors'] as $err ) {
					\WP_CLI::warning( $err );
				}
				if ( array() === $parsed['items'] ) {
					\WP_CLI::error( '参考の記事が1本も読めませんでした（「=== 」の行と「■ 欄の名前」の行を確かめてください）' );
				}
				if ( mb_strlen( $text ) > References::MAX_LENGTH ) {
					\WP_CLI::error( '長すぎます（' . mb_strlen( $text ) . '字。' . References::MAX_LENGTH . '字まで）' );
				}
			}
			$changed = References::save( array( $post_type => $text ), get_current_user_id() );
			if ( $changed ) {
				AuditLog::write( 'admin', 'ok', '', 'references ' . $action . ' via cli' );
			}
			\WP_CLI::success( $changed ? '保存しました' : '変更はありませんでした' );
		}
		$items = References::for_type( $post_type );
		$rows  = array();
		foreach ( $items as $it ) {
			$rows[] = array(
				'n'      => $it['n'],
				'name'   => $it['name'],
				'work'   => implode( '、', $it['work'] ),
				'fields' => count( $it['fields'] ),
				'chars'  => $it['chars'],
			);
		}
		if ( array() === $rows ) {
			\WP_CLI::log( '参考の記事はありません（' . $post_type . '）' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'n', 'name', 'work', 'fields', 'chars' ) );
	}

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
		// 試験中に MCP で足したカテゴリ（試験の印つき。記事が付いていないものだけ消す）。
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
			\WP_CLI::success( '試験の下書き・写真・カテゴリはありません' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'ID', 'post_type', 'title' ) );
		if ( empty( $assoc['yes'] ) ) {
			\WP_CLI::log( count( $rows ) . ' 件あります。--yes を付けると消します（カテゴリは、試験でない記事が付いていないものだけ）。' );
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
		// 試験の下書きを消した後で、記事が付いていない試験のカテゴリを消す。
		foreach ( TermService::test_terms_without_posts() as $t ) {
			if ( true === wp_delete_term( $t->term_id, $t->taxonomy ) ) {
				++$n;
			}
		}
		AuditLog::write( 'admin', 'ok', '', 'cleanup-tests deleted ' . $n . ' items', array( 'auth' => 'cli' ) );
		\WP_CLI::success( $n . ' 件の試験の下書き・写真・カテゴリを消しました' );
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
	 * 記事ごとの計測（0.9.67）：閲覧キーを決める・外す・数え直す。
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : set-key（閲覧キーを標準入力から読む。サイトにはハッシュだけを置く）・clear-key（画面をなくす）・status・reset（記録を全部消して数え直す。コピーして作ったサイトで使う）
	 *
	 * [--yes]
	 * : reset のとき：確認なしで行う
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function metrics( array $args, array $assoc ): void {
		switch ( $args[0] ?? '' ) {
			case 'set-key':
				if ( ! Viewer::set_key( trim( (string) stream_get_contents( STDIN ) ) ) ) {
					\WP_CLI::error( '閲覧キーは' . Viewer::MIN_KEY . '字以上にしてください（標準入力で渡す）' );
				}
				\WP_CLI::success( '閲覧キーを決めました：' . admin_url( 'options-general.php?page=ship-content-mcp&tab=metrics' ) );
				return;
			case 'clear-key':
				delete_option( Viewer::OPTION );
				\WP_CLI::success( '閲覧キーを外しました（計測の画面は出ません。記録は続きます）' );
				return;
			case 'status':
				\WP_CLI::log( '閲覧キー：' . ( Viewer::available() ? 'あり' : 'なし' ) . ' / 記録：' . count( Work::rows() ) . '件' );
				return;
			case 'reset':
				\WP_CLI::confirm( '計測の記録を全部消します。よろしいですか？', $assoc );
				\WP_CLI::success( Work::reset() . '件を消しました' );
				return;
		}
		\WP_CLI::error( 'set-key・clear-key・status・reset のどれかを指定してください' );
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
		\WP_CLI::success( 'トークンを ' . $count . ' 件止め、MCP を止めました。続けて：wp plugin delete ship-content-mcp mcp-adapter --deactivate' );
	}

	/**
	 * トークンの一覧・発行・停止（トークンは発行のときだけ表示。サイトにはハッシュだけ）。
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : list / token / revoke（token はトークンの発行。この1回だけ表示する）
	 * ---
	 * default: list
	 * ---
	 *
	 * [--for-user=<id>]
	 * : token のとき：使うユーザーの ID（Content MCP Operator のユーザー。new で MCP 用のユーザーを作る）
	 *
	 * [--label=<label>]
	 * : token のとき：制作担当者の名前
	 *
	 * [--entry-url=<url>]
	 * : token のとき：設定に入れる入口（既定はこのサイトの入口。https の入口に変えるときに使う。パスは変えない。WP-CLI の --url とは別）
	 *
	 * [--basic-auth-stdin]
	 * : token のとき：サーバーの Basic 認証（ID:パスワード）を標準入力から読んで、設定の例に入れる（コマンドの履歴に残さないため。サーバーには保存しない）
	 *
	 * [--key-id=<id>]
	 * : revoke のとき：止めるトークンの鍵 ID
	 *
	 * [--format=<format>]
	 * : list のとき：table / json / csv / yaml
	 *
	 * @param list<string>          $args
	 * @param array<string,string>  $assoc
	 */
	public function keys( array $args, array $assoc ): void {
		$action = $args[0] ?? 'list';
		if ( 'token' === $action ) {
			$user_id  = $this->cli_user( (string) ( $assoc['for-user'] ?? '' ) );
			$endpoint = \ShipContentMcp\MCP\Server::endpoint();
			$url      = ConnectionInfo::normalize_url( '' === (string) ( $assoc['entry-url'] ?? '' ) ? $endpoint : (string) $assoc['entry-url'], $endpoint );
			if ( '' === $url ) {
				\WP_CLI::error( '入口の URL が違います（パスは ' . (string) wp_parse_url( $endpoint, PHP_URL_PATH ) . ' のままにしてください）' );
			}
			$basic = isset( $assoc['basic-auth-stdin'] ) ? trim( (string) stream_get_contents( STDIN ) ) : '';
			if ( ! ConnectionInfo::valid_basic_auth( $basic ) ) {
				\WP_CLI::error( 'Basic 認証は「ID:パスワード」の形にしてください' );
			}
			try {
				$t = DeviceKeys::add_token( $user_id, (string) ( $assoc['label'] ?? '' ), get_current_user_id() );
			} catch ( \InvalidArgumentException $e ) {
				\WP_CLI::error( $e->getMessage() );
			}
			AuditLog::write( 'admin', 'ok', '', 'token issued via cli for user #' . $user_id, array( 'key_id' => $t['key_id'], 'auth' => 'cli' ) );
			$cfg = ConnectionInfo::client_configs( 'ship-' . ConnectionInfo::default_name( $url ), $url, $t['token'], $basic );
			\WP_CLI::log( 'SHIP_MCP_KEY_ID=' . $t['key_id'] );
			\WP_CLI::log( '① 入口の URL：' );
			\WP_CLI::line( $url );
			\WP_CLI::log( '② トークン（この1回だけ表示。合鍵と同じなので、共有のチャンネル・AI の会話に貼らない）：' );
			\WP_CLI::line( $t['token'] );
			\WP_CLI::log( 'アプリごとの入れ方は、管理画面の「使い方（制作担当者向け）」にあります（ChatGPT のアプリはヘッダー X-Ship-MCP-Token に ②、Claude のアプリは拡張機能を入れて ② を貼る）。' );
			\WP_CLI::log( '--- Antigravity（mcp_config.json の mcpServers に足す） ---' );
			\WP_CLI::log( $cfg['antigravity'] );
			\WP_CLI::log( '--- Antigravity に登録するコマンド（ターミナル） ---' );
			\WP_CLI::log( $cfg['antigravity_cli'] );
			\WP_CLI::log( '--- Claude Code に登録するコマンド ---' );
			\WP_CLI::log( $cfg['claude_code'] );
			\WP_CLI::success( '発行しました' );
			return;
		}
		if ( 'revoke' === $action ) {
			$key_id = (string) ( $assoc['key-id'] ?? '' );
			$ok     = DeviceKeys::revoke( $key_id, get_current_user_id() );
			AuditLog::write( 'admin', $ok ? 'ok' : 'error', '', 'key revoked via cli', array( 'key_id' => $key_id, 'auth' => 'cli' ) );
			$ok ? \WP_CLI::success( '止めました：' . $key_id ) : \WP_CLI::error( '止められませんでした（ないトークンか、すでに止めたトークン）' );
			return;
		}
		if ( 'list' !== $action ) {
			\WP_CLI::error( 'list / token / revoke のどれかを指定してください（0.9.36 から、つなぎ方はトークンだけです）' );
		}
		$rows = array();
		foreach ( DeviceKeys::all() as $r ) {
			$rows[] = array(
				'key_id'     => $r['key_id'],
				'type'       => DeviceKeys::is_token( $r ) ? 'token' : 'old',
				'user_id'    => $r['user_id'],
				'label'      => $r['label'],
				'created_at' => $r['created_at'],
				'last_used'  => $r['last_used_at'] ?? '',
				'revoked_at' => $r['revoked_at'] ?? '',
			);
		}
		\WP_CLI\Utils\format_items( in_array( (string) ( $assoc['format'] ?? 'table' ), array( 'table', 'json', 'csv', 'yaml' ), true ) ? (string) ( $assoc['format'] ?? 'table' ) : 'table', $rows, array( 'key_id', 'type', 'user_id', 'label', 'created_at', 'last_used', 'revoked_at' ) );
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

		// --- つなぎ方はトークンだけ（0.9.36） ---
		global $wpdb;
		$old_classes = array();
		foreach ( array( 'OAuth', 'OAuthServer', 'SignatureAuth', 'SignatureCodec', 'SiteKey', 'NonceStore', 'ConnectionCode' ) as $c ) {
			if ( class_exists( '\\ShipContentMcp\\Security\\' . $c ) ) {
				$old_classes[] = $c;
			}
		}
		$routes30   = rest_get_server()->get_routes();
		$old_routes = array_values( array_filter( array_keys( $routes30 ), static fn( $r ) => str_starts_with( (string) $r, '/' . Consts::NS . '/oauth' ) ) );
		$old_tables = array();
		foreach ( array( 'nonces', 'oauth_clients', 'oauth_tokens' ) as $t ) {
			$name = \ShipContentMcp\Core\Installer::table( $t );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ) === $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$old_tables[] = $t;
			}
		}
		$this->check(
			'T30 古いつなぎ方（OAuth・署名・接続コード）の部品・窓口・表・設定がない',
			array() === $old_classes && array() === $old_routes && array() === $old_tables && false === get_option( 'ship_content_mcp_site_key' ) && ! array_key_exists( 'auth_oauth', $settings ) && ! array_key_exists( 'auth_signature', $settings ) && ! array_key_exists( 'auth_app_password', $settings ) && Consts::DB_VERSION === (int) get_option( Consts::OPTION_DB_VERSION ),
			implode( ',', array_merge( $old_classes, $old_routes, $old_tables ) )
		);
		$kt         = \ShipContentMcp\Core\Installer::table( 'keys' );
		$old_active = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$kt} WHERE revoked_at IS NULL AND public_key NOT LIKE %s", $wpdb->esc_like( DeviceKeys::TOKEN_MARK ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$this->check( 'T31 トークンでない行（古い鍵・招待コード・許可した接続）は止まっている', 0 === $old_active, (string) $old_active );
		$saved_auth = $_SERVER['HTTP_AUTHORIZATION'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$saved_tok  = $_SERVER['HTTP_X_SHIP_MCP_TOKEN'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		unset( $_SERVER['HTTP_X_SHIP_MCP_TOKEN'] );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer smcpo_' . str_repeat( 'A', 43 );
		$old_bearer                    = \ShipContentMcp\Security\TokenAuth::presented();
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer smcp_k0123456789abcdef_' . str_repeat( 'A', 43 );
		$new_bearer                    = \ShipContentMcp\Security\TokenAuth::presented();
		if ( null === $saved_auth ) {
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
		} else {
			$_SERVER['HTTP_AUTHORIZATION'] = $saved_auth;
		}
		if ( null !== $saved_tok ) {
			$_SERVER['HTTP_X_SHIP_MCP_TOKEN'] = $saved_tok;
		}
		$this->check( 'T32 受け付けるのはトークン（X-Ship-MCP-Token か Bearer smcp_）だけ', '' === $old_bearer && '' !== $new_bearer );
		$t36 = 'smcp_k0123456789abcdef_' . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
		$p36 = DeviceKeys::parse_token( $t36 );
		$this->check( 'T36 トークン：形を読めて、ハッシュが64文字以内で、違う秘密では合わない', null !== $p36 && strlen( DeviceKeys::token_hash( $p36['secret'] ) ) <= 64 && ! hash_equals( DeviceKeys::token_hash( $p36['secret'] ), DeviceKeys::token_hash( $p36['secret'] . 'x' ) ) && 'bad_format' === DeviceKeys::verify_token( 'smcp_bad' ) && 'unknown_key' === DeviceKeys::verify_token( $t36 ) );
		$this->check( 'T37 写真のアップロード用 URL の入口がある', isset( rest_get_server()->get_routes()['/' . \ShipContentMcp\Core\Consts::NS . '/upload/(?P<ticket>[a-f0-9]{48})'] ) );

		// --- 投稿タイプ・方針・ACF ---
		$this->check( 'T40 固定ページ・メディアは候補にならない', ! isset( PostTypes::candidates()['page'] ) && ! isset( PostTypes::candidates()['attachment'] ) );
		$allowed = PostTypes::allowed();
		$this->check( 'T41 使える投稿タイプがある', array() !== $allowed, implode( ',', $allowed ) );
		foreach ( $allowed as $pt ) {
			$p = Policies::for_output( $pt );
			$this->check( 'T42 制作方針の形：' . $pt, array() === array_diff( array( 'post_type', 'site_context', 'site_policy', 'type_policy', 'version', 'warnings' ), array_keys( $p['data'] ) ) && $p['data']['version'] >= 1 );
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
				$this->check( 'T62 公開されない分類には、カテゴリを足せない：' . $pt . '/' . $tx['name'], $ok, ! empty( $tx['can_add_terms'] ) ? '足せる' : '足せない（' . ( $tx['public'] ? '設定・状態' : '公開されない分類' ) . '）' );
			}
		}
		$this->check( 'T63 カテゴリの名前の比べ方（全角・半角・空白・大文字小文字）', TermService::key( 'ＡＢＣ　市' ) === TermService::key( 'abc市' ) && TermService::key( 'ﾉﾉｲﾁ' ) === TermService::key( 'ノノイチ' ) );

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
		$pt = DraftReview::page_text(
			array(
				array( 'where' => 'コンセプト説明文', 'text' => '色あせが気になっていました。' ),
				array( 'where' => '概要（1番目） › 地域', 'text' => '青葉市' ),
				array( 'where' => '施工前セクション（1番目） › ユニット（1番目） › 説明', 'text' => '外壁の色あせ' ),
				array( 'where' => '施工前セクション（2番目） › テキスト', 'text' => '外壁の色がうすくなっていました。' ),
			)
		);
		$this->check( 'T95 画面の順の全文（見出しは変わり目だけ・表は名前：値・写真の説明に（写真））', "【コンセプト説明文】\n色あせが気になっていました。\n\n【概要】\n地域：青葉市\n\n【施工前セクション】\n（写真）外壁の色あせ\n外壁の色がうすくなっていました。" === $pt );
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

		// --- トークンの設定の例（0.9.36：ChatGPT のアプリ・Antigravity・Claude Code・拡張機能） ---
		$t_tok = 'smcp_k0123456789abcdef_' . str_repeat( 'Q', 43 );
		$t_cfg = ConnectionInfo::client_configs( 'ship-example', 'http://example.test/wp-json/ship-content/mcp', $t_tok, 'gate:pw' );
		$t_agy = json_decode( $t_cfg['antigravity'], true );
		$this->check(
			'T75 Antigravity の設定は serverUrl とヘッダー（X-Ship-MCP-Token・Basic）',
			is_array( $t_agy ) && 'http://example.test/wp-json/ship-content/mcp' === ( $t_agy['mcpServers']['ship-example']['serverUrl'] ?? '' ) && $t_tok === ( $t_agy['mcpServers']['ship-example']['headers']['X-Ship-MCP-Token'] ?? '' ) && 'Basic ' . base64_encode( 'gate:pw' ) === ( $t_agy['mcpServers']['ship-example']['headers']['Authorization'] ?? '' ),
			''
		);
		$this->check(
			'T76 Claude Code に登録する1行のコマンド（トークン・Basic 認証のヘッダー）と Codex の設定',
			str_starts_with( $t_cfg['claude_code'], "claude mcp add --transport http --scope user 'ship-example' 'http://example.test/wp-json/ship-content/mcp'" )
				&& false !== strpos( $t_cfg['claude_code'], "--header 'X-Ship-MCP-Token: " . $t_tok . "'" ) && false !== strpos( $t_cfg['claude_code'], "--header 'Authorization: Basic " . base64_encode( 'gate:pw' ) . "'" ) && false === strpos( $t_cfg['claude_code'], "\n" )
				&& str_starts_with( $t_cfg['codex'], '[mcp_servers.ship-example]' ) && false !== strpos( $t_cfg['codex'], '"X-Ship-MCP-Token" = "' . $t_tok . '"' ),
			''
		);
		$t_man = \ShipContentMcp\Admin\DesktopExtension::manifest( 'example', 'サンプル', 'http://example.test/wp-json/ship-content/mcp', '', SHIP_CONTENT_MCP_VERSION );
		$this->check(
			'T77 Claude のアプリの拡張機能：トークンは設定の欄から渡し、ファイルに入れない',
			'${user_config.token}' === ( $t_man['server']['mcp_config']['env']['SHIP_MCP_TOKEN'] ?? '' ) && ! empty( $t_man['user_config']['token']['sensitive'] ) && ! isset( $t_man['server']['mcp_config']['env']['SHIP_MCP_KEY_ID'] ) && \ShipContentMcp\Admin\DesktopExtension::available(),
			''
		);

		// --- 0.9.37：気をつける言葉・大げさな言葉・青空の設定・報告の項目・WebP ---
		$t_rd = array(
			array( 'where' => '施工後 › テキスト', 'text' => '外壁を塗り替え、新築のような外観になりました。下地を整えてから塗りました。' ),
			array( 'where' => 'お客様からの声', 'text' => '新築みたいで、整えてもらえて完璧です。' ),
		);
		$t_ex = array_values( array_filter( DraftReview::findings( $t_rd ), static fn( $f ) => 'exaggeration' === $f['kind'] ) );
		$t_cw = DraftReview::caution_findings( $t_rd, Policies::parse_caution( '- 気をつける言葉（使うときは、何をしたかと一緒に）：整える' ) );
		$t_pg = Abilities::photo_guide( 12 );
		$this->check(
			'T78 気をつける言葉・大げさな言葉（お客様の声は見ない）・青空は初期は「しない」・報告の項目',
			1 === count( $t_ex ) && 1 === count( $t_cw ) && is_string( $t_pg['sky_and_wires'] ) && is_array( Abilities::photo_guide( 12, true )['sky_and_wires'] ) && 9 === count( Abilities::REPORT ) && ! in_array( 'ship-content/import-image-url', Abilities::TOOLS, true ),
			'このサイトの方針：気をつける言葉 ' . count( Policies::caution_words() ) . ' 語・青空 ' . ( Policies::sky_enabled() ? 'する' : 'しない' )
		);
		$t_webp = '';
		$t_note = 'GD の WebP なし（試さない）';
		if ( function_exists( 'imagewebp' ) && function_exists( 'imagecreatetruecolor' ) && class_exists( '\\Imagick' ) ) {
			$t_img = imagecreatetruecolor( 32, 24 );
			ob_start();
			imagewebp( $t_img, null, 80 );
			$t_webp = (string) ob_get_clean();
			imagedestroy( $t_img );
		}
		$t_ok = true;
		if ( '' !== $t_webp ) {
			try {
				$t_m    = new \ReflectionMethod( PhotoStage::class, 'webp_for_imagick' );
				$t_read = (string) $t_m->invoke( null, $t_webp, 'image/webp' );
				$t_im   = new \Imagick();
				$t_im->readImageBlob( $t_read );
				$t_ok   = 32 === $t_im->getImageWidth() && 24 === $t_im->getImageHeight();
				$t_note = $t_read === $t_webp ? 'Imagick が WebP を読める' : 'Imagick が WebP を読めないので GD で PNG にして読む';
				$t_im->clear();
			} catch ( \Throwable $e ) {
				$t_ok   = false;
				$t_note = mb_substr( $e->getMessage(), 0, 80 );
			}
		}
		$this->check( 'T79 WebP の写真を作業場所に置ける（Imagick が WebP を読めないサーバーは GD で読む）', $t_ok, $t_note );

		// --- 参考の記事（0.9.38） ---
		$t_rt  = "説明の行\n=== 参考の記事\n名前: 外壁塗装（見本町）\n工事: 外壁塗装, 付帯部塗装\n良い所:\n- 施工中を工程ごとに書いている\n\n■ 使用商材・建材\n■外壁塗装\n見本塗料｜ミホンシリコンルーフ\n\n■ 施工中：下塗り\n写真の説明：外壁 下塗り\n下塗りは、上に重ねる塗料をよく密着させるための工程です。ひび割れの多い面には、厚みの出る下塗り材を選び、ローラーを細かく往復させて塗りました。\n=== 参考の記事\n名前: 浴室の交換\n工事: 設備交換\n■ 施工中：解体\n古い浴槽を外しました。\n=== 欄なし\n名前: 空";
		$t_rp  = References::parse( $t_rt );
		$t_sel = References::select( $t_rp['items'], '外壁 屋根', 3 );
		$t_rf  = DraftReview::reference_findings(
			array( array( 'where' => '施工中 › テキスト', 'text' => '下塗りは、上に重ねる塗料をよく密着させるための工程です。今回は北面のコケを落としてから、二階の窓まわりを先に塗りました。近所の方へも声をかけ、足場の音にも気を配りました。' ) ),
			array( array( 'name' => $t_rp['items'][0]['name'], 'reading' => References::reading( $t_rp['items'][0] ) ) )
		);
		$t_ff  = DraftReview::reference_fact_findings( array( array( 'where' => 'ご提案内容', 'text' => '外壁にはミホンシリコンルーフを使いました。' ) ), References::terms( $t_rp['items'] ), null );
		$this->check(
			'T80 参考の記事の読み分け・工事の内容での選び方・同じ言い回しと参考の記事にしかない商品名の知らせ',
			2 === count( $t_rp['items'] ) && 1 === count( $t_rp['errors'] ) && 1 === count( $t_sel ) && 1 === $t_sel[0]['n'] && array() === References::select( $t_rp['items'], 'トイレ', 3 ) && 1 === count( $t_rf ) && 'copy_reference' === $t_rf[0]['kind'] && 1 === count( $t_ff ) && 'reference_fact' === $t_ff[0]['kind'] && in_array( Abilities::GET_REFERENCES, Abilities::TOOLS, true ),
			'このサイトの参考の記事：' . implode( '・', array_map( static fn( $pt ) => $pt . ' ' . References::summary( $pt )['count'] . ' 本', PostTypes::allowed() ) )
		);

		// --- モザイク・隠した所の場所・写真の並べ方（0.9.39） ---
		$t_mz_ok   = true;
		$t_mz_note = 'Imagick なし（試さない）';
		if ( class_exists( '\\Imagick' ) ) {
			try {
				$t_src = new \Imagick();
				$t_src->newPseudoImage( 400, 300, 'plasma:fractal' );
				$t_src->setImageColorspace( \Imagick::COLORSPACE_SRGB );
				$t_mz = clone $t_src;
				$t_am = new \ReflectionMethod( PhotoStage::class, 'apply_mask' );
				$t_am->setAccessible( true );
				$t_am->invoke( null, $t_mz, array( 'x' => 100, 'y' => 100, 'w' => 80, 'h' => 40, 'style' => 'mosaic', 'color' => '' ) );
				$t_out_same = true;
				foreach ( array( array( 0, 0, 400, 99 ), array( 0, 141, 400, 159 ), array( 0, 100, 99, 40 ), array( 181, 100, 219, 40 ) ) as [ $x, $y, $w, $h ] ) {
					$t_a = $t_src->exportImagePixels( $x, $y, $w, $h, 'RGB', \Imagick::PIXEL_CHAR );
					$t_b = $t_mz->exportImagePixels( $x, $y, $w, $h, 'RGB', \Imagick::PIXEL_CHAR );
					$t_out_same = $t_out_same && $t_a === $t_b;
				}
				$t_in = $t_mz->exportImagePixels( 100, 100, 80, 40, 'RGB', \Imagick::PIXEL_CHAR );
				$t_cl = array();
				for ( $i = 0, $n = count( $t_in ); $i + 2 < $n; $i += 3 ) {
					$t_cl[ $t_in[ $i ] . ',' . $t_in[ $i + 1 ] . ',' . $t_in[ $i + 2 ] ] = true;
				}
				$t_mz_ok   = $t_out_same && count( $t_cl ) <= 32 && 10 === PhotoStage::mosaic_block( 80, 40 ) && 6 === PhotoStage::mosaic_block( 30, 12 );
				$t_mz_note = '四角の外は同じ：' . ( $t_out_same ? 'はい' : 'いいえ' ) . '・中の色の数 ' . count( $t_cl ) . '（32 以下）';
				$t_src->clear();
				$t_mz->clear();
			} catch ( \Throwable $e ) {
				$t_mz_ok   = false;
				$t_mz_note = mb_substr( $e->getMessage(), 0, 80 );
			}
		}
		$t_rot = PhotoGeometry::mask_rects( array( 'w' => 1000, 'h' => 600 ), array( array( 'op' => 'mask', 'x' => 100, 'y' => 50, 'w' => 40, 'h' => 20 ), array( 'op' => 'rotate', 'deg' => 90 ) ) );
		$t_lay = DraftReview::layout_findings( array( 'a' => array( array( 'ブロック' => 'u', 'レイアウト' => 'PC3カラム（type-c）', 'ユニット' => array( array( '画像' => '#1（横10×縦10）' ) ) ) ) ) );
		$this->check(
			'T81 モザイクは囲んだ四角の中だけ・回転の後の隠した所の場所・3カラムに写真1枚の知らせ（0.9.39）',
			$t_mz_ok && 1 === count( $t_rot ) && 530 === $t_rot[0]['x'] && 100 === $t_rot[0]['y'] && 1 === count( $t_lay ) && 'columns_over_photos' === $t_lay[0]['kind'] && in_array( 'mosaic', PhotoStage::MASK_STYLES, true ),
			$t_mz_note
		);

		// --- 隠す所は拡大の中で指定する（0.9.40） ---
		$t_ma = new \ReflectionMethod( PhotoStage::class, 'mask_area' );
		$t_ma->setAccessible( true );
		$t_zk = new \ReflectionMethod( PhotoStage::class, 'zoom_key' );
		$t_zk->setAccessible( true );
		$t_gr = PhotoGeometry::grid( 1600, 1200 );
		$t_st = array(
			'geom'         => array( 'w' => 1600, 'h' => 1200 ),
			'zooms_viewed' => array( $t_zk->invoke( null, array( 'x' => 160, 'y' => 120, 'w' => 160, 'h' => 120 ) ) => true ),
		);
		$t_mr = $t_ma->invoke( null, array( 'region' => array( 'x' => 10, 'y' => 10, 'w' => 10, 'h' => 10 ), 'x' => 50, 'y' => 50, 'w' => 25, 'h' => 25 ), $t_st, $t_gr, 0 );
		$t_er = array();
		foreach ( array(
			array( 'x' => 10, 'y' => 10, 'w' => 5, 'h' => 5 ),
			array( 'region' => array( 'x' => 30, 'y' => 30, 'w' => 10, 'h' => 10 ), 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50 ),
			array( 'region' => array( 'x' => 0, 'y' => 0, 'w' => 80, 'h' => 30 ), 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50 ),
		) as $t_bad ) {
			try {
				$t_ma->invoke( null, $t_bad, $t_st, $t_gr, 0 );
				$t_er[] = 'ok';
			} catch ( DomainError $e ) {
				$t_er[] = $e->admin_detail();
			}
		}
		$this->check(
			'T82 mask は拡大した region の中の割合で指定する（region なし・見ていない拡大・広すぎる拡大は断る）（0.9.40）',
			array( 'x' => 240, 'y' => 180, 'w' => 40, 'h' => 30 ) === $t_mr && array( 'mask needs region #0', 'mask region not viewed #0', 'mask region too large #0' ) === $t_er,
			json_encode( $t_mr ) . ' ' . implode( ' / ', $t_er )
		);

		// --- 登録の前の答え（0.9.41） ---
		$t_pa = new \ReflectionMethod( PhotoStage::class, 'privacy_answers' );
		$t_pa->setAccessible( true );
		$t_ps = array(
			'geom' => array( 'w' => 1600, 'h' => 1200 ),
			'base' => array( 'w' => 1600, 'h' => 1200 ),
			'ops'  => array(
				array( 'op' => 'mask', 'style' => 'mosaic', 'color' => '', 'x' => 10, 'y' => 10, 'w' => 40, 'h' => 20 ),
				array( 'op' => 'mask', 'style' => 'mosaic', 'color' => '', 'x' => 100, 'y' => 10, 'w' => 40, 'h' => 20 ),
			),
		);
		$t_full = array_fill_keys( array_keys( PhotoStage::PRIVACY_ITEMS ), 'none' );
		$t_pok  = $t_pa->invoke( null, array_merge( $t_full, array( 'nameplate' => 'masked: 1, 2', 'face' => 'unreadable', 'board' => 'kept:制作担当者が許可した' ) ), $t_ps );
		$t_pe   = array();
		foreach ( array(
			array( 'nameplate' => 'none' ),
			array_merge( $t_full, array( 'pole_tag' => 'masked:3' ) ),
			array_merge( $t_full, array( 'face' => 'ok' ) ),
		) as $t_bad ) {
			try {
				$t_pa->invoke( null, $t_bad, $t_ps );
				$t_pe[] = 'ok';
			} catch ( DomainError $e ) {
				$t_pe[] = $e->admin_detail();
			}
		}
		$this->check(
			'T83 写真の登録の前に、物ごとの答え（none・unreadable・masked:番号・kept:理由）を確かめる（0.9.41）',
			'masked:1,2' === ( $t_pok['nameplate'] ?? '' ) && 'unreadable' === ( $t_pok['face'] ?? '' ) && 'kept:制作担当者が許可した' === ( $t_pok['board'] ?? '' )
				&& array( 'privacy answers: ' . ( count( PhotoStage::PRIVACY_ITEMS ) - 1 ) . ' missing, 0 bad', 'privacy answers: 0 missing, 1 bad', 'privacy answers: 0 missing, 1 bad' ) === $t_pe,
			json_encode( $t_pok, JSON_UNESCAPED_UNICODE ) . ' ' . implode( ' / ', $t_pe )
		);

		// --- 登録する写真の長辺（0.9.42） ---
		$t_fl = array();
		foreach ( array(
			array( 405, false, 0, true ),    // 小さい：4倍の 1620
			array( 200, false, 0, true ),    // 小さい：4倍の 800
			array( 800, false, 0, true ),    // 小さい：4倍は 3200 → 2048
			array( 405, false, 0, false ),   // upscale=false：そのまま
			array( 1700, false, 0, true ),   // 小さくない：そのまま
			array( 3000, false, 0, true ),   // 大きい：2048 に縮める
			array( 405, true, 0, true ),     // 仕上げ：2048
			array( 405, false, 1024, true ), // long_side の指定
		) as [ $t_c, $t_d, $t_r, $t_u ] ) {
			$t_f    = PhotoStage::final_long( $t_c, $t_d, $t_r, $t_u );
			$t_fl[] = $t_f['long'] . ( $t_f['auto'] ? 'a' : '' );
		}
		$this->check(
			'T84 登録する写真の長辺：小さい写真は4倍まで・2048 までに拡大、upscale=false・long_side・仕上げのとき（0.9.42）',
			array( '1620a', '800a', '2048a', '405', '1700', '2048', '2048', '1024' ) === $t_fl,
			implode( ' ', $t_fl )
		);

		// --- 学んだルール（0.9.56）：WordPress を使わない部分だけ（オプションは書かない） ---
		$t_rules = Lessons::merge_rules(
			array( 'b02' ),
			array(
				array( 'id' => 's1', 'text' => 'お客様の声の欄は、声の後ろに結びの文を足さない。', 'kind' => 'format', 'fields' => array( '声' ), 'status' => 'active', 'posts' => array( 1, 2, 3 ) ),
				array( 'id' => 's2', 'text' => '見送った候補', 'kind' => 'other', 'status' => 'rejected', 'posts' => array( 1 ) ),
				array( 'id' => 's3', 'text' => '別の投稿タイプのルール', 'kind' => 'other', 'post_type' => 'blog', 'status' => 'active' ),
			)
		);
		$t_all  = Lessons::select( $t_rules, 'works', 100000 );
		$t_ids  = array_column( $t_all['rules'], 'id' );
		$t_voic = Lessons::select( $t_rules, 'works', 100000, 'お客様からの声' );
		$t_cut  = Lessons::select( $t_rules, 'works', 120 );
		$t_bmax = max( array_map( static fn( $r ) => mb_strlen( $r['text'] ), array_values( Lessons::BUILTIN ) ) );
		$this->check(
			'T85 学んだルール：止めた初期のルール・見送り・別の投稿タイプは渡さない、欄に関係するルールが先、字数の上限で切る、初期のルールは汎用の短い文（0.9.56）',
			! in_array( 'b02', $t_ids, true ) && ! in_array( 's2', $t_ids, true ) && ! in_array( 's3', $t_ids, true ) && 's1' === $t_ids[0]
			&& 's1' === $t_voic['rules'][0]['id'] && 'b04' === $t_voic['rules'][1]['id'] && ! in_array( 'b10', array_column( $t_voic['rules'], 'id' ), true )
			&& $t_cut['chars'] <= 120 && $t_cut['omitted'] > 0
			&& $t_bmax <= Lessons::RULE_MAX && ! Lessons::has_specific_number( implode( '', array_column( array_values( Lessons::BUILTIN ), 'text' ) ) )
			&& Lessons::normalize( 'A、b。 c' ) === Lessons::normalize( 'a b c' ) && '' === Lessons::clean_lesson( '<b></b> https://example.com/x ' )
			&& in_array( Abilities::RECORD_FIX, Abilities::TOOLS, true ) && in_array( Abilities::GET_LESSONS, Abilities::TOOLS, true )
			&& mb_strlen( implode( '', array_column( Lessons::select( Lessons::merge_rules( array(), array() ), 'works', Lessons::BUDGET_FIRST )['rules'], 'text' ) ) ) <= Lessons::BUDGET_FIRST,
			implode( ' ', $t_ids ) . ' / ' . implode( ' ', array_column( $t_voic['rules'], 'id' ) ) . ' / cut ' . $t_cut['chars'] . '+' . $t_cut['omitted']
		);

		// --- AI が一度に読む量（0.9.57） ---
		$t_rc = Policies::read_chars( PostTypes::allowed() );
		[ $t_ro, $t_rn ] = Lessons::fit_references( array( array( 'n' => 1, 'name' => 'x', 'good' => array(), 'fields' => array( array( 'name' => 'a', 'text' => str_repeat( 'あ', 20000 ) ) ) ), array( 'n' => 2, 'name' => 'y', 'good' => array(), 'fields' => array() ) ), Lessons::REFERENCES_BUDGET );
		$this->check(
			'T86 AI が一度に読む量：学んだルールは制作方針の残りの字数まで、参考の記事は1回 ' . Lessons::REFERENCES_BUDGET . '字まで（0.9.57）',
			Lessons::first_budget( $t_rc['total'] ) === max( 0, min( Lessons::BUDGET_FIRST, Lessons::READ_TARGET - $t_rc['total'] ) ) && 0 === Lessons::first_budget( Lessons::READ_TARGET + 1 )
			&& 1 === count( $t_ro ) && mb_strlen( $t_ro[0]['fields'][0]['text'] ) <= Lessons::REFERENCES_BUDGET + 20 && false !== mb_strpos( $t_rn, '2番' ),
			'policy ' . $t_rc['total'] . ' / lessons ' . Lessons::first_budget( $t_rc['total'] )
		);

		// --- 投稿タイプが2つ以上のとき（0.9.58） ---
		$t_cs = Abilities::creation_policy( true );
		$t_cn = Abilities::creation_policy( false );
		$t_mr = Lessons::merge_rules( array(), array(), array( 'works' ) );
		$this->check(
			'T87 投稿タイプが2つ以上なら最初の返事に投稿タイプごとの方針の中身を入れない・初期のルールは選んだ投稿タイプにだけ（0.9.58）',
			( array() === (array) $t_cn['type_policies'] || array() === (array) $t_cs['type_policies'] )
			&& ( array() === (array) $t_cn['type_policies'] || isset( $t_cs['type_policy_chars'] ) )
			&& array() === Lessons::select( $t_mr, 'menu', 100000 )['rules'] && array() !== Lessons::select( $t_mr, 'works', 100000 )['rules'],
			'types ' . implode( ',', array_keys( (array) $t_cn['type_policies'] ) )
		);

		// --- 制作方針を行ごとに直す（0.9.59）：1回目は保存しない・印が合わなければ保存しない ---
		$t_v0 = Policies::version();
		$t_pe = '';
		$t_dr = array();
		try {
			$t_dr = Abilities::update_policy( array( 'scope' => 'site_context', 'request' => '自己テスト', 'changes' => array( array( 'op' => 'add', 'text' => '【自己テスト】この行は保存されない' ) ) ) );
			try {
				Abilities::update_policy( array( 'scope' => 'site_context', 'request' => '自己テスト', 'changes' => array( array( 'op' => 'add', 'text' => '【自己テスト】この行は保存されない' ) ), 'confirm_token' => '0000000000000000' ) );
			} catch ( DomainError $e ) {
				$t_pe = $e->error_code();
			}
		} catch ( DomainError $e ) {
			$t_pe = $e->error_code();
		}
		$this->check(
			'T88 update-policy：1回目は差分だけ返して保存しない・確認の印が違えば保存しない（0.9.59）',
			in_array( Abilities::UPDATE_POLICY, Abilities::TOOLS, true ) && $t_v0 === Policies::version()
			&& ( ( false === ( $t_dr['data']['saved'] ?? null ) && 16 === strlen( (string) ( $t_dr['data']['confirm_token'] ?? '' ) ) && 'POLICY-004' === $t_pe ) || ( 'off' === Settings::get()['ai_policy_edit'] && 'POLICY-003' === $t_pe ) ),
			'mode ' . Settings::get()['ai_policy_edit'] . ' / ' . $t_pe
		);

		// --- 記事ごとの計測（0.9.67） ---
		global $wpdb;
		$t_wt = \ShipContentMcp\Core\Installer::table( 'work' );
		$t_wr = static fn( int $at, string $e, int $id = 0 ) => array( 'at' => $at, 'post_id' => $id, 'user_id' => 1, 'key_id' => 'k', 'event' => $e, 'n' => 1, 'detail' => '' );
		$t_wa = Summary::articles( array( $t_wr( 1000, 'list-post-types' ), $t_wr( 1600, 'create-draft', 7 ), $t_wr( 1660, 'update-draft', 7 ), $t_wr( 9000, 'update-draft', 7 ) ) )[7] ?? array();
		$this->check(
			'T89 計測：表がある・離席を数えず、自分の見直しを往復に数えない・閲覧キーなしでは開かない（0.9.67）',
			$t_wt === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t_wt ) ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			&& 660 === ( $t_wa['seconds'] ?? 0 ) && 1 === ( $t_wa['rounds'] ?? 0 ) && 2 === ( $t_wa['saves'] ?? 0 ) && ! Viewer::unlocked(),
			'key ' . ( Viewer::available() ? 'set' : 'none' ) . ' / rows ' . count( Work::rows() )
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
