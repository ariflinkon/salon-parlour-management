<?php

namespace App\Support;

use App\Exceptions\Refused;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Excel files, as much of them as the product needs: tables with a heading, out and in. Words are written as words and never as formulas,
 * so a name that begins with "=" does nothing. What comes in is limited in size before it is unpacked.
 */
class Sheet
{
    private const MOST_ROWS = 20000;

    private const MOST_BYTES = 40 * 1024 * 1024;

    // ------------------------------------------------------------------ writing

    /**
     * @param  array<string, array{0: list<string>, 1: iterable<list<string|int|float|null>>}>  $sheets  name => [heading, rows]; a float is written as money
     */
    public static function write(string $path, array $sheets): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The file could not be made.');
        }
        [$parts, $names, $links, $n] = ['', '', '', 0];
        $files = [];
        foreach ($sheets as $name => [$head, $rows]) {
            $n++;
            $files[] = $file = tempnam(sys_get_temp_dir(), 'sheet');
            self::table($file, $head, $rows);
            $zip->addFile($file, "xl/worksheets/sheet$n.xml");
            $parts .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $names .= '<sheet name="'.self::text(mb_substr(preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name), 0, 31)).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $links .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
        }
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $zip->addFromString('[Content_Types].xml', $xml.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$parts.'</Types>');
        $zip->addFromString('_rels/.rels', $xml.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $xml.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$names.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $xml.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$links.'<Relationship Id="rId'.($n + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        // 0 plain, 1 the heading, 2 money
        $zip->addFromString('xl/styles.xml', $xml.'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="3"><xf/><xf fontId="1" applyFont="1"/><xf numFmtId="4" applyNumberFormat="1"/></cellXfs></styleSheet>');
        $zip->close();
        array_map(unlink(...), $files);
    }

    private static function table(string $file, array $head, iterable $rows): void
    {
        $out = fopen($file, 'w');
        $widths = '';
        foreach ($head as $i => $title) {
            $widths .= '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.max(12, min(40, mb_strlen($title) + 6)).'" customWidth="1"/>';
        }
        fwrite($out, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>'.$widths.'</cols><sheetData>'.self::row($head, 1));
        foreach ($rows as $row) {
            fwrite($out, self::row(array_values($row)));
        }
        fwrite($out, '</sheetData></worksheet>');
        fclose($out);
    }

    private static function row(array $row, int $style = 0): string
    {
        $cells = '';
        foreach ($row as $value) {
            $cells .= match (true) {
                $value === null || $value === '' => '<c/>',
                is_float($value) => '<c s="2"><v>'.number_format($value, 2, '.', '').'</v></c>',
                is_int($value) => "<c><v>$value</v></c>",
                default => '<c t="inlineStr"'.($style ? " s=\"$style\"" : '').'><is><t xml:space="preserve">'.self::text((string) $value).'</t></is></c>',
            };
        }

        return "<row>$cells</row>";
    }

    private static function text(string $value): string
    {
        return htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '', ENT_XML1 | ENT_QUOTES);
    }

    // ------------------------------------------------------------------ reading

    /** The first table of an .xlsx or .csv file. @return list<list<string>> */
    public static function read(string $path): array
    {
        $rows = file_get_contents($path, false, null, 0, 4) === "PK\x03\x04" ? self::xlsx($path) : self::csv($path);

        return array_values(array_filter($rows, fn (array $row): bool => implode('', $row) !== ''));
    }

    /** @return list<list<string>> */
    private static function csv(string $path): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($path));
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw self::unreadable();
        }
        $first = strtok($text, "\n") ?: '';
        $by = collect([',', ';', "\t"])->sortByDesc(fn (string $c): int => substr_count($first, $c))->first();
        $in = fopen('php://temp', 'r+');
        fwrite($in, $text);
        rewind($in);
        $rows = [];
        while (($row = fgetcsv($in, null, $by, '"', '')) !== false) {
            $rows[] = array_map(fn ($v): string => trim((string) $v), $row);
            self::tooLong(count($rows));
        }

        return $rows;
    }

    /** @return list<list<string>> */
    private static function xlsx(string $path): array
    {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::RDONLY) === true ?: throw self::unreadable();
        $words = [];
        $shared = self::part($zip, 'xl/sharedStrings.xml');
        if ($shared !== null) {
            $xml = self::xml($shared);
            while ($xml->read()) {
                if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'si') {
                    $words[] = self::inside($xml, 'si');
                }
            }
        }
        // The first sheet of the workbook, which is not always sheet1.xml.
        $name = 'xl/worksheets/sheet1.xml';
        $book = self::part($zip, 'xl/workbook.xml');
        $links = self::part($zip, 'xl/_rels/workbook.xml.rels');
        if ($book !== null && $links !== null && preg_match('/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/', $book, $id) && preg_match_all('/<Relationship\b[^>]*>/', $links, $all)) {
            foreach ($all[0] as $link) {
                if (str_contains($link, 'Id="'.$id[1].'"') && preg_match('/Target="([^"]+)"/', $link, $target)) {
                    $name = str_starts_with($target[1], '/') ? ltrim($target[1], '/') : 'xl/'.$target[1];
                }
            }
        }
        $xml = self::xml(self::part($zip, $name) ?? throw self::unreadable());
        [$rows, $row, $type, $column] = [[], [], '', 0];
        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'row') {
                $row = [];
                $xml->isEmptyElement || $column = 0;
            } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'c') {
                $type = $xml->getAttribute('t') ?? '';
                $column = preg_match('/^([A-Z]{1,3})\d/', (string) $xml->getAttribute('r'), $m) ? array_reduce(str_split($m[1]), fn (int $n, string $c): int => $n * 26 + ord($c) - 64, 0) : $column + 1;
                $column <= 60 && $row = array_pad($row, $column, '');
            } elseif ($xml->nodeType === XMLReader::ELEMENT && in_array($xml->localName, ['v', 'is'], true) && $column >= 1 && $column <= 60) {
                $value = self::inside($xml, $xml->localName);
                $row[$column - 1] = trim($type === 's' ? ($words[(int) $value] ?? '') : $value);
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'row') {
                $rows[] = $row;
                self::tooLong(count($rows));
            }
        }

        return $rows;
    }

    /** The words inside an element, without the notes on how they are read aloud. */
    private static function inside(XMLReader $xml, string $name): string
    {
        if ($xml->isEmptyElement) {
            return '';
        }
        [$text, $skip] = ['', false];
        while ($xml->read() && ! ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === $name)) {
            $xml->localName === 'rPh' && $skip = $xml->nodeType === XMLReader::ELEMENT;
            ! $skip && in_array($xml->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true) && $text .= $xml->value;
        }

        return $text;
    }

    private static function part(ZipArchive $zip, string $name): ?string
    {
        $facts = $zip->statName($name);
        if ($facts === false) {
            return null;
        }
        // A small file can be made to unpack into something enormous. The size it tells may be a lie, so no more than that is read either.
        if ($facts['size'] > self::MOST_BYTES) {
            throw self::unreadable();
        }

        return $zip->getFromName($name, self::MOST_BYTES) ?: null;
    }

    private static function xml(string $text): XMLReader
    {
        if (stripos($text, '<!DOCTYPE') !== false) {
            throw self::unreadable();
        }

        return XMLReader::XML($text, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT) ?: throw self::unreadable();
    }

    private static function tooLong(int $rows): void
    {
        if ($rows > self::MOST_ROWS) {
            throw new Refused('TOO_LONG', 'একবারে সর্বোচ্চ ২০,০০০ লাইন নেওয়া যায়।', 'At most 20,000 lines at a time.');
        }
    }

    private static function unreadable(): Refused
    {
        return new Refused('FILE', 'ফাইলটি পড়া যাচ্ছে না। .xlsx অথবা UTF-8 .csv ফাইল দিন।', 'The file cannot be read. Give an .xlsx or a UTF-8 .csv file.');
    }
}
