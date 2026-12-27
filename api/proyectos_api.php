<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(0);
@ini_set('memory_limit', '256M');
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

$scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$hostUrl  = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'nuevoproyecto-naranjabackend.tidwyf.easypanel.host');
$baseDir  = dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'));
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
            'google_font',
            'secciones_json',
            'mision',
            'vision',
            'historia',
            'quienes_somos',
            'homepage_opciones_json',
            'homepage_seleccionada',
            'paso_actual',
            'estado',
            'notas_aprobacion',
        ];
        foreach ($permitidos as $c) {
            if (array_key_exists($c, $input)) {
                $campos[] = "{$c} = ?";
                $valores[] = is_array($input[$c]) ? json_encode($input[$c], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $input[$c];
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

// 4. Subir manualmente una variante de logo (Admin)
if ($method === 'POST' && $action === 'subir_variante_logo') {
    try {
        $id   = (int)($_POST['id'] ?? 0);
        $tipo = (string)($_POST['tipo'] ?? '');

        $mapaTipos = [
            'original' => ['col' => 'logo_original_url', 'exts' => ['png', 'jpg', 'jpeg', 'webp'], 'suffix' => 'orig'],
            'mejorado' => ['col' => 'logo_mejorado_url', 'exts' => ['png', 'webp'],                'suffix' => 'mejorado'],
            'web'      => ['col' => 'logo_web_url',      'exts' => ['png', 'webp'],                'suffix' => 'web'],
            'negro'    => ['col' => 'logo_negro_url',    'exts' => ['png', 'webp'],                'suffix' => 'negro'],
            'blanco'   => ['col' => 'logo_blanco_url',   'exts' => ['png', 'webp'],                'suffix' => 'blanco'],
            'svg'      => ['col' => 'logo_svg_url',      'exts' => ['svg'],                        'suffix' => 'vector'],
        ];

        if ($id <= 0 || !isset($mapaTipos[$tipo]) || empty($_FILES['archivo']['tmp_name'])) {
            responderJSON(['error' => 'ID, tipo válido y archivo son requeridos.'], 400);
        }

        $cfg  = $mapaTipos[$tipo];
        $file = $_FILES['archivo'];
        $ext  = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));

        if (!in_array($ext, $cfg['exts'], true)) {
            responderJSON([
                'error' => 'Formato no permitido para ' . $tipo . '. Permitidos: ' . implode(', ', $cfg['exts']),
            ], 400);
        }

        $nombreArchivo = 'proj_' . $id . '_' . $cfg['suffix'] . '_' . uniqid() . '.' . $ext;
        $rutaDestino   = $UPLOAD_DIR . $nombreArchivo;

        if (!@move_uploaded_file((string)$file['tmp_name'], $rutaDestino)) {
            responderJSON(['error' => "No se pudo guardar el archivo en {$UPLOAD_DIR} (revisa permisos del volumen)."], 500);
        }

        $url = $BASE_URL . $nombreArchivo;
        $col = $cfg['col'];

        if ($tipo === 'mejorado') {
            $pdo->prepare("UPDATE proyectos SET {$col} = ?, logo_procesado_url = ? WHERE id = ?")
                ->execute([$url, $url, $id]);
        } else {
            $pdo->prepare("UPDATE proyectos SET {$col} = ? WHERE id = ?")
                ->execute([$url, $id]);
        }

        responderJSON([
            'ok'    => true,
            'tipo'  => $tipo,
            'campo' => $col,
            'url'   => $url,
        ]);
    } catch (Throwable $e) {
        responderJSON(['error' => 'Error al subir variante: ' . $e->getMessage()], 500);
    }
}

responderJSON(['error' => 'Acción no encontrada: ' . $action], 404);