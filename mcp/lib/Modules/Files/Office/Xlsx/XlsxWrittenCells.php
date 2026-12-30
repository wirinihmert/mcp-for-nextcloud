<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use DOMElement;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use XMLReader;

/**
 * The guard of every edit, before its plan or its bytes are handed back: the new worksheet is parsed again, by streaming
 * so the tree is not held twice, and each edited cell must read back exactly as asked. Serializing a tree can drop text
 * it cannot write without an error; a difference refuses the edit and nothing is written.
 * The stored-file receipt also reads only its requested cells, preserving the row and cell layout checks of the grid.
 */
final class XlsxWrittenCells {
	/** Static check only. */
	private function __construct() {
	}

	/**
	 * Read a stored worksheet for the receipt without holding its entire tree a second time.
	 * Like XlsxSheetCells, check all row references and the direct cells of every requested row, in order.
	 * @param string $xml worksheet XML, already checked by XlsxSheetSize
	 * @param string $name sheet name for a layout refusal
	 * @param list<XlsxCellRef> $refs requested cells
	 * @param array<int,array{kind:string,value:string,length:int,truncated:bool,digest:string}> $shared shared strings by index
	 * @return array<string,array{kind:string,value:string,length:int,truncated:bool,digest:string}> cells in request order
	 * @throws XlsxRefusal|OfficeRefusal when the worksheet cannot be read faithfully
	 */
	public static function readReceipt(string $xml, string $name, array $refs, array $shared): array {
		$wanted = [];
		$empty = XlsxCellReading::read(null, []);
		$out = [];
		foreach ($refs as $ref) {
			$wanted[$ref->row][$ref->column] = $ref->a1();
			$out[$ref->a1()] = $empty;
		}
		$found = OfficeXml::stream($xml, static function (XMLReader $reader) use ($name, $wanted, $shared): array {
			$found = [];
			$seenData = false;
			$dataDepth = null;
			$row = $lastRow = $lastColumn = 0;
			while ($reader->read()) {
				$depth = $reader->depth;
				if ($reader->nodeType === XMLReader::END_ELEMENT && $dataDepth !== null) {
					if ($depth === $dataDepth) {
						$dataDepth = null;
					} elseif ($depth === $dataDepth + 1) {
						$row = 0;
					}
				}
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					continue;
				}
				if ($depth === 0 && $reader->namespaceURI !== XlsxWorkbook::MAIN) {
					throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'worksheet namespace');
				}
				if ($reader->namespaceURI !== XlsxWorkbook::MAIN) {
					continue;
				}
				if (!$seenData && $depth > 0 && $reader->localName === 'sheetData') {
					$seenData = true;
					$dataDepth = $reader->isEmptyElement ? null : $depth;
					continue;
				}
				if ($dataDepth === null) {
					continue;
				}
				if ($depth === $dataDepth + 1 && $reader->localName === 'row') {
					$raw = (string)$reader->getAttribute('r');
					$number = (int)$raw;
					if (!ctype_digit($raw) || $number <= $lastRow) {
						throw new XlsxRefusal(XlsxRefusal::LAYOUT, $name);
					}
					$lastRow = $number;
					$row = $reader->isEmptyElement ? 0 : $number;
					$lastColumn = 0;
				} elseif ($depth === $dataDepth + 2 && isset($wanted[$row]) && $reader->localName === 'c') {
					$at = XlsxCellRef::parse((string)$reader->getAttribute('r'));
					if ($at === null || $at->row !== $row || $at->column <= $lastColumn) {
						throw new XlsxRefusal(XlsxRefusal::LAYOUT, $name);
					}
					$lastColumn = $at->column;
					if (isset($wanted[$row][$lastColumn])) {
						$node = $reader->expand();
						if (!$node instanceof DOMElement) {
							throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'worksheet cell');
						}
						$found[$wanted[$row][$lastColumn]] = XlsxCellReading::read($node, $shared);
						unset($node);
					}
				}
			}
			if (!$seenData) {
				throw new XlsxRefusal(XlsxRefusal::LAYOUT, $name);
			}
			return $found;
		});
		return array_replace($out, $found);
	}

	/**
	 * @param string $xml the new worksheet
	 * @param list<array{0:XlsxCellRef,1:XlsxCellValue}> $cells the cells written and their values
	 * @throws XlsxRefusal when a cell is missing or reads back different
	 */
	public static function assertMatches(string $xml, array $cells): void {
		$expected = [];
		foreach ($cells as [$ref, $value]) {
			$expected[$ref->a1()] = XlsxCellShown::of($value->kind, $value->display());
		}
		try {
			$read = OfficeXml::stream($xml, static function (XMLReader $reader) use ($expected): array {
				$found = [];
				while ($reader->read()) {
					if ($reader->nodeType === XMLReader::ELEMENT && $reader->namespaceURI === XlsxWorkbook::MAIN && $reader->localName === 'c'
						&& isset($expected[$ref = strtoupper((string)$reader->getAttribute('r'))])) {
						$node = $reader->expand();
						$found[$ref] = $node instanceof DOMElement ? XlsxCellReading::read($node, []) : null;
					}
				}
				return $found;
			});
		} catch (OfficeRefusal) {
			throw new XlsxRefusal(XlsxRefusal::NOT_FAITHFUL);
		}
		foreach ($expected as $ref => $cell) {
			if (($read[$ref] ?? null) !== $cell) {
				throw new XlsxRefusal(XlsxRefusal::NOT_FAITHFUL, $ref);
			}
		}
	}
}
