FROM php:8.3-apache

# 1. Instalar librerías de GD + ImageMagick (preprocesamiento/upscale) + Potrace (curvas de Bézier)
RUN apt-get update && apt-get install -y \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libfreetype6-dev \
    imagemagick \
    potrace \
    && rm -rf /var/lib/apt/lists/*

# 2. Configurar e instalar GD + extensiones PDO MySQL
RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) gd pdo pdo_mysql

# 3. Habilitar mod_rewrite y cabeceras en Apache
RUN a2enmod rewrite headers

# 4. Evitar advertencias de ServerName en el arranque de Apache
RUN echo "ServerName localhost" >> /etc/apache2/apache2.conf

# 5. Copiar los archivos PHP al servidor web
COPY . /var/www/html/

# 6. Permisos adecuados (incluyendo escritura para /uploads/logos)
RUN mkdir -p /var/www/html/uploads/logos \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 775 /var/www/html/uploads

EXPOSE 80
```[cite: 14]

---

### 2. Reemplazar `generarLogoVectorizadoSVG()` en `proyectos_api.php`
En tu **`proyectos_api.php`**, reemplaza **únicamente** la función `generarLogoVectorizadoSVG(...)` por esta versión. Hace exactamente los 5 pasos de tu algoritmo por código puro:
1. **Línea base + Padding:** Toma la imagen sin fondo y añade un margen limpio.
2. **Upscale y suavizado:** Escala a `2048px` con interpolación de alta calidad y filtro de mediana suave para eliminar bordes serrados y ruido de compresión.
3. **Separación por capas (colores puros):** Agrupa los colores dominantes reales del logo (ignorando degradados sucios alrededor de las letras) y genera una **máscara binaria (PBM)** pura para cada color (ej. Capa 1: corazón magenta, Capa 2: texto negro)[cite: 15].
4. **Vectorización con curvas de Bézier (Potrace):** Ejecuta `potrace` sobre cada capa con parámetros de suavizado (`-a 1.25` para curvas fluidas, `-t 12` para eliminar motas/píxeles sueltos y `-O 0.25` para simplificar nodos) generando `<path d="M... C...">`.
5. **Ensamblado y optimización SVG:** Une todas las capas en un único SVG limpio con `viewBox` exacto, cero `<rect>` y peso mínimo.

```php
function generarLogoVectorizadoSVG($pngPath, $svgPath, $maxColores = 4) {
    $tmpDir = dirname($svgPath) . '/tmp_' . uniqid();
    if (!@mkdir($tmpDir, 0775, true)) {
        return false;
    }

    $hasConvert = !empty(trim((string)shell_exec('which convert 2>/dev/null')));
    $hasPotrace = !empty(trim((string)shell_exec('which potrace 2>/dev/null')));

    // Si ImageMagick + Potrace están instalados (recomendado), ejecutamos trazado real Bézier
    if ($hasConvert && $hasPotrace) {
        $upscaled = $tmpDir . '/upscaled.png';

        // Paso 1 y 2: Padding + Upscale a 2048px + Suavizado ligero preservando bordes duros
        $cmdPrep = sprintf(
            'convert %s -bordercolor none -border 40 -resize 2048x2048 -median 1x1 +dither %s 2>/dev/null',
            escapeshellarg($pngPath),
            escapeshellarg($upscaled)
        );
        @exec($cmdPrep);

        if (!file_exists($upscaled)) {
            $upscaled = $pngPath;
        }

        // Paso 3: Detectar colores dominantes reales desde el PNG upscaled (cuantizado)
        $im = @imagecreatefrompng($upscaled);
        if ($im) {
            $w = imagesx($im);
            $h = imagesy($im);
            $step = max(1, (int)($w / 140));
            $bins = [];

            for ($x = 0; $x < $w; $x += $step) {
                for ($y = 0; $y < $h; $y += $step) {
                    $rgba = imagecolorat($im, $x, $y);
                    $a = ($rgba >> 24) & 0x7F;
                    if ($a > 80) continue; // Ignorar transparencia

                    $r = ($rgba >> 16) & 0xFF;
                    $g = ($rgba >> 8) & 0xFF;
                    $b = $rgba & 0xFF;

                    // Cuantizar ligeramente para agrupar degradados sucios en colores puros
                    $rQ = min(255, (int)(round($r / 28) * 28));
                    $gQ = min(255, (int)(round($g / 28) * 28));
                    $bQ = min(255, (int)(round($b / 28) * 28));
                    $hex = sprintf('#%02X%02X%02X', $rQ, $gQ, $bQ);

                    if (!isset($bins[$hex])) {
                        $bins[$hex] = ['count' => 0, 'r' => $rQ, 'g' => $gQ, 'b' => $bQ];
                    }
                    $bins[$hex]['count']++;
                }
            }

            // Ordenar por frecuencia y fusionar tonos muy cercanos (distancia < 55)
            uasort($bins, fn($a, $b) => $b['count'] <=> $a['count']);
            $coloresCapa = [];
            foreach ($bins as $hex => $info) {
                $esDuplicado = false;
                foreach ($coloresCapa as $c) {
                    $dist = sqrt(
                        pow($info['r'] - $c['r'], 2) +
                        pow($info['g'] - $c['g'], 2) +
                        pow($info['b'] - $c['b'], 2)
                    );
                    if ($dist < 55) {
                        $esDuplicado = true;
                        break;
                    }
                }
                if (!$esDuplicado) {
                    $coloresCapa[] = ['hex' => $hex, 'r' => $info['r'], 'g' => $info['g'], 'b' => $info['b']];
                    if (count($coloresCapa) >= $maxColores) break;
                }
            }

            // Paso 3 y 4: Generar máscara binaria (PBM) por cada color y trazar con Potrace (curvas Bézier)
            $svgGroups = [];
            $viewBox = "0 0 $w $h";

            foreach ($coloresCapa as $idx => $c) {
                $maskPbm = $tmpDir . "/layer_{$idx}.pbm";
                $layerSvg = $tmpDir . "/layer_{$idx}.svg";

                // Máscara binaria limpia en PHP GD (negro = píxel perteneciente a esta capa, blanco = fondo)
                $mask = imagecreatetruecolor($w, $h);
                $white = imagecolorallocate($mask, 255, 255, 255);
                $black = imagecolorallocate($mask, 0, 0, 0);
                imagefill($mask, 0, 0, $white);

                $pbmHeader = "P4\n$w $h\n";
                $bytesPerRow = (int)ceil($w / 8);
                $bitmapData = '';
                $hayPixeles = false;

                for ($y = 0; $y < $h; $y++) {
                    $byte = 0;
                    $bitCount = 0;
                    for ($x = 0; $x < $w; $x++) {
                        $rgba = imagecolorat($im, $x, $y);
                        $a = ($rgba >> 24) & 0x7F;
                        $isMatch = false;

                        if ($a <= 80) {
                            $r = ($rgba >> 16) & 0xFF;
                            $g = ($rgba >> 8) & 0xFF;
                            $b = $rgba & 0xFF;
                            $dist = sqrt(pow($r - $c['r'], 2) + pow($g - $c['g'], 2) + pow($b - $c['b'], 2));
                            if ($dist <= 65) {
                                $isMatch = true;
                                $hayPixeles = true;
                            }
                        }

                        $byte = ($byte << 1) | ($isMatch ? 1 : 0);
                        $bitCount++;
                        if ($bitCount === 8) {
                            $bitmapData .= chr($byte);
                            $byte = 0;
                            $bitCount = 0;
                        }
                    }
                    if ($bitCount > 0) {
                        $byte = $byte << (8 - $bitCount);
                        $bitmapData .= chr($byte);
                    }
                }
                imagedestroy($mask);

                if (!$hayPixeles) continue;

                file_put_contents($maskPbm, $pbmHeader . $bitmapData);

                // Ejecutar Potrace: -s (SVG), -t 12 (quitar motas), -a 1.25 (suavizar esquinas), -O 0.25 (optimizar curvas)
                $cmdPotrace = sprintf(
                    'potrace -s -t 12 -a 1.25 -O 0.25 -o %s %s 2>/dev/null',
                    escapeshellarg($layerSvg),
                    escapeshellarg($maskPbm)
                );
                @exec($cmdPotrace);

                if (file_exists($layerSvg)) {
                    $rawSvg = file_get_contents($layerSvg);
                    if (preg_match('/viewBox="([^"]+)"/i', $rawSvg, $vbMatch)) {
                        $viewBox = $vbMatch[1];
                    }
                    // Extraer el grupo <g ...>...</g> con las curvas <path> y aplicar el color real de la capa
                    if (preg_match('/(<g[^>]*>.*?<\/g>)/is', $rawSvg, $gMatch)) {
                        $gContent = preg_replace('/fill="[^"]*"/i', 'fill="' . $c['hex'] . '"', $gMatch[1]);
                        $svgGroups[] = $gContent;
                    }
                }
            }
            imagedestroy($im);

            // Limpiar temporales
            foreach (glob($tmpDir . '/*') as $f) @unlink($f);
            @rmdir($tmpDir);

            // Paso 5: Ensamblar SVG final limpio y optimizado
            if (!empty($svgGroups)) {
                $finalSvg = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
                $finalSvg .= "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"$viewBox\" width=\"1080\" height=\"1080\">\n";
                $finalSvg .= implode("\n", $svgGroups) . "\n</svg>";
                return @file_put_contents($svgPath, $finalSvg) !== false;
            }
        }
    }

    // Limpieza si falló algo
    foreach (glob($tmpDir . '/*') as $f) @unlink($f);
    @rmdir($tmpDir);
    return false;
}