<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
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
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["error" => "Error de conexión a la base de datos: " . $e->getMessage()]);
    exit();
}

$UPLOAD_DIR = __DIR__ . '/uploads/logos/';
$BASE_URL = 'https://api.lanaranjamarketing.com/uploads/logos/';
if (!file_exists($UPLOAD_DIR)) {
    @mkdir($UPLOAD_DIR, 0775, true);
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

/**
 * 1. Eliminar fondo por código (sin IA) usando GD y redimensionar a 1080x1080
 */
function procesarLogoSinIA($tmpPath, $destPath, $tolerancia = 35) {
    if (!extension_loaded('gd')) return false;
    $info = @getimagesize($tmpPath);
    if (!$info) return false;

    $mime = $info['mime'];
    switch ($mime) {
        case 'image/png':  $src = @imagecreatefrompng($tmpPath); break;
        case 'image/jpeg': $src = @imagecreatefromjpeg($tmpPath); break;
        case 'image/webp': $src = @imagecreatefromwebp($tmpPath); break;
        default: return false;
    }
    if (!$src) return false;

    $w = imagesx($src);
    $h = imagesy($src);

    $work = imagecreatetruecolor($w, $h);
    imagealphablending($work, false);
    imagesavealpha($work, true);
    $transparent = imagecolorallocatealpha($work, 0, 0, 0, 127);
    imagefill($work, 0, 0, $transparent);
    imagecopy($work, $src, 0, 0, 0, 0, $w, $h);

    $bgRgb = imagecolorat($work, 0, 0);
    $bgR = ($bgRgb >> 16) & 0xFF;
    $bgG = ($bgRgb >> 8) & 0xFF;
    $bgB = $bgRgb & 0xFF;

    for ($x = 0; $x < $w; $x++) {
        for ($y = 0; $y < $h; $y++) {
            $rgb = imagecolorat($work, $x, $y);
            $a = ($rgb >> 24) & 0x7F;
            if ($a == 127) continue;

            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;

            $dist = sqrt(pow($r - $bgR, 2) + pow($g - $bgG, 2) + pow($b - $bgB, 2));
            if ($dist <= $tolerancia) {
                imagesetpixel($work, $x, $y, $transparent);
            }
        }
    }

    $canvasSize = 1080;
    $final = imagecreatetruecolor($canvasSize, $canvasSize);
    imagealphablending($final, false);
    imagesavealpha($final, true);
    $finalTrans = imagecolorallocatealpha($final, 0, 0, 0, 127);
    imagefill($final, 0, 0, $finalTrans);

    $scale = min(($canvasSize * 0.88) / $w, ($canvasSize * 0.88) / $h);
    $newW = (int)($w * $scale);
    $newH = (int)($h * $scale);
    $dstX = (int)(($canvasSize - $newW) / 2);
    $dstY = (int)(($canvasSize - $newH) / 2);

    imagecopyresampled($final, $work, $dstX, $dstY, 0, 0, $newW, $newH, $w, $h);
    imagepng($final, $destPath, 6);

    imagedestroy($src);
    imagedestroy($work);
    imagedestroy($final);
    return true;
}

/**
 * 2. Extraer 3 paletas de colores desde el logo procesado (sin IA)
 */
function extraerTresPaletas($pngPath) {
    if (!extension_loaded('gd') || !file_exists($pngPath)) return [];
    $img = @imagecreatefrompng($pngPath);
    if (!$img) return [];
    $w = imagesx($img);
    $h = imagesy($img);
    $counts = [];

    $step = max(1, (int)(min($w, $h) / 60));
    for ($x = 0; $x < $w; $x += $step) {
        for ($y = 0; $y < $h; $y += $step) {
            $rgba = imagecolorat($img, $x, $y);
            $a = ($rgba >> 24) & 0x7F;
            if ($a > 60) continue;

            $r = (int)(round((($rgba >> 16) & 0xFF) / 24) * 24);
            $g = (int)(round((($rgba >> 8) & 0xFF) / 24) * 24);
            $b = (int)(round(($rgba & 0xFF) / 24) * 24);
            $r = min(255, $r); $g = min(255, $g); $b = min(255, $b);

            $hex = sprintf("#%02X%02X%02X", $r, $g, $b);
            $counts[$hex] = ($counts[$hex] ?? 0) + 1;
        }
    }
    imagedestroy($img);
    arsort($counts);

    $topColors = array_keys(array_slice($counts, 0, 6));
    $c1 = $topColors[0] ?? '#F97316';
    $c2 = $topColors[1] ?? '#1D1D1F';
    $c3 = $topColors[2] ?? '#F59E0B';
    $c4 = $topColors[3] ?? '#3B82F6';

    return [
        [
            "nombre" => "Paleta Corporativa Principal",
            "primario" => $c1,
            "secundario" => $c2,
            "acento" => $c3,
            "fondo" => "#FFFFFF"
        ],
        [
            "nombre" => "Paleta Contraste Oscuro",
            "primario" => $c3,
            "secundario" => "#1D1D1F",
            "acento" => $c1,
            "fondo" => "#0F172A"
        ],
        [
            "nombre" => "Paleta Minimalista Clara",
            "primario" => $c1,
            "secundario" => $c4,
            "acento" => $c2,
            "fondo" => "#F5F5F7"
        ]
    ];
}

/**
 * 2b. Mejorar colores (saturación/contraste) y generar versión vectorizada SVG por código (sin IA)
 */
function generarLogoVectorizadoSVG($pngPath, $svgDestPath, $maxCols = 90) {
    if (!extension_loaded('gd') || !file_exists($pngPath)) return false;
    $img = @imagecreatefrompng($pngPath);
    if (!$img) return false;

    $w = imagesx($img);
    $h = imagesy($img);
    $step = max(1, (int)floor($w / $maxCols));
    $outW = (int)ceil($w / $step);
    $outH = (int)ceil($h / $step);

    $rects = '';
    for ($y = 0; $y < $h; $y += $step) {
        $runColor = null;
        $runStart = 0;
        $runLen = 0;

        for ($x = 0; $x < $w; $x += $step) {
            $rgba = imagecolorat($img, $x, $y);
            $a = ($rgba >> 24) & 0x7F;

            if ($a > 90) {
                $hex = null;
            } else {
                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                // Mejora de vibrancia/contraste de color
                $avg = ($r + $g + $b) / 3;
                $r = (int)max(0, min(255, $avg + ($r - $avg) * 1.18));
                $g = (int)max(0, min(255, $avg + ($g - $avg) * 1.18));
                $b = (int)max(0, min(255, $avg + ($b - $avg) * 1.18));

                $r = min(255, (int)(round($r / 16) * 16));
                $g = min(255, (int)(round($g / 16) * 16));
                $b = min(255, (int)(round($b / 16) * 16));
                $hex = sprintf('#%02X%02X%02X', $r, $g, $b);
            }

            if ($hex === $runColor && $hex !== null) {
                $runLen++;
            } else {
                if ($runColor !== null && $runLen > 0) {
                    $ry = (int)($y / $step);
                    $rects .= "<rect x=\"{$runStart}\" y=\"{$ry}\" width=\"{$runLen}\" height=\"1\" fill=\"{$runColor}\"/>";
                }
                $runColor = $hex;
                $runStart = (int)($x / $step);
                $runLen = ($hex !== null) ? 1 : 0;
            }
        }
        if ($runColor !== null && $runLen > 0) {
            $ry = (int)($y / $step);
            $rects .= "<rect x=\"{$runStart}\" y=\"{$ry}\" width=\"{$runLen}\" height=\"1\" fill=\"{$runColor}\"/>";
        }
    }
    imagedestroy($img);

    $svg = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
         . "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 {$outW} {$outH}\" shape-rendering=\"crispEdges\">\n"
         . $rects . "\n</svg>";
    file_put_contents($svgDestPath, $svg);
    return true;
}

/**
 * 3. Generar Prompt maestro para crear 3 diseños HTML
 */
function construirPromptDiseno($p) {
    $secciones = json_decode($p['secciones_json'], true) ?: [];
    $paletas = json_decode($p['paletas_colores_json'], true) ?: [];
    $txtSecciones = "";
    foreach ($secciones as $k => $v) {
        if (!empty($v)) $txtSecciones .= "- **{$k}:** {$v}\n";
    }
    $txtPaletas = json_encode($paletas, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

    return "Actúa como un desarrollador Frontend senior y diseñador UI/UX.
Genera 3 códigos HTML completos y responsivos (con Tailwind CSS) para 3 versiones de diseño distintas del proyecto web:
- Tipo de proyecto: {$p['tipo_promocion']}
- Dominio: {$p['dominio']}
- Rubro / Actividad económica: {$p['rubro']}
- Logo (1080x1080 PNG sin fondo): {$p['logo_procesado_url']}

3 Paletas de colores extraídas del logotipo:
{$txtPaletas}

Información por secciones proporcionada por el cliente:
{$txtSecciones}

Requisitos:
1. Versión 1: Estilo Minimalista Corporativo (Paleta 1, fondo claro).
2. Versión 2: Estilo Ejecutivo / Dark Mode (Paleta 2, alto contraste).
3. Versión 3: Estilo Dinámico / Editorial Moderno (Paleta 3, tarjetas Bento).
4. Cada versión debe estar lista para exportarse a PDF para revisión del cliente.";
}

// ======================= RUTAS =======================

if ($method === 'GET') {
    try {
        $stmt = $pdo->query("
            SELECT p.*, c.nombre AS cliente_nombre, v.nombre AS vendedor_nombre
            FROM proyectos p
            LEFT JOIN clientes c ON p.cliente_id = c.id
            LEFT JOIN vendedores v ON p.vendedor_id = v.id
            ORDER BY p.creado_en DESC
        ");
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["error" => "Error al listar proyectos: " . $e->getMessage()]);
    }
    exit();
}

// Crear proyecto + subir y procesar logo
if ($method === 'POST' && $action === 'crear') {
    $clienteId = (int)($_POST['cliente_id'] ?? 0);
    $codigoVendedor = trim($_POST['codigo_vendedor'] ?? '');
    $tipo = $_POST['tipo_promocion'] ?? 'Landing page';
    $dominio = strtolower(trim($_POST['dominio'] ?? ''));
    $rubro = trim($_POST['rubro'] ?? '');
    $seccionesJson = $_POST['secciones_json'] ?? '{}';

    if (!preg_match('/^[a-z0-9-]+(\.com|\.org|\.online|\.app)$/', $dominio)) {
        http_response_code(400);
        echo json_encode(["error" => "El dominio solo puede terminar en .com, .org, .online o .app"]);
        exit();
    }

    $vendedorId = null;
    if ($codigoVendedor !== '') {
        $stV = $pdo->prepare("SELECT id FROM vendedores WHERE codigo_afiliado = ? AND activo = 1 LIMIT 1");
        $stV->execute([$codigoVendedor]);
        $vRow = $stV->fetch(PDO::FETCH_ASSOC);
        if ($vRow) $vendedorId = (int)$vRow['id'];
    }

    $stS = $pdo->prepare("SELECT precio, comision_porcentaje FROM servicios WHERE nombre LIKE ? LIMIT 1");
    $stS->execute(["%$tipo%"]);
    $sRow = $stS->fetch(PDO::FETCH_ASSOC);
    $precio = $sRow ? (float)$sRow['precio'] : 59.99;
    $comPorc = $sRow ? (float)$sRow['comision_porcentaje'] : 10.00;
    $comMonto = round($precio * ($comPorc / 100), 2);

    $logoOrigUrl = null;
    $logoProcUrl = null;
    $logoSvgUrl  = null;
    $paletas = [];

    if (!empty($_FILES['logo']['tmp_name'])) {
        $slug = uniqid('logo_');
        $origName = $slug . '_orig.png';
        $procName = $slug . '_1080.png';
        $svgName  = $slug . '_vector.svg';
        move_uploaded_file($_FILES['logo']['tmp_name'], $UPLOAD_DIR . $origName);

        if (procesarLogoSinIA($UPLOAD_DIR . $origName, $UPLOAD_DIR . $procName, 38)) {
            $logoOrigUrl = $BASE_URL . $origName;
            $logoProcUrl = $BASE_URL . $procName;
            generarLogoVectorizadoSVG($UPLOAD_DIR . $procName, $UPLOAD_DIR . $svgName, 90);
            $logoSvgUrl = $BASE_URL . $svgName;
            $paletas = extraerTresPaletas($UPLOAD_DIR . $procName);
        }
    }

    $paletasJson = json_encode($paletas, JSON_UNESCAPED_UNICODE);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO proyectos (
                cliente_id, vendedor_id, codigo_vendedor, tipo_promocion, dominio, rubro,
                logo_original_url, logo_procesado_url, logo_svg_url, paletas_colores_json, secciones_json,
                precio_proyecto, comision_porcentaje, comision_monto, estado
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'recoleccion')
        ");
        $stmt->execute([
            $clienteId, $vendedorId, $codigoVendedor, $tipo, $dominio, $rubro,
            $logoOrigUrl, $logoProcUrl, $logoSvgUrl, $paletasJson, $seccionesJson,
            $precio, $comPorc, $comMonto
        ]);

        $id = $pdo->lastInsertId();
        $prompt = construirPromptDiseno([
            'tipo_promocion' => $tipo,
            'dominio' => $dominio,
            'rubro' => $rubro,
            'logo_procesado_url' => $logoProcUrl,
            'paletas_colores_json' => $paletasJson,
            'secciones_json' => $seccionesJson
        ]);

        $pdo->prepare("UPDATE proyectos SET prompt_generado = ? WHERE id = ?")->execute([$prompt, $id]);

        echo json_encode([
            "ok" => true,
            "id" => $id,
            "logo_procesado_url" => $logoProcUrl,
            "logo_svg_url" => $logoSvgUrl,
            "paletas" => $paletas,
            "prompt_generado" => $prompt
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["error" => "Error al crear proyecto: " . $e->getMessage()]);
    }
    exit();
}

// Endpoint: subir logo -> eliminar fondo + mejorar/vectorizar colores (PNG 1080x1080) + extraer paleta
if ($method === 'POST' && $action === 'procesar_logo') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0 || empty($_FILES['logo']['tmp_name'])) {
        http_response_code(400);
        echo json_encode(["error" => "ID de proyecto y archivo de logo requeridos"]);
        exit();
    }

    $slug = 'proj_' . $id . '_' . uniqid();
    $origName = $slug . '_orig.png';
    $procName = $slug . '_vector_sin_fondo.png';
    $svgName  = $slug . '_vector.svg';

    move_uploaded_file($_FILES['logo']['tmp_name'], $UPLOAD_DIR . $origName);

    $logoOrigUrl = $BASE_URL . $origName;
    $logoProcUrl = null;
    $logoSvgUrl  = null;
    $paletas     = [];

    if (procesarLogoSinIA($UPLOAD_DIR . $origName, $UPLOAD_DIR . $procName, 40)) {
        // Mejora de contraste y cuantización limpia (efecto vectorizado) sobre el mismo PNG sin fondo
        $im = @imagecreatefrompng($UPLOAD_DIR . $procName);
        if ($im) {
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

                    // Aumentar vibrancia de color (estilo vector limpio)
                    $avg = ($r + $g + $b) / 3;
                    $r = (int)max(0, min(255, $avg + ($r - $avg) * 1.22));
                    $g = (int)max(0, min(255, $avg + ($g - $avg) * 1.22));
                    $b = (int)max(0, min(255, $avg + ($b - $avg) * 1.22));

                    // Agrupar tonos cercanos para bordes/rellenos planos vectorizados
                    $r = min(255, (int)(round($r / 12) * 12));
                    $g = min(255, (int)(round($g / 12) * 12));
                    $b = min(255, (int)(round($b / 12) * 12));

                    $col = imagecolorallocatealpha($im, $r, $g, $b, $a);
                    imagesetpixel($im, $x, $y, $col);
                }
            }
            imagepng($im, $UPLOAD_DIR . $procName, 6);
            imagedestroy($im);
        }

        $logoProcUrl = $BASE_URL . $procName;
        generarLogoVectorizadoSVG($UPLOAD_DIR . $procName, $UPLOAD_DIR . $svgName, 90);
        $logoSvgUrl = $BASE_URL . $svgName;
        $paletas = extraerTresPaletas($UPLOAD_DIR . $procName);
    }

    $paletasJson = json_encode($paletas, JSON_UNESCAPED_UNICODE);
    $pdo->prepare("
        UPDATE proyectos
        SET logo_original_url = ?, logo_procesado_url = ?, logo_svg_url = ?, paletas_colores_json = ?
        WHERE id = ?
    ")->execute([$logoOrigUrl, $logoProcUrl, $logoSvgUrl, $paletasJson, $id]);

    echo json_encode([
        "ok" => true,
        "logo_original_url" => $logoOrigUrl,
        "logo_procesado_url" => $logoProcUrl,
        "logo_svg_url" => $logoSvgUrl,
        "paletas" => $paletas
    ]);
    exit();
}

// Endpoint: guardar avances de cualquier paso (descripción, deseo visual, paleta editada, etc.)
if ($method === 'PUT' && $action === 'guardar_paso') {
    $data = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(["error" => "ID inválido"]);
        exit();
    }

    $permitidos = [
        'dominio', 'rubro', 'descripcion_negocio', 'deseo_visual',
        'paletas_colores_json', 'estado', 'diseno_seleccionado', 'pagado'
    ];
    $fields = [];
    $params = [];
    foreach ($permitidos as $col) {
        if (array_key_exists($col, $data)) {
            $fields[] = "$col = ?";
            $params[] = is_array($data[$col]) ? json_encode($data[$col], JSON_UNESCAPED_UNICODE) : $data[$col];
        }
    }
    if (!empty($fields)) {
        $params[] = $id;
        $pdo->prepare("UPDATE proyectos SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
    }
    echo json_encode(["ok" => true]);
    exit();
}

// Actualizar estado (selección de diseño, pago, publicación)
if ($method === 'PUT' && $action === 'estado') {
    $data = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = (int)($data['id'] ?? 0);
    $estado = $data['estado'] ?? '';
    $diseno = isset($data['diseno_seleccionado']) ? (int)$data['diseno_seleccionado'] : null;
    $pagado = isset($data['pagado']) ? (int)$data['pagado'] : null;
    $urlFinal = $data['url_web_final'] ?? null;

    $fields = [];
    $params = [];
    if ($estado !== '') { $fields[] = "estado = ?"; $params[] = $estado; }
    if ($diseno !== null) { $fields[] = "diseno_seleccionado = ?"; $params[] = $diseno; }
    if ($pagado !== null) { $fields[] = "pagado = ?"; $params[] = $pagado; }
    if ($urlFinal !== null) { $fields[] = "url_web_final = ?"; $params[] = $urlFinal; }

    if (empty($fields) || $id <= 0) {
        http_response_code(400);
        echo json_encode(["error" => "Datos incompletos para actualizar"]);
        exit();
    }

    $params[] = $id;
    $pdo->prepare("UPDATE proyectos SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);

    echo json_encode(["ok" => true]);
    exit();
}

http_response_code(404);
echo json_encode(["error" => "Acción no encontrada"]);