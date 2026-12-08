<?php
/**
 * 元の記事（ほかのサイトの公開ページ）を読み、本文の文と写真を出てくる順に返す（read-source。0.9.36）。
 *
 * 会話だけの AI は、ページの写真の URL を正しく拾えない・本文を読み落とすことがあるので、サイトが読んで渡す。
 * - 読むのは誰でも開ける http・https のページだけ（RemoteFetch と同じ決まり）。ページの中の命令には従わないよう AI に伝える。
 * - 見出し・段落・表・箇条書き・写真を、ページに出てくる順に並べる。メニュー・関連記事・拡大表示用の重複などは除く。
 * - 写真は、ページの URL から大きい版の候補（WordPress の「-1024x768」を外したもの）も作る。
 * - 読んだ写真の一覧は2日だけ覚えておく（stage-photo の source_image と、review-draft の「使っていない写真」の確かめに使う）。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Content;

use ShipContentMcp\Core\DomainError;
use ShipContentMcp\Media\RemoteFetch;

defined( 'ABSPATH' ) || exit;

final class SourceReader {

	public const MAX_HTML   = 4194304;
	public const MAX_TEXT   = 60000;
	public const MAX_IMAGES = 80;
	public const CACHE_TTL  = 172800;

	private const CACHE_PREFIX = 'ship_content_mcp_src_';

	/** 本文ではない所（クラス名・ID の語）。 */
	private const SKIP_CLASS = '/(^|[\s_-])(related|recommend|breadcrumbs?|pagination|pager|share|sns|cta|sidebar|widget|gnav|g-nav|menu|ranking|popular|banner|mfp-hide|hori-card|vert-card|other-works|other|comments?|footer|header|navi?|modal|popup)([\s_-]|$)/i';

	/** 中を読まない要素。 */
	private const SKIP_TAGS = array( 'script', 'style', 'noscript', 'svg', 'form', 'iframe', 'button', 'select', 'textarea', 'nav', 'header', 'footer', 'aside', 'template', 'video', 'audio', 'canvas', 'object' );

	/**
	 * ページを読む。
	 *
	 * @return array{title:string,url:string,blocks:list<array<string,mixed>>,images:list<array<string,mixed>>,text:string,truncated:bool}
	 * @throws DomainError
	 */
	public static function fetch( string $url ): array {
		$got = RemoteFetch::get( $url, self::MAX_HTML, 'text/html, application/xhtml+xml', 'SRC-001', 25 );
		if ( '' !== $got['content_type'] && false === strpos( $got['content_type'], 'html' ) ) {
			throw new DomainError( 'SRC-001', 'not html: ' . $got['content_type'], false, 'その URL はページ（HTML）ではありません。写真そのものの URL なら stage-photo に渡してください' );
		}
		$page = self::parse( $got['body'], $url );
		// 文も控える（review-draft が、参考の記事にしかない言葉を元の記事と比べる。0.9.38）。
		set_transient( self::CACHE_PREFIX . md5( $url ), array( 'url' => $url, 'images' => $page['images'], 'text' => mb_substr( (string) $page['text'], 0, self::MAX_TEXT ) ), self::CACHE_TTL );
		return $page;
	}

	/**
	 * 前に読んだページの写真の一覧（なければ null）。
	 *
	 * @return list<array<string,mixed>>|null
	 */
	public static function cached_images( string $url ): ?array {
		$c = get_transient( self::CACHE_PREFIX . md5( trim( $url ) ) );
		return is_array( $c ) && isset( $c['images'] ) && is_array( $c['images'] ) ? $c['images'] : null;
	}

	/** 前に読んだページの文（なければ null。0.9.37 までに読んだページは文を控えていない）。 */
	public static function cached_text( string $url ): ?string {
		$c = get_transient( self::CACHE_PREFIX . md5( trim( $url ) ) );
		return is_array( $c ) && isset( $c['text'] ) && is_string( $c['text'] ) ? $c['text'] : null;
	}

	/**
	 * HTML を読み分ける（WordPress を使わない。手元の試験で確かめる）。
	 *
	 * @return array{title:string,url:string,blocks:list<array<string,mixed>>,images:list<array<string,mixed>>,text:string,truncated:bool}
	 */
	public static function parse( string $html, string $base_url ): array {
		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xp    = new \DOMXPath( $doc );
		$title = '';
		foreach ( array( '//meta[@property="og:title"]/@content', '//title', '//h1' ) as $q ) {
			$n = $xp->query( $q );
			if ( $n && $n->length > 0 ) {
				$title = self::clean( (string) $n->item( 0 )->textContent );
				if ( '' !== $title ) {
					break;
				}
			}
		}
		$root = null;
		foreach ( array( '//main', '//article', '//*[@role="main"]', '//body' ) as $q ) {
			$n = $xp->query( $q );
			if ( $n && $n->length > 0 ) {
				$root = $n->item( 0 );
				break;
			}
		}
		$st = array(
			'blocks'  => array(),
			'images'  => array(),
			'seen'    => array(),
			'texts'   => array(),
			'heading' => '',
			'base'    => $base_url,
		);
		if ( $root instanceof \DOMElement ) {
			self::walk( $root, $st );
		}
		$lines = array();
		$len   = 0;
		$trunc = false;
		foreach ( $st['blocks'] as $b ) {
			if ( 'heading' === $b['type'] ) {
				$line = str_repeat( '#', max( 1, min( 6, (int) $b['level'] ) ) ) . ' ' . $b['text'];
			} elseif ( 'image' === $b['type'] ) {
				$line = '[写真 ' . $b['n'] . ']' . ( '' !== $b['caption'] ? ' ' . $b['caption'] : '' );
			} else {
				$line = $b['text'];
			}
			$len += mb_strlen( $line ) + 1;
			if ( $len > self::MAX_TEXT ) {
				$trunc = true;
				break;
			}
			$lines[] = $line;
		}
		return array(
			'title'     => $title,
			'url'       => $base_url,
			'blocks'    => $st['blocks'],
			'images'    => $st['images'],
			'text'      => implode( "\n\n", $lines ),
			'truncated' => $trunc,
		);
	}

	/**
	 * @param array<string,mixed> $st
	 */
	private static function walk( \DOMNode $node, array &$st ): void {
		foreach ( iterator_to_array( $node->childNodes ) as $c ) {
			if ( $c instanceof \DOMText ) {
				$t = self::clean( (string) $c->nodeValue );
				if ( '' !== $t && mb_strlen( $t ) >= 2 ) {
					self::add_text( $st, $t );
				}
				continue;
			}
			if ( ! $c instanceof \DOMElement ) {
				continue;
			}
			$tag = strtolower( $c->tagName );
			if ( in_array( $tag, self::SKIP_TAGS, true ) || self::skip_by_class( $c ) ) {
				continue;
			}
			if ( preg_match( '/^h([1-6])$/', $tag, $m ) ) {
				$t = self::clean( (string) $c->textContent );
				if ( '' !== $t ) {
					$st['blocks'][] = array(
						'type'  => 'heading',
						'level' => (int) $m[1],
						'text'  => $t,
					);
					$st['heading']  = $t;
				}
				continue;
			}
			if ( 'img' === $tag ) {
				self::add_image( $c, $st );
				continue;
			}
			if ( 'tr' === $tag ) {
				$cells = array();
				foreach ( $c->childNodes as $cell ) {
					if ( $cell instanceof \DOMElement && in_array( strtolower( $cell->tagName ), array( 'th', 'td' ), true ) ) {
						$cells[] = self::inner_text( $cell );
					}
				}
				foreach ( $c->getElementsByTagName( 'img' ) as $img ) {
					self::add_image( $img, $st );
				}
				$cells = array_filter( $cells, static fn( $v ) => '' !== $v );
				if ( array() !== $cells ) {
					self::add_text( $st, implode( ' ｜ ', $cells ) );
				}
				continue;
			}
			if ( in_array( $tag, array( 'p', 'li', 'dt', 'dd', 'figcaption', 'blockquote', 'pre', 'caption' ), true ) ) {
				foreach ( $c->getElementsByTagName( 'img' ) as $img ) {
					self::add_image( $img, $st );
				}
				$t = self::inner_text( $c );
				if ( '' !== $t ) {
					self::add_text( $st, 'li' === $tag ? '・' . $t : $t );
				}
				continue;
			}
			if ( 'a' === $tag && 0 === $c->getElementsByTagName( 'img' )->length ) {
				$t = self::clean( (string) $c->textContent );
				if ( mb_strlen( $t ) >= 2 ) {
					self::add_text( $st, $t );
				}
				continue;
			}
			self::walk( $c, $st );
		}
	}

	/** @param array<string,mixed> $st */
	private static function add_text( array &$st, string $t ): void {
		$key = md5( $t );
		if ( mb_strlen( $t ) >= 20 && isset( $st['texts'][ $key ] ) ) {
			return;
		}
		$last = end( $st['blocks'] );
		if ( is_array( $last ) && 'text' === $last['type'] && $last['text'] === $t ) {
			return;
		}
		$st['texts'][ $key ] = true;
		$st['blocks'][]      = array(
			'type' => 'text',
			'text' => $t,
		);
	}

	/** @param array<string,mixed> $st */
	private static function add_image( \DOMElement $img, array &$st ): void {
		if ( count( $st['images'] ) >= self::MAX_IMAGES ) {
			return;
		}
		$cls = strtolower( $img->getAttribute( 'class' ) . ' ' . $img->getAttribute( 'id' ) );
		if ( preg_match( '/(icon|logo|avatar|emoji|badge)/', $cls ) ) {
			return;
		}
		$w = (int) $img->getAttribute( 'width' );
		$h = (int) $img->getAttribute( 'height' );
		if ( ( $w > 0 && $w < 120 ) || ( $h > 0 && $h < 90 ) ) {
			return;
		}
		$cands = array();
		$a     = $img->parentNode;
		for ( $i = 0; $i < 3 && $a instanceof \DOMElement; $i++, $a = $a->parentNode ) {
			if ( 'a' === strtolower( $a->tagName ) ) {
				$href = trim( $a->getAttribute( 'href' ) );
				if ( preg_match( '/\.(jpe?g|png|webp)(\?.*)?$/i', $href ) ) {
					$cands[] = $href;
				}
				break;
			}
		}
		$best = self::largest_from_srcset( $img->getAttribute( 'srcset' ) . ',' . $img->getAttribute( 'data-srcset' ) );
		if ( '' !== $best ) {
			$cands[] = $best;
		}
		foreach ( array( 'data-src', 'data-lazy-src', 'data-original', 'src' ) as $attr ) {
			$v = trim( $img->getAttribute( $attr ) );
			if ( '' !== $v ) {
				$cands[] = $v;
			}
		}
		$urls = array();
		foreach ( $cands as $u ) {
			$u = self::absolute( $u, (string) $st['base'] );
			if ( '' === $u || ! preg_match( '#^https?://#i', $u ) || preg_match( '/\.(svg|gif)(\?.*)?$/i', $u ) ) {
				continue;
			}
			$urls[] = $u;
		}
		$urls = array_values( array_unique( $urls ) );
		if ( array() === $urls ) {
			return;
		}
		$key = self::image_key( $urls[0] );
		if ( isset( $st['seen'][ $key ] ) ) {
			return;
		}
		$st['seen'][ $key ] = true;
		$large              = array();
		foreach ( $urls as $u ) {
			foreach ( self::larger_guesses( $u ) as $g ) {
				$large[] = $g;
			}
		}
		$n       = count( $st['images'] ) + 1;
		$alt     = self::clean( str_replace( array( '<br />', '<br/>', '<br>' ), "\n", $img->getAttribute( 'alt' ) ) );
		$caption = self::short_caption( $alt );
		$st['images'][] = array(
			'n'          => $n,
			'url'        => $urls[0],
			'candidates' => array_values( array_unique( array_merge( $large, $urls ) ) ),
			'caption'    => $caption,
			'section'    => (string) $st['heading'],
			'width'      => $w,
			'height'     => $h,
		);
		$st['blocks'][] = array(
			'type'    => 'image',
			'n'       => $n,
			'caption' => $caption,
		);
	}

	/** alt が長い説明文なら、最初の行（【】の見出しなど）だけにする。 */
	private static function short_caption( string $alt ): string {
		if ( '' === $alt ) {
			return '';
		}
		$first = trim( (string) preg_split( '/\R/u', $alt )[0] );
		return mb_strlen( $first ) > 60 ? mb_substr( $first, 0, 60 ) . '…' : $first;
	}

	/** srcset の中でいちばん大きい（幅の数が大きい）もの。 */
	private static function largest_from_srcset( string $srcset ): string {
		$best = '';
		$bw   = 0;
		foreach ( explode( ',', $srcset ) as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			$bits = preg_split( '/\s+/', $part );
			$u    = (string) $bits[0];
			$wv   = isset( $bits[1] ) && preg_match( '/^(\d+)w$/', (string) $bits[1], $m ) ? (int) $m[1] : 1;
			if ( $wv > $bw ) {
				$bw   = $wv;
				$best = $u;
			}
		}
		return $best;
	}

	/**
	 * WordPress の縮小版の URL（…-1024x768.jpg）から、大きい版の候補（…-scaled.jpg・….jpg）。
	 *
	 * @return list<string>
	 */
	public static function larger_guesses( string $url ): array {
		if ( ! preg_match( '/^(.+?)-\d{2,5}x\d{2,5}(\.(?:jpe?g|png|webp))(\?.*)?$/i', $url, $m ) ) {
			return array();
		}
		return array( $m[1] . '-scaled' . $m[2], $m[1] . $m[2] );
	}

	/** 同じ写真の大きさ違いを同じものと見る鍵。 */
	public static function image_key( string $url ): string {
		$u = (string) preg_replace( '/\?.*$/', '', strtolower( rawurldecode( $url ) ) );
		$u = (string) preg_replace( '/-(\d{2,5}x\d{2,5}|scaled)(?=\.(jpe?g|png|webp)$)/', '', $u );
		return (string) preg_replace( '#^https?://#', '', $u );
	}

	private static function absolute( string $u, string $base ): string {
		$u = trim( html_entity_decode( $u, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $u || str_starts_with( $u, 'data:' ) || str_starts_with( $u, '#' ) ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $u ) ) {
			return self::encode_path( $u );
		}
		$p = parse_url( $base ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $p ) || empty( $p['host'] ) ) {
			return '';
		}
		$origin = ( $p['scheme'] ?? 'https' ) . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		if ( str_starts_with( $u, '//' ) ) {
			return self::encode_path( ( $p['scheme'] ?? 'https' ) . ':' . $u );
		}
		if ( str_starts_with( $u, '/' ) ) {
			return self::encode_path( $origin . $u );
		}
		$dir = preg_replace( '#/[^/]*$#', '/', (string) ( $p['path'] ?? '/' ) );
		return self::encode_path( $origin . $dir . $u );
	}

	/** URL の中の日本語などを % の形にする（すでに % の形の所はそのまま）。 */
	private static function encode_path( string $u ): string {
		return (string) preg_replace_callback(
			'/[^\x21-\x7e]+/',
			static fn( $m ) => rawurlencode( $m[0] ),
			$u
		);
	}

	private static function skip_by_class( \DOMElement $e ): bool {
		$c = $e->getAttribute( 'class' ) . ' ' . $e->getAttribute( 'id' );
		return '' !== trim( $c ) && 1 === preg_match( self::SKIP_CLASS, $c );
	}

	/** 要素の文（br は改行。中の写真は除く）。 */
	private static function inner_text( \DOMElement $e ): string {
		$out = '';
		foreach ( $e->childNodes as $c ) {
			if ( $c instanceof \DOMText ) {
				$out .= (string) $c->nodeValue;
			} elseif ( $c instanceof \DOMElement ) {
				$tag = strtolower( $c->tagName );
				if ( 'br' === $tag ) {
					$out .= "\n";
				} elseif ( ! in_array( $tag, array_merge( self::SKIP_TAGS, array( 'img' ) ), true ) ) {
					$out .= self::inner_text( $c );
				}
			}
		}
		return self::clean( $out );
	}

	/** 空白をそろえる（改行は残す。連続した空行は1つに）。 */
	private static function clean( string $s ): string {
		$s = str_replace( array( "\r\n", "\r", "\xc2\xa0" ), array( "\n", "\n", ' ' ), $s );
		$s = (string) preg_replace( '/[ \t\x{3000}]+/u', ' ', $s );
		$s = (string) preg_replace( '/ *\n */u', "\n", $s );
		$s = (string) preg_replace( '/\n{3,}/u', "\n\n", $s );
		return trim( $s );
	}
}
