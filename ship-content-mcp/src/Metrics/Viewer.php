<?php
/**
 * 計測の画面（0.9.67）。サイト管理者が開ける（0.9.68 で閲覧キーをやめた）。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Metrics;

use ShipContentMcp\Security\DeviceKeys;

defined( 'ABSPATH' ) || exit;

final class Viewer {

	public static function hooks(): void {
		add_action( 'admin_post_ship_content_mcp_metrics_csv', array( self::class, 'handle_csv' ) );
	}

	public static function handle_csv(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( 'この操作をする権限がありません。' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'ship_content_mcp_metrics_csv' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="metrics-' . wp_date( 'Ymd' ) . '.csv"' );
		$fh = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $fh, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		foreach ( self::table_rows( self::articles() ) as $row ) {
			fputcsv( $fh, array_map( array( self::class, 'csv_cell' ), $row ), ',', '"', '' );
		}
		exit;
	}

	/** 表計算ソフトで式として動かないようにする。 */
	public static function csv_cell( $v ): string {
		$v = (string) $v;
		return 1 === preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v;
	}

	// ---- 画面 -----------------------------------------------------------------

	public static function render(): void {
		$articles = self::articles();
		echo '<h2>計測</h2><p>プラグインの 0.9.67 から後に、AI が MCP で作った記事の数字です。</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:12px 0">';
		wp_nonce_field( 'ship_content_mcp_metrics_csv' );
		echo '<input type="hidden" name="action" value="ship_content_mcp_metrics_csv"><button class="button button-primary">CSV で書き出す</button></form>';
		if ( array() === $articles ) {
			echo '<p><strong>まだ記録がありません。</strong>次に AI が下書きを作ると、ここに出ます。</p>';
		} else {
			self::html_table( '月ごと', self::month_rows( $articles ) );
			self::html_table( '記事ごと', self::table_rows( $articles ) );
		}
		echo '<h3>数字の見方</h3><ul style="list-style:disc;padding-left:1.5em;max-width:900px">';
		foreach ( array(
			'制作時間（目安）：AI がツールを呼んだ時刻の間を足したもの。15分以上空いた所は数えません。人が読んでいた時間と AI が考えていた時間は分けられません。',
			'「※」が付いた時間は、同じトークンで別の記事と同時に作っていて混ざっています（月の平均には入れません）。同じトークンで何本作ってもよく、続けて1本ずつ作るか、人ごとにトークンを分けると混ざりません。',
			'往復（目安）：下書きができた後、5分以上空いてからの保存か、人の指示の記録が付いた保存を1回と数えます。AI が続けて自分で見直した分は入りません。',
			'指示の数：AI が記録した、人に言われた直しの数。AI が記録し忘れると少なく出ます。',
			'MCP の外で変えた欄：管理画面などで直した入力欄の数（公開・下書きの切り替えだけなら数えません）。',
			'判定：制作担当者が答えたもの。答えがなければ空です。月ごとの表は、最初の判定で数えます。',
		) as $t ) {
			echo '<li>' . esc_html( $t ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * 最後の保存の後に、フックを通らずに変わった分（サーバーでの直接の変更など）も、数える前に拾う。
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function articles(): array {
		$found = 0;
		$out   = Summary::articles( Work::rows() );
		foreach ( array_keys( $out ) as $id ) {
			$found += Work::sync( $id );
		}
		return 0 === $found ? $out : Summary::articles( Work::rows() );
	}

	/**
	 * @param array<int,array<string,mixed>> $articles
	 * @return list<list<string>> 1行目は見出し
	 */
	private static function table_rows( array $articles ): array {
		$labels     = array_column( DeviceKeys::all(), 'label', 'key_id' );
		$rows       = array( array( 'ID', 'タイトル', '状態', '作った人（トークン）', '下書きができた日時', '下書きまでの分', '制作時間の分（目安）', '時間の混ざり', '往復（目安）', '指示の数', '保存の回数', 'MCP の外で変えた欄', '最初の判定', '最後の判定', '公開した日時' ) );
		$day        = static fn( int $t ) => $t > 0 ? (string) wp_date( 'Y-m-d H:i', $t ) : '';
		foreach ( array_reverse( $articles, true ) as $id => $a ) {
			$post   = get_post( $id );
			$status = $post ? get_post_status_object( $post->post_status ) : null;
			$rows[] = array(
				(string) $id,
				$post ? (string) $post->post_title : '（削除済み）',
				$status ? (string) $status->label : '-',
				(string) ( $labels[ $a['key_id'] ] ?? $a['key_id'] ),
				$day( $a['created'] ),
				(string) round( $a['draft_seconds'] / 60 ),
				(string) round( $a['seconds'] / 60 ),
				$a['mixed'] ? '※' : '',
				(string) $a['rounds'],
				(string) $a['fixes'],
				(string) $a['saves'],
				(string) $a['outside'],
				Work::VERDICTS[ $a['first_verdict'] ] ?? '',
				Work::VERDICTS[ $a['verdict'] ] ?? '',
				$day( $a['published'] ),
			);
		}
		return $rows;
	}

	/**
	 * @param array<int,array<string,mixed>> $articles
	 * @return list<list<string>>
	 */
	private static function month_rows( array $articles ): array {
		$rows = array( array( '月', '本数', '制作時間の平均（分・目安）', '往復の平均（目安）', '外で直さなかった記事', 'そのまま出せる', '少し直せば', '大きく直す' ) );
		foreach ( Summary::months( $articles, static fn( int $t ) => (string) wp_date( 'Y-m', $t ) ) as $m => $r ) {
			$rows[] = array( (string) $m, (string) $r['count'], null === $r['seconds'] ? '-' : (string) round( $r['seconds'] / 60 ), number_format( (float) $r['rounds'], 1 ), $r['no_outside'] . ' / ' . $r['count'], (string) $r['verdicts']['as_is'], (string) $r['verdicts']['minor'], (string) $r['verdicts']['major'] );
		}
		return $rows;
	}

	/**
	 * @param list<list<string>> $rows
	 */
	private static function html_table( string $title, array $rows ): void {
		echo '<h3>' . esc_html( $title ) . '</h3><div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
		foreach ( (array) array_shift( $rows ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . implode( '</td><td>', array_map( 'esc_html', $row ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 1つずつ esc_html 済み
		}
		echo '</tbody></table></div>';
	}
}
