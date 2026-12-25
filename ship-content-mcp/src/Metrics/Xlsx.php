<?php
/**
 * 小さな Excel（.xlsx）の書き出し（0.9.69）。外部のライブラリは使わない（PHP の ZipArchive だけ）。
 *
 * - 値：int・float は数、DateTimeInterface は日時、ほかは文字（式にはならない）。
 * - 1行目は見出し（色つき・固定・絞り込み）。列の幅は中身の長さから決める。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Metrics;

defined( 'ABSPATH' ) || exit;

final class Xlsx {

	private const MAX_WIDTH = 60;

	public static function supported(): bool {
		return class_exists( '\ZipArchive' );
	}

	/**
	 * @param array<string,list<list<mixed>>> $sheets シートの名前 => 行（1行目は見出し）
	 */
	public static function write( string $file, array $sheets ): bool {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return false;
		}
		$head  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
		$main  = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
		$rel   = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
		$pkg   = 'http://schemas.openxmlformats.org/package/2006/';
		$app   = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
		$types = '';
		$list  = '';
		$rels  = '';
		$names = '';
		$n     = 0;
		foreach ( $sheets as $name => $rows ) {
			++$n;
			$types .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="' . $app . 'worksheet+xml"/>';
			$list  .= '<sheet name="' . self::esc( $name ) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
			$rels  .= '<Relationship Id="rId' . $n . '" Type="' . $rel . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
			$range  = self::col( max( 1, count( $rows[0] ?? array() ) ) ) . '$' . max( 1, count( $rows ) );
			$names .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . ( $n - 1 ) . '" hidden="1">\'' . self::esc( str_replace( "'", "''", $name ) ) . '\'!$A$1:$' . $range . '</definedName>';
			$zip->addFromString( 'xl/worksheets/sheet' . $n . '.xml', $head . self::sheet( $rows, $main ) );
		}
		$zip->addFromString( '[Content_Types].xml', $head . '<Types xmlns="' . $pkg . 'content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="' . $app . 'sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="' . $app . 'styles+xml"/>' . $types . '</Types>' );
		$zip->addFromString( '_rels/.rels', $head . '<Relationships xmlns="' . $pkg . 'relationships"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>' );
		$zip->addFromString( 'xl/workbook.xml', $head . '<workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets>' . $list . '</sheets><definedNames>' . $names . '</definedNames></workbook>' );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', $head . '<Relationships xmlns="' . $pkg . 'relationships">' . $rels . '<Relationship Id="rId' . ( $n + 1 ) . '" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>' );
		$zip->addFromString( 'xl/styles.xml', $head . self::styles( $main ) );
		return $zip->close();
	}

	/**
	 * @param list<list<mixed>> $rows
	 */
	private static function sheet( array $rows, string $ns ): string {
		$width = array();
		$body  = '';
		foreach ( $rows as $i => $row ) {
			$body .= '<row r="' . ( $i + 1 ) . '"' . ( 0 === $i ? ' ht="36" customHeight="1"' : '' ) . '>';
			foreach ( array_values( $row ) as $k => $v ) {
				$ref  = self::col( $k + 1 ) . ( $i + 1 );
				$text = $v instanceof \DateTimeInterface ? '2026-01-01 00:00' : (string) $v;
				// 見出しは2行に折り返すので、半分の幅でよい。
				$w           = mb_strwidth( $text, 'UTF-8' ) + 3;
				$width[ $k ] = max( $width[ $k ] ?? 9, 0 === $i ? (int) ceil( $w / 2 ) + 3 : $w );
				if ( $v instanceof \DateTimeInterface ) {
					// Excel の日時：1899-12-30 からの日数（サイトの時刻のまま。分まで）。
					$body .= '<c r="' . $ref . '" s="3"><v>' . sprintf( '%.10F', intdiv( $v->getTimestamp() + $v->getOffset(), 60 ) / 1440 + 25569 ) . '</v></c>';
				} elseif ( is_int( $v ) || is_float( $v ) ) {
					$body .= '<c r="' . $ref . '" s="2"><v>' . ( is_int( $v ) ? $v : sprintf( '%.4F', $v ) ) . '</v></c>';
				} elseif ( '' !== $text ) {
					$body .= '<c r="' . $ref . '" s="' . ( 0 === $i ? 1 : 2 ) . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc( $text ) . '</t></is></c>';
				}
			}
			$body .= '</row>';
		}
		$cols = '';
		foreach ( $width as $k => $w ) {
			$cols .= '<col min="' . ( $k + 1 ) . '" max="' . ( $k + 1 ) . '" width="' . min( self::MAX_WIDTH, $w ) . '" customWidth="1"/>';
		}
		return '<worksheet xmlns="' . $ns . '"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
			. ( '' !== $cols ? '<cols>' . $cols . '</cols>' : '' ) . '<sheetData>' . $body . '</sheetData>'
			. ( array() !== $width ? '<autoFilter ref="A1:' . self::col( count( $width ) ) . max( 1, count( $rows ) ) . '"/>' : '' ) . '</worksheet>';
	}

	/** 書式：0 なし・1 見出し・2 本文・3 日時。 */
	private static function styles( string $ns ): string {
		$align = '<alignment vertical="top" wrapText="1"/>';
		return '<styleSheet xmlns="' . $ns . '"><numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy\-mm\-dd\ hh:mm"/></numFmts>'
			. '<fonts count="2"><font><sz val="11"/><name val="Yu Gothic"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Yu Gothic"/></font></fonts>'
			. '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1F4E79"/><bgColor indexed="64"/></patternFill></fill></fills>'
			. '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color rgb="FFD9D9D9"/></bottom><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4">'
			. '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
			. '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
			. '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1">' . $align . '</xf>'
			. '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1">' . $align . '</xf>'
			. '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
	}

	private static function col( int $n ): string {
		$s = '';
		while ( $n > 0 ) {
			$s = chr( 65 + ( $n - 1 ) % 26 ) . $s;
			$n = intdiv( $n - 1, 26 );
		}
		return $s;
	}

	private static function esc( string $s ): string {
		$s = (string) preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s );
		return htmlspecialchars( $s, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}
}
