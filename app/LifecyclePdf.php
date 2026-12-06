<?php
declare(strict_types=1);

namespace Saip;

/** Renders a lifecycle document as a small text PDF (A4, Helvetica, no external library). Built on demand and never stored, so personal data is not written to disk. */
final class LifecyclePdf
{
    private array $pages = []; private string $cur = ''; private float $y = 800;
    private const W = 595; private const LEFT = 48; private const RIGHT = 547;

    private static function enc(string $s): string
    {
        $s = (string)@mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $s);
    }
    private function width(string $s, float $size): float { return strlen($s) * $size * 0.5; }   // Helvetica averages about half an em per character
    private function newPage(): void { if ($this->cur !== '') $this->pages[] = $this->cur; $this->cur = ''; $this->y = 800; }
    private function need(float $h): void { if ($this->y - $h < 60) $this->newPage(); }
    private function text(float $x, string $s, float $size = 10, bool $bold = false): void
    {
        $this->cur .= sprintf("BT /%s %.1f Tf %.1f %.1f Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $this->y, self::enc($s));
    }
    private function rule(float $x1 = self::LEFT, float $x2 = self::RIGHT, float $w = .5): void
    {
        $this->cur .= sprintf("%.1f w %.1f %.1f m %.1f %.1f l S\n", $w, $x1, $this->y, $x2, $this->y);
    }
    private function para(string $label, ?string $value, float $size = 10): void
    {
        if ($value === null || $value === '') return;
        $max = (int)((self::RIGHT - self::LEFT - 120) / ($size * 0.5));
        $lines = explode("\n", wordwrap($value, max(20, $max), "\n", true)) ?: [''];
        foreach ($lines as $i => $l) { $this->need(14); if ($i === 0) $this->text(self::LEFT, $label, $size, true); $this->text(self::LEFT + 120, $l, $size); $this->y -= 14; }
    }

    /** @param array<string,mixed> $d from Lifecycle::find() */
    public static function render(array $d, string $company): string
    {
        $p = new self();
        $p->text(self::LEFT, $company, 9); $p->text(400, 'Argus', 9); $p->y -= 22;
        $p->text(self::LEFT, strtoupper((string)$d['title']), 16, true); $p->y -= 20;
        $p->text(self::LEFT, 'Document No. ' . $d['document_number'], 12, true);
        if ($d['status'] === 'cancelled') { $p->text(320, 'CANCELLED', 12, true); }
        $p->y -= 8; $p->rule(); $p->y -= 16;
        $p->para('Date', (string)$d['event_date']);
        $holder = static fn (string $pre) => implode(' / ', array_filter([$d[$pre . '_reference'], $d[$pre . '_name'], $d[$pre . '_email']])) ?: null;
        $p->para('From holder', $holder('from')); $p->para('To holder', $holder('to'));
        $p->para('From location', $d['from_location']); $p->para('To location', $d['to_location']);
        $p->para('Condition', $d['condition_rating']); $p->para('Accessories', $d['accessories']);
        if ($d['pullout_valid_from']) $p->para('Valid', $d['pullout_valid_from'] . ' to ' . $d['pullout_valid_to']);
        $p->para('Disposal reason', $d['disposal_reason']);
        if ($d['salvage_value'] !== null) $p->para('Salvage value', number_format((float)$d['salvage_value'], 2));
        $p->para('Notes', $d['notes']);
        if ($d['status'] === 'cancelled') $p->para('Cancelled', ($d['cancel_reason'] ?? '') . ' (' . ($d['cancelled_by'] ?? '') . ', ' . ($d['cancelled_at'] ?? '') . ' UTC)');
        $p->y -= 6; $p->need(40); $p->text(self::LEFT, 'Assets', 11, true); $p->y -= 6; $p->rule(); $p->y -= 13;
        $p->text(self::LEFT, 'Host name', 9, true); $p->text(190, 'Serial number', 9, true); $p->text(330, 'Type', 9, true); $p->text(410, 'Status change', 9, true); $p->y -= 6; $p->rule(); $p->y -= 13;
        foreach ($d['items'] as $i) {
            $p->need(16);
            $p->text(self::LEFT, mb_substr((string)$i['hostname'], 0, 24), 9); $p->text(190, mb_substr((string)($i['serial_number'] ?? '-'), 0, 24), 9); $p->text(330, mb_substr((string)($i['asset_type'] ?? ''), 0, 14), 9);
            $p->text(410, (Lifecycle::STATUSES[$i['prev_status']] ?? $i['prev_status']) . ' > ' . (Lifecycle::STATUSES[$i['new_status']] ?? $i['new_status']), 8);
            $p->y -= 14;
        }
        $p->need(130); $p->y -= 30;
        foreach ([['Releasing officer', $d['releasing_officer']], ['Approving officer', $d['approving_officer']], ['Security officer', $d['security_officer']], ['Received by', null]] as $k => [$role, $name]) {
            $x = self::LEFT + ($k % 2) * 260;
            if ($k === 2) $p->y -= 70;
            $y0 = $p->y; $p->rule($x, $x + 220); $p->y -= 12; $p->text($x, $role, 9, true); $p->y -= 11; if ($name) $p->text($x, (string)$name, 9);
            $p->y = $y0;
        }
        $p->y -= 20;
        $p->newPage();
        return $p->build($d['document_number'] . ' ' . $d['title']);
    }

    private function build(string $title): string
    {
        $objs = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>', 4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
        $kids = []; $n = 5;
        foreach ($this->pages as $i => $content) {
            $content .= sprintf("BT /F1 8 Tf %.1f 30 Td (Page %d of %d) Tj ET\n", self::LEFT, $i + 1, count($this->pages));
            $objs[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($n + 1) . ' 0 R >>';
            $objs[$n + 1] = "<< /Length " . strlen($content) . " >>\nstream\n$content" . "endstream";
            $kids[] = "$n 0 R"; $n += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $objs[$n] = '<< /Title (' . self::enc($title) . ') /Producer (Argus) >>';
        ksort($objs);
        $out = "%PDF-1.4\n"; $off = [];
        foreach ($objs as $id => $o) { $off[$id] = strlen($out); $out .= "$id 0 obj\n$o\nendobj\n"; }
        $x = strlen($out);
        $out .= "xref\n0 " . ($n + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $n; $i++) $out .= sprintf("%010d 00000 n \n", $off[$i]);
        return $out . "trailer\n<< /Size " . ($n + 1) . " /Root 1 0 R /Info $n 0 R >>\nstartxref\n$x\n%%EOF\n";
    }
}
