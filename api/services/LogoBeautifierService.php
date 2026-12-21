<?php
declare(strict_types=1);

class LogoBeautifierService
{
    public const DEFAULT_REDESIGN_PROMPT =
        "Basándote estrictamente en la imagen adjunta, rediseña y vectoriza el logotipo conservando su forma, composición, proporciones, símbolos y esencia originales sin reinterpretarlos ni añadir elementos decorativos extra. Mantén intacta su identidad visual y solo eleva su calidad técnica a un estándar de diseño gráfico profesional y alta resolución.\n" .
        "Reglas de fidelidad y limpieza:\n" .
        "- Preserva el isotipo, la silueta, los espacios negativos y la jerarquía general del original.\n" .
        "- Elimina ruido de compresión, artefactos JPG, halos, bordes dentados, sombras sucias o texturas accidentales.\n" .
        "- Respeta el texto solo si forma parte esencial de la marca; si el usuario pide retirarlo o conservarlo en una posición específica (por ejemplo, texto curvo o datos legales/RIF), aplícalo con precisión.\n" .
        "Criterios técnicos de vectorización y acabado:\n" .
        "- Trazado y geometría: curvas Bézier limpias, simetría cuidada, esquinas coherentes y bordes nítidos escalables a gran formato.\n" .
        "- Grosor y proporción de trazo: unifica el peso de línea y el espaciado entre trazos o recortes para que no se empasten al reducir el tamaño ni pierdan solidez al ampliarse.\n" .
        "- Color: intensifica y equilibra la paleta original con colores vivos, planos y consistentes (o gradientes sutiles solo si ya existían), asegurando buen contraste.\n" .
        "- Tamaño y encuadre: centrado sobre fondo limpio blanco sólido, con margen de respiro uniforme alrededor.\n" .
        "- Estilo final: acabado vectorial nítido, sofisticado y atemporal, listo para web, impresión y aplicaciones corporativas.";

    /**
     * Paso 1: Redibuja y limpia el logo usando un modelo de imagen de Gemini.
     * Devuelve la ruta del PNG redibujado en alta resolución o el error exacto de la API.
     */
    public function redesignLogoImage(
        string $sourcePng,
        string $outputPng,
        string $apiKey,
        ?string $customPrompt = null
    ): array {
        $imgBytes = @file_get_contents($sourcePng);
        if ($imgBytes === false) {
            return ['ok' => false, 'error' => 'No se pudo leer el PNG base para rediseñar.'];
        }

        $prompt = trim((string)$customPrompt) !== ''
            ? trim((string)$customPrompt)
            : self::DEFAULT_REDESIGN_PROMPT;

        $payload = [
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => [
                        'mime_type' => 'image/png',
                        'data' => base64_encode($imgBytes),
                    ]],
                ],
            ]],
            'generationConfig' => [
                'responseModalities' => ['IMAGE'],
                'temperature' => 0.2,
            ],
        ];

        $url = "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash-image:generateContent?key=" . urlencode($apiKey);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT => 60,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $code >= 400) {
            return ['ok' => false, 'error' => "Error Gemini Image ({$code}): " . ($err ?: (string)$raw)];
        }

        $json = json_decode((string)$raw, true);
        $parts = $json['candidates'][0]['content']['parts'] ?? [];
        $base64Out = null;

        foreach ($parts as $part) {
            if (!empty($part['inlineData']['data'])) {
                $base64Out = (string)$part['inlineData']['data'];
                break;
            }
            if (!empty($part['inline_data']['data'])) {
                $base64Out = (string)$part['inline_data']['data'];
                break;
            }
        }

        if ($base64Out === null) {
            return ['ok' => false, 'error' => 'Gemini Image no devolvió ninguna imagen en la respuesta.'];
        }

        $decoded = base64_decode($base64Out, true);
        if ($decoded === false) {
            return ['ok' => false, 'error' => 'No se pudo decodificar la imagen generada por Gemini.'];
        }

        if (@file_put_contents($outputPng, $decoded) === false) {
            return ['ok' => false, 'error' => 'No se pudo guardar el PNG rediseñado en el servidor.'];
        }

        return ['ok' => true, 'path' => $outputPng];
    }

    /**
     * Paso 2: Extrae nombre de marca, paleta de colores armónica y Google Font.
     */
    public function analyzeWithGemini(string $pngPath, string $apiKey): array
    {
        $src = @imagecreatefrompng($pngPath);
        if (!$src) {
            return ['ok' => false, 'error' => 'No se pudo leer el PNG para enviar a Gemini'];
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(512 / max(1, $w), 512 / max(1, $h));
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));

        $thumb = imagecreatetruecolor($nw, $nh);
        $white = imagecolorallocate($thumb, 255, 255, 255);
        imagefill($thumb, 0, 0, $white);
        imagecopyresampled($thumb, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($thumb, null, 78);
        $imgBytes = ob_get_clean();
        imagedestroy($src);
        imagedestroy($thumb);

        $prompt = 'Mejora sutilmente la paleta de este logo manteniendo su esencia y detecta la fuente mas parecida en Google Fonts. Responde SOLO JSON sin markdown: {"brand":"nombre","primario":"#HEX","secundario":"#HEX","acento":"#HEX","fondo":"#HEX","google_font":"NombreExacto"}';

        $payload = [
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => [
                        'mime_type' => 'image/jpeg',
                        'data' => base64_encode((string)$imgBytes),
                    ]],
                ],
            ]],
            'generationConfig' => [
                'temperature' => 0.2,
                'maxOutputTokens' => 140,
                'responseMimeType' => 'application/json',
            ],
        ];

        $url = "https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=" . urlencode($apiKey);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT => 25,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $code >= 400) {
            return ['ok' => false, 'error' => "Error Gemini ({$code}): " . ($err ?: (string)$raw)];
        }

        $json = json_decode((string)$raw, true);
        $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
        $parsed = json_decode(trim($text), true);

        if (!is_array($parsed)) {
            return ['ok' => false, 'error' => 'Gemini no devolvió un JSON válido: ' . $text];
        }

        return [
            'ok'          => true,
            'brand'       => trim((string)($parsed['brand'] ?? 'Marca')),
            'primario'    => strtoupper((string)($parsed['primario'] ?? '#F97316')),
            'secundario'  => strtoupper((string)($parsed['secundario'] ?? '#1D1D1F')),
            'acento'      => strtoupper((string)($parsed['acento'] ?? '#F59E0B')),
            'fondo'       => strtoupper((string)($parsed['fondo'] ?? '#F5F5F7')),
            'google_font' => trim((string)($parsed['google_font'] ?? 'Poppins')),
        ];
    }

    /**
     * Paso 3: Genera las 4 versiones finales sin fondo en PNG alta resolución:
     * 1) Mejorado a color (realce sutil de vibrancia)
     * 2) Versión Web horizontal (isotipo izq + nombre der)
     * 3) Versión Negro puro (monocromático)
     * 4) Versión Blanco puro (monocromático)
     */
    public function generateVariants(
        string $sourcePng,
        string $mejoradoPng,
        string $webPng,
        string $negroPng,
        string $blancoPng,
        string $brandName,
        string $primaryHex
    ): bool {
        $src = @imagecreatefrompng($sourcePng);
        if (!$src) {
            return false;
        }
        $w = imagesx($src);
        $h = imagesy($src);

        $colorImg = imagecreatetruecolor($w, $h);
        imagealphablending($colorImg, false);
        imagesavealpha($colorImg, true);
        imagefill($colorImg, 0, 0, imagecolorallocatealpha($colorImg, 0, 0, 0, 127));

        $blackImg = imagecreatetruecolor($w, $h);
        imagealphablending($blackImg, false);
        imagesavealpha($blackImg, true);
        imagefill($blackImg, 0, 0, imagecolorallocatealpha($blackImg, 0, 0, 0, 127));

        $whiteImg = imagecreatetruecolor($w, $h);
        imagealphablending($whiteImg, false);
        imagesavealpha($whiteImg, true);
        imagefill($whiteImg, 0, 0, imagecolorallocatealpha($whiteImg, 0, 0, 0, 127));

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgba = imagecolorat($src, $x, $y);
                $a = ($rgba >> 24) & 0x7F;
                if ($a >= 115) {
                    continue;
                }

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                $avg = ($r + $g + $b) / 3;
                $nr = (int)max(0, min(255, $avg + ($r - $avg) * 1.18));
                $ng = (int)max(0, min(255, $avg + ($g - $avg) * 1.18));
                $nb = (int)max(0, min(255, $avg + ($b - $avg) * 1.18));

                imagesetpixel($colorImg, $x, $y, imagecolorallocatealpha($colorImg, $nr, $ng, $nb, $a));
                imagesetpixel($blackImg, $x, $y, imagecolorallocatealpha($blackImg, 17, 17, 17, $a));
                imagesetpixel($whiteImg, $x, $y, imagecolorallocatealpha($whiteImg, 255, 255, 255, $a));
            }
        }
        imagedestroy($src);

        imagepng($colorImg, $mejoradoPng, 6);
        imagepng($blackImg, $negroPng, 6);
        imagepng($whiteImg, $blancoPng, 6);
        imagedestroy($blackImg);
        imagedestroy($whiteImg);

        $webW = 1200;
        $webH = 400;
        $web = imagecreatetruecolor($webW, $webH);
        imagealphablending($web, false);
        imagesavealpha($web, true);
        imagefill($web, 0, 0, imagecolorallocatealpha($web, 0, 0, 0, 127));
        imagealphablending($web, true);

        $iconSize = 320;
        imagecopyresampled($web, $colorImg, 40, 40, 0, 0, $iconSize, $iconSize, $w, $h);
        imagedestroy($colorImg);

        $rgb = sscanf(ltrim($primaryHex, '#'), '%02x%02x%02x') ?: [29, 29, 31];
        $textCol = imagecolorallocate($web, (int)$rgb[0], (int)$rgb[1], (int)$rgb[2]);
        $fontPath = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
        $label = $brandName !== '' ? $brandName : 'Marca';

        if (is_file($fontPath) && function_exists('imagettftext')) {
            imagettftext($web, 54, 0, 400, 220, $textCol, $fontPath, $label);
        } else {
            imagestring($web, 5, 400, 190, $label, $textCol);
        }

        imagepng($web, $webPng, 6);
        imagedestroy($web);
        return true;
    }
}