<?php
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(0);
ob_start();

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Content-Type: application/json; charset=UTF-8");

function responderJSON($data, $statusCode = 200) {
    if (ob_get_length()) {
        ob_end_clean();
    }
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    if (ob_get_length()) {
        ob_end_clean();
    }
    http_response_code(200);
    exit();
}

$host = getenv('DB_HOST') ?: 'nuevoproyecto_base_de_datos';
$db   = getenv('DB_NAME') ?: 'naranja_dashboard';
$user = getenv('DB_USER') ?: 'oefresca';
$pass = getenv('DB_PASS') ?: 'Oefs18009147$';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (Throwable $e) {
    responderJSON(["error" => "Error de conexión a la base de datos: " . $e->getMessage()], 500);
}

$UPLOAD_DIR = __DIR__ . '/uploads/logos/';
if (!is_dir($UPLOAD_DIR)) {
    @mkdir($UPLOAD_DIR, 0777, true);
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$hostUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'nuevoproyecto-naranjabackend.tidwyf.easypanel.host');
$baseDir = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
$BASE_URL = rtrim($hostUrl . ($baseDir === '/' || $baseDir === '\\' ? '' : $baseDir), '/') . '/uploads/logos/';

// ==========================================================
// FUNCIONES DE PROCESAMIENTO DE LOGO SIN IA (Puro PHP + GD)
// ==========================================================

function procesarLogoSinIA($origenPath, $destinoPngPath, $tolerancia = 42) {
    if (!extension_loaded('gd')) return false;
    $info = @getimagesize($origenPath);
    if (!$info) return false;
    $mime = $info['mime'] ?? '';

    switch ($mime) {
        case 'image/png':  $src = @imagecreatefrompng($origenPath); break;
        case 'image/jpeg': $src = @imagecreatefromjpeg($origenPath); break;
        case 'image/webp': $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($origenPath) : null; break;
        case 'image/gif':  $src = @imagecreatefromgif($origenPath); break;
        default: return false;
    }
    if (!$src) return false;

    $origW = imagesx($src);
    $origH = imagesy($src);

    // Convertir a TrueColor con canal alfa
    $work = imagecreatetruecolor($origW, $origH);
    imagealphablending($work, false);
    imagesavealpha($work, true);
    $transparent = imagecolorallocatealpha($work, 0, 0, 0, 127);
    imagefill($work, 0, 0, $transparent);
    imagecopy($work, $src, 0, 0, 0, 0, $origW, $origH);
    imagedestroy($src);

    // Muestrear color de fondo en las 4 esquinas
    $esquinas = [
        imagecolorat($work, 0, 0),
        imagecolorat($work, max(0, $origW - 1), 0),
        imagecolorat($work, 0, max(0, $origH - 1)),
        imagecolorat($work, max(0, $origW - 1), max(0, $origH - 1)),
    ];

    $bgR = 0; $bgG = 0; $bgB = 0; $count = 0;
    foreach ($esquinas as $c) {
        $a = ($c >> 24) & 0x7F;
        if ($a < 100) {
            $bgR += ($c >> 16) & 0xFF;
            $bgG += ($c >> 8) & 0xFF;
            $bgB += $c & 0xFF;
            $count++;
        }
    }

    // Si las esquinas no son ya transparentes, limpiar fondo similar
    if ($count > 0) {
        $bgR = (int)round($bgR / $count);
        $bgG = (int)round($bgG / $count);
        $bgB = (int)round($bgB / $count);

        for ($x = 0; $x < $origW; $x++) {
            for ($y = 0; $y < $origH; $y++) {
                $rgba = imagecolorat($work, $x, $y);
                $a = ($rgba >> 24) & 0x7F;
                if ($a >= 120) continue;

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                $dist = sqrt(pow($r - $bgR, 2) + pow($g - $bgG, 2) + pow($b - $bgB, 2));
                if ($dist <= $tolerancia) {
                    imagesetpixel($work, $x, $y, $transparent);
                } elseif ($dist <= $tolerancia + 22) {
                    $alphaSuave = (int)(127 * (1 - ($dist - $tolerancia) / 22));
                    $soft = imagecolorallocatealpha($work, $r, $g, $b, max(0, min(127, $alphaSuave)));
                    imagesetpixel($work, $x, $y, $soft);
                }
            }
        }
    }

    // Centrar en lienzo 1080x1080 manteniendo proporción
    $targetSize = 1080;
    $padding = 90;
    $maxDim = $targetSize - ($padding * 2);
    $ratio = min($maxDim / max(1, $origW), $maxDim / max(1, $origH));
    $newW = max(1, (int)round($origW * $ratio));
    $newH = max(1, (int)round($origH * $ratio));
    $dstX = (int)round(($targetSize - $newW) / 2);
    $dstY = (int)round(($targetSize - $newH) / 2);

    $canvas = imagecreatetruecolor($targetSize, $targetSize);
    imagealphablending($canvas, false);
    imagesavealpha($canvas, true);
    $transCanvas = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
    imagefill($canvas, 0, 0, $transCanvas);
    imagecopyresampled($canvas, $work, $dstX, $dstY, 0, 0, $newW, $newH, $origW, $origH);
    imagedestroy($work);

    $ok = @imagepng($canvas, $destinoPngPath, 6);
    imagedestroy($canvas);
    return $ok;
}

function vectorizarYMejorarColoresPNG($pngPath) {
    $im = @imagecreatefrompng($pngPath);
    if (!$im) return false;
    imagealphablending($im, false);
    imagesavealpha($im, true);
    $w = imagesx($im);
    $h = imagesy($im);

    for ($x = 0; $x < $w; $x++) {
        for ($y = 0; $y < $h; $y++) {
            $rgba = imagecolorat($im, $x, $y);
            $a = ($rgba >> 24) & 0x7F;
            if ($a > 100) continue;

            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;

            $avg = ($r + $g + $b) / 3;
            $r = (int)max(0, min(255, $avg + ($r - $avg) * 1.25));
            $g = (int)max(0, min(255, $avg + ($g - $avg) * 1.25));
            $b = (int)max(0, min(255, $avg + ($b - $avg) * 1.25));

            $r = min(255, (int)(round($r / 16) * 16));
            $g = min(255, (int)(round($g / 16) * 16));
            $b = min(255, (int)(round($b / 16) * 16));

            $col = imagecolorallocatealpha($im, $r, $g, $b, $a);
            imagesetpixel($im, $x, $y, $col);
        }
    }

    $ok = @imagepng($im, $pngPath, 6);
    imagedestroy($im);
    return $ok;
}

function generarLogoVectorizadoSVG($pngPath, $svgPath, $gridSize = 90) {
    $im = @imagecreatefrompng($pngPath);
    if (!$im) return false;
    $w = imagesx($im);
    $h = imagesy($im);

    $small = imagecreatetruecolor($gridSize, $gridSize);
    imagealphablending($small, false);
    imagesavealpha($small, true);
    $trans = imagecolorallocatealpha($small, 0, 0, 0, 127);
    imagefill($small, 0, 0, $trans);
    imagecopyresampled($small, $im, 0, 0, 0, 0, $gridSize, $gridSize, $w, $h);
    imagedestroy($im);

    $cell = 12;
    $size = $gridSize * $cell;
    $rects = [];

    for ($y = 0; $y < $gridSize; $y++) {
        for ($x = 0; $x < $gridSize; $x++) {
            $rgba = imagecolorat($small, $x, $y);
            $a = ($rgba >> 24) & 0x7F;
            if ($a > 90) continue;

            $r = min(255, (int)(round((($rgba >> 16) & 0xFF) / 16) * 16));
            $g = min(255, (int)(round((($rgba >> 8) & 0xFF) / 16) * 16));
            $b = min(255, (int)(round(($rgba & 0xFF) / 16) * 16));
            $hex = sprintf("#%02X%02X%02X", $r, $g, $b);

            $px = $x * $cell;
            $py = $y * $cell;
            $rects[] = "<rect x=\"$px\" y=\"$py\" width=\"$cell\" height=\"$cell\" fill=\"$hex\" />";
        }
    }
    imagedestroy($small);

    $svg = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    $svg .= "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 $size $size\" width=\"$size\" height=\"$size\" shape-rendering=\"crispEdges\">\n";
    $svg .= implode("\n", $rects) . "\n</svg>";
    return @file_put_contents($svgPath, $svg) !== false;
}

function extraerTresPaletas($pngPath) {
    $im = @imagecreatefrompng($pngPath);
    if (!$im) return [];
    $w = imagesx($im);
    $h = imagesy($im);

    $conteos = [];
    $step = max(1, (int)($w / 100));

    for ($x = 0; $x < $w; $x += $step) {
        for ($y = 0; $y < $h; $y += $step) {
            $rgba = imagecolorat($im, $x, $y);
            $a = ($rgba >> 24) & 0x7F;
            if ($a > 80) continue;

            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;

            $rQ = min(255, (int)(round($r / 24) * 24));
            $gQ = min(255, (int)(round($g / 24) * 24));
            $bQ = min(255, (int)(round($b / 24) * 24));
            $hex = sprintf("#%02X%02X%02X", $rQ, $gQ, $bQ);
            $conteos[$hex] = ($conteos[$hex] ?? 0) + 1;
        }
    }
    imagedestroy($im);

    arsort($conteos);
    $top = array_keys(array_slice($conteos, 0, 6, true));

    return [
        [
            'nombre' => 'Paleta Extraída',
            'primario' => $top[0] ?? '#F97316',
            'secundario' => $top[1] ?? '#1D1D1F',
            'acento' => $top[2] ?? '#F59E0B',
            'fondo' => '#F5F5F7',
        ]
    ];
}

// ==========================================================
// RUTAS / ENDPOINTS
// ==========================================================
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$idParam = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// 1. Listar proyectos
if ($method === 'GET' && ($action === '' || $action === 'listar')) {
    try {
        $stmt = $pdo->query("
            SELECT p.*,
                   c.nombre AS cliente_nombre,
                   v.nombre AS vendedor_nombre,
                   s.nombre AS servicio_nombre
            FROM proyectos p
            LEFT JOIN clientes c ON c.id = p.cliente_id
            LEFT JOIN vendedores v ON v.id = p.vendedor_id
            LEFT JOIN servicios s ON s.id = p.servicio_id
            ORDER BY p.id DESC
        ");
        responderJSON($stmt->fetchAll());
    } catch (Throwable $e) {
        responderJSON(["error" => "Error al listar proyectos: " . $e->getMessage()], 500);
    }
}

// 2. Obtener detalle de 1 proyecto
if ($method === 'GET' && $action === 'detalle' && $idParam > 0) {
    try {
        $stmt = $pdo->prepare("
            SELECT p.*,
                   c.nombre AS cliente_nombre,
                   v.nombre AS vendedor_nombre,
                   s.nombre AS servicio_nombre
            FROM proyectos p
            LEFT JOIN clientes c ON c.id = p.cliente_id
            LEFT JOIN vendedores v ON v.id = p.vendedor_id
            LEFT JOIN servicios s ON s.id = p.servicio_id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmt->execute([$idParam]);
        $row = $stmt->fetch();
        if (!$row) {
            responderJSON(["error" => "Proyecto no encontrado"], 404);
        }
        responderJSON($row);
    } catch (Throwable $e) {
        responderJSON(["error" => "Error al cargar detalle: " . $e->getMessage()], 500);
    }
}

// 3. Guardar datos de un paso (POST JSON)
if ($method === 'POST' && $action === 'guardar_paso') {
    try {
        $input = json_decode(file_get_contents("php://input"), true) ?? [];
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) {
            responderJSON(["error" => "ID de proyecto inválido"], 400);
        }

        $campos = [];
        $valores = [];
        $permitidos = [
            'dominio', 'rubro', 'descripcion_negocio', 'referencia_visual',
            'paletas_colores_json', 'paso_actual', 'estado', 'notas_aprobacion'
        ];
        foreach ($permitidos as $c) {
            if (array_key_exists($c, $input)) {
                $campos[] = "$c = ?";
                $valores[] = is_array($input[$c]) ? json_encode($input[$c], JSON_UNESCAPED_UNICODE) : $input[$c];
            }
        }

        if (empty($campos)) {
            responderJSON(["ok" => true]);
        }

        $valores[] = $id;
        $sql = "UPDATE proyectos SET " . implode(', ', $campos) . " WHERE id = ?";
        $pdo->prepare($sql)->execute($valores);
        responderJSON(["ok" => true]);
    } catch (Throwable $e) {
        responderJSON(["error" => "Error al guardar paso: " . $e->getMessage()], 500);
    }
}

// 4. Subir logo -> Limpiar fondo por código -> Vectorizar -> Extraer paleta -> Devolver Base64
if ($method === 'POST' && $action === 'procesar_logo') {
    try {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0 || empty($_FILES['logo']['tmp_name'])) {
            responderJSON(["error" => "ID de proyecto y archivo de logo requeridos"], 400);
        }

        if (!extension_loaded('gd')) {
            responderJSON(["error" => "El servidor PHP no tiene activa la extensión GD (imagecreatefrompng)."], 500);
        }

        if (!is_dir($UPLOAD_DIR)) {
            @mkdir($UPLOAD_DIR, 0777, true);
        }

        $slug = 'proj_' . $id . '_' . uniqid();
        $origName = $slug . '_orig.png';
        $procName = $slug . '_vector_sin_fondo.png';
        $svgName  = $slug . '_vector.svg';

        if (!@move_uploaded_file($_FILES['logo']['tmp_name'], $UPLOAD_DIR . $origName)) {
            responderJSON(["error" => "No se pudo guardar el archivo en $UPLOAD_DIR (revisa permisos de carpeta)."], 500);
        }

        if (!procesarLogoSinIA($UPLOAD_DIR . $origName, $UPLOAD_DIR . $procName, 42)) {
            responderJSON(["error" => "Formato de imagen no válido o dañado. Usa PNG, JPG, GIF o WEBP."], 500);
        }

        vectorizarYMejorarColoresPNG($UPLOAD_DIR . $procName);
        generarLogoVectorizadoSVG($UPLOAD_DIR . $procName, $UPLOAD_DIR . $svgName, 90);
        $paletas = extraerTresPaletas($UPLOAD_DIR . $procName);

        $logoOrigUrl = $BASE_URL . $origName;
        $logoProcUrl = $BASE_URL . $procName;
        $logoSvgUrl  = $BASE_URL . $svgName;
        $paletasJson = json_encode($paletas, JSON_UNESCAPED_UNICODE);

        $pdo->prepare("
            UPDATE proyectos
            SET logo_original_url = ?, logo_procesado_url = ?, logo_svg_url = ?, paletas_colores_json = ?
            WHERE id = ?
        ")->execute([$logoOrigUrl, $logoProcUrl, $logoSvgUrl, $paletasJson, $id]);

        $pngBase64 = base64_encode((string)@file_get_contents($UPLOAD_DIR . $procName));

        responderJSON([
            "ok" => true,
            "logo_original_url" => $logoOrigUrl,
            "logo_procesado_url" => $logoProcUrl,
            "logo_svg_url" => $logoSvgUrl,
            "logo_base64" => $pngBase64,
            "paletas" => $paletas
        ]);
    } catch (Throwable $e) {
        responderJSON(["error" => "Error al procesar logo: " . $e->getMessage()], 500);
    }
}

responderJSON(["error" => "Acción no encontrada"], 404);