<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(0);
ob_start();

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Content-Type: application/json; charset=UTF-8');

function sendJson(array $payload, int $statusCode = 200): never
{
    if (ob_get_length() !== false && ob_get_length() > 0) {
        ob_end_clean();
    }
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    if (ob_get_length() !== false && ob_get_length() > 0) {
        ob_end_clean();
    }
    http_response_code(200);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson([
        'success' => false,
        'error'   => 'Método no permitido. Usa POST multipart/form-data.',
    ], 405);
}

require_once __DIR__ . '/services/LogoVectorizerService.php';

try {
    if (empty($_FILES['logo']) || !is_array($_FILES['logo'])) {
        sendJson([
            'success' => false,
            'error'   => 'No se recibió ningún archivo en el campo "logo".',
        ], 400);
    }

    $file = $_FILES['logo'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        sendJson([
            'success' => false,
            'error'   => 'Error al subir el archivo (código PHP ' . (int)$file['error'] . ').',
        ], 400);
    }

    // Validar tamaño máximo (10 MB)
    $maxBytes = 10 * 1024 * 1024;
    if (($file['size'] ?? 0) > $maxBytes) {
        sendJson([
            'success' => false,
            'error'   => 'El archivo supera el límite permitido de 10 MB.',
        ], 400);
    }

    // Validar extensión y tipo MIME real
    $originalName = (string)($file['name'] ?? '');
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedExt = ['png', 'jpg', 'jpeg', 'webp'];
    if (!in_array($ext, $allowedExt, true)) {
        sendJson([
            'success' => false,
            'error'   => 'Formato no permitido. Solo se aceptan PNG, JPG, JPEG o WebP.',
        ], 400);
    }

    $tmpPath = (string)$file['tmp_name'];
    $imgInfo = @getimagesize($tmpPath);
    $allowedMime = ['image/png', 'image/jpeg', 'image/webp'];
    if ($imgInfo === false || !in_array((string)($imgInfo['mime'] ?? ''), $allowedMime, true)) {
        sendJson([
            'success' => false,
            'error'   => 'El archivo subido no es una imagen válida.',
        ], 400);
    }

    $uploadDir = __DIR__ . '/uploads/logos/';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        sendJson([
            'success' => false,
            'error'   => 'No se pudo crear el directorio /uploads/logos/.',
        ], 500);
    }

    $slug = 'logo_' . uniqid('', true);
    $savedInput = $uploadDir . $slug . '_orig.' . $ext;
    $outputPng  = $uploadDir . $slug . '_sin_fondo.png';
    $outputSvg  = $uploadDir . $slug . '_vector.svg';

    if (!@move_uploaded_file($tmpPath, $savedInput)) {
        sendJson([
            'success' => false,
            'error'   => 'No se pudo mover el archivo subido al directorio de destino.',
        ], 500);
    }

    $vectorizer = new LogoVectorizerService();
    $result = $vectorizer->vectorize($savedInput, $outputSvg, $outputPng, [
        'remove_bg'        => true,
        'bg_tolerance'     => 38,
        'filter_speckle'   => 4,
        'color_precision'  => 6,
        'corner_threshold' => 60,
    ]);

    if (!$result['success']) {
        @unlink($savedInput);
        @unlink($outputPng);
        sendJson($result, 500);
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'nuevoproyecto-naranjabackend.tidwyf.easypanel.host');
    $baseDir = dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'));
    $baseUrl = rtrim($scheme . '://' . $host . ($baseDir === '/' || $baseDir === '\\' ? '' : $baseDir), '/') . '/uploads/logos/';

    sendJson([
        'success'            => true,
        'logo_original_url'  => $baseUrl . basename($savedInput),
        'logo_procesado_url' => $baseUrl . basename($outputPng),
        'logo_svg_url'       => $baseUrl . basename($outputSvg),
        'svg_content'        => $result['svg_content'],
        'palette_hex'        => $result['palette_hex'],
        'error'              => null,
    ], 200);
} catch (Throwable $e) {
    sendJson([
        'success' => false,
        'error'   => 'Error inesperado en el servidor: ' . $e->getMessage(),
    ], 500);
}