<?php
declare(strict_types=1);

namespace Saip;

/** Minimal single-sheet .xlsx writer (stored zip, inline strings). No zip extension required. Cells are never formulas. zip() is also used for the collector package. */
final class Xlsx
{
    /** @param list<string> $header @param list<list<mixed>> $rows */
    public static function build(string $sheet, array $header, array $rows): string
    {
        $col = static function (int $i): string { $s = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s; return $s; };
        $cell = static function (int $c, int $r, mixed $v) use ($col): string {
            $ref = $col($c) . $r;
            if (is_int($v) || is_float($v)) return "<c r=\"$ref\"><v>$v</v></c>";
            if (is_string($v) && preg_match('/^-?\d{1,15}(\.\d+)?$/', $v) && !preg_match('/^0\d/', $v)) return "<c r=\"$ref\"><v>$v</v></c>";
            if ($v === null || $v === '') return '';
            $x = htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            return "<c r=\"$ref\" t=\"inlineStr\"><is><t xml:space=\"preserve\">$x</t></is></c>";
        };
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        $r = 1;
        foreach ([$header, ...$rows] as $row) {
            $xml .= "<row r=\"$r\">";
            foreach (array_values($row) as $c => $v) $xml .= $cell($c, $r, $v);
            $xml .= '</row>'; $r++;
        }
        $xml .= '</sheetData></worksheet>';
        $name = htmlspecialchars(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $sheet), 0, 31), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $name . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => $xml,
        ]);
    }

    private const MAX_PART_BYTES = 30000000;   // an entry that inflates beyond this is refused (zip bomb guard)

    /**
     * Reads the first worksheet of an .xlsx into rows of strings. No zip extension needed (entries are inflated with gzinflate).
     * Formulas are never evaluated: only the stored cell values are read. Throws \RuntimeException on anything that is not a readable workbook.
     * @return list<list<string>>
     */
    public static function read(string $bin, int $maxRows = 5001): array
    {
        $parts = self::unzip($bin, static fn (string $n): bool => $n === 'xl/sharedStrings.xml' || (bool)preg_match('#^xl/worksheets/[^/]+\.xml$#', $n));
        $sheets = array_filter(array_keys($parts), static fn ($n) => str_starts_with($n, 'xl/worksheets/'));
        if (!$sheets) throw new \RuntimeException('No worksheet found in the file.');
        sort($sheets);
        $sheetName = in_array('xl/worksheets/sheet1.xml', $sheets, true) ? 'xl/worksheets/sheet1.xml' : $sheets[0];
        $load = static function (string $xml): \SimpleXMLElement {
            $xml = preg_replace('/\sxmlns(:\w+)?="[^"]*"/', '', $xml) ?? $xml;   // plain names make the lookups below simple
            $x = @simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
            if (!$x) throw new \RuntimeException('The workbook is damaged.');
            return $x;
        };
        $shared = [];
        if (isset($parts['xl/sharedStrings.xml'])) {
            foreach ($load($parts['xl/sharedStrings.xml'])->si as $si) {
                $t = ''; foreach ($si->xpath('.//t') ?: [] as $piece) $t .= (string)$piece;
                $shared[] = $t;
            }
        }
        $colIndex = static function (string $ref): int { preg_match('/^([A-Z]+)/', strtoupper($ref), $m); $n = 0; foreach (str_split($m[1] ?? 'A') as $ch) $n = $n * 26 + (ord($ch) - 64); return $n - 1; };
        $out = [];
        foreach ($load($parts[$sheetName])->sheetData->row ?? [] as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $t = (string)$c['t'];
                $v = match ($t) {
                    's' => $shared[(int)$c->v] ?? '',
                    'inlineStr' => implode('', array_map('strval', $c->xpath('.//t') ?: [])),
                    default => (string)$c->v,
                };
                $cells[$colIndex((string)$c['r'])] = trim($v);
            }
            $line = [];
            if ($cells) for ($i = 0, $max = max(array_keys($cells)); $i <= $max; $i++) $line[] = $cells[$i] ?? '';
            $out[] = $line;
            if (count($out) >= $maxRows) break;
        }
        return $out;
    }

    /** Extracts the wanted entries of a zip held in memory. @return array<string,string> */
    private static function unzip(string $bin, callable $want): array
    {
        $eocd = strrpos(substr($bin, -65600), "PK\x05\x06");
        if ($eocd === false) throw new \RuntimeException('The file is not a valid .xlsx workbook.');
        $eocd += max(0, strlen($bin) - 65600);
        $h = unpack('vdisk/vcdisk/ventries/vtotal/Vsize/Voffset', substr($bin, $eocd + 4, 16));
        if (!$h || $h['total'] > 2000) throw new \RuntimeException('The file is not a valid .xlsx workbook.');
        $out = []; $pos = $h['offset'];
        for ($i = 0; $i < $h['total']; $i++) {
            if (substr($bin, $pos, 4) !== "PK\x01\x02") break;
            $m = unpack('v', substr($bin, $pos + 10, 2))[1];
            $csize = unpack('V', substr($bin, $pos + 20, 4))[1]; $usize = unpack('V', substr($bin, $pos + 24, 4))[1];
            $nlen = unpack('v', substr($bin, $pos + 28, 2))[1]; $elen = unpack('v', substr($bin, $pos + 30, 2))[1]; $clen = unpack('v', substr($bin, $pos + 32, 2))[1];
            $local = unpack('V', substr($bin, $pos + 42, 4))[1];
            $name = substr($bin, $pos + 46, $nlen);
            $pos += 46 + $nlen + $elen + $clen;
            if (!$want($name)) continue;
            if ($usize > self::MAX_PART_BYTES || substr($bin, $local, 4) !== "PK\x03\x04") throw new \RuntimeException('The workbook is too large or damaged.');
            $ln = unpack('v', substr($bin, $local + 26, 2))[1]; $le = unpack('v', substr($bin, $local + 28, 2))[1];
            $data = substr($bin, $local + 30 + $ln + $le, $csize);
            $raw = $m === 0 ? $data : ($m === 8 ? @gzinflate($data, self::MAX_PART_BYTES) : false);
            if ($raw === false || strlen($raw) > self::MAX_PART_BYTES) throw new \RuntimeException('The workbook could not be read.');
            $out[$name] = $raw;
        }
        return $out;
    }

    /** @param array<string,string> $files */
    public static function zip(array $files): string
    {
        $out = ''; $dir = ''; $n = 0;
        foreach ($files as $name => $data) {
            $crc = crc32($data); $len = strlen($data); $off = strlen($out);
            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0x21, $crc, $len, $len, strlen($name), 0) . $name . $data;
            $dir .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0x21, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $off) . $name;
            $n++;
        }
        return $out . $dir . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($dir), strlen($out), 0);
    }
}
