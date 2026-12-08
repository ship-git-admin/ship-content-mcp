<?php
/**
 * 自作の MCP サーバー（公式 MCP Adapter の create_server）。
 *
 * - 入口：/wp-json/ship-content/mcp（HTTP、Streamable HTTP の POST / DELETE）
 * - 載せるのは Abilities::TOOLS だけ。リソース・プロンプトはなし。
 * - 接続の権限：AccessGate::transport（有効・IP・認証の方法・専用の権限・低権限）
 * - MCP が無効のときは、サーバーを作らない（入口がない）。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\MCP;

use ShipContentMcp\Core\Consts;
use ShipContentMcp\Core\Settings;
use ShipContentMcp\Security\AccessGate;

defined( 'ABSPATH' ) || exit;

final class Server {

	/**
	 * サーバーの案内（initialize の instructions）。
	 *
	 * AI のアプリは、これを会話の初めに入れたり（Claude Code）、どのツールの説明にも付けたり（Codex）する。
	 * ツールが最初は見えず、AI が名前や説明で探す形のアプリもあるので、最初に呼ぶツールと写真の流れだけを、英語の言葉も入れて短く書く（0.9.5。0.9.37 で、ツールの全部の名前・順番は list-post-types の meta.steps・meta.tools に任せ、Codex で全部のツールの説明に付く分を約3分の1にした）。
	 */
	public const INSTRUCTIONS = 'WordPress の下書きを作る・直すツール（公開・削除はできない）。最初に list-post-types を呼ぶ（制作方針・手順・写真の手順 meta.photos・ツールの一覧 meta.tools が返る）。保存の後は review-draft。写真・画像（photo / image）は stage-photo → view-photo → edit-photo → register-photo で、返った attachment_id を使う。WordPress の管理画面・ログイン・ブラウザで代わりをしない。';

	private static string $last_error = '';

	/**
	 * @param object $adapter \WP\MCP\Core\McpAdapter
	 */
	public static function register( $adapter ): void {
		if ( ! Settings::enabled() ) {
			return;
		}
		$transport = '\\WP\\MCP\\Transport\\HttpTransport';
		$errors    = '\\WP\\MCP\\Infrastructure\\ErrorHandling\\NullMcpErrorHandler';
		$observe   = '\\WP\\MCP\\Infrastructure\\Observability\\NullMcpObservabilityHandler';
		if ( ! class_exists( $transport ) || ! method_exists( $adapter, 'create_server' ) ) {
			self::$last_error = 'adapter api not found';
			return;
		}
		try {
			$adapter->create_server(
				Consts::SERVER_ID,
				Consts::NS,
				Consts::ROUTE,
				'Ship Content MCP',
				self::INSTRUCTIONS,
				SHIP_CONTENT_MCP_VERSION,
				array( $transport ),
				class_exists( $errors ) ? $errors : null,
				class_exists( $observe ) ? $observe : null,
				Abilities::TOOLS,
				array(),
				array(),
				array( AccessGate::class, 'transport' )
			);
		} catch ( \Throwable $e ) {
			self::$last_error = get_class( $e ) . ': ' . mb_substr( $e->getMessage(), 0, 200 );
		}
	}

	public static function last_error(): string {
		return self::$last_error;
	}

	public static function endpoint(): string {
		return rest_url( ltrim( Consts::REST_ROUTE, '/' ) );
	}
}
