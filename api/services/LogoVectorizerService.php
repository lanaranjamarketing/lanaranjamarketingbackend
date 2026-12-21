<?php
declare(strict_types=1);

class LogoVectorizerService
{
    private string $vtracerBin;
    private int $minDimension;
    private int $maxDimension;

    public function __construct(
        string $vtracerBin = '/usr/local/bin/vtracer',
        int $minDimension = 512,
        int $maxDimension = 1800
    ) {
        $this->vtracerBin = $vtracerBin;
        $this->minDimension = $minDimension;
        $this->maxDimension = $maxDimension;
    }

    /**
     * Vectoriza un logo (PNG, JPG o WebP) a SVG a color usando VTracer
     * y extrae la paleta de colores dominantes en formato hexadecimal.
     *
     * @param string $inputPath          Ruta absoluta del archivo original subido
     * @param string $outputSvgPath      Ruta absoluta donde se guardará el archivo .svg final
     * @param string|null $outputPngPath Ruta opcional para guardar el PNG sin fondo pre-procesado
     * @param array<string, mixed> $options Opciones configurables para VTracer
     * @return array<string, mixed>
     */
    public function vectorize(
        string $inputPath,
        string $outputSvgPath,
        ?string $outputPngPath = null,
        array $options = []
    ): array {
        $tempFiles = [];

        try {
            if (!is_file($inputPath) || !is_readable($inputPath)) {
                return $this->errorResponse('El archivo de imagen de entrada no existe o no es legible.');
            }

            if (!extension_loaded('gd')) {
                return $this->errorResponse('La extensión GD de PHP no está instalada o habilitada.');
            }

            if (!is_executable($this->vtracerBin)) {
                return $this->errorResponse("No se encontró el binario ejecutable de VTracer en {$this->vtracerBin}.");
            }

            $outputDir = dirname($outputSvgPath);
            if (!is_dir($outputDir) && !@mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
                return $this->errorResponse("No se pudo crear el directorio de salida: {$outputDir}");
            }

            // 1. Pre-procesamiento con GD: conservar transparencia, limpiar fondo sólido y normalizar tamaño
            $tempPreprocessedPng = $outputPngPath
                ?? ($outputDir . '/tmp_vtracer_' . uniqid('', true) . '.png');

            if ($outputPngPath === null) {
                $tempFiles[] = $tempPreprocessedPng;
            }

            $tolerance = isset($options['bg_tolerance']) ? (int)$options['bg_tolerance'] : 38;
            $removeBg = isset($options['remove_bg']) ? (bool)$options['remove_bg'] : true;

            $prepOk = $this->preprocessImage($inputPath, $tempPreprocessedPng, $removeBg, $tolerance);
            if (!$prepOk) {
                return $this->errorResponse('No se pudo pre-procesar la imagen. Verifica que sea PNG, JPG o WebP válido.');
            }

            // 2. Parámetros optimizados de VTracer para logotipos a color (con guiones medios)
            $filterSpeckle   = isset($options['filter_speckle']) ? max(0, (int)$options['filter_speckle']) : 4;
            $colorPrecision  = isset($options['color_precision']) ? max(1, min(8, (int)$options['color_precision'])) : 6;
            $cornerThreshold = isset($options['corner_threshold']) ? max(0, min(180, (int)$options['corner_threshold'])) : 60;

            $cmd = sprintf(
                '%s --input %s --output %s --mode spline --filter-speckle %d --color-precision %d --corner-threshold %d 2>&1',
                escapeshellcmd($this->vtracerBin),
                escapeshellarg($tempPreprocessedPng),
                escapeshellarg($outputSvgPath),
                $filterSpeckle,
                $colorPrecision,
                $cornerThreshold
            );

            $cmdOutput = [];
            $exitCode = 0;
            @exec($cmd, $cmdOutput, $exitCode);

            if ($exitCode !== 0 || !is_file($outputSvgPath) || filesize($outputSvgPath) === 0) {
                $detail = implode(' | ', $cmdOutput);
                $this->cleanupFiles(array_merge($tempFiles, [$outputSvgPath]));
                return $this->errorResponse(
                    'VTracer falló al vectorizar la imagen.' . ($detail !== '' ? " Detalle: {$detail}" : '')
                );
            }

            $svgContent = (string)@file_get_contents($outputSvgPath);

            // 3. Extracción de paleta de colores dominantes (priorizando colores saturados, sin grises)
            $paletteHex = $this->extractPaletteFromSvg($svgContent, 6);
            if (count($paletteHex) < 4) {
                $paletteFromImg = $this->extractPaletteFromPng($tempPreprocessedPng, 6);
                $paletteHex = array_values(array_unique(array_merge($paletteHex, $paletteFromImg)));
                $paletteHex = array_slice($paletteHex, 0, 6);
            }

            // 4. Limpieza de archivos temporales (si el PNG no se pidió conservar)
            $this->cleanupFiles($tempFiles);

            return [
                'success'            => true,
                'svg_path'           => $outputSvgPath,
                'svg_content'        => $svgContent,
                'processed_png_path' => ($outputPngPath !== null && is_file($outputPngPath)) ? $outputPngPath : null,
                'palette_hex'        => $paletteHex,
                'error'              => null,
            ];
        } catch (Throwable $e) {
            $this->cleanupFiles($tempFiles);
            return $this->errorResponse('Excepción durante la vectorización: ' . $e->getMessage());
        }
    }

    /**
     * Carga PNG/JPG/WebP, conserva transparencia, elimina fondo sólido opcional
     * y redimensiona suavemente si la imagen es demasiado pequeña o muy grande.
     */
    private function preprocessImage(
        string $sourcePath,
        string $destPngPath,
        bool $removeBackground = true,
        int $tolerance = 38
    ): bool {
        $info = @getimagesize($sourcePath);
        if ($info === false) {
            return false;
        }

        $mime = (string)($info['mime'] ?? '');
        $src = match ($mime) {
            'image/png'  => @imagecreatefrompng($sourcePath),
            'image/jpeg' => @imagecreatefromjpeg($sourcePath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false,
            default      => false,
        };

        if ($src === false) {
            return false;
        }

        $origW = imagesx($src);
        $origH = imagesy($src);

        // Convertir a TrueColor con canal alfa preservado
        $work = imagecreatetruecolor($origW, $origH);
        imagealphablending($work, false);
        imagesavealpha($work, true);
        $transparent = imagecolorallocatealpha($work, 0, 0, 0, 127);
        imagefill($work, 0, 0, $transparent);
        imagecopy($work, $src, 0, 0, 0, 0, $origW, $origH);
        imagedestroy($src);

        // Eliminar fondo sólido muestreado desde las 4 esquinas (si no es ya transparente)
        if ($removeBackground && $origW > 2 && $origH > 2) {
            $corners = [
                imagecolorat($work, 0, 0),
                imagecolorat($work, $origW - 1, 0),
                imagecolorat($work, 0, $origH - 1),
                imagecolorat($work, $origW - 1, $origH - 1),
            ];

            $bgR = 0;
            $bgG = 0;
            $bgB = 0;
            $opaqueCorners = 0;

            foreach ($corners as $c) {
                $a = ($c >> 24) & 0x7F;
                if ($a < 100) {
                    $bgR += ($c >> 16) & 0xFF;
                    $bgG += ($c >> 8) & 0xFF;
                    $bgB += $c & 0xFF;
                    $opaqueCorners++;
                }
            }

            if ($opaqueCorners >= 3) {
                $bgR = (int)round($bgR / $opaqueCorners);
                $bgG = (int)round($bgG / $opaqueCorners);
                $bgB = (int)round($bgB / $opaqueCorners);

                for ($y = 0; $y < $origH; $y++) {
                    for ($x = 0; $x < $origW; $x++) {
                        $rgba = imagecolorat($work, $x, $y);
                        $a = ($rgba >> 24) & 0x7F;
                        if ($a >= 120) {
                            continue;
                        }
                        $r = ($rgba >> 16) & 0xFF;
                        $g = ($rgba >> 8) & 0xFF;
                        $b = $rgba & 0xFF;

                        $dist = sqrt(
                            (($r - $bgR) ** 2) +
                            (($g - $bgG) ** 2) +
                            (($b - $bgB) ** 2)
                        );

                        if ($dist <= $tolerance) {
                            imagesetpixel($work, $x, $y, $transparent);
                        }
                    }
                }
            }
        }

        // Normalizar tamaño: upscale si es muy pequeña, downscale si es enorme
        $maxSide = max($origW, $origH);
        $scale = 1.0;
        if ($maxSide < $this->minDimension) {
            $scale = $this->minDimension / $maxSide;
        } elseif ($maxSide > $this->maxDimension) {
            $scale = $this->maxDimension / $maxSide;
        }

        $targetW = max(1, (int)round($origW * $scale));
        $targetH = max(1, (int)round($origH * $scale));
        $padding = (int)round(max($targetW, $targetH) * 0.04);

        $canvasW = $targetW + ($padding * 2);
        $canvasH = $targetH + ($padding * 2);

        $canvas = imagecreatetruecolor($canvasW, $canvasH);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $canvasTrans = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $canvasTrans);

        imagecopyresampled(
            $canvas,
            $work,
            $padding,
            $padding,
            0,
            0,
            $targetW,
            $targetH,
            $origW,
            $origH
        );
        imagedestroy($work);

        $saved = @imagepng($canvas, $destPngPath, 6);
        imagedestroy($canvas);

        return $saved;
    }

    /**
     * Extrae los colores hexadecimales dominantes priorizando tonos con saturación real
     * y descartando grises de antialiasing, blancos y sombras neutras.
     *
     * @return list<string>
     */
    private function extractPaletteFromSvg(string $svgContent, int $limit = 6): array
    {
        if ($svgContent === '') {
            return [];
        }

        $chromatic = [];
        $neutrals  = [];

        if (preg_match_all('/fill=["\']#([0-9a-fA-F]{6})["\']/', $svgContent, $matches)) {
            foreach ($matches[1] as $rawHex) {
                $hex = '#' . strtoupper($rawHex);
                $rgb = $this->hexToRgb($hex);
                if ($rgb === null) {
                    continue;
                }

                [$r, $g, $b] = $rgb;
                $max = max($r, $g, $b);
                $min = min($r, $g, $b);
                $sat = $max - $min; // 0 = gris puro
                $lum = (int)round(($r + $g + $b) / 3);

                // Ignorar blancos casi puros
                if ($lum > 240) {
                    continue;
                }

                if ($sat >= 35) {
                    $chromatic[$hex] = ($chromatic[$hex] ?? 0) + 1;
                } else {
                    $neutrals[$hex] = ($neutrals[$hex] ?? 0) + 1;
                }
            }
        }

        arsort($chromatic);
        arsort($neutrals);

        // Primero colores vibrantes, luego neutros si hacen falta para completar la paleta
        $ordered = array_merge(array_keys($chromatic), array_keys($neutrals));
        return $this->deduplicateCloseColors($ordered, $limit, 42.0);
    }

    /**
     * Respaldo desde el PNG procesado priorizando píxeles saturados (ignora grises de bordes).
     *
     * @return list<string>
     */
    private function extractPaletteFromPng(string $pngPath, int $limit = 6): array
    {
        $im = @imagecreatefrompng($pngPath);
        if ($im === false) {
            return [];
        }

        $w = imagesx($im);
        $h = imagesy($im);
        $step = max(1, (int)floor(max($w, $h) / 140));
        $chromatic = [];
        $neutrals  = [];

        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $rgba = imagecolorat($im, $x, $y);
                $a = ($rgba >> 24) & 0x7F;
                if ($a > 80) {
                    continue;
                }

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                $max = max($r, $g, $b);
                $min = min($r, $g, $b);
                $sat = $max - $min;
                $lum = (int)round(($r + $g + $b) / 3);

                if ($lum > 240) {
                    continue;
                }

                $rQ = min(255, (int)(round($r / 16) * 16));
                $gQ = min(255, (int)(round($g / 16) * 16));
                $bQ = min(255, (int)(round($b / 16) * 16));
                $hex = sprintf('#%02X%02X%02X', $rQ, $gQ, $bQ);

                if ($sat >= 35) {
                    $chromatic[$hex] = ($chromatic[$hex] ?? 0) + 1;
                } else {
                    $neutrals[$hex] = ($neutrals[$hex] ?? 0) + 1;
                }
            }
        }
        imagedestroy($im);

        arsort($chromatic);
        arsort($neutrals);

        $ordered = array_merge(array_keys($chromatic), array_keys($neutrals));
        return $this->deduplicateCloseColors($ordered, $limit, 45.0);
    }

    /**
     * Evita colores casi idénticos en la paleta final.
     *
     * @param list<string> $hexList
     * @return list<string>
     */
    private function deduplicateCloseColors(array $hexList, int $limit, float $minDistance): array
    {
        $result = [];

        foreach ($hexList as $hex) {
            $rgbA = $this->hexToRgb($hex);
            if ($rgbA === null) {
                continue;
            }

            $isDuplicate = false;
            foreach ($result as $existing) {
                $rgbB = $this->hexToRgb($existing);
                if ($rgbB === null) {
                    continue;
                }
                $dist = sqrt(
                    (($rgbA[0] - $rgbB[0]) ** 2) +
                    (($rgbA[1] - $rgbB[1]) ** 2) +
                    (($rgbA[2] - $rgbB[2]) ** 2)
                );
                if ($dist < $minDistance) {
                    $isDuplicate = true;
                    break;
                }
            }

            if (!$isDuplicate) {
                $result[] = $hex;
                if (count($result) >= $limit) {
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * @return array{0:int,1:int,2:int}|null
     */
    private function hexToRgb(string $hex): ?array
    {
        $clean = ltrim($hex, '#');
        if (strlen($clean) !== 6) {
            return null;
        }
        return [
            (int)hexdec(substr($clean, 0, 2)),
            (int)hexdec(substr($clean, 2, 2)),
            (int)hexdec(substr($clean, 4, 2)),
        ];
    }

    /**
     * @param list<string> $files
     */
    private function cleanupFiles(array $files): void
    {
        foreach ($files as $file) {
            if ($file !== '' && is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function errorResponse(string $message): array
    {
        return [
            'success'            => false,
            'svg_path'           => null,
            'svg_content'        => null,
            'processed_png_path' => null,
            'palette_hex'        => [],
            'error'              => $message,
        ];
    }
}