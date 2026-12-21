<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(0);
@ini_set('memory_limit', '512M');
@set_time_limit(120);
ob_start();

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Content-Type: application/json; charset=UTF-8');

function responderJSON(array $data, int $statusCode = 200): never
{
    if (ob_get_length() !== false && ob_get_length() > 0) {
        ob_end_clean();
    }
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    if (ob_get_length() !== false && ob_get_length() > 0) {
        ob_end_clean();
    }
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/services/LogoVectorizerService.php';
require_once __DIR__ . '/services/LogoBeautifierService.php';

$host = getenv('DB_HOST') ?: 'nuevoproyecto_base_de_datos';
$db   = getenv('DB_NAME') ?: 'naranja_dashboard';
$user = getenv('DB_USER') ?: 'oefresca';
$pass = getenv('DB_PASS') ?: 'Oefs18009147$';

try {
    $pdo = new PDO("mysql:host={$host};dbname={$db};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    responderJSON(['error' => 'Error de conexión a la base de datos: ' . $e->getMessage()], 500);
}

// Ruta del volumen persistente en Easypanel: /var/www/html/naranja/uploads
$UPLOAD_DIR = '/var/www/html/naranja/uploads/logos/';
if (!is_dir($UPLOAD_DIR)) {
    @mkdir($UPLOAD_DIR, 0775, true);
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$hostUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'nuevoproyecto-naranjabackend.tidwyf.easypanel.host');
$baseDir = dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'));
$BASE_URL = rtrim($hostUrl . ($baseDir === '/' || $baseDir === '\\' ? '' : $baseDir), '/') . '/uploads/logos/';

$method  = (string)$_SERVER['REQUEST_METHOD'];
$action  = (string)($_GET['action'] ?? '');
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
        responderJSON(['error' => 'Error al listar proyectos: ' . $e->getMessage()], 500);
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
            responderJSON(['error' => 'Proyecto no encontrado'], 404);
        }
        responderJSON($row);
    } catch (Throwable $e) {
        responderJSON(['error' => 'Error al cargar detalle: ' . $e->getMessage()], 500);
    }
}

// 3. Guardar datos de un paso (POST JSON)
if ($method === 'POST' && $action === 'guardar_paso') {
    try {
        $input = json_decode((string)file_get_contents('php://input'), true) ?? [];
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) {
            responderJSON(['error' => 'ID de proyecto inválido'], 400);
        }

        $campos = [];
        $valores = [];
        $permitidos = [
            'dominio',
            'rubro',
            'descripcion_negocio',
            'referencia_visual',
            'paletas_colores_json',
            'paso_actual',
            'estado',
            'notas_aprobacion',
        ];
        foreach ($permitidos as $c) {
            if (array_key_exists($c, $input)) {
                $campos[] = "{$c} = ?";
                $valores[] = is_array($input[$c]) ? json_encode($input[$c], JSON_UNESCAPED_UNICODE) : $input[$c];
            }
        }

        if (empty($campos)) {
            responderJSON(['ok' => true]);
        }

        $valores[] = $id;
        $sql = 'UPDATE proyectos SET ' . implode(', ', $campos) . ' WHERE id = ?';
        $pdo->prepare($sql)->execute($valores);
        responderJSON(['ok' => true]);
    } catch (Throwable $e) {
        responderJSON(['error' => 'Error al guardar paso: ' . $e->getMessage()], 500);
    }
}

// 4. Subir logo -> Limpiar fondo -> Vectorizar a color con VTracer -> Extraer paleta
if ($method === 'POST' && $action === 'procesar_logo') {
    try {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0 || empty($_FILES['logo']['tmp_name'])) {
            responderJSON(['error' => 'ID de proyecto y archivo de logo requeridos'], 400);
        }

        $origFile = $_FILES['logo'];
        $ext = strtolower(pathinfo((string)($origFile['name'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
            responderJSON(['error' => 'Formato no permitido. Usa PNG, JPG, JPEG o WebP.'], 400);
        }

        $slug     = 'proj_' . $id . '_' . uniqid('', true);
        $origName = $slug . '_orig.' . $ext;
        $procName = $slug . '_sin_fondo.png';
        $svgName  = $slug . '_vector.svg';

        $origPath = $UPLOAD_DIR . $origName;
        $procPath = $UPLOAD_DIR . $procName;
        $svgPath  = $UPLOAD_DIR . $svgName;

        if (!@move_uploaded_file((string)$origFile['tmp_name'], $origPath)) {
            responderJSON(['error' => "No se pudo guardar el archivo en {$UPLOAD_DIR} (revisa permisos del volumen)."], 500);
        }

        $vectorizer = new LogoVectorizerService();
        $result = $vectorizer->vectorize($origPath, $svgPath, $procPath, [
            'remove_bg'        => true,
            'bg_tolerance'     => 38,
            'filter_speckle'   => 4,
            'color_precision'  => 6,
            'corner_threshold' => 60,
        ]);

        if (!$result['success']) {
            responderJSON(['error' => $result['error'] ?? 'Error al vectorizar con VTracer'], 500);
        }

        $hex = $result['palette_hex'];
        $paletas = [
            [
                'nombre'     => 'Paleta VTracer',
                'primario'   => $hex[0] ?? '#F97316',
                'secundario' => $hex[1] ?? '#1D1D1F',
                'acento'     => $hex[2] ?? '#F59E0B',
                'fondo'      => $hex[3] ?? '#F5F5F7',
            ],
        ];

        $logoOrigUrl = $BASE_URL . $origName;
        $logoProcUrl = $BASE_URL . $procName;
        $logoSvgUrl  = $BASE_URL . $svgName;
        $paletasJson = json_encode($paletas, JSON_UNESCAPED_UNICODE);

        $pdo->prepare("
            UPDATE proyectos
            SET logo_original_url = ?, logo_procesado_url = ?, logo_svg_url = ?, paletas_colores_json = ?
            WHERE id = ?
        ")->execute([$logoOrigUrl, $logoProcUrl, $logoSvgUrl, $paletasJson, $id]);

        $pngBase64 = base64_encode((string)@file_get_contents($procPath));

        responderJSON([
            'ok'                 => true,
            'success'            => true,
            'logo_original_url'  => $logoOrigUrl,
            'logo_procesado_url' => $logoProcUrl,
            'logo_svg_url'       => $logoSvgUrl,
            'logo_base64'        => $pngBase64,
            'palette_hex'        => $hex,
            'paletas'            => $paletas,
        ]);
    } catch (Throwable $e) {
        responderJSON(['error' => 'Error al procesar logo: ' . $e->getMessage()], 500);
    }
}

// 5A. Solo rediseñar / vectorizar visualmente la imagen con Gemini Image (Paso 1 de la barra de carga)
if ($method === 'POST' && $action === 'redisenar_logo_ia') {
    try {
        $input = json_decode((string)file_get_contents('php://input'), true) ?? [];
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) {
            responderJSON(['error' => 'ID inválido'], 400);
        }

        $apiKey = (string)$pdo->query("SELECT valor FROM configuracion WHERE clave='gemini_api_key'")->fetchColumn();
        if (trim($apiKey) === '') {
            responderJSON(['error' => 'Configura primero tu API Key de Gemini en la sección Configuración.'], 400);
        }

        $stP = $pdo->prepare('SELECT * FROM proyectos WHERE id = ? LIMIT 1');
        $stP->execute([$id]);
        $proj = $stP->fetch();
        if (!$proj || empty($proj['logo_procesado_url'])) {
            responderJSON(['error' => 'Primero sube y procesa el logo base en este paso.'], 400);
        }

        $baseFile = basename((string)$proj['logo_procesado_url']);
        $srcPng = $UPLOAD_DIR . $baseFile;
        if (!is_file($srcPng)) {
            responderJSON(['error' => "No se encontró el archivo PNG base en {$srcPng}. Vuelve a subir el logo base."], 404);
        }

        $customPrompt = '';
        try {
            $customPrompt = (string)($pdo->query("SELECT valor FROM configuracion WHERE clave='gemini_logo_prompt'")->fetchColumn() ?: '');
        } catch (Throwable $e) {
            $customPrompt = '';
        }

        $slug          = 'proj_' . $id . '_ia_' . uniqid();
        $redisenadoNom = $slug . '_redisenado_raw.png';
        $redisenadoRaw = $UPLOAD_DIR . $redisenadoNom;

        $beautifier = new LogoBeautifierService();
        $redesign = $beautifier->redesignLogoImage($srcPng, $redisenadoRaw, trim($apiKey), $customPrompt);

        if (!$redesign['ok'] || !is_file($redisenadoRaw) || filesize($redisenadoRaw) === 0) {
            responderJSON([
                'ok'    => false,
                'error' => 'Gemini Image no pudo rediseñar el logo: ' . ($redesign['error'] ?? 'respuesta vacía'),
            ], 502);
        }

        responderJSON([
            'ok'              => true,
            'slug'            => $slug,
            'redisenado_file' => $redisenadoNom,
            'redisenado_url'  => $BASE_URL . $redisenadoNom,
        ]);
    } catch (Throwable $e) {
        responderJSON(['error' => 'Error al rediseñar con IA: ' . $e->getMessage()], 500);
    }
}

// 5B. Una vez generada la imagen IA: limpiar fondo, extraer paleta/fuente y generar 4 variantes + SVG
if ($method === 'POST' && $action === 'generar_variantes_ia') {
    try {
        $input = json_decode((string)file_get_contents('php://input'), true) ?? [];
        $id = (int)($input['id'] ?? 0);
        $redisenadoFile = basename((string)($input['redisenado_file'] ?? ''));
        $slug = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($input['slug'] ?? ('proj_' . $id . '_ia_' . uniqid())));

        if ($id <= 0 || $redisenadoFile === '') {
            responderJSON(['error' => 'Faltan parámetros de la imagen generada por IA.'], 400);
        }

        $redisenadoRaw = $UPLOAD_DIR . $redisenadoFile;
        if (!is_file($redisenadoRaw)) {
            responderJSON(['error' => "No se encontró la imagen generada por IA en {$redisenadoRaw}."], 404);
        }

        $apiKey = (string)$pdo->query("SELECT valor FROM configuracion WHERE clave='gemini_api_key'")->fetchColumn();
        if (trim($apiKey) === '') {
            responderJSON(['error' => 'Configura primero tu API Key de Gemini.'], 400);
        }

        $redisenadoSinBg = $UPLOAD_DIR . $slug . '_redisenado_sin_fondo.png';
        $mejoradoNom     = $slug . '_mejorado.png';
        $webNom          = $slug . '_web.png';
        $negroNom        = $slug . '_negro.png';
        $blancoNom       = $slug . '_blanco.png';
        $svgNom          = $slug . '_vector.svg';

        $vectorizer = new LogoVectorizerService();
        $clean = $vectorizer->vectorize($redisenadoRaw, $UPLOAD_DIR . $svgNom, $redisenadoSinBg, [
            'remove_bg'        => true,
            'bg_tolerance'     => 28,
            'filter_speckle'   => 4,
            'color_precision'  => 6,
            'corner_threshold' => 60,
        ]);

        $sourceForVariants = ($clean['success'] && is_file($redisenadoSinBg))
            ? $redisenadoSinBg
            : $redisenadoRaw;

        $beautifier = new LogoBeautifierService();
        $ai = $beautifier->analyzeWithGemini($sourceForVariants, trim($apiKey));
        if (!$ai['ok']) {
            responderJSON(['error' => $ai['error']], 502);
        }

        $beautifier->generateVariants(
            $sourceForVariants,
            $UPLOAD_DIR . $mejoradoNom,
            $UPLOAD_DIR . $webNom,
            $UPLOAD_DIR . $negroNom,
            $UPLOAD_DIR . $blancoNom,
            $ai['brand'],
            $ai['secundario']
        );

        if (!is_file($UPLOAD_DIR . $mejoradoNom) || filesize($UPLOAD_DIR . $mejoradoNom) === 0) {
            responderJSON([
                'ok'    => false,
                'error' => 'No se pudo escribir el PNG mejorado en ' . $UPLOAD_DIR . ' (revisa permisos de escritura y volumen en Easypanel).',
            ], 500);
        }

        if (!is_file($UPLOAD_DIR . $svgNom)) {
            $vectorizer->vectorize($UPLOAD_DIR . $mejoradoNom, $UPLOAD_DIR . $svgNom, null, [
                'remove_bg'        => false,
                'filter_speckle'   => 4,
                'color_precision'  => 6,
                'corner_threshold' => 60,
            ]);
        }

        $paletas = [[
            'nombre'     => 'Paleta IA Mejorada',
            'primario'   => $ai['primario'],
            'secundario' => $ai['secundario'],
            'acento'     => $ai['acento'],
            'fondo'      => $ai['fondo'],
        ]];

        $urls = [
            'logo_mejorado_url' => $BASE_URL . $mejoradoNom,
            'logo_web_url'      => $BASE_URL . $webNom,
            'logo_negro_url'    => $BASE_URL . $negroNom,
            'logo_blanco_url'   => $BASE_URL . $blancoNom,
            'logo_svg_url'      => is_file($UPLOAD_DIR . $svgNom) ? ($BASE_URL . $svgNom) : null,
            'google_font'       => $ai['google_font'],
        ];

        $pdo->prepare("
            UPDATE proyectos
            SET logo_mejorado_url = ?, logo_web_url = ?, logo_negro_url = ?, logo_blanco_url = ?,
                logo_svg_url = COALESCE(?, logo_svg_url), google_font = ?, paletas_colores_json = ?
            WHERE id = ?
        ")->execute([
            $urls['logo_mejorado_url'],
            $urls['logo_web_url'],
            $urls['logo_negro_url'],
            $urls['logo_blanco_url'],
            $urls['logo_svg_url'],
            $urls['google_font'],
            json_encode($paletas, JSON_UNESCAPED_UNICODE),
            $id,
        ]);

        responderJSON([
            'ok'      => true,
            'brand'   => $ai['brand'],
            'paletas' => $paletas,
            'urls'    => $urls,
        ]);
    } catch (Throwable $e) {
        responderJSON(['error' => 'Error al generar variantes: ' . $e->getMessage()], 500);
    }
}

// 5C. Compatibilidad para el botón actual de Flutter (?action=embellecer_logo)
if ($method === 'POST' && $action === 'embellecer_logo') {
    try {
        $input = json_decode((string)file_get_contents('php://input'), true) ?? [];
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) {
            responderJSON(['error' => 'ID inválido'], 400);
        }

        $apiKey = (string)$pdo->query("SELECT valor FROM configuracion WHERE clave='gemini_api_key'")->fetchColumn();
        if (trim($apiKey) === '') {
            responderJSON(['error' => 'Configura primero tu API Key de Gemini en la sección Configuración.'], 400);
        }

        $stP = $pdo->prepare('SELECT * FROM proyectos WHERE id = ? LIMIT 1');
        $stP->execute([$id]);
        $proj = $stP->fetch();
        if (!$proj || empty($proj['logo_procesado_url'])) {
            responderJSON(['error' => 'Primero sube y procesa el logo base en este paso.'], 400);
        }

        $srcPng = $UPLOAD_DIR . basename((string)$proj['logo_procesado_url']);
        if (!is_file($srcPng)) {
            responderJSON(['error' => "No se encontró el archivo PNG base en {$srcPng}. Vuelve a subir el logo base."], 404);
        }

        $customPrompt = '';
        try {
            $customPrompt = (string)($pdo->query("SELECT valor FROM configuracion WHERE clave='gemini_logo_prompt'")->fetchColumn() ?: '');
        } catch (Throwable $e) {
            $customPrompt = '';
        }

        $slug            = 'proj_' . $id . '_ia_' . uniqid();
        $redisenadoRaw   = $UPLOAD_DIR . $slug . '_redisenado_raw.png';
        $redisenadoSinBg = $UPLOAD_DIR . $slug . '_redisenado_sin_fondo.png';
        $mejoradoNom     = $slug . '_mejorado.png';
        $webNom          = $slug . '_web.png';
        $negroNom        = $slug . '_negro.png';
        $blancoNom       = $slug . '_blanco.png';
        $svgNom          = $slug . '_vector.svg';

        $beautifier = new LogoBeautifierService();
        $redesign = $beautifier->redesignLogoImage($srcPng, $redisenadoRaw, trim($apiKey), $customPrompt);
        if (!$redesign['ok'] || !is_file($redisenadoRaw) || filesize($redisenadoRaw) === 0) {
            responderJSON([
                'ok'    => false,
                'error' => 'Gemini Image no pudo rediseñar el logo: ' . ($redesign['error'] ?? 'respuesta vacía'),
            ], 502);
        }

        $vectorizer = new LogoVectorizerService();
        $clean = $vectorizer->vectorize($redisenadoRaw, $UPLOAD_DIR . $svgNom, $redisenadoSinBg, [
            'remove_bg'        => true,
            'bg_tolerance'     => 28,
            'filter_speckle'   => 4,
            'color_precision'  => 6,
            'corner_threshold' => 60,
        ]);

        $sourceForVariants = ($clean['success'] && is_file($redisenadoSinBg))
            ? $redisenadoSinBg
            : $redisenadoRaw;

        $ai = $beautifier->analyzeWithGemini($sourceForVariants, trim($apiKey));
        if (!$ai['ok']) {
            responderJSON(['error' => $ai['error']], 502);
        }

        $beautifier->generateVariants(
            $sourceForVariants,
            $UPLOAD_DIR . $mejoradoNom,
            $UPLOAD_DIR . $webNom,
            $UPLOAD_DIR . $negroNom,
            $UPLOAD_DIR . $blancoNom,
            $ai['brand'],
            $ai['secundario']
        );

        if (!is_file($UPLOAD_DIR . $mejoradoNom) || filesize($UPLOAD_DIR . $mejoradoNom) === 0) {
            responderJSON([
                'ok'    => false,
                'error' => 'No se pudo escribir el PNG mejorado en ' . $UPLOAD_DIR . ' (revisa permisos de escritura y volumen en Easypanel).',
            ], 500);
        }

        if (!is_file($UPLOAD_DIR . $svgNom)) {
            $vectorizer->vectorize($UPLOAD_DIR . $mejoradoNom, $UPLOAD_DIR . $svgNom, null, [
                'remove_bg'        => false,
                'filter_speckle'   => 4,
                'color_precision'  => 6,
                'corner_threshold' => 60,
            ]);
        }

        $paletas = [[
            'nombre'     => 'Paleta IA Mejorada',
            'primario'   => $ai['primario'],
            'secundario' => $ai['secundario'],
            'acento'     => $ai['acento'],
            'fondo'      => $ai['fondo'],
        ]];

        $urls = [
            'logo_mejorado_url' => $BASE_URL . $mejoradoNom,
            'logo_web_url'      => $BASE_URL . $webNom,
            'logo_negro_url'    => $BASE_URL . $negroNom,
            'logo_blanco_url'   => $BASE_URL . $blancoNom,
            'logo_svg_url'      => is_file($UPLOAD_DIR . $svgNom) ? ($BASE_URL . $svgNom) : null,
            'google_font'       => $ai['google_font'],
        ];

        $pdo->prepare("
            UPDATE proyectos
            SET logo_mejorado_url = ?, logo_web_url = ?, logo_negro_url = ?, logo_blanco_url = ?,
                logo_svg_url = COALESCE(?, logo_svg_url), google_font = ?, paletas_colores_json = ?
            WHERE id = ?
        ")->execute([
            $urls['logo_mejorado_url'],
            $urls['logo_web_url'],
            $urls['logo_negro_url'],
            $urls['logo_blanco_url'],
            $urls['logo_svg_url'],
            $urls['google_font'],
            json_encode($paletas, JSON_UNESCAPED_UNICODE),
            $id,
        ]);

        responderJSON([
            'ok'      => true,
            'brand'   => $ai['brand'],
            'paletas' => $paletas,
            'urls'    => $urls,
        ]);
    } catch (Throwable $e) {
        responderJSON(['error' => 'Error al embellecer logo: ' . $e->getMessage()], 500);
    }
}

responderJSON(['error' => 'Acción no encontrada: ' . $action], 404);
