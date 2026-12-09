<?php

namespace App\Helpers;

use Illuminate\Support\Collection;
use RuntimeException;
use ZipArchive;

class SimpleXlsxExporter
{
    /**
     * Generate a temporary .xlsx file for a year's receipts and return its path.
     *
     * @param  Collection<int, \App\Models\Receipt>  $receipts
     */
    public static function exportReceipts(Collection $receipts, string $namaMadrasah, string $tahunAnggaran): string
    {
        $tempBase = tempnam(sys_get_temp_dir(), 'kuitansi_xlsx_');
        if ($tempBase === false) {
            throw new RuntimeException('Gagal membuat file sementara untuk export Excel.');
        }

        $xlsxPath = $tempBase . '.xlsx';
        @unlink($tempBase);

        $zip = new ZipArchive();
        if ($zip->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat arsip XLSX.');
        }

        $sheetTitle = self::sanitizeSheetName('Kuitansi ' . $tahunAnggaran);

        $zip->addFromString('[Content_Types].xml', self::contentTypesXml());
        $zip->addFromString('_rels/.rels', self::rootRelsXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml());
        $zip->addFromString('xl/workbook.xml', self::workbookXml($sheetTitle));
        $zip->addFromString('xl/styles.xml', self::stylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', self::sheetXml($receipts, $namaMadrasah, $tahunAnggaran));

        $zip->close();

        return $xlsxPath;
    }

    private static function sanitizeSheetName(string $name): string
    {
        $clean = str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $name);
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? 'Kuitansi');

        return mb_substr($clean !== '' ? $clean : 'Kuitansi', 0, 31);
    }

    private static function escapeXml(string $value): string
    {
        // Strip control chars disallowed in XML 1.0 (keep tab, LF, CR)
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';

        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function inlineStrCell(string $ref, string $value, int $style): string
    {
        $escaped = self::escapeXml($value);

        return "<c r=\"{$ref}\" s=\"{$style}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">{$escaped}</t></is></c>";
    }

    private static function numberCell(string $ref, int $value, int $style, ?string $formula = null): string
    {
        $formulaXml = $formula !== null ? "<f>{$formula}</f>" : '';

        return "<c r=\"{$ref}\" s=\"{$style}\">{$formulaXml}<v>{$value}</v></c>";
    }

    private static function sheetXml(Collection $receipts, string $namaMadrasah, string $tahunAnggaran): string
    {
        $rowsXml = [];

        // Row 1 & 2: Kop
        $kopTitle = 'DAFTAR KUITANSI BOS - ' . ($namaMadrasah !== '' ? $namaMadrasah : 'Madrasah');
        $kopYear = 'Tahun Anggaran: ' . $tahunAnggaran;

        $rowsXml[] = '<row r="1" ht="20" customHeight="1">' . self::inlineStrCell('A1', $kopTitle, 1) . '</row>';
        $rowsXml[] = '<row r="2" ht="18" customHeight="1">' . self::inlineStrCell('A2', $kopYear, 1) . '</row>';

        // Row 4: Table headers matching Daftar Kuitansi
        $headers = [
            'A' => 'Nomor Bukti',
            'B' => 'Tanggal',
            'C' => 'Penerima Uang',
            'D' => 'Jumlah Uang',
            'E' => 'Untuk Pembayaran',
        ];
        $headerCells = '';
        foreach ($headers as $col => $label) {
            $headerCells .= self::inlineStrCell($col . '4', $label, 2);
        }
        $rowsXml[] = '<row r="4" ht="22" customHeight="1">' . $headerCells . '</row>';

        // Data rows starting at row 5
        $rowNum = 5;
        $totalJumlah = 0;

        foreach ($receipts as $receipt) {
            $jumlah = (int) $receipt->jumlah;
            $totalJumlah += $jumlah;

            $tanggal = $receipt->tanggal ? $receipt->tanggal->format('d/m/Y') : '';
            $penerima = $receipt->nama_penerima ?: 'ditulis di tempat';

            $cells = self::inlineStrCell("A{$rowNum}", (string) $receipt->nomor_bukti, 4)
                . self::inlineStrCell("B{$rowNum}", $tanggal, 4)
                . self::inlineStrCell("C{$rowNum}", (string) $penerima, 3)
                . self::numberCell("D{$rowNum}", $jumlah, 5)
                . self::inlineStrCell("E{$rowNum}", (string) $receipt->untuk_pembayaran, 3);

            $rowsXml[] = "<row r=\"{$rowNum}\">{$cells}</row>";
            $rowNum++;
        }

        // Total row
        $totalRow = $rowNum;
        $lastDataRow = $rowNum - 1;
        $formula = $lastDataRow >= 5 ? "SUM(D5:D{$lastDataRow})" : null;

        $totalCells = self::inlineStrCell("A{$totalRow}", 'TOTAL', 6)
            . self::inlineStrCell("B{$totalRow}", '', 6)
            . self::inlineStrCell("C{$totalRow}", '', 6)
            . self::numberCell("D{$totalRow}", $totalJumlah, 7, $formula)
            . self::inlineStrCell("E{$totalRow}", '', 6);

        $rowsXml[] = "<row r=\"{$totalRow}\" ht=\"20\" customHeight=\"1\">{$totalCells}</row>";

        $sheetData = implode('', $rowsXml);

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
    <cols>
        <col min="1" max="1" width="18" customWidth="1"/>
        <col min="2" max="2" width="14" customWidth="1"/>
        <col min="3" max="3" width="26" customWidth="1"/>
        <col min="4" max="4" width="18" customWidth="1"/>
        <col min="5" max="5" width="48" customWidth="1"/>
    </cols>
    <sheetData>{$sheetData}</sheetData>
    <mergeCells count="3">
        <mergeCell ref="A1:E1"/>
        <mergeCell ref="A2:E2"/>
        <mergeCell ref="A{$totalRow}:C{$totalRow}"/>
    </mergeCells>
</worksheet>
XML;
    }

    private static function contentTypesXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
    <Default Extension="xml" ContentType="application/xml"/>
    <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
    <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
    <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>
XML;
    }

    private static function rootRelsXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>
XML;
    }

    private static function workbookRelsXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
    <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>
XML;
    }

    private static function workbookXml(string $sheetTitle): string
    {
        $escapedTitle = self::escapeXml($sheetTitle);

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
    <sheets>
        <sheet name="{$escapedTitle}" sheetId="1" r:id="rId1"/>
    </sheets>
</workbook>
XML;
    }

    private static function stylesXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
    <numFmts count="1">
        <numFmt numFmtId="164" formatCode="#,##0"/>
    </numFmts>
    <fonts count="3">
        <font><sz val="11"/><name val="Calibri"/></font>
        <font><b/><sz val="11"/><name val="Calibri"/></font>
        <font><b/><sz val="12"/><name val="Calibri"/></font>
    </fonts>
    <fills count="3">
        <fill><patternFill patternType="none"/></fill>
        <fill><patternFill patternType="gray125"/></fill>
        <fill><patternFill patternType="solid"><fgColor rgb="FFE5E7EB"/><bgColor indexed="64"/></patternFill></fill>
    </fills>
    <borders count="2">
        <border><left/><right/><top/><bottom/><diagonal/></border>
        <border>
            <left style="thin"><color auto="1"/></left>
            <right style="thin"><color auto="1"/></right>
            <top style="thin"><color auto="1"/></top>
            <bottom style="thin"><color auto="1"/></bottom>
            <diagonal/>
        </border>
    </borders>
    <cellStyleXfs count="1">
        <xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
    </cellStyleXfs>
    <cellXfs count="8">
        <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
        <xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>
        <xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">
            <alignment horizontal="center" vertical="center"/>
        </xf>
        <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1">
            <alignment vertical="top" wrapText="1"/>
        </xf>
        <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1">
            <alignment horizontal="center" vertical="top"/>
        </xf>
        <xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1">
            <alignment horizontal="right" vertical="top"/>
        </xf>
        <xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">
            <alignment horizontal="center" vertical="center"/>
        </xf>
        <xf numFmtId="164" fontId="1" fillId="2" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">
            <alignment horizontal="right" vertical="center"/>
        </xf>
    </cellXfs>
    <cellStyles count="1">
        <cellStyle name="Normal" xfId="0" builtinId="0"/>
    </cellStyles>
</styleSheet>
XML;
    }
}
