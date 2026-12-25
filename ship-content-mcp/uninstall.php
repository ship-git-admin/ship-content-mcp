<?php
/**
 * プラグインを削除したときの後片付け（公開時の片付けで使う）。
 *
 * 消すもの：このプラグインの表（トークン・記録・二重送信の防止・写真の転送。0.9.35 までの OAuth・使い捨て番号の表が残っていればそれも）、設定・制作方針などの
 * オプション、アップロード用 URL の札・元の記事の読み込みの控え（transient）、写真の作業場所（uploads/ship-content-mcp-stage）、ロール「Content MCP Operator」。
 * 残すもの：作った下書き・写真（コンテンツなので）、MCP 用のユーザー（下書きの作成者のため。ロールはなくなるので何もできない）。
 *
 * @package ShipContentMcp
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

foreach ( array( 'keys', 'nonces', 'log', 'work', 'idem', 'uploads', 'chunks', 'oauth_clients', 'oauth_tokens' ) as $ship_content_mcp_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $wpdb->prefix . 'ship_content_mcp_' . $ship_content_mcp_table ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange
}

foreach ( array( 'ship_content_mcp_', '_transient_ship_content_mcp_', '_transient_timeout_ship_content_mcp_', 'external_updates-ship-content-mcp' ) as $ship_content_mcp_prefix ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $ship_content_mcp_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

// 写真の作業場所（0.9.36。uploads/ship-content-mcp-stage。登録前の写真の写し）。
$ship_content_mcp_uploads = wp_upload_dir( null, false );
if ( empty( $ship_content_mcp_uploads['error'] ) ) {
	$ship_content_mcp_stage = trailingslashit( $ship_content_mcp_uploads['basedir'] ) . 'ship-content-mcp-stage';
	if ( is_dir( $ship_content_mcp_stage ) && ! is_link( $ship_content_mcp_stage ) ) {
		$ship_content_mcp_items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $ship_content_mcp_stage, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $ship_content_mcp_items as $ship_content_mcp_item ) {
			if ( $ship_content_mcp_item->isDir() && ! $ship_content_mcp_item->isLink() ) {
				@rmdir( $ship_content_mcp_item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			} else {
				@unlink( $ship_content_mcp_item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			}
		}
		@rmdir( $ship_content_mcp_stage ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
	}
}

remove_role( 'ship_content_operator' );
wp_cache_flush();
