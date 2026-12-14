<?php
/**
 * 写真の作業場所（0.9.36）。コマンドもファイルも使えない会話の AI（ChatGPT・Claude のアプリのチャットなど）が、
 * 写真の取り込み・個人情報の確かめと隠し・仕上げ（現像）・登録を、サイトの上で行うためのもの。
 *
 * 流れ：stage-photo（URL か既存の写真から作業場所に置く）→ view-photo（全体・区画・拡大を画像で見る）→
 *       edit-photo（隠す・仕上げ・切り出し・回転）→ view-photo（直した後を見る）→ register-photo（メディアに登録）。
 *
 * - 作業場所は wp-content/uploads/ship-content-mcp-stage/u{ユーザー}/{24桁}/（.htaccess で外から読めない）。24時間で消える。
 * - 元の写真（base.jpg）と、直したこと（ops）・仕上げ（develop）を記録し、毎回 base から作り直す（JPEG を重ねて保存しない）。
 * - 登録の前の確かめ：最後の直しの後に全体を見たこと、外観の写真（kind=exterior）は全部の区画を元の大きさで見たこと。
 *   隠した区画は、隠した後にもう一度見る（見ていない区画があれば登録しない。PHOTO-003）。
 * - ほかのユーザーの作業場所は見えない・使えない。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Media;

use ShipContentMcp\Content\PostTypes;
use ShipContentMcp\Core\DomainError;
use ShipContentMcp\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class PhotoStage {

	public const TTL          = 86400;
	public const WORK_MAX     = 2400;
	public const VIEW_ALL_MAX = 1280;
	public const REGION_MAX   = 1024;
	public const FINAL_MAX    = 2048;

	/** 元の写真の長辺がこれより小さいときは、登録のときに拡大する（0.9.42）。 */
	public const UPSCALE_MIN = 1600;
	/** 拡大は元の何倍まで（0.9.42）。 */
	public const UPSCALE_FACTOR = 4;
	public const MAX_STAGES   = 80;
	public const MAX_OPS      = 80;
	public const MASK_MAX     = 0.25;

	/**
	 * mask の拡大（region）の大きさの上限（写真の幅・高さに対する割合。0.9.40）。広い所を拡大しても、目盛り1つ分のずれは小さくならない。
	 */
	public const ZOOM_MAX = 0.5;

	/** 隠す範囲がこれより広い（写真の面積の割合）と知らせる（0.9.39。塗る fill は除く）。 */
	public const MASK_WIDE = 0.02;

	/** 隠し方。mosaic：境目のはっきりした細かいモザイク（初期。0.9.39）・blur：ぼかし・fill：周りの色で塗る。 */
	public const MASK_STYLES = array( 'mosaic', 'blur', 'fill' );

	/** 隠した所の確かめの画像の、前と後それぞれの長辺。 */
	public const MASK_VIEW = 520;

	/**
	 * 登録の前に、写真ごとに答えてもらう物（0.9.41）。値は none（写っていない）・unreadable（元の大きさで見ても読めない・顔が分からない）・
	 * masked:番号（隠した。mask_list の n）・kept:理由（隠さない理由）。
	 *
	 * 2026-12-09、区画を全部見た記録があるのに、同じ物（施工後の表札・電柱の札、ガスボンベの社名・地名）が2回続けて残った。
	 * 方針に名前を書くだけでは効かず、文字のありそうな所を道具で探す方法も試したが、見落とした所を上位に拾えなかった（2026-12-09 の試作）。
	 */
	public const PRIVACY_ITEMS = array(
		'nameplate'      => '表札・ポスト・郵便受けの名前',
		'pole_tag'       => '電柱の札（番号・地名）',
		'license_plate'  => '車・バイクのナンバー',
		'signboard'      => 'ほかの会社の看板・足場の幕・のぼり（会社名・電話番号）',
		'equipment_text' => 'ガスボンベ・メーター・設備の文字（社名・地名）',
		'vehicle_text'   => '車体・作業車の文字（社名・電話番号）',
		'board'          => '工事黒板の施主名・住所',
		'face'           => '人の顔',
		'other_text'     => 'そのほかの読める名前・住所・電話番号',
	);

	/** 登録した写真を差し替えられる時間（register-photo の replace_attachment_id。0.9.41）。 */
	public const REPLACE_TTL = 86400;

	/** 登録した写真に、どう作ったかを残す post meta。 */
	public const META_PHOTO = '_ship_content_mcp_photo';

	private const DIR          = 'ship-content-mcp-stage';
	private const PURGE_OPTION = 'ship_content_mcp_stage_purged';
	private const FONT         = 'DejaVu-Sans-Bold';

	// ---- 外から呼ぶもの ---------------------------------------------------------------

	public static function available(): bool {
		return class_exists( '\Imagick' );
	}

	/**
	 * 写真を作業場所に置く（URL・既存の添付・取り込み済みの中身）。
	 *
	 * @param array<string,mixed> $in post_type, url?, attachment_id?
	 * @return array{data:array<string,mixed>,warnings:list<string>,log:array<string,mixed>}
	 * @throws DomainError
	 */
	public static function stage( array $in ): array {
		self::assert_available();
		$post_type = (string) ( $in['post_type'] ?? '' );
		PostTypes::assert_writable( $post_type );
		$url = trim( (string) ( $in['url'] ?? '' ) );
		$aid = (int) ( $in['attachment_id'] ?? 0 );
		if ( ( '' === $url ) === ( $aid <= 0 ) ) {
			throw new DomainError( 'PHOTO-004', 'url xor attachment_id', false, 'url（写真そのものの URL）か attachment_id（登録済みの写真）のどちらか1つを指定してください' );
		}
		if ( '' !== $url ) {
			$again = self::reuse( $url, $post_type );
			if ( null !== $again ) {
				return $again;
			}
			$got = self::fetch_largest( $url );
			$out = self::stage_bytes(
				$got['body'],
				array(
					'url'           => $got['url'],
					'requested'     => $url,
					'host'          => $got['host'],
					'attachment_id' => 0,
				),
				$post_type
			);
			if ( $got['url'] !== $url ) {
				$out['warnings'][] = '元のページの写真の大きい版（' . $got['url'] . '）を使いました。';
			}
			return $out;
		}
		$a = get_post( $aid );
		if ( ! $a instanceof \WP_Post || 'attachment' !== $a->post_type || ! wp_attachment_is_image( $aid ) ) {
			throw new DomainError( 'POST-001', 'attachment not an image: ' . $aid, false, 'attachment_id は、メディアに登録済みの写真の ID にしてください' );
		}
		$file = function_exists( 'wp_get_original_image_path' ) ? (string) wp_get_original_image_path( $aid ) : '';
		if ( '' === $file || ! is_file( $file ) ) {
			$file = (string) get_attached_file( $aid );
		}
		$body = is_file( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( '' === $body ) {
			throw new DomainError( 'POST-001', 'attachment file missing: ' . $aid, false, 'その写真のファイルが見つかりません' );
		}
		return self::stage_bytes(
			$body,
			array(
				'url'           => '',
				'host'          => '',
				'attachment_id' => $aid,
			),
			$post_type
		);
	}

	/**
	 * 同じ人が同じ URL の写真をもう置いていて、まだ登録していなければ、その作業場所を返す（置き直さない。0.9.36）。
	 * 見た区画・直しはそのまま引き継ぐ。
	 *
	 * @return array{data:array<string,mixed>,warnings:list<string>,log:array<string,mixed>}|null
	 */
	public static function reuse( string $url, string $post_type ): ?array {
		$url = trim( $url );
		if ( '' === $url ) {
			return null;
		}
		$user  = get_current_user_id();
		$found = null;
		foreach ( (array) glob( self::user_dir( $user ) . '/*', GLOB_ONLYDIR ) as $d ) {
			$s = self::load_state_file( (string) $d );
			if ( null === $s || 0 !== (int) $s['registered'] || (string) $s['post_type'] !== $post_type || (int) $s['created'] + self::TTL - 600 < time() ) {
				continue;
			}
			$src = (array) ( $s['source'] ?? array() );
			if ( $url !== (string) ( $src['requested'] ?? '' ) && $url !== (string) ( $src['url'] ?? '' ) ) {
				continue;
			}
			if ( null === $found || (int) $s['created'] > (int) $found['created'] ) {
				$found = $s;
			}
		}
		if ( null === $found ) {
			return null;
		}
		return array(
			'data'     => self::summary( $found ),
			'warnings' => array( 'この写真はもう作業場所に置いてあるので、同じ stage_id を返しました（見た区画・直しはそのまま）。' ),
			'log'      => array( 'detail' => 'stage reuse ' . $found['id'] ),
		);
	}

	/**
	 * 写真の URL を読む。WordPress の縮小版の URL（…-1024x768.jpg）なら、大きい版（…-scaled.jpg・….jpg）を先に試す。
	 *
	 * @return array{body:string,host:string,url:string}
	 * @throws DomainError 最後の候補の誤り
	 */
	public static function fetch_largest( string $url ): array {
		$cands = array_merge( \ShipContentMcp\Content\SourceReader::larger_guesses( $url ), array( $url ) );
		$last  = null;
		foreach ( $cands as $u ) {
			try {
				$got = UploadService::fetch_image( $u );
				return array(
					'body' => $got['body'],
					'host' => $got['host'],
					'url'  => $u,
				);
			} catch ( DomainError $e ) {
				$last = $e;
			}
		}
		throw $last ?? new DomainError( 'MEDIA-003', 'no candidates' );
	}

	/**
	 * Imagick が WebP を読めないサーバー（GD は読める）では、GD で開いて PNG にしてから渡す（0.9.37）。
	 * PNG は劣化しないので、そのあとの処理は JPEG・PNG と同じ。どちらも読めなければそのまま返す（PHOTO-001 になる）。
	 */
	private static function webp_for_imagick( string $body, string $mime ): string {
		if ( 'image/webp' !== $mime || ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagepng' ) ) {
			return $body;
		}
		try {
			if ( array() !== \Imagick::queryFormats( 'WEBP' ) ) {
				return $body;
			}
		} catch ( \Throwable $e ) {
			return $body;
		}
		$img = @imagecreatefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $img ) {
			return $body;
		}
		ob_start();
		$ok  = imagepng( $img, null, 1 );
		$png = (string) ob_get_clean();
		imagedestroy( $img );
		return ( $ok && '' !== $png ) ? $png : $body;
	}

	/**
	 * 取り込んだ中身を作業場所に置く（read-source の写真の取り込みからも使う）。
	 *
	 * @param array{url:string,host:string,attachment_id:int} $source
	 * @return array{data:array<string,mixed>,warnings:list<string>,log:array<string,mixed>}
	 * @throws DomainError
	 */
	public static function stage_bytes( string $body, array $source, string $post_type ): array {
		self::assert_available();
		self::maybe_purge();
		$user = get_current_user_id();
		if ( self::count_for( $user ) >= self::MAX_STAGES ) {
			throw new DomainError( 'PHOTO-004', 'too many stages', true, '作業場所の写真が多すぎます（' . self::MAX_STAGES . '枚まで）。登録（register-photo）を済ませるか、24時間待ってください' );
		}
		$info = @getimagesizefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$mime = ImageSniff::sniff( substr( $body, 0, 16 ) );
		if ( null === $mime || ! is_array( $info ) || ( $info['mime'] ?? '' ) !== $mime ) {
			throw new DomainError( 'MEDIA-002', 'not an allowed image' );
		}
		[ $w0, $h0 ] = $info;
		if ( $w0 < 16 || $h0 < 16 || $w0 > UploadService::MAX_SIDE || $h0 > UploadService::MAX_SIDE || $w0 * $h0 > UploadService::MAX_PIXELS ) {
			throw new DomainError( 'MEDIA-002', 'dimensions out of range: ' . $w0 . 'x' . $h0, false, '写真の縦横の大きさが範囲外です（' . $w0 . '×' . $h0 . '）' );
		}
		$id  = bin2hex( random_bytes( 12 ) );
		$dir = self::user_dir( $user ) . '/' . $id;
		if ( ! wp_mkdir_p( $dir ) ) {
			throw new DomainError( 'PHOTO-001', 'mkdir failed', true );
		}
		$read = self::webp_for_imagick( $body, $mime );
		try {
			$im = new \Imagick();
			if ( 'image/jpeg' === $mime && max( $w0, $h0 ) > 2 * self::WORK_MAX ) {
				// 大きな JPEG は、読むときに縮める（速く、メモリも少ない）。
				[ $hw, $hh ] = PhotoGeometry::fit_long( (int) $w0, (int) $h0, self::WORK_MAX );
				$im->setOption( 'jpeg:size', $hw . 'x' . $hh );
			}
			$im->readImageBlob( $read );
			unset( $read );
			$im->setIteratorIndex( 0 );
			$im = $im->getImage();
			$im->autoOrient();
			$cs = $im->getImageColorspace();
			if ( \Imagick::COLORSPACE_SRGB !== $cs && \Imagick::COLORSPACE_RGB !== $cs ) {
				$im->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
			}
			if ( $im->getImageAlphaChannel() ) {
				$im->setImageBackgroundColor( new \ImagickPixel( 'white' ) );
				$im = $im->mergeImageLayers( \Imagick::LAYERMETHOD_FLATTEN );
			}
			$im->stripImage();
			$w = $im->getImageWidth();
			$h = $im->getImageHeight();
			if ( max( $w, $h ) > self::WORK_MAX ) {
				[ $w, $h ] = PhotoGeometry::fit_long( $w, $h, self::WORK_MAX );
				$im->resizeImage( $w, $h, \Imagick::FILTER_LANCZOS, 1 );
			}
			self::write_jpeg( $im, $dir . '/base.jpg', 95 );
			$w = $im->getImageWidth();
			$h = $im->getImageHeight();
			$im->clear();
		} catch ( \ImagickException $e ) {
			self::rrmdir( $dir );
			throw new DomainError( 'PHOTO-001', 'imagick: ' . mb_substr( $e->getMessage(), 0, 120 ), false, 'この写真を読み込めませんでした（壊れているか、対応していない形式です）' );
		}
		$state = array(
			'v'            => 1,
			'id'           => $id,
			'user'         => $user,
			'post_type'    => $post_type,
			'created'      => time(),
			'source'       => $source + array(
				'width'  => (int) $w0,
				'height' => (int) $h0,
				'sha256' => hash( 'sha256', $body ),
			),
			'base'         => array(
				'w' => $w,
				'h' => $h,
			),
			'geom'         => array(
				'w' => $w,
				'h' => $h,
			),
			'version'      => 1,
			'ops'          => array(),
			'develop'      => null,
			'viewed_all'   => 0,
			'masks_viewed' => 0,
			'tiles_viewed' => array(),
			'work_version' => 0,
			'registered'   => 0,
		);
		self::save_state( $dir, $state );
		return array(
			'data'     => self::summary( $state ),
			'warnings' => array(),
			'log'      => array( 'detail' => 'stage ' . $id . ( '' !== $source['host'] ? ' from ' . $source['host'] : ' from #' . $source['attachment_id'] ) ),
		);
	}

	/**
	 * 作業場所の写真を画像で返す（view-photo）。全体（区画の線と名前つき）・1区画（元の大きさ・目盛りつき）・拡大（写真全体の割合で指定）・
	 * check（全体と全部の区画を、別々の画像で1回に）。
	 *
	 * @param array<string,mixed> $in stage_id, area, region?, original?
	 * @return array{images:list<string>,log:array<string,mixed>}
	 * @throws DomainError
	 */
	public static function view( array $in ): array {
		self::assert_available();
		$id       = (string) ( $in['stage_id'] ?? '' );
		$area     = strtoupper( trim( (string) ( $in['area'] ?? 'ALL' ) ) );
		$original = ! empty( $in['original'] );
		return self::locked(
			$id,
			static function ( string $dir, array $state ) use ( $in, $area, $original, $id ): array {
				self::assert_open( $state, $dir );
				$im = $original ? self::read( $dir . '/base.jpg' ) : self::work( $dir, $state );
				$w  = $im->getImageWidth();
				$h  = $im->getImageHeight();
				$g  = PhotoGeometry::grid( $w, $h );
				$more = array();
				if ( 'MASKS' === $area ) {
					// 隠した所ごとに、隠す前（赤い枠）と隠した後を並べて拡大する（0.9.39）。
					$imgs = self::render_masks( $dir, $state, $im, $g );
					if ( array() === $imgs ) {
						throw new DomainError( 'PHOTO-004', 'no masks', false, 'この写真には隠した所がありません（area=masks は、edit-photo の mask の後に使います）' );
					}
					$out                   = array_shift( $imgs );
					$more                  = $imgs;
					$state['masks_viewed'] = (int) $state['version'];
				} elseif ( 'CHECK' === $area ) {
					// 全体と、全部の区画（1区画ずつ別の画像。並べて1枚にはしない）を、1回で返す（0.9.36）。
					// 隠した所があれば、全体のすぐ後に、隠す前と後の拡大も返す（0.9.39）。
					$out = self::render_all( $im, $g, $original ? 'ORIGINAL (before edits)' : 'ALL  v' . $state['version'] );
					if ( ! $original ) {
						$more = self::render_masks( $dir, $state, $im, $g );
						if ( array() !== $more ) {
							$state['masks_viewed'] = (int) $state['version'];
						}
					}
					foreach ( $g['tiles'] as $t ) {
						$more[] = self::render_tile( $im, $t, ( $original ? 'ORIGINAL ' : '' ) . $t['name'] . '  v' . $state['version'] );
						if ( ! $original ) {
							$state['tiles_viewed'][ $t['name'] ] = true;
						}
					}
					if ( ! $original ) {
						$state['viewed_all'] = (int) $state['version'];
					}
				} elseif ( 'ALL' === $area ) {
					$out = self::render_all( $im, $g, $original ? 'ORIGINAL (before edits)' : 'ALL  v' . $state['version'] );
					if ( ! $original ) {
						$state['viewed_all'] = (int) $state['version'];
					}
				} elseif ( 'REGION' === $area ) {
					$r = PhotoGeometry::area_px( (array) ( $in['region'] ?? array() ), $w, $h, $g );
					if ( null === $r ) {
						throw new DomainError( 'PHOTO-004', 'bad region', false, 'region が正しくありません（tile があればその区画の中の割合、なければ写真全体の割合で、x・y・w・h は 0〜100）' );
					}
					$out = self::render_region( $im, $r, ( $original ? 'ORIGINAL ' : '' ) . 'ZOOM  v' . $state['version'] );
					// mask はこの拡大の中の割合で指定する（0.9.40）。見た拡大を覚えておく。
					$state['zooms_viewed'][ self::zoom_key( $r ) ] = true;
				} else {
					$t = PhotoGeometry::tile( $g, $area );
					if ( null === $t ) {
						throw new DomainError( 'PHOTO-004', 'bad tile ' . $area, false, 'area は check・all・masks・region・区画の名前（' . implode( '・', array_column( $g['tiles'], 'name' ) ) . '）のどれかです' );
					}
					$out = self::render_tile( $im, $t, ( $original ? 'ORIGINAL ' : '' ) . $t['name'] . '  v' . $state['version'] );
					if ( ! $original ) {
						$state['tiles_viewed'][ $t['name'] ] = true;
					}
				}
				$im->clear();
				self::save_state( $dir, $state );
				return array(
					'images' => array_merge( array( $out ), $more ),
					'log'    => array( 'detail' => 'view ' . $id . ' ' . strtolower( $area ) ),
				);
			}
		);
	}

	/**
	 * 写真を直す（edit-photo）。operations を順に当てる。
	 *
	 * @param array<string,mixed> $in stage_id, operations
	 * @return array{data:array<string,mixed>,warnings:list<string>,log:array<string,mixed>}
	 * @throws DomainError
	 */
	public static function edit( array $in ): array {
		self::assert_available();
		$id  = (string) ( $in['stage_id'] ?? '' );
		$ops = array_values( (array) ( $in['operations'] ?? array() ) );
		if ( array() === $ops ) {
			throw new DomainError( 'PHOTO-004', 'no operations', false, 'operations に直すことを1つ以上入れてください' );
		}
		return self::locked(
			$id,
			static function ( string $dir, array $state ) use ( $ops, $id ): array {
				self::assert_open( $state, $dir );
				$warnings = array();
				$done     = array();
				foreach ( $ops as $n => $op ) {
					$op   = (array) $op;
					$type = (string) ( $op['type'] ?? '' );
					$geom = $state['geom'];
					$grid = PhotoGeometry::grid( (int) $geom['w'], (int) $geom['h'] );
					switch ( $type ) {
						case 'mask':
							$r = self::mask_area( (array) ( $op['area'] ?? array() ), $state, $grid, $n );
							if ( $r['w'] * $r['h'] > self::MASK_MAX * $geom['w'] * $geom['h'] ) {
								throw new DomainError( 'PHOTO-004', 'mask too large #' . $n, false, ( $n + 1 ) . '番目：隠す範囲が広すぎます（写真の ' . (int) ( self::MASK_MAX * 100 ) . '% まで）。隠す物（表札・ナンバー・文字の所）だけを、少し余白を付けて囲んでください' );
							}
							$style = in_array( $op['style'] ?? '', self::MASK_STYLES, true ) ? (string) $op['style'] : 'mosaic';
							$color = is_string( $op['color'] ?? null ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $op['color'] ) ? strtolower( $op['color'] ) : '';
							$share = $r['w'] * $r['h'] / max( 1, $geom['w'] * $geom['h'] );
							if ( 'fill' !== $style && $share > self::MASK_WIDE ) {
								$warnings[] = ( $n + 1 ) . '番目：隠す範囲が写真の ' . round( 100 * $share, 1 ) . '% あります。隠すのは読める文字と顔の所だけです（表札・ナンバー・看板の文字の所を、少しの余白で囲む。車・看板・人の全体は囲まない）。文字の所だけなら、このままでかまいません。';
							}
							$state['ops'][] = array(
								'op'    => 'mask',
								'style' => $style,
								'color' => $color,
							) + $r;
							$touched = PhotoGeometry::touching( $r, $grid );
							foreach ( $touched as $t ) {
								unset( $state['tiles_viewed'][ $t ] );
							}
							$done[] = 'mask ' . $style . ' ' . implode( '・', $touched );
							break;
						case 'remove_mask':
							$k     = (int) ( $op['index'] ?? 0 );
							$rects = self::mask_rects( $state );
							$pos   = self::mask_op_position( $state, $k );
							if ( null === $pos ) {
								throw new DomainError( 'PHOTO-004', 'bad mask index #' . $n, false, ( $n + 1 ) . '番目：index は、隠した所の番号（1〜' . count( $rects ) . '。view-photo の area=masks と、返事の mask_list の n）です' );
							}
							foreach ( $rects as $mr ) {
								if ( $k === $mr['n'] ) {
									foreach ( PhotoGeometry::touching( $mr, $grid ) as $t ) {
										unset( $state['tiles_viewed'][ $t ] );
									}
								}
							}
							array_splice( $state['ops'], $pos, 1 );
							$done[] = 'remove_mask ' . $k;
							break;
						case 'crop':
							$r = PhotoGeometry::area_px( (array) ( $op['area'] ?? array() ), (int) $geom['w'], (int) $geom['h'], $grid );
							if ( null === $r ) {
								throw new DomainError( 'PHOTO-004', 'bad crop area #' . $n, false, ( $n + 1 ) . '番目：切り出す area が正しくありません' );
							}
							$r = self::fit_aspect( $r, (string) ( $op['aspect'] ?? '' ) );
							if ( min( $r['w'], $r['h'] ) < 200 ) {
								throw new DomainError( 'PHOTO-004', 'crop too small #' . $n, false, ( $n + 1 ) . '番目：切り出すと小さくなりすぎます' );
							}
							$state['ops'][]        = array( 'op' => 'crop' ) + $r;
							$state['geom']         = array(
								'w' => $r['w'],
								'h' => $r['h'],
							);
							$state['tiles_viewed'] = array();
							$state['zooms_viewed'] = array();
							$done[]                = 'crop ' . $r['w'] . 'x' . $r['h'];
							break;
						case 'rotate':
							$deg = (int) ( $op['degrees'] ?? 0 );
							if ( ! in_array( $deg, array( 90, 180, 270 ), true ) ) {
								throw new DomainError( 'PHOTO-004', 'bad rotate #' . $n, false, ( $n + 1 ) . '番目：degrees は 90・180・270（時計回り）です' );
							}
							$state['ops'][] = array(
								'op'  => 'rotate',
								'deg' => $deg,
							);
							if ( 180 !== $deg ) {
								$state['geom'] = array(
									'w' => $geom['h'],
									'h' => $geom['w'],
								);
							}
							$state['tiles_viewed'] = array();
							$state['zooms_viewed'] = array();
							$done[]                = 'rotate ' . $deg;
							break;
						case 'develop':
							$state['develop'] = PhotoTone::params( $op );
							$done[]           = 'develop ' . $state['develop']['preset'];
							break;
						case 'develop_off':
							$state['develop'] = null;
							$done[]           = 'develop off';
							break;
						case 'undo':
							if ( array() === $state['ops'] ) {
								$warnings[] = ( $n + 1 ) . '番目：取り消す直しがありません。';
								break;
							}
							array_pop( $state['ops'] );
							$state['geom']         = self::geom_after( $state );
							$state['tiles_viewed'] = array();
							$state['zooms_viewed'] = array();
							$done[]                = 'undo';
							break;
						case 'reset':
							$state['ops']          = array();
							$state['develop']      = null;
							$state['geom']         = $state['base'];
							$state['tiles_viewed'] = array();
							$state['zooms_viewed'] = array();
							$done[]                = 'reset';
							break;
						default:
							throw new DomainError( 'PHOTO-004', 'unknown op ' . $type, false, ( $n + 1 ) . '番目：type は mask・remove_mask・develop・develop_off・crop・rotate・undo・reset のどれかです' );
					}
				}
				if ( count( $state['ops'] ) > self::MAX_OPS ) {
					throw new DomainError( 'PHOTO-004', 'too many ops', false, '直しが多すぎます（' . self::MAX_OPS . 'まで）。reset からやり直してください' );
				}
				++$state['version'];
				// 作り直して確かめる（失敗したら保存しない）。
				$im   = self::render( $dir, $state );
				$clip = self::clipping( $im );
				self::write_jpeg( $im, $dir . '/work.jpg', 92 );
				$im->clear();
				$state['work_version'] = (int) $state['version'];
				self::save_state( $dir, $state );
				if ( null !== $state['develop'] && ( $clip['white'] >= 1.0 || $clip['black'] >= 1.0 ) ) {
					$warnings[] = '白飛び ' . $clip['white'] . '%・黒つぶれ ' . $clip['black'] . '% です（どちらも 1% 未満が目安）。exposure・shadows・contrast を見直してください。';
				}
				return array(
					'data'     => self::summary( $state ) + array(
						'applied'  => $done,
						'clipping' => $clip,
					),
					'warnings' => $warnings,
					'log'      => array( 'detail' => 'edit ' . $id . ' ' . implode( ', ', $done ) ),
				);
			}
		);
	}

	/**
	 * 作業場所の写真をメディアに登録する（register-photo）。
	 *
	 * @param array<string,mixed> $in stage_id, post_type, kind, filename?, title?, alt?, attach_to_post_id?, long_side?
	 * @return array{data:array<string,mixed>,warnings:list<string>,log:array<string,mixed>}
	 * @throws DomainError
	 */
	public static function register( array $in ): array {
		self::assert_available();
		$id = (string) ( $in['stage_id'] ?? '' );
		return self::locked(
			$id,
			static function ( string $dir, array $state ) use ( $in, $id ): array {
				$replace = (int) ( $in['replace_attachment_id'] ?? 0 );
				if ( (int) $state['registered'] > 0 && get_post( (int) $state['registered'] ) && $replace <= 0 ) {
					if ( (int) ( $state['registered_version'] ?? $state['version'] ) === (int) $state['version'] ) {
						return array(
							'data'     => UploadService::attachment_info( (int) $state['registered'] ) + array( 'idempotent_replay' => true ),
							'warnings' => array( 'この写真はもう登録しました（同じ attachment_id を返しました）。' ),
							'log'      => array( 'post_id' => (int) $state['registered'] ),
						);
					}
					throw new DomainError(
						'PHOTO-002',
						'edited after register',
						false,
						'この作業場所の写真は、もう attachment_id ' . (int) $state['registered'] . ' として登録しました。直した写真でその写真を差し替えるなら、replace_attachment_id=' . (int) $state['registered'] . ' を付けて呼んでください（同じ attachment_id のまま中身が替わるので、欄の値は変えなくてよい）。別の写真として登録するなら、stage-photo に同じ URL か attachment_id を渡して置き直してください'
					);
				}
				$post_type = (string) ( $in['post_type'] ?? '' );
				if ( $post_type !== $state['post_type'] ) {
					throw new DomainError( 'PHOTO-004', 'post_type mismatch', false, 'post_type が、stage-photo のときと違います' );
				}
				PostTypes::assert_writable( $post_type );
				$parent = UploadService::check_parent( (int) ( $in['attach_to_post_id'] ?? 0 ), $post_type );
				$kind   = 'closeup' === ( $in['kind'] ?? '' ) ? 'closeup' : 'exterior';
				$geom   = $state['geom'];
				$grid   = PhotoGeometry::grid( (int) $geom['w'], (int) $geom['h'] );
				$need   = array();
				if ( (int) $state['viewed_all'] !== (int) $state['version'] ) {
					$need[] = 'all';
				}
				if ( array() !== self::mask_rects( $state ) && (int) ( $state['masks_viewed'] ?? 0 ) !== (int) $state['version'] ) {
					$need[] = 'masks';
				}
				if ( 'exterior' === $kind ) {
					foreach ( $grid['tiles'] as $t ) {
						if ( empty( $state['tiles_viewed'][ $t['name'] ] ) ) {
							$need[] = $t['name'];
						}
					}
				}
				$privacy = array();
				if ( array() === $need ) {
					$privacy = self::privacy_answers( $in['privacy'] ?? null, $state );
				}
				if ( array() !== $need ) {
					throw new DomainError(
						'PHOTO-003',
						'not checked: ' . implode( ',', $need ),
						false,
						'まだ見ていない所があるので登録しません。view-photo を area=check で呼んで（直した後の全体・隠した所の前と後・全部の区画）、もう一度呼んでください。見ていない所：' . implode( '・', $need ),
						array(
							array(
								'need_view' => $need,
								'version'   => (int) $state['version'],
							),
						)
					);
				}
				$im   = self::render( $dir, $state );
				$cur  = max( $im->getImageWidth(), $im->getImageHeight() );
				$fin  = self::final_long( $cur, null !== $state['develop'], (int) ( $in['long_side'] ?? 0 ), false !== ( $in['upscale'] ?? true ) );
				$long = $fin['long'];
				$up   = $long > $cur;
				if ( $long !== $cur ) {
					if ( $fin['auto'] ) {
						// 小さい写真の JPEG のブロックのむらを、拡大で目立たせないように、先にならす（境目は残る）。
						$im->despeckleImage();
					}
					[ $tw, $th ] = PhotoGeometry::fit_long( $im->getImageWidth(), $im->getImageHeight(), $long );
					$im->resizeImage( $tw, $th, \Imagick::FILTER_LANCZOS, 1 );
				}
				if ( $up || null !== $state['develop'] ) {
					self::sharpen( $im, $up ? ( $long > 2 * $cur ? 0.85 : 0.7 ) : 0.45 );
				}
				$warn_up = array();
				if ( $fin['auto'] ) {
					$warn_up[] = '元の写真が小さい（長辺 ' . $cur . 'px）ので、長辺 ' . $long . 'px に拡大して登録しました（Lanczos とシャープ。0.9.42）。元の大きさのまま登録するなら upscale=false を付けて呼び直してください（同じ stage_id で、replace_attachment_id を付ける）。';
				}
				$base = sanitize_file_name( (string) pathinfo( (string) ( $in['filename'] ?? '' ), PATHINFO_FILENAME ) );
				$name = ( '' !== $base ? mb_substr( $base, 0, 150 ) : 'photo-' . substr( $id, 0, 8 ) ) . '.jpg';
				require_once ABSPATH . 'wp-admin/includes/file.php';
				$tmp = (string) wp_tempnam( $name );
				$replaced = 0;
				try {
					self::write_jpeg( $im, $tmp, 90 );
					$im->clear();
					if ( $replace > 0 ) {
						$replaced = self::replace_attachment( $replace, $tmp, $in );
						$stored   = array(
							'id'       => $replace,
							'data'     => UploadService::attachment_info( $replace ) + array(
								'replaced'          => true,
								'idempotent_replay' => false,
							),
							'warnings' => array( 'attachment_id ' . $replace . ' の写真を、直した写真に差し替えました（同じ attachment_id のまま。欄の値は変えなくてよい）。' ),
						);
					} else {
						$stored = ( new UploadService() )->store( $tmp, $name, 'image/jpeg', $post_type, $parent, $in, (string) hash_file( 'sha256', $tmp ) );
					}
					$tmp = '';
				} finally {
					if ( '' !== $tmp && file_exists( $tmp ) ) {
						wp_delete_file( $tmp );
					}
				}
				$masks = 0;
				foreach ( $state['ops'] as $o ) {
					$masks += 'mask' === $o['op'] ? 1 : 0;
				}
				$record = array(
					'source_url'           => (string) $state['source']['url'],
					'source_attachment_id' => (int) $state['source']['attachment_id'],
					'requested_url'        => (string) ( $state['source']['requested'] ?? '' ),
					'kind'                 => $kind,
					'tiles_checked'        => 'exterior' === $kind ? count( $grid['tiles'] ) : 0,
					'masks'                => $masks,
					'cropped'              => in_array( 'crop', array_column( $state['ops'], 'op' ), true ),
					'rotated'              => in_array( 'rotate', array_column( $state['ops'], 'op' ), true ),
					'develop'              => PhotoTone::shown( $state['develop'] ),
					'privacy'              => $privacy,
					'long_side'            => $long,
					'upscaled_from'        => $up ? $cur : 0,
					'at'                   => gmdate( 'c' ),
				);
				if ( $replace > 0 ) {
					$record['replaced'] = $replaced;
				}
				update_post_meta( $stored['id'], self::META_PHOTO, (string) wp_json_encode( $record ) );
				$state['registered']         = $stored['id'];
				$state['registered_version'] = (int) $state['version'];
				// 写真は作業場所に残す（0.9.41。直して差し替えられるように。24時間で消える）。
				self::save_state( $dir, $state );
				return array(
					'data'     => $stored['data'] + array( 'photo' => $record ),
					'warnings' => array_merge( $stored['warnings'], $warn_up ),
					'log'      => array(
						'post_id' => $stored['id'],
						'detail'  => 'register ' . $id . ' as #' . $stored['id'],
					),
				);
			}
		);
	}

	/**
	 * 登録する写真の長辺を決める（0.9.42）。
	 * - long_side の指定があればそれ（400〜2048）。
	 * - 仕上げ（develop）をかけた写真は 2048（小さければ拡大）。
	 * - 元が小さい写真（長辺 UPSCALE_MIN 未満）は、upscale を false にしない限り、元の UPSCALE_FACTOR 倍まで（上限 2048）に拡大する（auto）。
	 *   2026-12-10、元の記事の写真が 400×540 前後しかなく、そのまま登録すると粗く見えたため。
	 * - ほかは 2048 を超える分だけ縮める。
	 *
	 * @return array{long:int,auto:bool}
	 */
	public static function final_long( int $cur, bool $developed, int $requested, bool $upscale ): array {
		$auto = false;
		if ( $requested > 0 ) {
			$long = $requested;
		} elseif ( $developed ) {
			$long = self::FINAL_MAX;
		} elseif ( $upscale && $cur < self::UPSCALE_MIN ) {
			$long = min( self::FINAL_MAX, $cur * self::UPSCALE_FACTOR );
			$auto = $long > $cur;
		} else {
			$long = min( $cur, self::FINAL_MAX );
		}
		$long = max( 400, min( self::FINAL_MAX, $long ) );
		return array( 'long' => $long, 'auto' => $auto );
	}

	/**
	 * 登録の前の答え（privacy。0.9.41）を確かめて、そろえた形で返す。足りない・使えない答えがあれば PHOTO-003。
	 *
	 * @param mixed               $in
	 * @param array<string,mixed> $state
	 * @return array<string,string>
	 * @throws DomainError
	 */
	private static function privacy_answers( $in, array $state ): array {
		$ans   = is_array( $in ) ? $in : array();
		$rects = array_column( self::mask_rects( $state ), 'n' );
		$need  = array();
		$bad   = array();
		$out   = array();
		foreach ( self::PRIVACY_ITEMS as $k => $label ) {
			$v = trim( (string) ( $ans[ $k ] ?? '' ) );
			if ( '' === $v ) {
				$need[] = $k . '（' . $label . '）';
				continue;
			}
			if ( 1 === preg_match( '/^(none|unreadable)$/', $v ) ) {
				$out[ $k ] = $v;
				continue;
			}
			if ( 1 === preg_match( '/^masked\s*:\s*([0-9][0-9,\s]*)$/', $v, $m ) ) {
				$ns   = array_values( array_unique( array_map( 'intval', preg_split( '/[,\s]+/', trim( $m[1] ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) ) );
				$miss = array_diff( $ns, $rects );
				if ( array() === $ns || array() !== $miss ) {
					$bad[] = $k . '：隠した所 ' . implode( ',', $miss ) . ' がありません（edit-photo の返事の mask_list の n。今ある番号：' . ( array() === $rects ? 'なし' : implode( ',', $rects ) ) . '）';
					continue;
				}
				$out[ $k ] = 'masked:' . implode( ',', $ns );
				continue;
			}
			if ( 1 === preg_match( '/^kept\s*:\s*(.{4,})$/u', $v, $m ) ) {
				$out[ $k ] = 'kept:' . mb_substr( trim( $m[1] ), 0, 100 );
				continue;
			}
			$bad[] = $k . '：「' . mb_substr( $v, 0, 30 ) . '」は使えない答えです';
		}
		if ( array() !== $need || array() !== $bad ) {
			throw new DomainError(
				'PHOTO-003',
				'privacy answers: ' . count( $need ) . ' missing, ' . count( $bad ) . ' bad',
				false,
				'登録の前に、写真のすみずみを見て、次の物ごとに privacy で答えてください。none＝写っていない、unreadable＝写っているが元の大きさの区画で見ても文字が読めない・顔が分からない、masked:番号＝隠した（edit-photo の返事の mask_list の n。複数は masked:1,2）、kept:理由＝隠さない理由（制作担当者が許可した・工事の材料名だけ、など）。写っているか迷う物は、view-photo の area=region で拡大して確かめてから答えます。'
				. ( array() !== $need ? '答えていない物：' . implode( '、', $need ) . '。' : '' )
				. ( array() !== $bad ? '直す答え：' . implode( '、', $bad ) . '。' : '' ),
				array(
					array(
						'privacy_items' => self::PRIVACY_ITEMS,
						'missing'       => array_values( array_diff( array_keys( self::PRIVACY_ITEMS ), array_keys( $out ) ) ),
					),
				)
			);
		}
		return $out;
	}

	/**
	 * register-photo で登録した写真を、同じ attachment_id のまま直した写真に差し替える（0.9.41）。
	 * 同じ人が24時間以内に登録した写真で、下書き以外の投稿に使われていないものだけ（公開中の記事の写真は変えない）。
	 *
	 * 2026-12-09、AI が顔を隠す前の写真を先に登録し、隠した写真を別に登録して、隠す前の写真がメディアに残った。
	 *
	 * @param array<string,mixed> $in register-photo の入力（alt）
	 * @return int 差し替えた回数（この写真で何回目か）
	 * @throws DomainError
	 */
	private static function replace_attachment( int $att, string $tmp, array $in ): int {
		$post = get_post( $att );
		$rec  = $post instanceof \WP_Post ? json_decode( (string) get_post_meta( $att, self::META_PHOTO, true ), true ) : null;
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || ! is_array( $rec ) ) {
			throw new DomainError( 'PHOTO-005', 'replace target not registered #' . $att, false, 'replace_attachment_id ' . $att . ' は、register-photo で登録した写真ではありません（差し替えられるのは register-photo で登録した写真だけ）' );
		}
		if ( (int) $post->post_author !== get_current_user_id() ) {
			throw new DomainError( 'PHOTO-005', 'replace target not mine #' . $att, false, 'replace_attachment_id ' . $att . ' は、ほかの人が登録した写真なので差し替えられません' );
		}
		$at = strtotime( (string) ( $rec['at'] ?? '' ) );
		if ( false === $at || $at + self::REPLACE_TTL < time() ) {
			throw new DomainError( 'PHOTO-005', 'replace target too old #' . $att, false, 'replace_attachment_id ' . $att . ' は、登録から24時間を過ぎたので差し替えられません。新しく登録して、欄の値を新しい attachment_id に変えてください' );
		}
		$used = self::used_outside_drafts( $att );
		if ( $used > 0 ) {
			throw new DomainError( 'PHOTO-005', 'replace target used by #' . $used, false, 'replace_attachment_id ' . $att . ' は、下書きでない投稿（' . $used . '）に使われているので差し替えられません。新しく登録して、下書きの欄の値を新しい attachment_id に変えてください' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$old_file = (string) get_attached_file( $att );
		$dir      = dirname( $old_file );
		if ( '' === $old_file || ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
			throw new DomainError( 'PHOTO-001', 'replace dir #' . $att, true, '写真の置き場所に書き込めませんでした' );
		}
		$base = (string) preg_replace( '/-r\d+$/', '', (string) pathinfo( $old_file, PATHINFO_FILENAME ) );
		$n    = (int) ( $rec['replaced'] ?? 0 ) + 1;
		$new  = $dir . '/' . wp_unique_filename( $dir, $base . '-r' . $n . '.jpg' );
		if ( ! @copy( $tmp, $new ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			throw new DomainError( 'PHOTO-001', 'replace copy #' . $att, true, '写真を置けませんでした。もう一度試してください' );
		}
		@chmod( $new, 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		$old_meta = wp_get_attachment_metadata( $att );
		$backup   = get_post_meta( $att, '_wp_attachment_backup_sizes', true );
		$siblings = self::format_copies( $old_file, is_array( $old_meta ) ? $old_meta : array() );
		wp_delete_attachment_files( $att, is_array( $old_meta ) ? $old_meta : array(), is_array( $backup ) ? $backup : array(), $old_file );
		// サイトの仕組み（WebP の自動配信など）が作った写し（….webp・….jpg.webp）も消す。隠す前の写真が URL で見られるまま残らないように。
		foreach ( $siblings as $f ) {
			if ( is_file( $f ) ) {
				wp_delete_file( $f );
			}
		}
		update_attached_file( $att, $new );
		wp_update_post(
			array(
				'ID'             => $att,
				'post_mime_type' => 'image/jpeg',
			)
		);
		wp_update_attachment_metadata( $att, wp_generate_attachment_metadata( $att, $new ) );
		update_post_meta( $att, UploadService::META_SHA256, (string) hash_file( 'sha256', $new ) );
		if ( isset( $in['alt'] ) ) {
			update_post_meta( $att, '_wp_attachment_image_alt', mb_substr( sanitize_text_field( (string) $in['alt'] ), 0, 300 ) );
		}
		return $n;
	}

	/**
	 * 写真のファイル（元・縮小版・original_image）ごとの、別の形式の写し（拡張子を webp・avif に替えたもの、後ろに .webp を足したもの）。
	 *
	 * @param array<string,mixed> $meta
	 * @return list<string>
	 */
	private static function format_copies( string $file, array $meta ): array {
		$dir   = dirname( $file );
		$files = array( $file );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $s ) {
			if ( is_array( $s ) && '' !== (string) ( $s['file'] ?? '' ) ) {
				$files[] = $dir . '/' . basename( (string) $s['file'] );
			}
		}
		if ( '' !== (string) ( $meta['original_image'] ?? '' ) ) {
			$files[] = $dir . '/' . basename( (string) $meta['original_image'] );
		}
		$out = array();
		foreach ( $files as $f ) {
			$stem  = $dir . '/' . pathinfo( $f, PATHINFO_FILENAME );
			$out[] = $stem . '.webp';
			$out[] = $stem . '.avif';
			$out[] = $f . '.webp';
		}
		return array_values( array_unique( $out ) );
	}

	/** その写真を使っている、下書きでない投稿の ID（なければ 0）。ACF の値・アイキャッチ・本文の wp-image-ID を見る。 */
	private static function used_outside_drafts( int $att ): int {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_value = %s OR meta_value LIKE %s",
				(string) $att,
				'%' . $wpdb->esc_like( '"' . $att . '"' ) . '%'
			)
		);
		$ids = array_merge(
			(array) $ids,
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s", '%' . $wpdb->esc_like( 'wp-image-' . $att ) . '%' )
			)
		);
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $pid ) {
			$p = get_post( $pid );
			if ( ! $p instanceof \WP_Post || $pid === $att || in_array( $p->post_type, array( 'attachment', 'revision' ), true ) ) {
				continue;
			}
			if ( ! in_array( $p->post_status, array( 'draft', 'auto-draft' ), true ) ) {
				return $pid;
			}
		}
		return 0;
	}

	// ---- 作り直し ---------------------------------------------------------------------

	/** 今の版の写真（作業用の大きさ）。作り直したものがあればそれを使う。 */
	private static function work( string $dir, array &$state ): \Imagick {
		$file = $dir . '/work.jpg';
		if ( (int) $state['work_version'] === (int) $state['version'] && is_file( $file ) ) {
			return self::read( $file );
		}
		if ( array() === $state['ops'] && null === $state['develop'] ) {
			return self::read( $dir . '/base.jpg' );
		}
		$im = self::render( $dir, $state );
		self::write_jpeg( $im, $file, 92 );
		$state['work_version'] = (int) $state['version'];
		return $im;
	}

	/** base から、直したことと仕上げを当てて作り直す（skip_masks：隠す前の姿。隠した所の確かめに使う）。 */
	private static function render( string $dir, array $state, bool $skip_masks = false ): \Imagick {
		$im = self::read( $dir . '/base.jpg' );
		foreach ( $state['ops'] as $o ) {
			switch ( $o['op'] ) {
				case 'mask':
					if ( ! $skip_masks ) {
						self::apply_mask( $im, $o );
					}
					break;
				case 'crop':
					$im->cropImage( (int) $o['w'], (int) $o['h'], (int) $o['x'], (int) $o['y'] );
					$im->setImagePage( 0, 0, 0, 0 );
					break;
				case 'rotate':
					$im->rotateImage( new \ImagickPixel( 'black' ), (int) $o['deg'] );
					$im->setImagePage( 0, 0, 0, 0 );
					break;
			}
		}
		if ( is_array( $state['develop'] ) ) {
			self::develop( $im, $state['develop'] );
		}
		return $im;
	}

	/**
	 * 隠す：mosaic＝囲んだ四角の中だけを、境目のはっきりした細かいモザイクにする（0.9.39 の初期。四角の外は変えない）、
	 * blur＝その所をにじませる（細かく縮めてから広げ、ぼかす。縁はなだらかで、四角より少し広くかかる）、fill＝周りの色（か color）で塗る。
	 *
	 * 2026-12-08、blur は四角より広くにじみ、AI が車や人を丸ごと囲んだこともあって、写真に大きなぼかしの四角が残った。
	 *
	 * @param array<string,mixed> $o x, y, w, h, style, color
	 */
	private static function apply_mask( \Imagick $im, array $o ): void {
		$iw = $im->getImageWidth();
		$ih = $im->getImageHeight();
		$x  = (int) $o['x'];
		$y  = (int) $o['y'];
		$w  = (int) $o['w'];
		$h  = (int) $o['h'];
		if ( 'mosaic' === ( $o['style'] ?? 'blur' ) ) {
			$block = self::mosaic_block( $w, $h );
			$patch = $im->getImageRegion( $w, $h, $x, $y );
			$patch->resizeImage( max( 1, (int) ceil( $w / $block ) ), max( 1, (int) ceil( $h / $block ) ), \Imagick::FILTER_BOX, 1 );
			$patch->sampleImage( $w, $h );
			$im->compositeImage( $patch, \Imagick::COMPOSITE_OVER, $x, $y );
			$patch->clear();
			return;
		}
		$f  = (int) max( 2, min( 16, round( min( $w, $h ) * 0.1 ) ) );
		$ex = array(
			'x' => max( 0, $x - 2 * $f ),
			'y' => max( 0, $y - 2 * $f ),
		);
		$ex['w'] = min( $iw, $x + $w + 2 * $f ) - $ex['x'];
		$ex['h'] = min( $ih, $y + $h + 2 * $f ) - $ex['y'];
		if ( 'fill' === $o['style'] ) {
			$color = '' !== (string) $o['color'] ? (string) $o['color'] : self::ring_color( $im, $x, $y, $w, $h );
			$patch = new \Imagick();
			$patch->newImage( $ex['w'], $ex['h'], new \ImagickPixel( $color ) );
			$patch->setImageColorspace( $im->getImageColorspace() );
		} else {
			$patch = $im->getImageRegion( $ex['w'], $ex['h'], $ex['x'], $ex['y'] );
			$block = (int) max( 6, round( min( $w, $h ) / 5 ) );
			$patch->scaleImage( max( 1, (int) ceil( $ex['w'] / $block ) ), max( 1, (int) ceil( $ex['h'] / $block ) ) );
			$patch->resizeImage( $ex['w'], $ex['h'], \Imagick::FILTER_TRIANGLE, 1 );
			$patch->blurImage( 0, max( 2.0, $block * 0.6 ) );
		}
		$mask = new \Imagick();
		$mask->newImage( $ex['w'], $ex['h'], new \ImagickPixel( 'black' ) );
		$d = new \ImagickDraw();
		$d->setFillColor( new \ImagickPixel( 'white' ) );
		$d->rectangle( $x - $ex['x'] - $f, $y - $ex['y'] - $f, $x - $ex['x'] + $w - 1 + $f, $y - $ex['y'] + $h - 1 + $f );
		$mask->drawImage( $d );
		$mask->blurImage( 0, $f / 2 );
		$patch->setImageAlphaChannel( \Imagick::ALPHACHANNEL_SET );
		$patch->compositeImage( $mask, \Imagick::COMPOSITE_COPYOPACITY, 0, 0 );
		$im->compositeImage( $patch, \Imagick::COMPOSITE_OVER, $ex['x'], $ex['y'] );
		$patch->clear();
		$mask->clear();
	}

	/** モザイクの1マスの大きさ（画素）。短い辺を4マス前後に分ける（文字・顔が読めない粗さ）。 */
	public static function mosaic_block( int $w, int $h ): int {
		return (int) max( 6, (int) ceil( min( $w, $h ) / 4 ) );
	}

	/** 四角のすぐ外の帯の平均の色（#rrggbb）。 */
	private static function ring_color( \Imagick $im, int $x, int $y, int $w, int $h ): string {
		$iw    = $im->getImageWidth();
		$ih    = $im->getImageHeight();
		$t     = (int) max( 3, round( min( $w, $h ) * 0.15 ) );
		$boxes = array(
			array( $x, max( 0, $y - $t ), $w, min( $t, $y ) ),
			array( $x, $y + $h, $w, min( $t, $ih - $y - $h ) ),
			array( max( 0, $x - $t ), $y, min( $t, $x ), $h ),
			array( $x + $w, $y, min( $t, $iw - $x - $w ), $h ),
		);
		$sum = array( 0.0, 0.0, 0.0 );
		$n   = 0;
		foreach ( $boxes as [ $bx, $by, $bw, $bh ] ) {
			if ( $bw < 1 || $bh < 1 ) {
				continue;
			}
			$r = $im->getImageRegion( $bw, $bh, $bx, $by );
			$r->scaleImage( 1, 1 );
			$c = $r->getImagePixelColor( 0, 0 )->getColor( 1 );
			$r->clear();
			$a       = $bw * $bh;
			$sum[0] += $c['r'] * $a;
			$sum[1] += $c['g'] * $a;
			$sum[2] += $c['b'] * $a;
			$n      += $a;
		}
		if ( 0 === $n ) {
			return '#808080';
		}
		return sprintf( '#%02x%02x%02x', (int) round( 255 * $sum[0] / $n ), (int) round( 255 * $sum[1] / $n ), (int) round( 255 * $sum[2] / $n ) );
	}

	/**
	 * 仕上げ（現像）。写真全体に同じだけかける。
	 *
	 * @param array<string,mixed> $p PhotoTone::params の結果
	 */
	private static function develop( \Imagick $im, array $p ): void {
		$thumb = clone $im;
		$thumb->thumbnailImage( 200, 200, true );
		$tw  = $thumb->getImageWidth();
		$th  = $thumb->getImageHeight();
		$rgb = $thumb->exportImagePixels( 0, 0, $tw, $th, 'RGB', \Imagick::PIXEL_FLOAT );
		$px  = array();
		for ( $i = 0, $n = count( $rgb ); $i + 2 < $n; $i += 3 ) {
			$px[] = array( (float) $rgb[ $i ], (float) $rgb[ $i + 1 ], (float) $rgb[ $i + 2 ] );
		}
		$gain = PhotoTone::wb_gain( $px, (float) $p['wb'] );
		foreach ( array( \Imagick::CHANNEL_RED, \Imagick::CHANNEL_GREEN, \Imagick::CHANNEL_BLUE ) as $k => $ch ) {
			if ( abs( $gain[ $k ] - 1.0 ) > 0.001 ) {
				$im->evaluateImage( \Imagick::EVALUATE_MULTIPLY, $gain[ $k ], $ch );
				$thumb->evaluateImage( \Imagick::EVALUATE_MULTIPLY, $gain[ $k ], $ch );
			}
		}
		$thumb->transformImageColorspace( \Imagick::COLORSPACE_LAB );
		$ls = array_map( 'floatval', $thumb->exportImagePixels( 0, 0, $tw, $th, 'R', \Imagick::PIXEL_FLOAT ) );
		$thumb->clear();
		[ $lo, $hi ] = PhotoTone::levels( $ls, $p );

		$im->transformImageColorspace( \Imagick::COLORSPACE_LAB );
		if ( (float) $p['noise'] >= 0.1 ) {
			$im->blurImage( 0, 0.4 + 2.0 * (float) $p['noise'], \Imagick::CHANNEL_GREEN | \Imagick::CHANNEL_BLUE );
		}
		$luts = array(
			\Imagick::CHANNEL_RED   => PhotoTone::tone_lut( $p, $lo, $hi ),
			\Imagick::CHANNEL_GREEN => PhotoTone::chroma_lut( $p, false ),
			\Imagick::CHANNEL_BLUE  => PhotoTone::chroma_lut( $p, true ),
		);
		foreach ( $luts as $ch => $lut ) {
			$clut = new \Imagick();
			$clut->readImageBlob( PhotoTone::pgm( $lut ) );
			$im->clutImage( $clut, $ch );
			$clut->clear();
		}
		$im->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
	}

	/** 明るさ（Lab の L）だけを少しシャープにする（縁に色のふちを出さない）。 */
	private static function sharpen( \Imagick $im, float $amount ): void {
		$im->transformImageColorspace( \Imagick::COLORSPACE_LAB );
		$im->unsharpMaskImage( 0, 0.9, $amount, 0.02, \Imagick::CHANNEL_RED );
		$im->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
	}

	/**
	 * 白飛び・黒つぶれの割合（%。赤・緑・青がそろって 250 以上・8 以下）。
	 *
	 * @return array{white:float,black:float}
	 */
	private static function clipping( \Imagick $im ): array {
		$t = clone $im;
		$t->thumbnailImage( 400, 400, true );
		$w   = $t->getImageWidth();
		$h   = $t->getImageHeight();
		$px  = $t->exportImagePixels( 0, 0, $w, $h, 'RGB', \Imagick::PIXEL_CHAR );
		$t->clear();
		$n   = intdiv( count( $px ), 3 );
		$wh  = 0;
		$bl  = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$r = $px[ 3 * $i ];
			$g = $px[ 3 * $i + 1 ];
			$b = $px[ 3 * $i + 2 ];
			if ( $r >= 250 && $g >= 250 && $b >= 250 ) {
				++$wh;
			} elseif ( $r <= 8 && $g <= 8 && $b <= 8 ) {
				++$bl;
			}
		}
		return array(
			'white' => $n > 0 ? round( 100 * $wh / $n, 2 ) : 0.0,
			'black' => $n > 0 ? round( 100 * $bl / $n, 2 ) : 0.0,
		);
	}

	// ---- 見る画像を作る -----------------------------------------------------------------

	/**
	 * 全体：長辺 VIEW_ALL_MAX に縮め、区画の線と名前を描く。上に見出しの帯。
	 *
	 * @param array{cols:int,rows:int,tiles:list<array{name:string,x:int,y:int,w:int,h:int}>} $g
	 */
	private static function render_all( \Imagick $im, array $g, string $title ): string {
		$w  = $im->getImageWidth();
		$h  = $im->getImageHeight();
		$v  = clone $im;
		$sc = min( 1.0, self::VIEW_ALL_MAX / max( $w, $h ) );
		if ( $sc < 1.0 ) {
			$v->resizeImage( (int) round( $w * $sc ), (int) round( $h * $sc ), \Imagick::FILTER_LANCZOS, 1 );
		}
		$d = new \ImagickDraw();
		$d->setStrokeColor( new \ImagickPixel( 'rgba(255,255,255,0.85)' ) );
		$d->setStrokeWidth( 2 );
		foreach ( $g['tiles'] as $t ) {
			if ( $t['x'] > 0 ) {
				$d->line( $t['x'] * $sc, $t['y'] * $sc, $t['x'] * $sc, ( $t['y'] + $t['h'] ) * $sc );
			}
			if ( $t['y'] > 0 ) {
				$d->line( $t['x'] * $sc, $t['y'] * $sc, ( $t['x'] + $t['w'] ) * $sc, $t['y'] * $sc );
			}
		}
		$v->drawImage( $d );
		foreach ( $g['tiles'] as $t ) {
			self::label( $v, (int) ( $t['x'] * $sc ) + 4, (int) ( $t['y'] * $sc ) + 4, $t['name'], 15 );
		}
		$head = $title . '   ' . $w . 'x' . $h . '   tiles ' . $g['cols'] . 'x' . $g['rows'];
		$out  = self::frame( $v, 0, 26, $head );
		$v->clear();
		return self::jpeg_blob( $out, 82 );
	}

	/**
	 * 1区画：元の大きさのまま切り出し、上と左に区画の中の割合（0〜100）の目盛りを付ける。
	 *
	 * @param array{name:string,x:int,y:int,w:int,h:int} $t
	 */
	private static function render_tile( \Imagick $im, array $t, string $title ): string {
		$v   = $im->getImageRegion( $t['w'], $t['h'], $t['x'], $t['y'] );
		$out = self::ruled( $v, 0.0, 100.0, 0.0, 100.0, $title . '   (x,y % inside this tile. lines every 10%)' );
		$v->clear();
		return self::jpeg_blob( $out, 85 );
	}

	/**
	 * 拡大：指定した所を切り出し、長辺 REGION_MAX まで広げる（4倍まで）。目盛りは、この拡大の中の割合（0〜100。0.9.40）。
	 * mask の area は、同じ region と、この目盛りの割合で指定する。
	 *
	 * @param array{x:int,y:int,w:int,h:int} $r
	 */
	private static function render_region( \Imagick $im, array $r, string $title ): string {
		$v  = $im->getImageRegion( $r['w'], $r['h'], $r['x'], $r['y'] );
		$sc = min( 4.0, self::REGION_MAX / max( $r['w'], $r['h'] ) );
		if ( abs( $sc - 1.0 ) > 0.01 ) {
			$v->resizeImage( (int) round( $r['w'] * $sc ), (int) round( $r['h'] * $sc ), $sc > 1 ? \Imagick::FILTER_TRIANGLE : \Imagick::FILTER_LANCZOS, 1 );
		}
		$out = self::ruled( $v, 0.0, 100.0, 0.0, 100.0, $title . '   (x,y % inside this zoom. lines every 10%. mask: same region + these %)' );
		$v->clear();
		return self::jpeg_blob( $out, 85 );
	}

	/**
	 * 隠した所ごとに、隠す前（赤い枠）と隠した後を、まわりを少し含めて拡大し、左右に並べた画像（0.9.39）。
	 *
	 * 2026-12-08、AI が隠す場所を読み違え（ナンバーの横を隠す・大きく囲む）、隠した後の全体の確かめでも見逃した。
	 *
	 * @param array{cols:int,rows:int,tiles:list<array{name:string,x:int,y:int,w:int,h:int}>} $g
	 * @return list<string>
	 */
	private static function render_masks( string $dir, array $state, \Imagick $after, array $g ): array {
		$rects = self::mask_rects( $state );
		if ( array() === $rects ) {
			return array();
		}
		$before = self::render( $dir, $state, true );
		$w      = $after->getImageWidth();
		$h      = $after->getImageHeight();
		$total  = count( $rects );
		$out    = array();
		foreach ( $rects as $r ) {
			$pad = (int) max( 40, min( 400, round( 0.75 * max( $r['w'], $r['h'] ) ) ) );
			$x0  = max( 0, $r['x'] - $pad );
			$y0  = max( 0, $r['y'] - $pad );
			$cw  = min( $w, $r['x'] + $r['w'] + $pad ) - $x0;
			$ch  = min( $h, $r['y'] + $r['h'] + $pad ) - $y0;
			$sc  = min( 4.0, self::MASK_VIEW / max( 1, $cw, $ch ) );
			$tw  = max( 1, (int) round( $cw * $sc ) );
			$th  = max( 1, (int) round( $ch * $sc ) );
			$b   = $before->getImageRegion( $cw, $ch, $x0, $y0 );
			$a   = $after->getImageRegion( $cw, $ch, $x0, $y0 );
			foreach ( array( $b, $a ) as $v ) {
				$v->setImagePage( 0, 0, 0, 0 );
				$v->resizeImage( $tw, $th, $sc > 1 ? \Imagick::FILTER_TRIANGLE : \Imagick::FILTER_LANCZOS, 1 );
			}
			$d = new \ImagickDraw();
			$d->setFillOpacity( 0 );
			$d->setStrokeColor( new \ImagickPixel( '#ff2a2a' ) );
			$d->setStrokeWidth( 2 );
			$d->rectangle( ( $r['x'] - $x0 ) * $sc - 2, ( $r['y'] - $y0 ) * $sc - 2, ( $r['x'] - $x0 + $r['w'] ) * $sc + 1, ( $r['y'] - $y0 + $r['h'] ) * $sc + 1 );
			$b->drawImage( $d );
			$t   = PhotoGeometry::tile_at( $g, $r['x'] + $r['w'] / 2, $r['y'] + $r['h'] / 2 );
			$pos = null !== $t
				? 'tile ' . $t['name'] . ': x ' . self::num( 100 * ( $r['x'] - $t['x'] ) / $t['w'] ) . '-' . self::num( 100 * ( $r['x'] + $r['w'] - $t['x'] ) / $t['w'] ) . ', y ' . self::num( 100 * ( $r['y'] - $t['y'] ) / $t['h'] ) . '-' . self::num( 100 * ( $r['y'] + $r['h'] - $t['y'] ) / $t['h'] ) . ' %'
				: '';
			$canvas = new \Imagick();
			$canvas->newImage( max( 760, 2 * $tw + 12 ), $th + 44, new \ImagickPixel( '#202020' ) );
			$canvas->setImageColorspace( $after->getImageColorspace() );
			$canvas->compositeImage( $b, \Imagick::COMPOSITE_OVER, 0, 44 );
			$canvas->compositeImage( $a, \Imagick::COMPOSITE_OVER, $tw + 12, 44 );
			self::text( $canvas, 6, 17, 'MASK ' . $r['n'] . '/' . $total . '  ' . $r['style'] . '  ' . $pos . '  v' . $state['version'], 13, '#ffd54a' );
			self::text( $canvas, 6, 37, 'before (red box = masked)', 12, '#ffffff' );
			self::text( $canvas, $tw + 18, 37, 'after', 12, '#ffffff' );
			$b->clear();
			$a->clear();
			$out[] = self::jpeg_blob( $canvas, 85 );
		}
		$before->clear();
		return $out;
	}

	/**
	 * mask の場所（0.9.40）。area は、拡大（view-photo area=region）に使った region と、その拡大の中の割合 x・y・w・h。
	 *
	 * 2026-12-09、AI が区画（長辺 800px）の10%の目盛りで隠す所を読み、目盛り1つ分（約70px）ずれて、ナンバー・電柱の札の
	 * 半分が見えたまま・何もない所を隠した。拡大の中で指定すれば、同じ読み違いでも写真の上のずれは数分の1になる。
	 * 拡大を見ないで指定した mask は受け付けない。
	 *
	 * @param array<string,mixed>                                                               $area
	 * @param array<string,mixed>                                                               $state
	 * @param array{cols:int,rows:int,tiles:list<array{name:string,x:int,y:int,w:int,h:int}>} $grid
	 * @return array{x:int,y:int,w:int,h:int}
	 * @throws DomainError
	 */
	private static function mask_area( array $area, array $state, array $grid, int $n ): array {
		$w   = (int) $state['geom']['w'];
		$h   = (int) $state['geom']['h'];
		$how = '（隠す物を区画の画像で見つけたら、そのまわり（物の2〜4倍の広さ）を view-photo の area=region・region {tile, x, y, w, h} で拡大して見て、mask の area に同じ region と、拡大の画像の目盛りで読んだ割合 x・y・w・h を入れます）';
		if ( ! isset( $area['region'] ) || ! is_array( $area['region'] ) ) {
			throw new DomainError( 'PHOTO-004', 'mask needs region #' . $n, false, ( $n + 1 ) . '番目：mask の area には region（拡大に使った所）が要ります' . $how );
		}
		$z = PhotoGeometry::area_px( (array) $area['region'], $w, $h, $grid );
		if ( null === $z ) {
			throw new DomainError( 'PHOTO-004', 'bad mask region #' . $n, false, ( $n + 1 ) . '番目：area.region が正しくありません（tile があればその区画の中の割合、なければ写真全体の割合で、x・y・w・h は 0〜100）' );
		}
		if ( $z['w'] > self::ZOOM_MAX * $w + 1 || $z['h'] > self::ZOOM_MAX * $h + 1 ) {
			throw new DomainError( 'PHOTO-004', 'mask region too large #' . $n, false, ( $n + 1 ) . '番目：area.region が広すぎます（写真の幅・高さの ' . (int) ( 100 * self::ZOOM_MAX ) . '% まで）。隠す物のまわりだけを拡大してください' . $how );
		}
		if ( empty( $state['zooms_viewed'][ self::zoom_key( $z ) ] ) ) {
			throw new DomainError( 'PHOTO-004', 'mask region not viewed #' . $n, false, ( $n + 1 ) . '番目：この region の拡大をまだ見ていません。先に view-photo を area=region と同じ region で呼んで、拡大の画像の目盛りで場所を読んでください' );
		}
		$r = PhotoGeometry::area_px(
			array(
				'x' => $area['x'] ?? 0,
				'y' => $area['y'] ?? 0,
				'w' => $area['w'] ?? 0,
				'h' => $area['h'] ?? 0,
			),
			$z['w'],
			$z['h'],
			array( 'tiles' => array() )
		);
		if ( null === $r ) {
			throw new DomainError( 'PHOTO-004', 'bad mask area #' . $n, false, ( $n + 1 ) . '番目：area の x・y・w・h（拡大の中の割合 0〜100）が正しくありません' );
		}
		return array(
			'x' => $z['x'] + $r['x'],
			'y' => $z['y'] + $r['y'],
			'w' => $r['w'],
			'h' => $r['h'],
		);
	}

	/** 拡大した所の印（写真の座標の四角）。 */
	private static function zoom_key( array $r ): string {
		return (int) $r['x'] . ',' . (int) $r['y'] . ',' . (int) $r['w'] . ',' . (int) $r['h'];
	}

	/**
	 * 今の写真の座標で、隠した所の四角（0.9.39）。
	 *
	 * @return list<array{n:int,x:int,y:int,w:int,h:int,style:string}>
	 */
	private static function mask_rects( array $state ): array {
		return PhotoGeometry::mask_rects( (array) $state['base'], (array) $state['ops'] );
	}

	/** k 番目の mask が、直したことの何番目か（0 から。なければ null）。 */
	private static function mask_op_position( array $state, int $k ): ?int {
		$n = 0;
		foreach ( $state['ops'] as $i => $o ) {
			if ( 'mask' === $o['op'] && ++$n === $k ) {
				return (int) $i;
			}
		}
		return null;
	}

	/** 上と左に目盛りを付ける。 */
	private static function ruled( \Imagick $v, float $x0, float $x1, float $y0, float $y1, string $title ): \Imagick {
		$left = 34;
		$top  = 44;
		$out  = self::frame( $v, $left, $top, $title );
		$w    = $v->getImageWidth();
		$h    = $v->getImageHeight();
		$d    = new \ImagickDraw();
		$d->setStrokeColor( new \ImagickPixel( '#dddddd' ) );
		$d->setStrokeWidth( 1 );
		$sx = self::step( $x1 - $x0 );
		for ( $p = ceil( $x0 / $sx ) * $sx; $p <= $x1 + 1e-6; $p += $sx ) {
			$px = $left + ( $p - $x0 ) / max( 1e-6, $x1 - $x0 ) * ( $w - 1 );
			$d->line( $px, $top - 8, $px, $top - 1 );
		}
		$sy = self::step( $y1 - $y0 );
		for ( $p = ceil( $y0 / $sy ) * $sy; $p <= $y1 + 1e-6; $p += $sy ) {
			$py = $top + ( $p - $y0 ) / max( 1e-6, $y1 - $y0 ) * ( $h - 1 );
			$d->line( $left - 8, $py, $left - 1, $py );
		}
		$out->drawImage( $d );
		// 写真の上にも、目盛りの位置に細い線を引く（端の目盛りだけだと、真ん中の場所を読み違えるため。0.9.39）。
		$g = new \ImagickDraw();
		$g->setStrokeWidth( 1 );
		foreach ( array( array( 'rgba(0,0,0,0.35)', 1 ), array( 'rgba(255,255,255,0.45)', 0 ) ) as [ $color, $off ] ) {
			$g->setStrokeColor( new \ImagickPixel( $color ) );
			for ( $p = ceil( $x0 / $sx ) * $sx; $p <= $x1 + 1e-6; $p += $sx ) {
				$px = $left + ( $p - $x0 ) / max( 1e-6, $x1 - $x0 ) * ( $w - 1 ) + $off;
				if ( $px > $left + 1 && $px < $left + $w - 2 ) {
					$g->line( $px, $top, $px, $top + $h - 1 );
				}
			}
			for ( $p = ceil( $y0 / $sy ) * $sy; $p <= $y1 + 1e-6; $p += $sy ) {
				$py = $top + ( $p - $y0 ) / max( 1e-6, $y1 - $y0 ) * ( $h - 1 ) + $off;
				if ( $py > $top + 1 && $py < $top + $h - 2 ) {
					$g->line( $left, $py, $left + $w - 1, $py );
				}
			}
		}
		$out->drawImage( $g );
		for ( $p = ceil( $x0 / $sx ) * $sx; $p <= $x1 + 1e-6; $p += $sx ) {
			$px = $left + ( $p - $x0 ) / max( 1e-6, $x1 - $x0 ) * ( $w - 1 );
			self::text( $out, (int) max( $left - 4, min( $left + $w - 22, $px - 8 ) ), $top - 10, self::num( $p ), 11, '#ffffff' );
		}
		for ( $p = ceil( $y0 / $sy ) * $sy; $p <= $y1 + 1e-6; $p += $sy ) {
			$py = $top + ( $p - $y0 ) / max( 1e-6, $y1 - $y0 ) * ( $h - 1 );
			self::text( $out, 2, (int) min( $top + $h - 2, max( $top + 10, $py + 4 ) ), self::num( $p ), 11, '#ffffff' );
		}
		return $out;
	}

	/** 目盛りの間隔（5〜10本になるように）。 */
	private static function step( float $span ): float {
		foreach ( array( 1, 2, 5, 10, 20, 25 ) as $s ) {
			if ( $span / $s <= 10 ) {
				return (float) $s;
			}
		}
		return 25.0;
	}

	private static function num( float $p ): string {
		return (string) (int) round( $p );
	}

	/** 画像の周りに余白（左・上）と見出しを付けた新しい画像。 */
	private static function frame( \Imagick $v, int $left, int $top, string $title ): \Imagick {
		$out = new \Imagick();
		$out->newImage( $v->getImageWidth() + $left, $v->getImageHeight() + $top, new \ImagickPixel( '#202020' ) );
		$out->setImageColorspace( $v->getImageColorspace() );
		$out->compositeImage( $v, \Imagick::COMPOSITE_OVER, $left, $top );
		self::text( $out, 6, 17, $title, 13, '#ffd54a' );
		return $out;
	}

	/** 黒い札つきの文字（区画の名前）。 */
	private static function label( \Imagick $im, int $x, int $y, string $s, int $size ): void {
		$d = new \ImagickDraw();
		$d->setFillColor( new \ImagickPixel( 'rgba(0,0,0,0.65)' ) );
		$d->rectangle( $x, $y, $x + (int) ( $size * 0.75 * strlen( $s ) ) + 8, $y + $size + 6 );
		$im->drawImage( $d );
		self::text( $im, $x + 4, $y + $size + 1, $s, $size, '#ffffff' );
	}

	private static function text( \Imagick $im, int $x, int $y, string $s, int $size, string $color ): void {
		try {
			$d = new \ImagickDraw();
			$d->setFont( self::FONT );
			$d->setFontSize( $size );
			$d->setFillColor( new \ImagickPixel( $color ) );
			$d->annotation( $x, $y, $s );
			$im->drawImage( $d );
		} catch ( \ImagickException $e ) {
			unset( $e ); // 字体がないサイトでは文字なし（線と目盛りは出る）。
		}
	}

	// ---- 計算 -------------------------------------------------------------------------

	/**
	 * 縦横比に合わせて四角を縮める（中心はそのまま）。aspect は「4:3」の形。空なら変えない。
	 *
	 * @param array{x:int,y:int,w:int,h:int} $r
	 * @return array{x:int,y:int,w:int,h:int}
	 */
	public static function fit_aspect( array $r, string $aspect ): array {
		if ( ! preg_match( '/^(\d{1,2}):(\d{1,2})$/', trim( $aspect ), $m ) || 0 === (int) $m[1] || 0 === (int) $m[2] ) {
			return $r;
		}
		$ratio = (int) $m[1] / (int) $m[2];
		$w     = $r['w'];
		$h     = $r['h'];
		if ( $w / $h > $ratio ) {
			$w = (int) round( $h * $ratio );
		} else {
			$h = (int) round( $w / $ratio );
		}
		return array(
			'x' => $r['x'] + intdiv( $r['w'] - $w, 2 ),
			'y' => $r['y'] + intdiv( $r['h'] - $h, 2 ),
			'w' => $w,
			'h' => $h,
		);
	}

	/**
	 * 直したことを当てた後の大きさ（取り消しのとき）。
	 *
	 * @return array{w:int,h:int}
	 */
	private static function geom_after( array $state ): array {
		$g = $state['base'];
		foreach ( $state['ops'] as $o ) {
			if ( 'crop' === $o['op'] ) {
				$g = array(
					'w' => (int) $o['w'],
					'h' => (int) $o['h'],
				);
			} elseif ( 'rotate' === $o['op'] && 180 !== (int) $o['deg'] ) {
				$g = array(
					'w' => $g['h'],
					'h' => $g['w'],
				);
			}
		}
		return $g;
	}

	/**
	 * AI に返す作業場所の様子。
	 *
	 * @return array<string,mixed>
	 */
	public static function summary( array $state ): array {
		$g    = PhotoGeometry::grid( (int) $state['geom']['w'], (int) $state['geom']['h'] );
		$left = array();
		foreach ( $g['tiles'] as $t ) {
			if ( empty( $state['tiles_viewed'][ $t['name'] ] ) ) {
				$left[] = $t['name'];
			}
		}
		$masks = 0;
		foreach ( $state['ops'] as $o ) {
			$masks += 'mask' === $o['op'] ? 1 : 0;
		}
		$gw    = max( 1, (int) $state['geom']['w'] );
		$gh    = max( 1, (int) $state['geom']['h'] );
		$mlist = array();
		foreach ( self::mask_rects( $state ) as $r ) {
			$mlist[] = array(
				'n'     => $r['n'],
				'style' => $r['style'],
				'tiles' => PhotoGeometry::touching( $r, $g ),
				'share' => sprintf( '%.2f%%', 100 * $r['w'] * $r['h'] / ( $gw * $gh ) ),
			);
		}
		return array(
			'stage_id'          => (string) $state['id'],
			'version'           => (int) $state['version'],
			'width'             => (int) $state['geom']['w'],
			'height'            => (int) $state['geom']['h'],
			'orientation'       => $state['geom']['h'] > $state['geom']['w'] ? 'portrait' : 'landscape',
			'source'            => array(
				'url'           => (string) $state['source']['url'],
				'attachment_id' => (int) $state['source']['attachment_id'],
				'width'         => (int) $state['source']['width'],
				'height'        => (int) $state['source']['height'],
			),
			'tiles'             => array_column( $g['tiles'], 'name' ),
			'grid'              => $g['cols'] . 'x' . $g['rows'],
			'masks'             => $masks,
			'mask_list'         => $mlist,
			'develop'           => PhotoTone::shown( $state['develop'] ),
			'viewed_all_latest' => (int) $state['viewed_all'] === (int) $state['version'],
			'masks_checked'     => array() === $mlist || (int) ( $state['masks_viewed'] ?? 0 ) === (int) $state['version'],
			'tiles_not_viewed'  => $left,
		);
	}

	// ---- 保存場所 ---------------------------------------------------------------------

	/** @throws DomainError */
	private static function assert_available(): void {
		if ( ! self::available() ) {
			throw new DomainError( 'PHOTO-001', 'imagick not available', false, 'このサイトのサーバーでは写真を加工できません（Imagick がない）' );
		}
	}

	/**
	 * 登録した後も、見る・直すことはできる（0.9.41。直した写真で、登録した写真を差し替えるため）。0.9.40 までに登録した作業場所は、
	 * 登録のときに写真を片付けたので使えない。
	 *
	 * @throws DomainError
	 */
	private static function assert_open( array $state, string $dir ): void {
		if ( (int) $state['registered'] > 0 && ! is_file( $dir . '/base.jpg' ) ) {
			throw new DomainError( 'PHOTO-002', 'already registered', false, 'この写真はもう登録しました（attachment_id ' . (int) $state['registered'] . '）。直すときは stage-photo に attachment_id を渡して置き直してください' );
		}
	}

	private static function root(): string {
		$up   = wp_upload_dir( null, false );
		$root = rtrim( (string) $up['basedir'], '/' ) . '/' . self::DIR;
		if ( ! is_dir( $root ) ) {
			wp_mkdir_p( $root );
		}
		if ( ! is_file( $root . '/.htaccess' ) ) {
			file_put_contents( $root . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! is_file( $root . '/index.php' ) ) {
			file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $root;
	}

	private static function user_dir( int $user ): string {
		$d = self::root() . '/u' . $user;
		if ( ! is_dir( $d ) ) {
			wp_mkdir_p( $d );
		}
		return $d;
	}

	private static function count_for( int $user ): int {
		$n = 0;
		foreach ( (array) glob( self::user_dir( $user ) . '/*', GLOB_ONLYDIR ) as $d ) {
			$s = self::load_state_file( (string) $d );
			$n += ( null !== $s && 0 === (int) $s['registered'] ) ? 1 : 0;
		}
		return $n;
	}

	/**
	 * 作業場所を固めて（ほかの呼び出しと重ならないように）処理する。
	 *
	 * @param callable(string,array):array $fn
	 * @return array<string,mixed>
	 * @throws DomainError
	 */
	private static function locked( string $id, callable $fn ): array {
		if ( 1 !== preg_match( '/^[0-9a-f]{24}$/', $id ) ) {
			throw new DomainError( 'PHOTO-002', 'bad stage id', false, 'stage_id が違います（stage-photo の返事の stage_id を使ってください）' );
		}
		$dir = self::user_dir( get_current_user_id() ) . '/' . $id;
		if ( ! is_dir( $dir ) ) {
			throw new DomainError( 'PHOTO-002', 'stage not found', false, 'その作業場所は見つかりません（24時間で消えます）。stage-photo からやり直してください' );
		}
		$fh = fopen( $dir . '/lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh || ! flock( $fh, LOCK_EX ) ) {
			throw new DomainError( 'PHOTO-001', 'lock failed', true );
		}
		try {
			$state = self::load_state_file( $dir );
			if ( null === $state || (int) $state['user'] !== get_current_user_id() ) {
				throw new DomainError( 'PHOTO-002', 'state missing', false, 'その作業場所は見つかりません。stage-photo からやり直してください' );
			}
			if ( 0 === (int) $state['registered'] && ! is_file( $dir . '/base.jpg' ) ) {
				throw new DomainError( 'PHOTO-002', 'base missing', false, 'その作業場所の写真が見つかりません。stage-photo からやり直してください' );
			}
			return $fn( $dir, $state );
		} catch ( \ImagickException $e ) {
			throw new DomainError( 'PHOTO-001', 'imagick: ' . mb_substr( $e->getMessage(), 0, 120 ), true, '写真の加工に失敗しました。もう一度試してください' );
		} finally {
			flock( $fh, LOCK_UN );
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/** @return array<string,mixed>|null */
	private static function load_state_file( string $dir ): ?array {
		$raw = is_file( $dir . '/state.json' ) ? (string) file_get_contents( $dir . '/state.json' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$s   = json_decode( $raw, true );
		return is_array( $s ) && isset( $s['id'], $s['user'], $s['version'] ) ? $s : null;
	}

	private static function save_state( string $dir, array $state ): void {
		$state['updated'] = time();
		file_put_contents( $dir . '/state.json.tmp', (string) wp_json_encode( $state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		rename( $dir . '/state.json.tmp', $dir . '/state.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
	}

	private static function read( string $file ): \Imagick {
		$im = new \Imagick( $file );
		$im->setImagePage( 0, 0, 0, 0 );
		return $im;
	}

	private static function write_jpeg( \Imagick $im, string $file, int $q ): void {
		$im->setImageFormat( 'jpeg' );
		$im->setImageCompressionQuality( $q );
		$im->stripImage();
		$im->writeImage( $file );
	}

	private static function jpeg_blob( \Imagick $im, int $q ): string {
		$im->setImageFormat( 'jpeg' );
		$im->setImageCompressionQuality( $q );
		$im->stripImage();
		$b = $im->getImageBlob();
		$im->clear();
		return $b;
	}

	/** 24時間たった作業場所を消す（リクエストのついでに。10分に1回）。 */
	public static function maybe_purge( bool $force = false ): int {
		$last = (int) get_option( self::PURGE_OPTION, 0 );
		if ( ! $force && time() - $last < 600 ) {
			return 0;
		}
		update_option( self::PURGE_OPTION, time(), false );
		$n = 0;
		foreach ( (array) glob( self::root() . '/u*/*', GLOB_ONLYDIR ) as $d ) {
			$s    = self::load_state_file( (string) $d );
			$time = null !== $s ? (int) ( $s['updated'] ?? $s['created'] ?? 0 ) : (int) filemtime( (string) $d );
			if ( time() - $time > self::TTL ) {
				self::rrmdir( (string) $d );
				++$n;
			}
		}
		return $n;
	}

	/** 作業場所を全部消す（プラグインの削除・試験の片付け）。 */
	public static function purge_all(): void {
		$up = wp_upload_dir( null, false );
		self::rrmdir( rtrim( (string) $up['basedir'], '/' ) . '/' . self::DIR );
	}

	private static function rrmdir( string $dir ): void {
		if ( ! is_dir( $dir ) || false === strpos( $dir, self::DIR ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $f ) {
			if ( '.' === $f || '..' === $f ) {
				continue;
			}
			$p = $dir . '/' . $f;
			if ( is_dir( $p ) && ! is_link( $p ) ) {
				self::rrmdir( $p );
			} else {
				@unlink( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
