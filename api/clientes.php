<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}
<?php
require_once __DIR__ . '/db.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $stmt = $pdo->query("SELECT id, nombre, empresa, email, telefono, direccion, rol, activo, creado_en FROM usuarios WHERE rol = 'cliente' ORDER BY id DESC");
    echo json_encode($stmt->fetchAll());
    exit();
}

if ($method === 'POST') {
    $data = json_decode(file_get_contents("php://input"), true);

    $nombre    = trim($data['nombre'] ?? '');
    $empresa   = trim($data['empresa'] ?? '');
    $email     = trim($data['email'] ?? '');
    $telefono  = trim($data['telefono'] ?? '');
    $direccion = trim($data['direccion'] ?? '');
    $password  = $data['password'] ?? 'Naranja2026!';

    if (empty($nombre) || empty($email) || empty($telefono) || empty($direccion)) {
        http_response_code(400);
        echo json_encode(["error" => "Nombre, email, teléfono y dirección de facturación son obligatorios."]);
        exit();
    }

    $hash = password_hash($password, PASSWORD_BCRYPT);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO usuarios (nombre, empresa, email, password_hash, rol, telefono, direccion, activo, creado_en)
            VALUES (:nombre, :empresa, :email, :hash, 'cliente', :telefono, :direccion, 1, NOW())
        ");
        $stmt->execute([
            ':nombre'    => $nombre,
            ':empresa'   => $empresa,
            ':email'     => $email,
            ':hash'      => $hash,
            ':telefono'  => $telefono,
            ':direccion' => $direccion,
        ]);

        http_response_code(201);
        echo json_encode(["id" => $pdo->lastInsertId(), "mensaje" => "Cliente registrado correctamente"]);
    } catch (PDOException $e) {
        http_response_code(400);
        echo json_encode(["error" => "No se pudo registrar el cliente: " . $e->getMessage()]);
    }
    exit();
}