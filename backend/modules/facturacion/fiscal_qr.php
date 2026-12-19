<?php
declare(strict_types=1);

/**
 * Codificador QR (ISO/IEC 18004) en modo byte, sin dependencias externas.
 * Implementación basada en el algoritmo de referencia de Project Nayuki (MIT).
 * Se usa exclusivamente para el QR fiscal de ARCA (RG 4892/2020).
 */
final class FiscalQr
{
    // Índice 0 = nivel L, 1 = nivel M. Versiones 0..40 (0 no se usa).
    private const ECC_CODEWORDS_PER_BLOCK = [
        [-1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
    ];
    private const NUM_ERROR_CORRECTION_BLOCKS = [
        [-1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
        [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
    ];
    private const FORMAT_BITS = [1, 0]; // L = 01, M = 00

    private int $size;
    /** @var array<int,array<int,bool>> */
    private array $modules = [];
    /** @var array<int,array<int,bool>> */
    private array $isFunction = [];

    private function __construct(private readonly int $version, private readonly int $ecl)
    {
        $this->size = $version * 4 + 17;
        for ($y = 0; $y < $this->size; $y++) {
            $this->modules[$y] = array_fill(0, $this->size, false);
            $this->isFunction[$y] = array_fill(0, $this->size, false);
        }
    }

    /**
     * Genera la matriz de módulos (true = oscuro) con corrección de errores M.
     * @return array<int,array<int,bool>>
     */
    public static function matrix(string $data, bool $mediumEcc = true): array
    {
        $ecl = $mediumEcc ? 1 : 0;
        $bytes = array_values(unpack('C*', $data) ?: []);
        $version = 0;
        for ($v = 1; $v <= 40; $v++) {
            $countBits = $v <= 9 ? 8 : 16;
            $needed = 4 + $countBits + 8 * count($bytes);
            if ($needed <= self::numDataCodewords($v, $ecl) * 8) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) throw new InvalidArgumentException('Datos demasiado extensos para un código QR.');

        $bits = [];
        $append = static function (int $value, int $length) use (&$bits): void {
            for ($i = $length - 1; $i >= 0; $i--) $bits[] = ($value >> $i) & 1;
        };
        $append(0b0100, 4);
        $append(count($bytes), $version <= 9 ? 8 : 16);
        foreach ($bytes as $byte) $append($byte, 8);

        $capacity = self::numDataCodewords($version, $ecl) * 8;
        $append(0, min(4, $capacity - count($bits)));
        $append(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $capacity; $pad ^= 0xEC ^ 0x11) $append($pad, 8);

        $codewords = array_fill(0, intdiv(count($bits), 8), 0);
        foreach ($bits as $i => $bit) $codewords[$i >> 3] |= $bit << (7 - ($i & 7));

        $qr = new self($version, $ecl);
        $qr->drawFunctionPatterns();
        $all = $qr->addEccAndInterleave($codewords);
        $qr->drawCodewords($all);

        $bestMask = 0;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $qr->applyMask($mask);
            $qr->drawFormatBits($mask);
            $penalty = $qr->penalty();
            if ($penalty < $bestPenalty) {
                $bestMask = $mask;
                $bestPenalty = $penalty;
            }
            $qr->applyMask($mask); // XOR: deshace la máscara.
        }
        $qr->applyMask($bestMask);
        $qr->drawFormatBits($bestMask);
        return $qr->modules;
    }

    private static function numRawDataModules(int $ver): int
    {
        $result = (16 * $ver + 128) * $ver + 64;
        if ($ver >= 2) {
            $numAlign = intdiv($ver, 7) + 2;
            $result -= (25 * $numAlign - 10) * $numAlign - 55;
            if ($ver >= 7) $result -= 36;
        }
        return $result;
    }

    private static function numDataCodewords(int $ver, int $ecl): int
    {
        return intdiv(self::numRawDataModules($ver), 8)
            - self::ECC_CODEWORDS_PER_BLOCK[$ecl][$ver] * self::NUM_ERROR_CORRECTION_BLOCKS[$ecl][$ver];
    }

    private function setFunction(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    private function drawFunctionPatterns(): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->setFunction(6, $i, $i % 2 === 0);
            $this->setFunction($i, 6, $i % 2 === 0);
        }
        $this->drawFinder(3, 3);
        $this->drawFinder($this->size - 4, 3);
        $this->drawFinder(3, $this->size - 4);

        $positions = $this->alignmentPositions();
        $count = count($positions);
        for ($i = 0; $i < $count; $i++) {
            for ($j = 0; $j < $count; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $count - 1) || ($i === $count - 1 && $j === 0)) continue;
                $this->drawAlignment($positions[$i], $positions[$j]);
            }
        }
        $this->drawFormatBits(0);
        $this->drawVersion();
    }

    private function drawFinder(int $x, int $y): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $dist = max(abs($dx), abs($dy));
                $xx = $x + $dx;
                $yy = $y + $dy;
                if ($xx >= 0 && $xx < $this->size && $yy >= 0 && $yy < $this->size) {
                    $this->setFunction($xx, $yy, $dist !== 2 && $dist !== 4);
                }
            }
        }
    }

    private function drawAlignment(int $x, int $y): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $this->setFunction($x + $dx, $y + $dy, max(abs($dx), abs($dy)) !== 1);
            }
        }
    }

    /** @return int[] */
    private function alignmentPositions(): array
    {
        if ($this->version === 1) return [];
        $numAlign = intdiv($this->version, 7) + 2;
        $step = intdiv($this->version * 4 + $numAlign * 2 + 1, $numAlign * 2 - 2) * 2;
        $result = [];
        for ($i = 0; $i < $numAlign - 1; $i++) $result[] = $this->size - 7 - $i * $step;
        $result[] = 6;
        return array_reverse($result);
    }

    private function drawFormatBits(int $mask): void
    {
        $data = (self::FORMAT_BITS[$this->ecl] << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = static fn(int $i): bool => (($bits >> $i) & 1) === 1;

        for ($i = 0; $i <= 5; $i++) $this->setFunction(8, $i, $bit($i));
        $this->setFunction(8, 7, $bit(6));
        $this->setFunction(8, 8, $bit(7));
        $this->setFunction(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) $this->setFunction(14 - $i, 8, $bit($i));

        for ($i = 0; $i < 8; $i++) $this->setFunction($this->size - 1 - $i, 8, $bit($i));
        for ($i = 8; $i < 15; $i++) $this->setFunction(8, $this->size - 15 + $i, $bit($i));
        $this->setFunction(8, $this->size - 8, true);
    }

    private function drawVersion(): void
    {
        if ($this->version < 7) return;
        $rem = $this->version;
        for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        $bits = ($this->version << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $dark = (($bits >> $i) & 1) === 1;
            $a = $this->size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $this->setFunction($a, $b, $dark);
            $this->setFunction($b, $a, $dark);
        }
    }

    /** @return int[] */
    private function addEccAndInterleave(array $data): array
    {
        $numBlocks = self::NUM_ERROR_CORRECTION_BLOCKS[$this->ecl][$this->version];
        $blockEccLen = self::ECC_CODEWORDS_PER_BLOCK[$this->ecl][$this->version];
        $rawCodewords = intdiv(self::numRawDataModules($this->version), 8);
        $numShortBlocks = $numBlocks - $rawCodewords % $numBlocks;
        $shortBlockLen = intdiv($rawCodewords, $numBlocks);

        $divisor = self::rsDivisor($blockEccLen);
        $blocks = [];
        $k = 0;
        for ($i = 0; $i < $numBlocks; $i++) {
            $len = $shortBlockLen - $blockEccLen + ($i < $numShortBlocks ? 0 : 1);
            $dat = array_slice($data, $k, $len);
            $k += $len;
            $ecc = self::rsRemainder($dat, $divisor);
            if ($i < $numShortBlocks) $dat[] = 0;
            $blocks[] = array_merge($dat, $ecc);
        }
        $result = [];
        $blockLen = count($blocks[0]);
        for ($i = 0; $i < $blockLen; $i++) {
            foreach ($blocks as $j => $block) {
                if ($i !== $shortBlockLen - $blockEccLen || $j >= $numShortBlocks) $result[] = $block[$i];
            }
        }
        return $result;
    }

    private static function rsDivisor(int $degree): array
    {
        $result = array_fill(0, $degree - 1, 0);
        $result[] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::gfMultiply($result[$j], $root);
                if ($j + 1 < $degree) $result[$j] ^= $result[$j + 1];
            }
            $root = self::gfMultiply($root, 0x02);
        }
        return $result;
    }

    private static function rsRemainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coef) $result[$i] ^= self::gfMultiply($coef, $factor);
        }
        return $result;
    }

    private static function gfMultiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z & 0xFF;
    }

    private function drawCodewords(array $data): void
    {
        $i = 0;
        $total = count($data) * 8;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) $right = 5;
            for ($vert = 0; $vert < $this->size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $this->size - 1 - $vert : $vert;
                    if (!$this->isFunction[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($data[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    default => ((($x + $y) % 2) + ($x * $y) % 3) % 2 === 0,
                };
                if (!$this->isFunction[$y][$x] && $invert) $this->modules[$y][$x] = !$this->modules[$y][$x];
            }
        }
    }

    /** Penalización estándar simplificada (reglas 1, 2, 3 y 4). */
    private function penalty(): int
    {
        $n = $this->size;
        $m = $this->modules;
        $result = 0;
        for ($pass = 0; $pass < 2; $pass++) {
            for ($a = 0; $a < $n; $a++) {
                $runColor = null;
                $runLength = 0;
                $line = [];
                for ($b = 0; $b < $n; $b++) {
                    $value = $pass === 0 ? $m[$a][$b] : $m[$b][$a];
                    $line[] = $value;
                    if ($value === $runColor) {
                        $runLength++;
                        if ($runLength === 5) $result += 3;
                        elseif ($runLength > 5) $result++;
                    } else {
                        $runColor = $value;
                        $runLength = 1;
                    }
                }
                $text = implode('', array_map(static fn(bool $v): string => $v ? '1' : '0', $line));
                $result += 40 * (substr_count($text, '10111010000') + substr_count($text, '00001011101'));
            }
        }
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $c = $m[$y][$x];
                if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) $result += 3;
            }
        }
        $dark = 0;
        foreach ($m as $row) foreach ($row as $cell) if ($cell) $dark++;
        $total = $n * $n;
        $k = intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1;
        return $result + max(0, $k) * 10;
    }

    /** URL del QR fiscal según especificación de ARCA. */
    public static function urlArca(array $datos): string
    {
        $payload = [
            'ver' => 1,
            'fecha' => (string)$datos['fecha'],
            'cuit' => (int)$datos['cuit'],
            'ptoVta' => (int)$datos['ptoVta'],
            'tipoCmp' => (int)$datos['tipoCmp'],
            'nroCmp' => (int)$datos['nroCmp'],
            'importe' => round((float)$datos['importe'], 2),
            'moneda' => 'PES',
            'ctz' => 1,
            'tipoDocRec' => (int)$datos['tipoDocRec'],
            'nroDocRec' => (int)$datos['nroDocRec'],
            'tipoCodAut' => 'E',
            'codAut' => (int)$datos['codAut'],
        ];
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        return 'https://www.arca.gob.ar/fe/qr/?p=' . base64_encode((string)$json);
    }
}
