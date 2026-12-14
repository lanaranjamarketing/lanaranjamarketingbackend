<?php
require_once 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(["error" => "Método no permitido"]);
    exit;
}

$usuarioId = isset($_GET['usuario_id']) ? intval($_GET['usuario_id']) : 0;

if ($usuarioId <= 0) {
    http_response_code(400);
    echo json_encode(["error" => "ID de usuario inválido"]);
    exit;
}

$stmt = $pdo->prepare("
    SELECT * FROM servicios_activos
    WHERE usuario_id = :usuario_id
    ORDER BY id DESC
");
$stmt->execute(['usuario_id' => $usuarioId]);
$servicios = $stmt->fetchAll();

echo json_encode($servicios);