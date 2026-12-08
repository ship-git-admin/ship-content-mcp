<?php
/**
 * 写真の仕上げ（現像）の計算。画像の道具を使わない計算だけ（手元の試験で確かめる）。
 *
 * Lightroom などの RAW 現像の基本補正の順に近い形で、明るさ（Lab の L）と色（a・b）の曲線を作る。
 *  1 露光量（L を光の量に戻して 2^EV 倍し、明るい所は肩を付ける。色の3つを別々に頭打ちにしないので色相がずれない）
 *  2 白レベル・黒レベル（写真ごとに、明るい側・暗い側の端をそろえる）
 *  3 ハイライト（下げる）・シャドウ（上げる）・日陰の中間（任意）
 *  4 コントラスト（なだらかな S 字。ごく暗い所はかけない）
 *  5 自然な彩度（色の薄い所ほど強く）と、青（空）を少し深く
 * 写真全体に同じだけかける（範囲を選ばない）。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Media;

defined( 'ABSPATH' ) || exit;

final class PhotoTone {

	/** 曲線の点の数。 */
	public const LUT_SIZE = 1024;

	/**
	 * 仕上げの型。after＝完成後の写真（ふつうの外壁）、after_dark＝完成後で外壁が濃い色（紺・黒・濃いグレー・濃い茶）。
	 * 2026-12-01 のユーザーの判断（コントラスト・明瞭度は弱め、明るさは露光量とシャドウで出す）に合わせた値。
	 */
	public const PRESETS = array(
		'after'      => array(
			'exposure' => 0.30,
			'shadows'  => 0.35,
			'contrast' => 0.20,
			'vibrance' => 0.35,
			'blue'     => 0.12,
			'noise'    => 0.30,
			'wb'       => 0.40,
		),
		'after_dark' => array(
			'exposure' => 0.30,
			'shadows'  => 0.50,
			'contrast' => 0.15,
			'vibrance' => 0.30,
			'blue'     => 0.12,
			'noise'    => 0.30,
			'wb'       => 0.40,
		),
	);

	/** AI が変えられる値と範囲。 */
	public const RANGES = array(
		'exposure'   => array( -1.0, 1.5 ),
		'shadows'    => array( 0.0, 1.0 ),
		'shadow_mid' => array( 0.0, 1.0 ),
		'highlights' => array( 0.0, 1.0 ),
		'contrast'   => array( 0.0, 0.5 ),
		'vibrance'   => array( 0.0, 0.8 ),
		'blue'       => array( 0.0, 0.3 ),
		'noise'      => array( 0.0, 1.0 ),
		'wb'         => array( 0.0, 1.0 ),
	);

	/** 型にない値の初期値。 */
	private const BASE = array(
		'exposure'   => 0.0,
		'shadows'    => 0.0,
		'shadow_mid' => 0.0,
		'highlights' => 0.25,
		'contrast'   => 0.0,
		'vibrance'   => 0.0,
		'blue'       => 0.0,
		'noise'      => 0.0,
		'wb'         => 0.0,
		'white_pct'  => 99.8,
		'white_to'   => 0.985,
		'black_pct'  => 0.2,
		'black_to'   => 0.025,
	);

	/**
	 * 型と AI の指定から、使う値をそろえる（範囲の外は端に寄せる）。
	 *
	 * @param array<string,mixed> $in preset?, exposure?, …
	 * @return array<string,float|string>
	 */
	public static function params( array $in ): array {
		$preset = is_string( $in['preset'] ?? null ) && isset( self::PRESETS[ $in['preset'] ] ) ? $in['preset'] : 'after';
		$p      = array_merge( self::BASE, self::PRESETS[ $preset ] );
		foreach ( self::RANGES as $k => [ $lo, $hi ] ) {
			if ( isset( $in[ $k ] ) && is_numeric( $in[ $k ] ) ) {
				$p[ $k ] = max( $lo, min( $hi, (float) $in[ $k ] ) );
			}
		}
		$p['preset'] = $preset;
		return $p;
	}

	/**
	 * 返事・記録に出す形（型と、AI が変えられる値だけ。数は文字にして桁をそろえる。サーバーの設定で 0.3 が 0.29999… と出ないように）。
	 *
	 * @param array<string,float|string>|null $p
	 * @return array<string,string>|null
	 */
	public static function shown( ?array $p ): ?array {
		if ( null === $p ) {
			return null;
		}
		$out = array( 'preset' => (string) ( $p['preset'] ?? 'after' ) );
		foreach ( array_keys( self::RANGES ) as $k ) {
			if ( isset( $p[ $k ] ) ) {
				$out[ $k ] = rtrim( rtrim( number_format( (float) $p[ $k ], 3, '.', '' ), '0' ), '.' );
			}
		}
		return $out;
	}

	/** 露光量：L（0〜1）を光の量に戻して 2^EV 倍し、明るい所に肩を付けて L に戻す。 */
	public static function exposure( float $l, float $ev ): float {
		$y = $l > 0.08 ? ( ( $l * 100 + 16 ) / 116 ) ** 3 : $l * 100 / 903.3;
		$y = $y * ( 2.0 ** $ev );
		if ( $y > 0.7 ) {
			$y = 0.7 + ( $y - 0.7 ) / ( 1 + ( $y - 0.7 ) / 0.3 );
		}
		$l = $y > 0.008856 ? ( 116 * ( $y ** ( 1 / 3 ) ) - 16 ) / 100 : $y * 903.3 / 100;
		return max( 0.0, min( 1.0, $l ) );
	}

	/**
	 * 写真の明るさの見本（L の値 0〜1）から、白レベル・黒レベルの基準（露光量をかけた後の端の値）を求める。
	 *
	 * @param list<float>               $samples
	 * @param array<string,float|string> $p
	 * @return array{0:float,1:float} [lo, hi]
	 */
	public static function levels( array $samples, array $p ): array {
		if ( array() === $samples ) {
			return array( 0.0, 1.0 );
		}
		$v = array();
		foreach ( $samples as $s ) {
			$v[] = self::exposure( (float) $s, (float) $p['exposure'] );
		}
		sort( $v );
		$n  = count( $v );
		$lo = $v[ (int) min( $n - 1, max( 0, floor( $n * (float) $p['black_pct'] / 100 ) ) ) ];
		$hi = $v[ (int) min( $n - 1, max( 0, floor( $n * (float) $p['white_pct'] / 100 ) ) ) ];
		if ( $hi - $lo < 0.2 ) {
			// ほぼ同じ明るさだけの写真（霧・壁の寄り）は、端をそろえない。
			return array( 0.0, 1.0 );
		}
		return array( $lo, $hi );
	}

	/** 明るさの曲線の1点（L 0〜1 → 0〜1）。 */
	public static function tone( float $l, array $p, float $lo, float $hi ): float {
		$l = self::exposure( $l, (float) $p['exposure'] );
		if ( ! ( 0.0 === $lo && 1.0 === $hi ) ) {
			$l = (float) $p['black_to'] + ( $l - $lo ) * ( (float) $p['white_to'] - (float) $p['black_to'] ) / max( $hi - $lo, 1e-3 );
			$l = max( 0.0, min( 1.0, $l ) );
		}
		$hl = max( 0.0, min( 1.0, ( $l - 0.55 ) / 0.45 ) ) ** 1.5;
		$l  = $l - (float) $p['highlights'] * 0.12 * $hl * ( 1 - $hl * 0.3 );
		$sd = max( 0.0, min( 1.0, ( 0.45 - $l ) / 0.45 ) ) ** 1.5;
		$l  = $l + (float) $p['shadows'] * 0.12 * $sd * max( 0.0, min( 1.0, $l / 0.08 ) );
		if ( (float) $p['shadow_mid'] > 0 ) {
			$l = $l + (float) $p['shadow_mid'] * 0.10 * exp( -( ( ( $l - 0.30 ) / 0.14 ) ** 2 ) );
		}
		$c    = (float) $p['contrast'];
		$lc   = ( 1 - $c ) * $l + $c * ( $l * $l * ( 3 - 2 * $l ) );
		$ramp = max( 0.0, min( 1.0, ( $l - 0.03 ) / 0.22 ) );
		$l    = $l + ( $lc - $l ) * $ramp;
		return max( 0.0, min( 1.0, $l ) );
	}

	/**
	 * 明るさの曲線（LUT_SIZE 点、0〜1）。
	 *
	 * @param array<string,float|string> $p
	 * @return list<float>
	 */
	public static function tone_lut( array $p, float $lo, float $hi ): array {
		$out = array();
		for ( $i = 0; $i < self::LUT_SIZE; $i++ ) {
			$out[] = self::tone( $i / ( self::LUT_SIZE - 1 ), $p, $lo, $hi );
		}
		return $out;
	}

	/**
	 * 色（a か b）の曲線。値は 0〜1（0.5 が無彩色。Lab の単位では (v-0.5)×255）。
	 * 自然な彩度：色の薄い所ほど強く（60 の濃さで 0）。b が負（青）のときは blue の分だけ足す。
	 *
	 * @param array<string,float|string> $p
	 * @return list<float>
	 */
	public static function chroma_lut( array $p, bool $is_b ): array {
		$out = array();
		$vib = (float) $p['vibrance'];
		$blu = (float) $p['blue'];
		for ( $i = 0; $i < self::LUT_SIZE; $i++ ) {
			$v = $i / ( self::LUT_SIZE - 1 );
			$d = ( $v - 0.5 ) * 255;
			$k = 1 + $vib * max( 0.0, min( 1.0, 1 - abs( $d ) / 60 ) );
			if ( $is_b && $d < 0 ) {
				$k *= 1 + $blu * max( 0.0, min( 1.0, -$d / 10 ) );
			}
			$out[] = max( 0.0, min( 1.0, $d * $k / 255 + 0.5 ) );
		}
		return $out;
	}

	/**
	 * 曲線を、16bit のグレーの PGM（幅 LUT_SIZE・高さ 1）にする（Imagick の clutImage に渡す）。
	 *
	 * @param list<float> $lut
	 */
	public static function pgm( array $lut ): string {
		$vals = array();
		foreach ( $lut as $v ) {
			$vals[] = (int) round( max( 0.0, min( 1.0, $v ) ) * 65535 );
		}
		return 'P5' . "\n" . count( $lut ) . " 1\n65535\n" . pack( 'n*', ...$vals );
	}

	/**
	 * ホワイトバランス：灰色に近い明るめの画素の平均を灰色に寄せる倍率（弱く。0.94〜1.06）。
	 *
	 * @param list<array{0:float,1:float,2:float}> $rgb 0〜1 の RGB
	 * @return array{0:float,1:float,2:float}
	 */
	public static function wb_gain( array $rgb, float $strength ): array {
		$sum = array( 0.0, 0.0, 0.0 );
		$n   = 0;
		foreach ( $rgb as [ $r, $g, $b ] ) {
			$mx = max( $r, $g, $b );
			$mn = min( $r, $g, $b );
			$s  = $mx > 0 ? ( $mx - $mn ) / $mx : 0;
			if ( $s < 0.12 && $mx > 0.35 && $mx < 0.92 ) {
				$sum[0] += $r;
				$sum[1] += $g;
				$sum[2] += $b;
				++$n;
			}
		}
		if ( $n < 50 || $strength <= 0 ) {
			return array( 1.0, 1.0, 1.0 );
		}
		$mean = array( $sum[0] / $n, $sum[1] / $n, $sum[2] / $n );
		$avg  = ( $mean[0] + $mean[1] + $mean[2] ) / 3;
		$out  = array();
		foreach ( $mean as $m ) {
			$out[] = max( 0.94, min( 1.06, 1 + $strength * ( $avg / max( $m, 1e-4 ) - 1 ) ) );
		}
		return array( $out[0], $out[1], $out[2] );
	}
}
