<?php
declare(strict_types=1);

class LogoVectorizerService
{
    /**
     * Limpia opcionalmente el fondo, vectoriza la imagen a SVG con VTracer
     * y extrae la paleta de colores dominante en formato hexadecimal.
     *
     * @param string      $inputPath     Ruta del archivo de entrada (PNG, JPG, JPEG, WebP).
     * @param string      $svgPath       Ruta donde se guardará el archivo .svg resultante.
     * @param string|null $outputPngPath Ruta opcional para guardar el PNG sin fondo.
     * @param array       $options       Opciones: remove_bg, bg_tolerance, filter_speckle, color_precision, corner_threshold.
     *
     * @return array{success: bool, error?: string, palette_hex: string[], svg_path: string, png_path: ?string, used_vtracer: bool}
     */
    public function vectorize(
        string $inputPath,
        string $svgPath,
        ?string $outputPngPath = null,
        array $options = []
    ): array {
        if (!is_file($inputPath)) {
            return [
                'success'      => false,
                'error'        => 'No se encontró la imagen de entrada para vectorizar.',
                'palette_hex'  => [],
                'svg_path'     => $svgPath,
                'png_path'     => $outputPngPath,
                'used_vtracer' => false,
            ];
        }

        $removeBg        = (bool)($options['remove_bg'] ?? true);
        $bgTolerance     = (int)($options['bg_tolerance'] ?? 32);
        $filterSpeckle   = (int)($options['filter_speckle'] ?? 4);
        $colorPrecision  = (int)($options['color_precision'] ?? 6);
        $cornerThreshold = (int)($options['corner_threshold'] ?? 60);

        $src = $this->loadImage($inputPath);
        if (!$src) {
            return [
                'success'      => false,
                'error'        => 'Formato de imagen no soportado o archivo dañado (GD no pudo leerlo).',
                'palette_hex'  => [],
                'svg_path'     => $svgPath,
                'png_path'     => $outputPngPath,
                'used_vtracer' => false,
            ];
        }

        $w = imagesx($src);
        $h = imagesy($src);

        // Convertir a truecolor con canal alfa habilitado
        $work = imagecreatetruecolor($w, $h);
        imagealphablending($work, false);
        imagesavealpha($work, true);
        $trans = imagecolorallocatealpha($work, 0, 0, 0, 127);
        imagefill($work, 0, 0, $trans);
        imagecopy($work, $src, 0, 0, 0, 0, $w, $h);
        imagedestroy($src);

        // Paso 1: Remover fondo conectado a los bordes (flood-fill BFS)
        if ($removeBg) {
            $this->removeBackgroundFromCorners($work, $w, $h, $bgTolerance);
        }

        // Guardar PNG procesado (o usar archivo temporal para VTracer)
        $tempPngToVectorize = $outputPngPath ?: (sys_get_temp_dir() . '/lv_' . uniqid('', true) . '.png');
        $pngDir = dirname($tempPngToVectorize);
        if (!is_dir($pngDir)) {
            @mkdir($pngDir, 0775, true);
        }

        if (!imagepng($work, $tempPngToVectorize, 6)) {
            imagedestroy($work);
            return [
                'success'      => false,
                'error'        => 'No se pudo guardar el PNG procesado sin fondo.',
                'palette_hex'  => [],
                'svg_path'     => $svgPath,
                'png_path'     => $outputPngPath,
                'used_vtracer' => false,
            ];
        }

        // Paso 2: Extraer paleta hexadecimal dominante
        $paletteHex = $this->extractPalette($work, $w, $h, 5);
        imagedestroy($work);

        // Paso 3: Vectorizar a SVG con VTracer (si está instalado en el sistema)
        $svgDir = dirname($svgPath);
        if (!is_dir($svgDir)) {
            @mkdir($svgDir, 0775, true);
        }

        $usedVTracer = $this->runVTracer(
            $tempPngToVectorize,
            $svgPath,
            $filterSpeckle,
            $colorPrecision,
            $cornerThreshold
        );

        // Si VTracer no está instalado o falló, generar SVG contenedor con el PNG en base64
        if (!$usedVTracer || !is_file($svgPath) || filesize($svgPath) === 0) {
            $this->writeFallbackSvg($tempPngToVectorize, $svgPath, $w, $h);
        }

        // Eliminar temporal si no se pidió outputPngPath
        if ($outputPngPath === null && is_file($tempPngToVectorize)) {
            @unlink($tempPngToVectorize);
        }

        return [
            'success'      => true,
            'palette_hex'  => $paletteHex,
            'svg_path'     => $svgPath,
            'png_path'     => $outputPngPath,
            'used_vtracer' => $usedVTracer,
        ];
    }

    /**
     * Carga PNG, JPG, JPEG o WebP usando GD.
     */
    private function loadImage(string $path)
    {
        $info = @getimagesize($path);
        if (!$info || empty($info['mime'])) {
            return null;
        }

        return match ($info['mime']) {
            'image/png'  => @imagecreatefrompng($path),
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null,
            default      => null,
        };
    }

    /**
     * Elimina el fondo conectado a las 4 esquinas usando flood-fill (preserva blancos internos).
     */
    private function removeBackgroundFromCorners($img, int $w, int $h, int $tolerance): void
    {
        $cornerRgb = imagecolorat($img, 0, 0);
        $bgA = ($cornerRgb >> 24) & 0x7F;
        if ($bgA >= 115) {
            // Ya tiene fondo transparente en la esquina
            return;
        }

        $bgR = ($cornerRgb >> 16) & 0xFF;
        $bgG = ($cornerRgb >> 8) & 0xFF;
        $bgB = $cornerRgb & 0xFF;

        $trans = imagecolorallocatealpha($img, 0, 0, 0, 127);
        $tolSq = $tolerance * $tolerance * 3;

        $visited = array_fill(0, $w * $h, false);
        $queue = new SplQueue();

        // Semillas en los 4 bordes
        $seeds = [
            [0, 0],
            [$w - 1, 0],
            [0, $h - 1],
            [$w - 1, $h - 1],
        ];
        foreach ($seeds as [$sx, $sy]) {
            $idx = $sy * $w + $sx;
            if (!$visited[$idx]) {
                $visited[$idx] = true;
                $queue->enqueue([$sx, $sy]);
            }
        }

        while (!$queue->isEmpty()) {
            [$x, $y] = $queue->dequeue();
            $rgba = imagecolorat($img, $x, $y);
            $a = ($rgba >> 24) & 0x7F;
            if ($a >= 120) {
                continue;
            }

            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;

            $dr = $r - $bgR;
            $dg = $g - $bgG;
            $db = $b - $bgB;
            $distSq = ($dr * $dr) + ($dg * $dg) + ($db * $db);

            if ($distSq <= $tolSq) {
                imagesetpixel($img, $x, $y, $trans);

                if ($x > 0 && !$visited[$y * $w + ($x - 1)]) {
                    $visited[$y * $w + ($x - 1)] = true;
                    $queue->enqueue([$x - 1, $y]);
                }
                if ($x + 1 < $w && !$visited[$y * $w + ($x + 1)]) {
                    $visited[$y * $w + ($x + 1)] = true;
                    $queue->enqueue([$x + 1, $y]);
                }
                if ($y > 0 && !$visited[($y - 1) * $w + $x]) {
                    $visited[($y - 1) * $w + $x] = true;
                    $queue->enqueue([$x, $y - 1]);
                }
                if ($y + 1 < $h && !$visited[($y + 1) * $w + $x]) {
                    $visited[($y + 1) * $w + $x] = true;
                    $queue->enqueue([$x, $y + 1]);
                }
            }
        }
    }

    /**
     * Extrae los colores hexadecimales más frecuentes (ignorando transparencias).
     *
     * @return string[]
     */
    private function extractPalette($img, int $w, int $h, int $limit = 5): array
    {
        $buckets = [];
        $stepX = max(1, (int)floor($w / 120));
        $stepY = max(1, (int)floor($h / 120));

        for ($y = 0; $y < $h; $y += $stepY) {
            for ($x = 0; $x < $w; $x += $stepX) {
                $rgba = imagecolorat($img, $x, $y);
                $a = ($rgba >> 24) & 0x7F;
                if ($a >= 100) {
                    continue;
                }

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                // Agrupar colores similares (cuantización de 16)
                $qr = (int)(round($r / 16) * 16);
                $qg = (int)(round($g / 16) * 16);
                $qb = (int)(round($b / 16) * 16);

                $qr = min(255, $qr);
                $qg = min(255, $qg);
                $qb = min(255, $qb);

                $hex = sprintf('#%02X%02X%02X', $qr, $qg, $qb);
                $buckets[$hex] = ($buckets[$hex] ?? 0) + 1;
            }
        }

        arsort($buckets);
        $palette = array_slice(array_keys($buckets), 0, $limit);

        if (empty($palette)) {
            return ['#F97316', '#1D1D1F', '#F59E0B', '#F5F5F7'];
        }

        return $palette;
    }

    /**
     * Ejecuta el binario CLI de VTracer si está disponible en el servidor.
     */
    private function runVTracer(
        string $inputPng,
        string $outputSvg,
        int $filterSpeckle,
        int $colorPrecision,
        int $cornerThreshold
    ): bool {
        if (!function_exists('exec')) {
            return false;
        }

        $bin = $this->findVTracerBinary();
        if ($bin === null) {
            return false;
        }

        $cmd = sprintf(
            '%s --input %s --output %s --colormode color --hierarchical stacked --mode spline --filter_speckle %d --color_precision %d --corner_threshold %d 2>&1',
            escapeshellcmd($bin),
            escapeshellarg($inputPng),
            escapeshellarg($outputSvg),
            max(0, min(128, $filterSpeckle)),
            max(1, min(8, $colorPrecision)),
            max(0, min(180, $cornerThreshold))
        );

        $output = [];
        $exitCode = 1;
        @exec($cmd, $output, $exitCode);

        return $exitCode === 0 && is_file($outputSvg) && filesize($outputSvg) > 0;
    }

    /**
     * Busca la ruta del ejecutable vtracer en el sistema.
     */
    private function findVTracerBinary(): ?string
    {
        $candidates = [
            '/usr/local/bin/vtracer',
            '/usr/bin/vtracer',
            'vtracer',
        ];

        foreach ($candidates as $cand) {
            if ($cand === 'vtracer') {
                $which = trim((string)@shell_exec('which vtracer 2>/dev/null'));
                if ($which !== '' && is_file($which) && is_executable($which)) {
                    return $which;
                }
            } elseif (is_file($cand) && is_executable($cand)) {
                return $cand;
            }
        }

        return null;
    }

    /**
     * Fallback limpio si VTracer no está instalado: envuelve el PNG en un SVG válido.
     */
    private function writeFallbackSvg(string $pngPath, string $svgPath, int $w, int $h): void
    {
        $data = @file_get_contents($pngPath);
        if ($data === false) {
            return;
        }

        $b64 = base64_encode($data);
        $svg = <<<SVG
<?xml version="1.0" encoding="UTF-8"?>
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {$w} {$h}" width="{$w}" height="{$h}">
  <image href="data:image/png;base64,{$b64}" width="{$w}" height="{$h}" />
</svg>
SVG;
        @file_put_contents($svgPath, $svg);
    }
}