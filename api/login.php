<?php
require_once 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "error" => "Método no permitido"]);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);
$email = trim($input['email'] ?? '');
$password = $input['password'] ?? '';

if (empty($email) || empty($password)) {
    http_response_code(400);
    echo json_encode(["success" => false, "error" => "Completa correo y contraseña"]);
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM usuarios WHERE email = :email LIMIT 1");
$stmt->execute(['email' => $email]);
$usuario = $stmt->fetch();

if (!$usuario || !password_verify($password, $usuario['password_hash'])) {
    http_response_code(401);
    echo json_encode(["success" => false, "error" => "Correo o contraseña incorrectos"]);
    exit;
}

unset($usuario['password_hash']);
$usuario['token'] = bin2hex(random_bytes(24));

echo json_encode([
    "success" => true,
    "usuario" => $usuario
]);