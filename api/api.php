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
            http_response_code(200);
            echo json_encode(["id" => $pdo->lastInsertId(), "ok" => true]);
            exit();
        }
        if ($method === 'PUT') {
            $id        = intval($_GET['id'] ?? $input['id'] ?? 0);
            $nombre    = trim($input['nombre'] ?? '');
            $empresa   = trim($input['empresa'] ?? '');
            $email     = trim($input['email'] ?? '');
            $telefono  = trim($input['telefono'] ?? '');
            $direccion = trim($input['direccion'] ?? '');

            $stmt = $pdo->prepare("UPDATE usuarios SET nombre = ?, empresa = ?, email = ?, telefono = ?, direccion = ? WHERE id = ?");
            $stmt->execute([$nombre, $empresa, $email, $telefono, $direccion, $id]);
            echo json_encode(["ok" => true]);
            exit();
        }
        if ($method === 'DELETE') {
            $id = intval($_GET['id'] ?? 0);
            $stmt = $pdo->prepare("DELETE FROM usuarios WHERE id = ? AND rol = 'cliente'");
            $stmt->execute([$id]);
            echo json_encode(["ok" => true]);
            exit();
        }
    }

    // 2. SERVICIOS (Catálogo independiente)
    if ($recurso === 'servicios') {
        if ($method === 'GET') {
            $stmt = $pdo->query("
                SELECT s.*, 
                       (SELECT COUNT(*) FROM cliente_servicios cs WHERE cs.servicio_id = s.id AND cs.estado = 'activo') AS clientes_activos
                FROM servicios s
                ORDER BY s.id DESC
            ");
            echo json_encode($stmt->fetchAll());
            exit();
        }

        if ($method === 'POST') {
            $nombre = trim($input['nombre'] ?? '');
            if ($nombre === '') {
                http_response_code(400);
                echo json_encode(['error' => 'El nombre del servicio es obligatorio.']);
                exit();
            }

            $stmt = $pdo->prepare("
                INSERT INTO servicios (nombre, categoria, descripcion, precio, ciclo, activo)
                VALUES (:nombre, :categoria, :descripcion, :precio, :ciclo, :activo)
            ");
            $stmt->execute([
                ':nombre'      => $nombre,
                ':categoria'   => trim($input['categoria'] ?? 'General'),
                ':descripcion' => trim($input['descripcion'] ?? ''),
                ':precio'      => floatval($input['precio'] ?? 0),
                ':ciclo'       => $input['ciclo'] ?? 'mensual',
                ':activo'      => isset($input['activo']) ? (int)$input['activo'] : 1,
            ]);
            http_response_code(200);
            echo json_encode(['ok' => true, 'id' => $pdo->lastInsertId()]);
            exit();
        }

        if ($method === 'PUT') {
            $id = intval($_GET['id'] ?? $input['id'] ?? 0);
            $stmt = $pdo->prepare("
                UPDATE servicios 
                SET nombre = :nombre, categoria = :categoria, descripcion = :descripcion, 
                    precio = :precio, ciclo = :ciclo, activo = :activo
                WHERE id = :id
            ");
            $stmt->execute([
                ':id'          => $id,
                ':nombre'      => trim($input['nombre'] ?? ''),
                ':categoria'   => trim($input['categoria'] ?? 'General'),
                ':descripcion' => trim($input['descripcion'] ?? ''),
                ':precio'      => floatval($input['precio'] ?? 0),
                ':ciclo'       => $input['ciclo'] ?? 'mensual',
                ':activo'      => isset($input['activo']) ? (int)$input['activo'] : 1,
            ]);
            echo json_encode(['ok' => true]);
            exit();
        }

        if ($method === 'DELETE') {
            $id = intval($_GET['id'] ?? 0);
            $stmt = $pdo->prepare("DELETE FROM servicios WHERE id = :id");
            $stmt->execute([':id' => $id]);
            echo json_encode(['ok' => true]);
            exit();
        }
    }

    // 3. CLIENTE_SERVICIOS (0 o varios servicios por cliente)
    if ($recurso === 'cliente_servicios') {
        if ($method === 'GET') {
            $clienteId = intval($_GET['cliente_id'] ?? 0);
            if ($clienteId > 0) {
                $stmt = $pdo->prepare("
                    SELECT cs.*, s.nombre AS servicio_nombre, s.categoria, s.ciclo
                    FROM cliente_servicios cs
                    INNER JOIN servicios s ON s.id = cs.servicio_id
                    WHERE cs.cliente_id = :cid
                    ORDER BY cs.id DESC
                ");
                $stmt->execute([':cid' => $clienteId]);
            } else {
                $stmt = $pdo->query("
                    SELECT cs.*, s.nombre AS servicio_nombre, s.categoria, s.ciclo
                    FROM cliente_servicios cs
                    INNER JOIN servicios s ON s.id = cs.servicio_id
                    ORDER BY cs.id DESC
                ");
            }
            echo json_encode($stmt->fetchAll());
            exit();
        }

        if ($method === 'POST') {
            $stmt = $pdo->prepare("
                INSERT INTO cliente_servicios (cliente_id, servicio_id, precio_acordado, estado, fecha_inicio, fecha_renovacion, notas)
                VALUES (:cliente_id, :servicio_id, :precio_acordado, :estado, :fecha_inicio, :fecha_renovacion, :notas)
            ");
            $stmt->execute([
                ':cliente_id'       => intval($input['cliente_id']),
                ':servicio_id'      => intval($input['servicio_id']),
                ':precio_acordado'  => floatval($input['precio_acordado'] ?? 0),
                ':estado'           => $input['estado'] ?? 'activo',
                ':fecha_inicio'     => !empty($input['fecha_inicio']) ? $input['fecha_inicio'] : date('Y-m-d'),
                ':fecha_renovacion' => !empty($input['fecha_renovacion']) ? $input['fecha_renovacion'] : null,
                ':notas'            => trim($input['notas'] ?? ''),
            ]);
            http_response_code(200);
            echo json_encode(['ok' => true, 'id' => $pdo->lastInsertId()]);
            exit();
        }

        if ($method === 'PUT') {
            $id = intval($_GET['id'] ?? $input['id'] ?? 0);
            $stmt = $pdo->prepare("
                UPDATE cliente_servicios 
                SET estado = :estado, precio_acordado = :precio_acordado, fecha_renovacion = :fecha_renovacion, notas = :notas
                WHERE id = :id
            ");
            $stmt->execute([
                ':id'               => $id,
                ':estado'           => $input['estado'] ?? 'activo',
                ':precio_acordado'  => floatval($input['precio_acordado'] ?? 0),
                ':fecha_renovacion' => !empty($input['fecha_renovacion']) ? $input['fecha_renovacion'] : null,
                ':notas'            => trim($input['notas'] ?? ''),
            ]);
            echo json_encode(['ok' => true]);
            exit();
        }

        if ($method === 'DELETE') {
            $id = intval($_GET['id'] ?? 0);
            $stmt = $pdo->prepare("DELETE FROM cliente_servicios WHERE id = :id");
            $stmt->execute([':id' => $id]);
            echo json_encode(['ok' => true]);
            exit();
        }
    }

    // 4. DOCUMENTOS / PRESUPUESTOS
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
            http_response_code(200);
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