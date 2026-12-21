<?php
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(0);
ob_start();

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Content-Type: application/json; charset=UTF-8');

function outJson(array $data, int $code = 200): never {
    if (ob_get_length()) ob_end_clean();
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') outJson([], 200);

$host = getenv('DB_HOST') ?: 'nuevoproyecto_base_de_datos';
$db   = getenv('DB_NAME') ?: 'naranja_dashboard';
$user = getenv('DB_USER') ?: 'oefresca';
$pass = getenv('DB_PASS') ?: 'Oefs18009147$';

try {
    $pdo = new PDO("mysql:host={$host};dbname={$db};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    outJson(['error' => 'Error de conexión BD: ' . $e->getMessage()], 500);
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $st = $pdo->query("SELECT clave, valor FROM configuracion");
    $map = [];
    foreach ($st->fetchAll() as $r) {
        $map[$r['clave']] = $r['clave'] === 'gemini_api_key' && !empty($r['valor'])
            ? substr($r['valor'], 0, 6) . '••••••••' . substr($r['valor'], -4)
            : $r['valor'];
    }
    $hasKey = !empty($pdo->query("SELECT valor FROM configuracion WHERE clave='gemini_api_key'")->fetchColumn());
    outJson(['ok' => true, 'config' => $map, 'has_gemini_key' => $hasKey]);
}

if ($method === 'POST') {
    $input = json_decode((string)file_get_contents('php://input'), true) ?? [];
    $key = trim((string)($input['gemini_api_key'] ?? ''));
    if ($key === '') {
        outJson(['error' => 'La API Key no puede estar vacía'], 400);
    }
    $st = $pdo->prepare("
        INSERT INTO configuracion (clave, valor) VALUES ('gemini_api_key', ?)
        ON DUPLICATE KEY UPDATE valor = VALUES(valor)
    ");
    $st->execute([$key]);
    outJson(['ok' => true, 'mensaje' => 'API Key de Gemini guardada correctamente']);
}

outJson(['error' => 'Método no soportado'], 405);