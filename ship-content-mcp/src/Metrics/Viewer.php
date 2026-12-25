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

	/** 数字の見方（画面と Excel に同じ文を出す）。 */
	private const NOTES = array(
		'制作時間（目安）：AI がツールを呼んだ時刻の間を足したもの。15分以上空いた所は数えません。',
		'人の時間（推定）：AI の作業が一段落してから、人の指示や判定でまた動き出すまでの時間。残りを AI の時間としています。15分以上かけて読んだとき・依頼文を書く時間・最後の確認の時間は入らないので、1本ごとの正確な時間ではなく、月ごとの減り方を見るために使ってください。',
		'「※」が付いた時間は、同じトークンで別の記事と同時に作っていて混ざっています（月の平均には入れません）。同じトークンで何本作ってもよく、続けて1本ずつ作るか、人ごとにトークンを分けると混ざりません。',
		'往復（目安）：下書きができた後、5分以上空いてからの保存か、人の指示の記録が付いた保存を1回と数えます。AI が続けて自分で見直した分は入りません。',
		'指示の数：AI が記録した、人に言われた直しの数。AI が記録し忘れると少なく出ます。',
		'MCP の外で変えた欄：管理画面などで直した入力欄の数（公開・下書きの切り替えだけなら数えません）。',
		'判定：制作担当者が答えたもの。答えがなければ空です。月ごと・担当ごとの表は、最初の判定で数えます。',
	);

	public static function hooks(): void {
		add_action( 'admin_post_ship_content_mcp_metrics_xlsx', array( self::class, 'handle_xlsx' ) );
	}

	public static function handle_xlsx(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( 'この操作をする権限がありません。' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'ship_content_mcp_metrics_xlsx' );
		$file = wp_tempnam( 'metrics' );
		if ( ! Xlsx::supported() || ! Xlsx::write( $file, self::sheets() ) ) {
			wp_delete_file( $file );
			wp_die( esc_html( 'Excel を作れませんでした（サーバーの PHP に ZipArchive がないか、一時フォルダに書けません）。' ) );
		}
		nocache_headers();
		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="metrics-' . wp_date( 'Ymd' ) . '.xlsx"' );
		header( 'Content-Length: ' . filesize( $file ) );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		wp_delete_file( $file );
		exit;
	}

	/**
	 * @return array<string,list<list<mixed>>>
	 */
	public static function sheets(): array {
		$articles = self::articles();
		return array(
			'月ごと'     => self::month_rows( $articles ),
			'担当ごと'   => self::person_rows( $articles ),
			'記事ごと'   => self::table_rows( $articles ),
			'数字の見方' => array_merge( array( array( '数字の見方' ) ), array_map( static fn( $t ) => array( $t ), self::NOTES ) ),
		);
	}

	// ---- 画面 -----------------------------------------------------------------

	public static function render(): void {
		$articles = self::articles();
		echo '<h2>計測</h2><p>プラグインの 0.9.67 から後に、AI が MCP で作った記事の数字です。</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:12px 0">';
		wp_nonce_field( 'ship_content_mcp_metrics_xlsx' );
		echo '<input type="hidden" name="action" value="ship_content_mcp_metrics_xlsx"><button class="button button-primary">Excel で書き出す</button></form>';
		if ( array() === $articles ) {
			echo '<p><strong>まだ記録がありません。</strong>次に AI が下書きを作ると、ここに出ます。</p>';
		} else {
			self::html_table( '月ごと', self::month_rows( $articles ) );
			self::html_table( '担当ごと（トークンの名前）', self::person_rows( $articles ) );
			self::html_table( '記事ごと', self::table_rows( $articles ) );
		}
		echo '<h3>数字の見方</h3><ul style="list-style:disc;padding-left:1.5em;max-width:900px">';
		foreach ( self::NOTES as $t ) {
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
	 * @return list<list<mixed>> 1行目は見出し
	 */
	private static function table_rows( array $articles ): array {
		$rows       = array( array( 'ID', 'タイトル', '状態', '作った人（トークン）', '下書きができた日時', '下書きまでの分', '制作時間の分（目安）', '人の分（推定）', 'AI の分（推定）', '時間の混ざり', '往復（目安）', '指示の数', '保存の回数', 'MCP の外で変えた欄', '最初の判定', '最後の判定', '公開した日時' ) );
		$day        = static fn( int $t ) => $t > 0 ? ( new \DateTimeImmutable( '@' . $t ) )->setTimezone( wp_timezone() ) : '';
		foreach ( array_reverse( $articles, true ) as $id => $a ) {
			$post   = get_post( $id );
			$status = $post ? get_post_status_object( $post->post_status ) : null;
			$rows[] = array(
				(int) $id,
				$post ? (string) $post->post_title : '（削除済み）',
				$status ? (string) $status->label : '-',
				self::person( $a ),
				$day( $a['created'] ),
				(int) round( $a['draft_seconds'] / 60 ),
				(int) round( $a['seconds'] / 60 ),
				(int) round( $a['human'] / 60 ),
				(int) round( $a['seconds'] / 60 ) - (int) round( $a['human'] / 60 ),
				$a['mixed'] ? '※' : '',
				(int) $a['rounds'],
				(int) $a['fixes'],
				(int) $a['saves'],
				(int) $a['outside'],
				Work::VERDICTS[ $a['first_verdict'] ] ?? '',
				Work::VERDICTS[ $a['verdict'] ] ?? '',
				$day( $a['published'] ),
			);
		}
		return $rows;
	}

	/** 作った人（トークンの名前。同じ人のトークンを作り直しても、名前が同じならまとまる）。 */
	public static function person( array $a ): string {
		static $labels = null;
		$labels ??= array_column( DeviceKeys::all(), 'label', 'key_id' );
		return (string) ( $labels[ $a['key_id'] ] ?? $a['key_id'] );
	}

	/**
	 * @param array<int,array<string,mixed>> $articles
	 * @return list<list<mixed>>
	 */
	private static function month_rows( array $articles ): array {
		$g = Summary::groups( $articles, static fn( array $a ) => (string) wp_date( 'Y-m', (int) $a['created'] ) );
		krsort( $g );
		return self::group_rows( '月', $g );
	}

	/**
	 * @param array<int,array<string,mixed>> $articles
	 * @return list<list<mixed>>
	 */
	private static function person_rows( array $articles ): array {
		$g = Summary::groups( $articles, array( self::class, 'person' ) );
		ksort( $g );
		return self::group_rows( '担当', $g );
	}

	/**
	 * @param array<string,array<string,mixed>> $groups Summary::groups()
	 * @return list<list<mixed>>
	 */
	private static function group_rows( string $label, array $groups ): array {
		$rows = array( array( $label, '本数', '制作時間の平均（分・目安）', '人の平均（分・推定）', 'AI の平均（分・推定）', '往復の平均（目安）', '外で直さなかった本数', 'そのまま出せる', '少し直せば', '大きく直す' ) );
		$min  = static fn( ?float $s ) => null === $s ? '-' : (int) round( $s / 60 );
		foreach ( $groups as $name => $r ) {
			$all    = null === $r['seconds'] ? null : (float) $r['seconds'];
			$human  = null === $r['human'] ? null : (float) $r['human'];
			$rows[] = array( (string) $name, (int) $r['count'], $min( $all ), $min( $human ), null === $all ? '-' : $min( $all ) - $min( $human ), round( (float) $r['rounds'], 1 ), (int) $r['no_outside'], (int) $r['verdicts']['as_is'], (int) $r['verdicts']['minor'], (int) $r['verdicts']['major'] );
		}
		return $rows;
	}

	/**
	 * @param list<list<mixed>> $rows
	 */
	private static function html_table( string $title, array $rows ): void {
		echo '<h3>' . esc_html( $title ) . '</h3><div style="overflow-x:auto"><table class="widefat striped"' . ( count( $rows[0] ) > 12 ? ' style="min-width:1500px"' : '' ) . '><thead><tr>';
		foreach ( (array) array_shift( $rows ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . implode( '</td><td>', array_map( static fn( $v ) => esc_html( $v instanceof \DateTimeInterface ? $v->format( 'Y-m-d H:i' ) : (string) $v ), $row ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 1つずつ esc_html 済み
		}
		echo '</tbody></table></div>';
	}
}
