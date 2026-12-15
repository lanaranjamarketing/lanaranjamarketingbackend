<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$host = getenv('DB_HOST') ?: 'base_de_datos';
$db   = getenv('DB_NAME') ?: 'naranja_dashboard';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["error" => "Error BD: " . $e->getMessage()]);
    exit();
}

$recurso = $_GET['recurso'] ?? '';
$method  = $_SERVER['REQUEST_METHOD'];
$input   = json_decode(file_get_contents("php://input"), true) ?: [];

try {
    // 1. CLIENTES
    if ($recurso === 'clientes') {
        if ($method === 'GET') {
            $stmt = $pdo->query("SELECT id, nombre, empresa, email, telefono, direccion, rol, activo FROM usuarios WHERE rol = 'cliente' ORDER BY id DESC");
            echo json_encode($stmt->fetchAll());
            exit();
        }
        if ($method === 'POST') {
            $nombre    = trim($input['nombre'] ?? '');
            $empresa   = trim($input['empresa'] ?? '');
            $email     = trim($input['email'] ?? '');
            $telefono  = trim($input['telefono'] ?? '');
            $direccion = trim($input['direccion'] ?? '');
            $password  = $input['password'] ?? 'Naranja2026!';

            if ($nombre === '' || $email === '' || $telefono === '' || $direccion === '') {
                http_response_code(400);
                echo json_encode(["error" => "Nombre, email, teléfono y dirección de facturación son obligatorios."]);
                exit();
            }

            $stmt = $pdo->prepare("INSERT INTO usuarios (nombre, empresa, email, password_hash, rol, telefono, direccion, activo, creado_en) VALUES (?, ?, ?, ?, 'cliente', ?, ?, 1, NOW())");
            $stmt->execute([$nombre, $empresa, $email, password_hash($password, PASSWORD_BCRYPT), $telefono, $direccion]);
            http_response_code(201);
            echo json_encode(["id" => $pdo->lastInsertId(), "ok" => true]);
            exit();
        }
    }

    // 2. SERVICIOS
    if ($recurso === 'servicios') {
        if ($method === 'GET') {
            $uid = $_GET['usuario_id'] ?? null;
            if ($uid) {
                $stmt = $pdo->prepare("SELECT s.*, u.nombre AS cliente_nombre, u.email AS cliente_email FROM servicios_activos s INNER JOIN usuarios u ON u.id = s.usuario_id WHERE s.usuario_id = ? ORDER BY s.id DESC");
                $stmt->execute([$uid]);
            } else {
                $stmt = $pdo->query("SELECT s.*, u.nombre AS cliente_nombre, u.email AS cliente_email FROM servicios_activos s INNER JOIN usuarios u ON u.id = s.usuario_id ORDER BY s.id DESC");
            }
            echo json_encode($stmt->fetchAll());
            exit();
        }
        if ($method === 'POST') {
            $uid       = (int)($input['usuario_id'] ?? 0);
            $tipo      = $input['tipo_servicio'] ?? 'Hosting';
            $nombre    = trim($input['nombre_servicio'] ?? '');
            $dominio   = trim($input['dominio_asociado'] ?? '');
            $modalidad = $input['modalidad_pago'] ?? 'periodico';
            $inicial   = (float)($input['monto_inicial'] ?? 0);
            $periodico = (float)($input['monto_periodico'] ?? 0);
            $ciclo     = $input['ciclo_facturacion'] ?? 'mensual';
            $activo    = isset($input['activo']) ? (int)$input['activo'] : 1;

            if ($uid <= 0 || $nombre === '') {
                http_response_code(400);
                echo json_encode(["error" => "Cliente y nombre del servicio son obligatorios."]);
                exit();
            }
            if ($modalidad === 'unico') { $periodico = 0; $ciclo = 'ninguno'; }
            if ($modalidad === 'periodico') { $inicial = 0; }

            $stmt = $pdo->prepare("INSERT INTO servicios_activos (usuario_id, tipo_servicio, nombre_servicio, dominio_asociado, modalidad_pago, monto_inicial, monto_periodico, ciclo_facturacion, activo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$uid, $tipo, $nombre, $dominio, $modalidad, $inicial, $periodico, $ciclo, $activo]);
            http_response_code(201);
            echo json_encode(["id" => $pdo->lastInsertId(), "ok" => true]);
            exit();
        }
        if ($method === 'PATCH' || $method === 'PUT') {
            $id     = (int)($input['id'] ?? 0);
            $activo = isset($input['activo']) ? (int)$input['activo'] : 0;
            $stmt   = $pdo->prepare("UPDATE servicios_activos SET activo = ? WHERE id = ?");
            $stmt->execute([$activo, $id]);
            echo json_encode(["ok" => true, "activo" => $activo]);
            exit();
        }
    }

    // 3. DOCUMENTOS / PRESUPUESTOS
    if ($recurso === 'documentos') {
        if ($method === 'GET') {
            $uid  = $_GET['usuario_id'] ?? null;
            $tipo = $_GET['tipo'] ?? null;
            $where = [];
            $params = [];
            if ($uid) { $where[] = "d.usuario_id = ?"; $params[] = $uid; }
            if ($tipo) { $where[] = "d.tipo = ?"; $params[] = $tipo; }

            $sql = "SELECT d.*, u.nombre AS cliente_nombre, u.email AS cliente_email, u.telefono AS cliente_telefono, u.direccion AS direccion_facturacion FROM documentos d INNER JOIN usuarios u ON u.id = d.usuario_id";
            if ($where) $sql .= " WHERE " . implode(" AND ", $where);
            $sql .= " ORDER BY d.id DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            echo json_encode($stmt->fetchAll());
            exit();
        }
        if ($method === 'POST') {
            $uid    = (int)($input['usuario_id'] ?? 0);
            $titulo = trim($input['titulo'] ?? 'Presupuesto');
            $tipo   = $input['tipo'] ?? 'presupuesto';
            $estado = $input['estado'] ?? 'pendiente';
            $items  = $input['items'] ?? [];

            if ($uid <= 0) {
                http_response_code(400);
                echo json_encode(["error" => "Debes asociar un cliente."]);
                exit();
            }

            $total = 0.0;
            foreach ($items as $it) {
                $total += ((float)($it['cantidad'] ?? 1)) * ((float)($it['precio_unitario'] ?? 0));
            }

            $stmt = $pdo->prepare("INSERT INTO documentos (usuario_id, tipo, titulo, total, estado, creado_en) VALUES (?, ?, ?, ?, ?, NOW())");
            $stmt->execute([$uid, $tipo, $titulo, $total, $estado]);
            $docId = $pdo->lastInsertId();

            if (!empty($items)) {
                $stmtIt = $pdo->prepare("INSERT INTO documento_items (documento_id, descripcion, cantidad, precio_unitario, subtotal) VALUES (?, ?, ?, ?, ?)");
                foreach ($items as $it) {
                    $c = (float)($it['cantidad'] ?? 1);
                    $p = (float)($it['precio_unitario'] ?? 0);
                    $stmtIt->execute([$docId, trim($it['descripcion'] ?? ''), $c, $p, $c * $p]);
                }
            }
            http_response_code(201);
            echo json_encode(["id" => $docId, "ok" => true]);
            exit();
        }
    }

    http_response_code(400);
    echo json_encode(["error" => "Recurso no válido"]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(["error" => $e->getMessage()]);
}