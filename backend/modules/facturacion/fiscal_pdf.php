<?php
declare(strict_types=1);

require_once __DIR__ . '/fiscal_pdf_metricas.php';
require_once __DIR__ . '/fiscal_qr.php';

/**
 * Generador de PDF fiscal (Factura C / Nota de Crédito C) sin dependencias.
 *
 * Se construye EXCLUSIVAMENTE desde el snapshot fiscal autorizado y los datos
 * de autorización (número, fecha, CAE, vencimiento). La salida es
 * determinista: el mismo comprobante produce siempre los mismos bytes, lo que
 * permite regenerar y verificar el documento sin volver a facturar.
 */
final class FiscalPdf
{
    private const W = 595.28;
    private const H = 841.89;
    private const M = 28.0;

    /** @var string[] */
    private array $ops = [];
    /** @var string[][] */
    private array $pages = [];

    public static function render(array $snapshot, array $autorizacion): string
    {
        foreach (['numero', 'fecha', 'cae', 'cae_vto'] as $field) {
            if (empty($autorizacion[$field])) {
                throw new InvalidArgumentException('No se puede generar un PDF fiscal sin autorización completa.');
            }
        }
        if (!preg_match('/^\d{14}$/', (string)$autorizacion['cae'])) {
            throw new InvalidArgumentException('CAE inválido para el PDF fiscal.');
        }
        $pdf = new self();
        $pdf->build($snapshot, $autorizacion);
        return $pdf->output($snapshot, $autorizacion);
    }

    // ---------------------------------------------------------------- layout

    private function build(array $s, array $a): void
    {
        $isCredit = (int)$s['cbte_tipo'] === 13;
        $lines = array_values($s['lineas'] ?? []);
        $chunks = [];
        $firstCapacity = $isCredit ? 12 : 15;
        $chunks[] = array_slice($lines, 0, $firstCapacity);
        for ($offset = $firstCapacity; $offset < count($lines); $offset += 22) {
            $chunks[] = array_slice($lines, $offset, 22);
        }
        $pageCount = count($chunks);

        foreach ($chunks as $index => $chunk) {
            $this->ops = [];
            $last = $index === $pageCount - 1;
            $y = $this->header($s, $a, $index + 1, $pageCount);
            if ($index === 0) {
                $y = $this->periodBox($s, $a, $y);
                $y = $this->receiverBox($s, $y);
                if ($isCredit) $y = $this->associationBox($s, $y);
            }
            $this->itemsTable($chunk, $y);
            if ($last) $this->totals($s);
            $this->footer($s, $a, $index + 1, $pageCount);
            if (($s['entorno'] ?? '') === 'MOCK') $this->watermark();
            $this->pages[] = $this->ops;
        }
    }

    private function header(array $s, array $a, int $page, int $pages): float
    {
        $e = $s['emisor'];
        $isCredit = (int)$s['cbte_tipo'] === 13;
        $top = self::H - self::M;
        $left = self::M;
        $right = self::W - self::M;
        $mid = self::W / 2;

        $this->rect($left, $top - 18, $right - $left, 18, 0.6);
        $this->textCenter($mid, $top - 13, 10, 'ORIGINAL', true);

        $boxTop = $top - 18;
        $boxBottom = $boxTop - 118;
        $this->rect($left, $boxBottom, $right - $left, $boxTop - $boxBottom, 0.6);
        $this->line($mid, $boxBottom, $mid, $boxTop - 46, 0.6);

        // Letra del comprobante.
        $this->fillRect($mid - 24, $boxTop - 46, 48, 46, 1.0);
        $this->rect($mid - 24, $boxTop - 46, 48, 46, 0.9);
        $this->textCenter($mid, $boxTop - 30, 26, 'C', true);
        $this->textCenter($mid, $boxTop - 42, 7, 'COD. ' . str_pad((string)$s['cbte_tipo'], 2, '0', STR_PAD_LEFT), true);

        // Emisor.
        $y = $boxTop - 22;
        foreach ($this->wrap((string)$e['razon_social'], 12, true, $mid - $left - 42) as $row) {
            $this->text($left + 10, $y, 12, $row, true);
            $y -= 14;
        }
        $y -= 4;
        $y = $this->labelValue($left + 10, $y, 'Domicilio Comercial: ', (string)$e['domicilio'], $mid - $left - 40);
        $this->labelValue($left + 10, $y - 2, 'Condición frente al IVA: ', (string)$e['condicion_iva'], $mid - $left - 40);

        // Comprobante.
        $x = $mid + 34;
        $this->text($x, $boxTop - 24, 15, $isCredit ? 'NOTA DE CRÉDITO' : 'FACTURA', true);
        $this->text($x, $boxTop - 44, 9, sprintf(
            'Punto de Venta: %05d     Comp. Nro: %08d',
            (int)$e['punto_venta'],
            (int)$a['numero']
        ), true);
        $rows = [
            ['Fecha de Emisión: ', self::date((string)$a['fecha'])],
            ['CUIT: ', self::cuit((string)$e['cuit'])],
            ['Ingresos Brutos: ', (string)$e['ingresos_brutos']],
            ['Fecha de Inicio de Actividades: ', self::date((string)$e['inicio_actividades'])],
        ];
        $y = $boxTop - 62;
        foreach ($rows as [$label, $value]) {
            $this->labelValue($x, $y, $label, $value, $right - $x - 8);
            $y -= 13;
        }
        if ($pages > 1) $this->textRight($right - 8, $boxBottom + 6, 7, "Hoja {$page} de {$pages}");
        return $boxBottom - 6;
    }

    private function periodBox(array $s, array $a, float $top): float
    {
        $left = self::M;
        $width = self::W - 2 * self::M;
        $this->rect($left, $top - 20, $width, 20, 0.6);
        $y = $top - 13.5;
        $x = $left + 10;
        $x = $this->inlinePair($x, $y, 'Período Facturado Desde: ', self::date((string)$s['fch_serv_desde']));
        $x = $this->inlinePair($x + 18, $y, 'Hasta: ', self::date((string)$s['fch_serv_hasta']));
        $this->inlinePair($x + 18, $y, 'Fecha de Vto. para el pago: ', self::date((string)$a['fecha']));
        return $top - 26;
    }

    private function receiverBox(array $s, float $top): float
    {
        $r = $s['receptor'];
        $left = self::M;
        $width = self::W - 2 * self::M;
        $height = 58;
        $this->rect($left, $top - $height, $width, $height, 0.6);
        $col2 = $left + $width * 0.42;
        $y = $top - 14;
        $this->labelValue($left + 10, $y, 'DNI: ', (string)$r['doc_nro'], $col2 - $left - 16);
        $this->labelValue($col2, $y, 'Apellido y Nombre / Razón Social: ', (string)$r['nombre'], $left + $width - $col2 - 8);
        $y -= 14;
        $this->labelValue($left + 10, $y, 'Condición frente al IVA: ', (string)$r['condicion_iva'], $col2 - $left - 16);
        $this->labelValue($col2, $y, 'Domicilio: ', (string)($r['domicilio'] ?: '-'), $left + $width - $col2 - 8);
        $y -= 14;
        $this->labelValue($left + 10, $y, 'Condición de venta: ', (string)$s['condicion_venta'], $col2 - $left - 16);
        $this->labelValue($col2, $y, 'Socio N°: ', (string)$r['id_socio'], $left + $width - $col2 - 8);
        return $top - $height - 6;
    }

    private function associationBox(array $s, float $top): float
    {
        $asoc = $s['asociado'];
        $left = self::M;
        $width = self::W - 2 * self::M;
        $motivo = $this->wrap('Motivo: ' . (string)($s['motivo'] ?? ''), 8, false, $width - 20);
        $height = 22 + 11 * count($motivo);
        $this->rect($left, $top - $height, $width, $height, 0.6);
        $this->labelValue($left + 10, $top - 14, 'Comprobante asociado: ', sprintf(
            'Factura C  N° %05d-%08d  del %s  ·  CAE %s',
            (int)$asoc['punto_venta'],
            (int)$asoc['numero'],
            self::date((string)$asoc['fecha']),
            (string)$asoc['cae']
        ), $width - 20);
        $y = $top - 27;
        foreach ($motivo as $row) {
            $this->text($left + 10, $y, 8, $row);
            $y -= 11;
        }
        return $top - $height - 6;
    }

    /** @param array<int,array<string,mixed>> $lines */
    private function itemsTable(array $lines, float $top): void
    {
        $left = self::M;
        $right = self::W - self::M;
        $cols = [
            ['Código', 62, 'L'],
            ['Producto / Servicio', 213, 'L'],
            ['Cantidad', 44, 'R'],
            ['U. Medida', 50, 'C'],
            ['Precio Unit.', 64, 'R'],
            ['% Bonif', 40, 'R'],
            ['Subtotal', 66.28, 'R'],
        ];
        $this->fillRect($left, $top - 16, $right - $left, 16, 0.85);
        $this->rect($left, $top - 16, $right - $left, 16, 0.6);
        $x = $left;
        foreach ($cols as [$label, $width, $align]) {
            $this->alignedText($x, $width, $top - 11, 7.5, $label, $align, true);
            $x += $width;
        }
        $y = $top - 16;
        foreach ($lines as $line) {
            [$price, $discount] = self::priceAndDiscount($line);
            $descRows = $this->wrap((string)$line['descripcion'], 7.5, false, 205);
            $rowHeight = max(16, 6 + 9 * count($descRows));
            $base = $y - 11;
            $cells = [
                (string)$line['codigo'],
                null,
                '1,00',
                'unidades',
                self::money($price),
                self::number($discount),
                self::money((string)$line['importe']),
            ];
            $x = $left;
            foreach ($cols as $index => [, $width, $align]) {
                if ($index === 1) {
                    $rowY = $base;
                    foreach ($descRows as $row) {
                        $this->text($x + 4, $rowY, 7.5, $row);
                        $rowY -= 9;
                    }
                } else {
                    $this->alignedText($x, $width, $base, 7.5, (string)$cells[$index], $align);
                }
                $x += $width;
            }
            $y -= $rowHeight;
            $this->line($left, $y, $right, $y, 0.3);
        }
    }

    private function totals(array $s): void
    {
        $right = self::W - self::M;
        $left = self::M + 290;
        $bottom = 178;
        $this->rect(self::M, $bottom, self::W - 2 * self::M, 66, 0.6);
        $rows = [
            ['Subtotal: $', self::money((string)$s['importe_total']), false],
            ['Importe Otros Tributos: $', '0,00', false],
            ['Importe Total: $', self::money((string)$s['importe_total']), true],
        ];
        $y = $bottom + 48;
        foreach ($rows as [$label, $value, $bold]) {
            $this->textRight($right - 100, $y, 9, $label, true);
            $this->textRight($right - 10, $y, $bold ? 11 : 9, $value, true);
            $y -= 18;
        }
        $this->text(self::M + 10, $bottom + 48, 8, 'Moneda: Pesos argentinos', false);
        if (!empty($s['medio_pago'])) {
            $this->text(self::M + 10, $bottom + 34, 8, 'Medio de pago informado: ' . $s['medio_pago'], false);
        }
        unset($left);
    }

    private function footer(array $s, array $a, int $page, int $pages): void
    {
        $e = $s['emisor'];
        $r = $s['receptor'];
        $qrUrl = FiscalQr::urlArca([
            'fecha' => (string)$a['fecha'],
            'cuit' => (int)$e['cuit'],
            'ptoVta' => (int)$e['punto_venta'],
            'tipoCmp' => (int)$s['cbte_tipo'],
            'nroCmp' => (int)$a['numero'],
            'importe' => (float)$s['importe_total'],
            'tipoDocRec' => (int)$r['doc_tipo'],
            'nroDocRec' => (int)$r['doc_nro'],
            'codAut' => (int)$a['cae'],
        ]);
        $matrix = FiscalQr::matrix($qrUrl);
        $size = 96.0;
        $x0 = self::M + 4;
        $y0 = 64.0;
        $module = $size / count($matrix);
        $this->ops[] = '0 0 0 rg';
        foreach ($matrix as $row => $cells) {
            foreach ($cells as $col => $dark) {
                if (!$dark) continue;
                $this->ops[] = sprintf(
                    '%s %s %s %s re f',
                    self::n($x0 + $col * $module),
                    self::n($y0 + $size - ($row + 1) * $module),
                    self::n($module + 0.02),
                    self::n($module + 0.02)
                );
            }
        }
        $textX = $x0 + $size + 14;
        $this->text($textX, $y0 + 70, 11, 'Comprobante Autorizado', true);
        $this->text($textX, $y0 + 56, 7.5, 'Consulte la validez de este comprobante escaneando el código QR.');
        $right = self::W - self::M;
        $this->textRight($right - 10, $y0 + 70, 10, 'CAE N°: ' . $a['cae'], true);
        $this->textRight($right - 10, $y0 + 56, 10, 'Fecha de Vto. de CAE: ' . self::date((string)$a['cae_vto']), true);
        $this->textCenter(self::W / 2, 34, 7.5, "Pág. {$page}/{$pages}");
    }

    private function watermark(): void
    {
        $this->ops[] = '0.8 0 0 rg';
        $this->textCenter(self::W / 2, 440, 22, 'DOCUMENTO DE PRUEBA - SIN VALIDEZ FISCAL', true, '0.8 0 0');
        $this->textCenter(self::W / 2, 300, 12, 'Generado por el entorno de testing (MOCK). No fue emitido ante ARCA.', true, '0.8 0 0');
    }

    // ------------------------------------------------------------- helpers

    /** @return array{0:string,1:string} */
    private static function priceAndDiscount(array $line): array
    {
        $amount = (float)$line['importe'];
        $base = isset($line['monto_base']) ? (float)$line['monto_base'] : 0.0;
        $pct = isset($line['porcentaje_descuento']) ? (float)$line['porcentaje_descuento'] : 0.0;
        // La bonificación sólo se expresa cuando reproduce exactamente el importe cobrado.
        if ($pct > 0 && $base > 0 && abs(round($base * (1 - $pct / 100), 2) - $amount) < 0.005) {
            return [number_format($base, 2, '.', ''), number_format($pct, 2, '.', '')];
        }
        return [number_format($amount, 2, '.', ''), '0.00'];
    }

    private function labelValue(float $x, float $y, string $label, string $value, float $maxWidth): float
    {
        $labelWidth = self::width($label, 8, true);
        $this->text($x, $y, 8, $label, true);
        $rows = $this->wrap($value, 8, false, max(40, $maxWidth - $labelWidth));
        foreach ($rows as $index => $row) {
            $this->text($x + $labelWidth, $y - $index * 10, 8, $row);
        }
        return $y - 10 * max(1, count($rows)) - 2;
    }

    private function inlinePair(float $x, float $y, string $label, string $value): float
    {
        $this->text($x, $y, 8, $label, true);
        $x += self::width($label, 8, true);
        $this->text($x, $y, 8, $value);
        return $x + self::width($value, 8, false);
    }

    /** @return string[] */
    private function wrap(string $text, float $size, bool $bold, float $maxWidth): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $rows = [];
        $current = '';
        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($current !== '' && self::width($candidate, $size, $bold) > $maxWidth) {
                $rows[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }
        if ($current !== '' || $rows === []) $rows[] = $current;
        return $rows;
    }

    private function alignedText(float $x, float $width, float $y, float $size, string $text, string $align, bool $bold = false): void
    {
        match ($align) {
            'R' => $this->textRight($x + $width - 4, $y, $size, $text, $bold),
            'C' => $this->textCenter($x + $width / 2, $y, $size, $text, $bold),
            default => $this->text($x + 4, $y, $size, $text, $bold),
        };
    }

    private function text(float $x, float $y, float $size, string $text, bool $bold = false, string $color = '0 0 0'): void
    {
        $this->ops[] = sprintf(
            'BT %s rg /%s %s Tf %s %s Td (%s) Tj ET',
            $color,
            $bold ? 'F2' : 'F1',
            self::n($size),
            self::n($x),
            self::n($y),
            self::escape(self::encode($text))
        );
    }

    private function textRight(float $x, float $y, float $size, string $text, bool $bold = false): void
    {
        $this->text($x - self::width($text, $size, $bold), $y, $size, $text, $bold);
    }

    private function textCenter(float $x, float $y, float $size, string $text, bool $bold = false, string $color = '0 0 0'): void
    {
        $this->text($x - self::width($text, $size, $bold) / 2, $y, $size, $text, $bold, $color);
    }

    private function rect(float $x, float $y, float $w, float $h, float $lineWidth): void
    {
        $this->ops[] = sprintf('0 0 0 RG %s w %s %s %s %s re S', self::n($lineWidth), self::n($x), self::n($y), self::n($w), self::n($h));
    }

    private function fillRect(float $x, float $y, float $w, float $h, float $gray): void
    {
        $this->ops[] = sprintf('%s g %s %s %s %s re f 0 g', self::n($gray), self::n($x), self::n($y), self::n($w), self::n($h));
    }

    private function line(float $x1, float $y1, float $x2, float $y2, float $lineWidth): void
    {
        $this->ops[] = sprintf('0 0 0 RG %s w %s %s m %s %s l S', self::n($lineWidth), self::n($x1), self::n($y1), self::n($x2), self::n($y2));
    }

    public static function width(string $text, float $size, bool $bold): float
    {
        $table = $bold ? FiscalPdfMetricas::HELVETICA_BOLD : FiscalPdfMetricas::HELVETICA;
        $encoded = self::encode($text);
        $sum = 0;
        $length = strlen($encoded);
        for ($i = 0; $i < $length; $i++) $sum += $table[ord($encoded[$i])] ?? 556;
        return $sum * $size / 1000;
    }

    private static function encode(string $text): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text) ?? '';
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        return $converted === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '' : $converted;
    }

    private static function escape(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }

    private static function n(float $value): string
    {
        $formatted = number_format($value, 2, '.', '');
        return str_contains($formatted, '.') ? rtrim(rtrim($formatted, '0'), '.') : $formatted;
    }

    public static function money(string $amount): string
    {
        return number_format((float)$amount, 2, ',', '.');
    }

    private static function number(string $value): string
    {
        return number_format((float)$value, 2, ',', '.');
    }

    public static function date(string $iso): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m)) return $iso;
        return "{$m[3]}/{$m[2]}/{$m[1]}";
    }

    private static function cuit(string $cuit): string
    {
        return preg_match('/^(\d{2})(\d{8})(\d)$/', $cuit, $m) ? "{$m[1]}-{$m[2]}-{$m[3]}" : $cuit;
    }

    // -------------------------------------------------------------- output

    private function output(array $s, array $a): string
    {
        $pageCount = count($this->pages);
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $firstPage = 6;
        for ($i = 0; $i < $pageCount; $i++) $kids[] = ($firstPage + $i * 2) . ' 0 R';
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pageCount . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $title = sprintf(
            '%s %05d-%08d',
            (int)$s['cbte_tipo'] === 13 ? 'Nota de Credito C' : 'Factura C',
            (int)$s['emisor']['punto_venta'],
            (int)$a['numero']
        );
        $objects[5] = '<< /Title (' . self::escape($title) . ') /Producer (RH Negativo - Facturacion electronica) >>';
        foreach ($this->pages as $index => $ops) {
            $pageId = $firstPage + $index * 2;
            $contentId = $pageId + 1;
            $content = implode("\n", $ops);
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::n(self::W) . ' ' . self::n(self::H) . ']'
                . ' /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $contentId . ' 0 R >>';
            $compressed = gzcompress($content, 9);
            $objects[$contentId] = '<< /Length ' . strlen($compressed) . ' /Filter /FlateDecode >>' . "\nstream\n" . $compressed . "\nendstream";
        }
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $max = max(array_keys($objects));
        $pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $pdf .= isset($offsets[$i]) ? sprintf("%010d 00000 n \n", $offsets[$i]) : "0000000000 65535 f \n";
        }
        $pdf .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
        return $pdf;
    }

    /** Validación estructural mínima de un PDF generado o descargado. */
    public static function isValidPdf(string $bytes): bool
    {
        return strlen($bytes) > 400
            && str_starts_with($bytes, '%PDF-1.')
            && str_ends_with(rtrim($bytes), '%%EOF')
            && str_contains($bytes, '/Type /Catalog')
            && preg_match('/startxref\s+\d+\s+%%EOF\s*$/', $bytes) === 1;
    }
}
