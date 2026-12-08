<?php
/**
 * 写真の作業場所の計算（区画の分け方・場所の換算）。WordPress も画像の道具も使わない（手元の試験で確かめる）。
 *
 * 区画（タイル）：写真を、長辺が TILE_MAX 以下になる升目に分ける。列は A・B・C…、行は 1・2・3…（左上が A1）。
 * 場所：AI は「区画の中の割合（0〜100）」か「写真全体の割合（0〜100）」で場所を指定する。画素に直して使う。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Media;

defined( 'ABSPATH' ) || exit;

final class PhotoGeometry {

	/** 1区画の長辺の上限（画素）。AI が元の大きさのまま見て、小さな文字（表札・ナンバー）を読める大きさ。 */
	public const TILE_MAX = 800;

	/** 列の名前に使う文字（26 列まで）。 */
	private const LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

	/**
	 * 写真の升目。
	 *
	 * @return array{cols:int,rows:int,tiles:list<array{name:string,x:int,y:int,w:int,h:int}>}
	 */
	public static function grid( int $w, int $h, int $tile_max = self::TILE_MAX ): array {
		$w     = max( 1, $w );
		$h     = max( 1, $h );
		$cols  = min( 26, max( 1, (int) ceil( $w / $tile_max ) ) );
		$rows  = min( 26, max( 1, (int) ceil( $h / $tile_max ) ) );
		$tiles = array();
		for ( $r = 0; $r < $rows; $r++ ) {
			$y0 = (int) round( $r * $h / $rows );
			$y1 = (int) round( ( $r + 1 ) * $h / $rows );
			for ( $c = 0; $c < $cols; $c++ ) {
				$x0      = (int) round( $c * $w / $cols );
				$x1      = (int) round( ( $c + 1 ) * $w / $cols );
				$tiles[] = array(
					'name' => self::LETTERS[ $c ] . ( $r + 1 ),
					'x'    => $x0,
					'y'    => $y0,
					'w'    => max( 1, $x1 - $x0 ),
					'h'    => max( 1, $y1 - $y0 ),
				);
			}
		}
		return array(
			'cols'  => $cols,
			'rows'  => $rows,
			'tiles' => $tiles,
		);
	}

	/**
	 * 区画の名前から位置（なければ null）。大文字・小文字・全角は問わない。
	 *
	 * @param array{tiles:list<array{name:string,x:int,y:int,w:int,h:int}>} $grid
	 * @return array{name:string,x:int,y:int,w:int,h:int}|null
	 */
	public static function tile( array $grid, string $name ): ?array {
		$name = strtoupper( trim( self::ascii( $name ) ) );
		foreach ( $grid['tiles'] as $t ) {
			if ( $t['name'] === $name ) {
				return $t;
			}
		}
		return null;
	}

	/**
	 * AI が指定した場所を、写真の画素の四角に直す。
	 * - tile があれば、その区画の中の割合（x・y・w・h は 0〜100）。
	 * - なければ、写真全体の割合。
	 * 写真の外にはみ出した分は切る。小さすぎる・幅のないものは null。
	 *
	 * @param array<string,mixed>                                          $area tile?, x, y, w, h
	 * @param array{tiles:list<array{name:string,x:int,y:int,w:int,h:int}>} $grid
	 * @return array{x:int,y:int,w:int,h:int}|null
	 */
	public static function area_px( array $area, int $img_w, int $img_h, array $grid ): ?array {
		$base = array(
			'x' => 0,
			'y' => 0,
			'w' => $img_w,
			'h' => $img_h,
		);
		$tile = isset( $area['tile'] ) && is_string( $area['tile'] ) && '' !== trim( $area['tile'] ) ? self::tile( $grid, $area['tile'] ) : null;
		if ( isset( $area['tile'] ) && is_string( $area['tile'] ) && '' !== trim( $area['tile'] ) && null === $tile ) {
			return null;
		}
		if ( null !== $tile ) {
			$base = $tile;
		}
		$p  = static fn( $v ): float => max( 0.0, min( 100.0, is_numeric( $v ) ? (float) $v : 0.0 ) );
		$x  = $p( $area['x'] ?? 0 );
		$y  = $p( $area['y'] ?? 0 );
		$aw = $p( $area['w'] ?? 0 );
		$ah = $p( $area['h'] ?? 0 );
		$x0 = (int) floor( $base['x'] + $base['w'] * $x / 100 );
		$y0 = (int) floor( $base['y'] + $base['h'] * $y / 100 );
		$x1 = (int) ceil( $base['x'] + $base['w'] * min( 100.0, $x + $aw ) / 100 );
		$y1 = (int) ceil( $base['y'] + $base['h'] * min( 100.0, $y + $ah ) / 100 );
		$x0 = max( 0, min( $img_w, $x0 ) );
		$y0 = max( 0, min( $img_h, $y0 ) );
		$x1 = max( 0, min( $img_w, $x1 ) );
		$y1 = max( 0, min( $img_h, $y1 ) );
		if ( $x1 - $x0 < 2 || $y1 - $y0 < 2 ) {
			return null;
		}
		return array(
			'x' => $x0,
			'y' => $y0,
			'w' => $x1 - $x0,
			'h' => $y1 - $y0,
		);
	}

	/**
	 * 四角にかかる区画の名前。
	 *
	 * @param array{x:int,y:int,w:int,h:int}                               $rect
	 * @param array{tiles:list<array{name:string,x:int,y:int,w:int,h:int}>} $grid
	 * @return list<string>
	 */
	public static function touching( array $rect, array $grid ): array {
		$out = array();
		foreach ( $grid['tiles'] as $t ) {
			if ( $rect['x'] < $t['x'] + $t['w'] && $rect['x'] + $rect['w'] > $t['x'] && $rect['y'] < $t['y'] + $t['h'] && $rect['y'] + $rect['h'] > $t['y'] ) {
				$out[] = $t['name'];
			}
		}
		return $out;
	}

	/**
	 * 長辺を $long にしたときの大きさ（縦横比を保つ）。
	 *
	 * @return array{0:int,1:int}
	 */
	public static function fit_long( int $w, int $h, int $long ): array {
		$w = max( 1, $w );
		$h = max( 1, $h );
		if ( $w >= $h ) {
			return array( $long, max( 1, (int) round( $h * $long / $w ) ) );
		}
		return array( max( 1, (int) round( $w * $long / $h ) ), $long );
	}

	/** 全角の英数字を半角に（「Ｂ２」→「B2」）。 */
	private static function ascii( string $s ): string {
		return function_exists( 'mb_convert_kana' ) ? mb_convert_kana( $s, 'a', 'UTF-8' ) : $s;
	}
}
