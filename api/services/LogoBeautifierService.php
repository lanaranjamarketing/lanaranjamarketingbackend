<?php
declare(strict_types=1);

class LogoBeautifierService
{
    /**
     * Prompt ultra-compacto (~80 tokens) para Gemini:
     * Solo pide mejora armónica de tonalidades + referencia exacta en Google Fonts.
     */
    public function analyzeWithGemini(string $pngPath, string $apiKey): array
    {
        // Miniatura 512px para gastar el mínimo de tokens de imagen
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

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode($apiKey);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => 25,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $code >= 400) {
            return ['ok' => false, 'error' => "Error Gemini ({$code}): " . ($err ?: $raw)];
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
     * Genera las 4 versiones finales sin fondo en PNG alta resolución:
     * 1) Mejorado a color (1080x1080)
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
        if (!$src) return false;
        $w = imagesx($src);
        $h = imagesy($src);

        // 1. Logo mejorado (realce sutil de contraste/vibrancia conservando esencia)
        $colorImg = imagecreatetruecolor($w, $h);
        imagealphablending($colorImg, false);
        imagesavealpha($colorImg, true);
        $trans = imagecolorallocatealpha($colorImg, 0, 0, 0, 127);
        imagefill($colorImg, 0, 0, $trans);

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
                if ($a >= 115) continue;

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                // Mejora sutil de vibrancia (sin perder la esencia original)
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

        // 2. Versión Web horizontal (1200x400): dibujo izquierda + nombre derecha sin fondo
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