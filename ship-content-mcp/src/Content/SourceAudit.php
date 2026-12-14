<?php
/** 元記事の取得結果と、投稿の実データを照合する。外部通信は行わない。 */
namespace ShipContentMcp\Content;

use ShipContentMcp\Media\PhotoStage;

defined( 'ABSPATH' ) || exit;

final class SourceAudit {
	/** 登録時に取得した写真のURLを照合する。再利用・追加支給など由来が不明な写真は警告する。 */
	public static function photo_errors( string $source, array $paths, int $post_id, array &$warnings, ?array $registered = null ): array {
		$errors = array();
		if ( null !== $registered ) {
			$manifest = array_fill_keys( array_map( 'intval', $registered ), true );
			foreach ( array_diff_key( $paths, $manifest ) as $id => $path ) {
				$errors[] = array( 'path' => $path, 'code' => 'unregistered_photo', 'message' => "画像 #$id が今回の登録ID一覧にありません。登録結果と照合してください。" );
			}
			foreach ( array_diff_key( $manifest, $paths ) as $id => $_ ) {
				$warnings[] = "登録画像 #$id が未使用です。掲載漏れか除外理由を確認してください。";
			}
		}
		if ( '' === $source ) {
			return $errors;
		}
		$images = SourceReader::cached_images( $source );
		$allowed = array();
		foreach ( (array) $images as $image ) {
			foreach ( array_merge( array( $image['url'] ), $image['candidates'] ?? array() ) as $url ) {
				$allowed[ SourceReader::image_key( $url ) ] = true;
			}
		}
		if ( ! $allowed ) {
			$warnings[] = '元写真の一覧がなく照合できません。read-source で元記事を再取得し、追加支給分は個別に確認してください。';
		}
		foreach ( $paths as $id => $path ) {
			$record = json_decode( (string) get_post_meta( $id, PhotoStage::META_PHOTO, true ), true );
			$parent = (int) wp_get_post_parent_id( $id );
			$other = $parent && $parent !== $post_id ? (string) get_post_meta( $parent, '_ship_content_mcp_source_url', true ) : '';
			$urls = array_filter( array( $record['source_url'] ?? '', $record['requested_url'] ?? '' ) );
			$match = false;
			foreach ( $urls as $url ) {
				if ( isset( $allowed[ SourceReader::image_key( $url ) ] ) ) {
					$match = true;
				}
			}
			if ( ! $match && ( ( $allowed && $urls ) || ( '' !== $other && $source !== $other ) ) ) {
				$errors[] = array(
					'path' => $path, 'code' => 'source_photo_mismatch',
					'message' => "画像 #$id は元記事の写真と一致しません。今回の register-photo の返答と掲載位置を確認してください。",
				);
			} elseif ( ! $urls || ( $parent && $parent !== $post_id ) ) {
				$warnings[] = "画像 #$id は登録元が不明か別投稿でも使われています。今回の登録ID、工程と使用許可を確認してください。";
			}
		}
		return $errors;
	}

	private static function finding( string $kind, string $where, string $message, string $excerpt = '' ): array {
		return compact( 'kind', 'where', 'message', 'excerpt' );
	}

	/** 表示用テキストでは href が消えるため、保存された本文・ACFの各欄からリンクを取り直す。 */
	private static function destinations( array $data ): array {
		$fields = array( $data['content'] ?? '' );
		foreach ( $data['acf'] ?? array() as $field ) {
			$fields[] = $field['value'] ?? '';
		}
		$seen = array();
		array_walk_recursive(
			$fields,
			static function ( $html ) use ( &$seen ) {
				if ( ! is_string( $html ) || false === stripos( $html, '<a' ) ) {
					return;
				}
				$tags = new \WP_HTML_Tag_Processor( $html );
				while ( $tags->next_tag( 'a' ) ) {
					$href = $tags->get_attribute( 'href' );
					if ( ! is_string( $href ) || ! preg_match( '~^(?:https?://|/)~i', $href ) ) {
						continue;
					}
					$url = SourceReader::link_url( $href, home_url( '/' ) );
					if ( '' !== $url ) {
						$seen[ $url ] = 1 + ( $seen[ $url ] ?? 0 );
					}
				}
			}
		);
		return $seen;
	}

	private static function norm( string $value ): string {
		$value = mb_strtolower( mb_convert_kana( $value, 'asKV', 'UTF-8' ) );
		return (string) preg_replace( '/[\s,]+/u', '', $value );
	}

	/** 数字、型番と専門語の照合候補。意味の同一性や施工の有無は断定しない。 */
	public static function facts( string $source, string $article ): array {
		$source = mb_convert_kana( $source, 'asKV', 'UTF-8' );
		$plain = self::norm( $article );
		$found = array();
		$patterns = array(
			'金額・期間・数量' => '/(?<![0-9,.])(?:約\s*)?[0-9][0-9,]*(?:\.[0-9]+)?\s*(?:万円|円|日間?|週間|[ヶかカ]月間?|年間?|回|箇所|台|枚|㎡|m²|mm|cm)/u',
			'商品名' => '/[「【]([^」】\n]{2,36})[」】](?=の?設置|を設置|を採用|を使用|を取り付け)/u',
			'製品・型番' => '/(?<![a-zA-Z0-9])(?:[A-Za-z]{1,12}[-_]?\\d[0-9A-Za-z_-]{1,24}|\\d{2,6}(?=\\s*タイプ)|[ァ-ヺー]{3,20}(?=\\s*(?:\\d{2,6}タイプ|[A-Z][.A-Z0-9-]*)))(?![a-z])/u',
			'用語・商品名' => '/(?:[一-龠ぁ-ん]{2,12}[（(]([ァ-ヺー]{2,20})[）)]|「([ァ-ヺー][ァ-ヺーa-zA-Z0-9.-]{1,28})」)/u',
		);
		foreach ( $patterns as $label => $pattern ) {
			preg_match_all( $pattern, $source, $matches, PREG_SET_ORDER );
			foreach ( $matches as $match ) {
				$item = $match[2] ?? $match[1] ?? $match[0];
				$key  = self::norm( $item );
				if ( '' === $key || isset( $found[ $key ] ) || ( '製品・型番' === $label && preg_match( '/[ァ-ヺー]$/u', $item ) && preg_match( '/' . preg_quote( $item, '/' ) . '[A-Z][.A-Z0-9-]+/u', $source ) ) ) {
					continue;
				}
				$needle = preg_quote( $key, '~' );
				if ( preg_match( '/^\d/', $key ) ) {
					$needle = '(?<![0-9.])' . $needle;
				}
				if ( preg_match( '/[0-9]$/', $key ) ) {
					$needle .= '(?![0-9])';
				}
				if ( ! preg_match( '~' . $needle . '~u', $plain ) ) {
					$found[ $key ] = self::finding( 'source_fact', $label, '元記事の表記が見当たりません。言い換え・単位・数値や条件を確認してください。', $item );
				}
				if ( count( $found ) >= 15 ) {
					break 2;
				}
			}
		}
		return array_values( $found );
	}

	public static function review( string $source, array $data, array $reading ): array {
		$text = SourceReader::cached_text( $source );
		$links = SourceReader::cached_links( $source );
		$out = array();
		if ( null === $text || null === $links ) {
			$out[] = self::finding( 'source_unavailable', '元記事', '照合資料が不足しています。元URLを read-source で再取得してから再確認してください。' );
		}
		$seen = $links ? self::destinations( $data ) : array();
		foreach ( (array) $links as $link ) {
			$url = $link['url'];
			if ( ! empty( $seen[ $url ] ) ) {
				--$seen[ $url ];
				continue;
			}
			$where = implode( '・', array_filter( array( $link['section'], $link['context'] ) ) );
			$out[] = self::finding( 'source_link', $where ?: '元記事', '元のリンク先が見当たりません。移行先の変更や省略理由を確認してください。', $link['text'] . ' ' . $url );
		}
		$article = implode( "\n", array_column( $reading, 'text' ) );
		// 監修者のプロフィールや会社の沿革は工事の実績とは別。
		$body = preg_split( '/^#{1,6}\s*(?:この記事の)?監修者\s*$/mu', (string) $text, 2 )[0];
		$out = array_merge( $out, self::facts( $body, $article ) );
		$plain = self::norm( $article );
		foreach ( (array) SourceReader::cached_images( $source ) as $image ) {
			$caption = trim( $image['caption'] ?? '' );
			if ( mb_strlen( $caption ) < 12 || ! preg_match( '/ため|防ぐ|防ぎ|工夫|配慮|ように|補強|長持ち/u', $caption ) ) {
				continue;
			}
			if ( ! str_contains( $plain, self::norm( $caption ) ) ) {
				$out[] = self::finding( 'source_caption', '元写真 ' . $image['n'], '元写真の説明にある目的や工夫を本文・写真説明で引き継いだか確認してください。', mb_substr( $caption, 0, 100 ) );
			}
		}
		return $out;
	}
}
