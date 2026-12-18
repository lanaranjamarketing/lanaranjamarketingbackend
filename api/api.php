<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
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
    echo json_encode(["error" => "Error de conexión a la base de datos"]);
    exit;
}

$recurso = $_GET['recurso'] ?? '';
$method  = $_SERVER['REQUEST_METHOD'];
$id      = isset($_GET['id']) ? (int)$_GET['id'] : null;
$input   = json_decode(file_get_contents("php://input"), true) ?? [];

// ========================
// 1. SERVICIOS (ÚNICO LUGAR DONDE SE SETEA EL % DE COMISIÓN)
// ========================
if ($recurso === 'servicios') {
    if ($method === 'GET') {
        $stmt = $pdo->query("
            SELECT s.*,
                   (SELECT COUNT(*) FROM cliente_servicios cs WHERE cs.servicio_id = s.id AND cs.estado = 'activo') AS clientes_activos
            FROM servicios s
            ORDER BY s.id DESC
        ");
        echo json_encode($stmt->fetchAll());
        exit;
    }

    if ($method === 'POST') {
        $stmt = $pdo->prepare("
            INSERT INTO servicios (nombre, categoria, descripcion, precio, comision_porcentaje, ciclo, activo)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            trim($input['nombre'] ?? ''),
            trim($input['categoria'] ?? 'General'),
            trim($input['descripcion'] ?? ''),
            (float)($input['precio'] ?? 0),
            (float)($input['comision_porcentaje'] ?? 10),
            $input['ciclo'] ?? 'mensual',
            isset($input['activo']) ? (int)$input['activo'] : 1
        ]);
        echo json_encode(["ok" => true, "id" => $pdo->lastInsertId()]);
        exit;
    }

    if ($method === 'PUT') {
        $sid = $id ?? (int)($input['id'] ?? 0);
        $stmt = $pdo->prepare("
            UPDATE servicios
            SET nombre = ?, categoria = ?, descripcion = ?, precio = ?, comision_porcentaje = ?, ciclo = ?, activo = ?
            WHERE id = ?
        ");
        $stmt->execute([
            trim($input['nombre'] ?? ''),
            trim($input['categoria'] ?? 'General'),
            trim($input['descripcion'] ?? ''),
            (float)($input['precio'] ?? 0),
            (float)($input['comision_porcentaje'] ?? 10),
            $input['ciclo'] ?? 'mensual',
            isset($input['activo']) ? (int)$input['activo'] : 1,
            $sid
        ]);
        echo json_encode(["ok" => true]);
        exit;
    }

    if ($method === 'DELETE' && $id) {
        $pdo->prepare("DELETE FROM servicios WHERE id = ?")->execute([$id]);
        echo json_encode(["ok" => true]);
        exit;
    }
}

// ========================
// 2. VENDEDORES (SIN % DE COMISIÓN PROPIO — SOLO CÓDIGO DE AFILIADO)
// ========================
if ($recurso === 'vendedores') {
    if ($method === 'GET') {
        $stmt = $pdo->query("
            SELECT v.*,
                   (SELECT COUNT(*) FROM cliente_servicios cs WHERE cs.vendedor_id = v.id AND cs.estado = 'activo') AS ventas_activas,
                   (SELECT COALESCE(SUM(cs.comision_monto), 0) FROM cliente_servicios cs WHERE cs.vendedor_id = v.id AND cs.estado = 'activo') AS comisiones_totales
            FROM vendedores v
            ORDER BY v.id DESC
        ");
        echo json_encode($stmt->fetchAll());
        exit;
    }

    if ($method === 'POST') {
        $nombre   = trim($input['nombre'] ?? '');
        $email    = trim($input['email'] ?? '');
        $telefono = trim($input['telefono'] ?? '');
        $codigo   = strtoupper(trim($input['codigo_afiliado'] ?? ''));
        $activo   = isset($input['activo']) ? (int)$input['activo'] : 1;
        $password = !empty($input['password']) ? $input['password'] : 'password';

        if ($nombre === '' || $email === '') {
            http_response_code(400);
            echo json_encode(["error" => "Nombre y correo son obligatorios"]);
            exit;
        }

        if ($codigo === '') {
            $prefijo = strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', $nombre), 0, 4) ?: 'VEND');
            $codigo = $prefijo . '-' . rand(100, 999);
        }

        try {
            $pdo->beginTransaction();

            $hash = password_hash($password, PASSWORD_BCRYPT);
            $stmtUser = $pdo->prepare("
                INSERT INTO usuarios (nombre, empresa, email, password_hash, rol, codigo_afiliado, telefono, direccion, activo, creado_en)
                VALUES (?, 'La Naranja Marketing', ?, ?, 'vendedor', ?, ?, 'Hazleton, PA', ?, NOW())
            ");
            $stmtUser->execute([$nombre, $email, $hash, $codigo, $telefono, $activo]);
            $usuarioId = $pdo->lastInsertId();

            $stmt = $pdo->prepare("
                INSERT INTO vendedores (usuario_id, nombre, email, telefono, codigo_afiliado, activo)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$usuarioId, $nombre, $email, $telefono, $codigo, $activo]);
            $vendedorId = $pdo->lastInsertId();

            $pdo->commit();
            echo json_encode(["ok" => true, "id" => $vendedorId, "codigo_afiliado" => $codigo]);
        } catch (PDOException $e) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(["error" => "El correo o código de afiliado ya está registrado"]);
        }
        exit;
    }

    if ($method === 'PUT') {
        $vid      = $id ?? (int)($input['id'] ?? 0);
        $nombre   = trim($input['nombre'] ?? '');
        $email    = trim($input['email'] ?? '');
        $telefono = trim($input['telefono'] ?? '');
        $codigo   = strtoupper(trim($input['codigo_afiliado'] ?? ''));
        $activo   = isset($input['activo']) ? (int)$input['activo'] : 1;

        try {
            $stmtGet = $pdo->prepare("SELECT usuario_id FROM vendedores WHERE id = ?");
            $stmtGet->execute([$vid]);
            $row = $stmtGet->fetch();

            $stmt = $pdo->prepare("
                UPDATE vendedores
                SET nombre = ?, email = ?, telefono = ?, codigo_afiliado = ?, activo = ?
                WHERE id = ?
            ");
            $stmt->execute([$nombre, $email, $telefono, $codigo, $activo, $vid]);

            if ($row && !empty($row['usuario_id'])) {
                $stmtUser = $pdo->prepare("
                    UPDATE usuarios SET nombre = ?, email = ?, telefono = ?, codigo_afiliado = ?, activo = ? WHERE id = ?
                ");
                $stmtUser->execute([$nombre, $email, $telefono, $codigo, $activo, $row['usuario_id']]);
            }

            echo json_encode(["ok" => true]);
        } catch (PDOException $e) {
            http_response_code(400);
            echo json_encode(["error" => "Error al actualizar vendedor (correo o código duplicado)"]);
        }
        exit;
    }

    if ($method === 'DELETE' && $id) {
        $stmtGet = $pdo->prepare("SELECT usuario_id FROM vendedores WHERE id = ?");
        $stmtGet->execute([$id]);
        $row = $stmtGet->fetch();

        $pdo->prepare("DELETE FROM vendedores WHERE id = ?")->execute([$id]);
        if ($row && !empty($row['usuario_id'])) {
            $pdo->prepare("DELETE FROM usuarios WHERE id = ? AND rol = 'vendedor'")->execute([$row['usuario_id']]);
        }
        echo json_encode(["ok" => true]);
        exit;
    }
}

// ========================
// 3. CLIENTES
// ========================
if ($recurso === 'clientes') {
    if ($method === 'GET') {
        $stmt = $pdo->query("SELECT * FROM clientes ORDER BY id DESC");
        echo json_encode($stmt->fetchAll());
        exit;
    }
    if ($method === 'POST') {
        $stmt = $pdo->prepare("INSERT INTO clientes (nombre, empresa, email, telefono, direccion) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([
            trim($input['nombre'] ?? ''),
            trim($input['empresa'] ?? ''),
            trim($input['email'] ?? ''),
            trim($input['telefono'] ?? ''),
            trim($input['direccion'] ?? '')
        ]);
        echo json_encode(["ok" => true, "id" => $pdo->lastInsertId()]);
        exit;
    }
    if ($method === 'PUT') {
        $cid = $id ?? (int)($input['id'] ?? 0);
        $stmt = $pdo->prepare("UPDATE clientes SET nombre=?, empresa=?, email=?, telefono=?, direccion=? WHERE id=?");
        $stmt->execute([
            trim($input['nombre'] ?? ''),
            trim($input['empresa'] ?? ''),
            trim($input['email'] ?? ''),
            trim($input['telefono'] ?? ''),
            trim($input['direccion'] ?? ''),
            $cid
        ]);
        echo json_encode(["ok" => true]);
        exit;
    }
    if ($method === 'DELETE' && $id) {
        $pdo->prepare("DELETE FROM clientes WHERE id = ?")->execute([$id]);
        echo json_encode(["ok" => true]);
        exit;
    }
}

// ========================
// 4. CLIENTE_SERVICIOS (TOMA EL % DE COMISIÓN AUTOMÁTICO DEL SERVICIO)
// ========================
if ($recurso === 'cliente_servicios') {
    if ($method === 'GET') {
        $stmt = $pdo->query("
            SELECT cs.*,
                   s.nombre AS servicio_nombre,
                   s.ciclo,
                   v.nombre AS vendedor_nombre,
                   v.codigo_afiliado AS vendedor_codigo
            FROM cliente_servicios cs
            INNER JOIN servicios s ON s.id = cs.servicio_id
            LEFT JOIN vendedores v ON v.id = cs.vendedor_id
            ORDER BY cs.id DESC
        ");
        echo json_encode($stmt->fetchAll());
        exit;
    }

    if ($method === 'POST') {
        $servicioId = (int)$input['servicio_id'];
        $precio = (float)($input['precio_acordado'] ?? 0);
        $vendedorId = !empty($input['vendedor_id']) ? (int)$input['vendedor_id'] : null;

        // Obtener el % de comisión directamente desde el catálogo de servicios
        $stmtSrv = $pdo->prepare("SELECT comision_porcentaje FROM servicios WHERE id = ? LIMIT 1");
        $stmtSrv->execute([$servicioId]);
        $srvRow = $stmtSrv->fetch();
        $comisionPct = $srvRow ? (float)$srvRow['comision_porcentaje'] : 0.0;
        $comisionMonto = $vendedorId ? round($precio * ($comisionPct / 100), 2) : 0.0;

        $stmt = $pdo->prepare("
            INSERT INTO cliente_servicios (cliente_id, servicio_id, vendedor_id, precio_acordado, comision_porcentaje, comision_monto, estado, fecha_inicio, fecha_renovacion, notas)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            (int)$input['cliente_id'],
            $servicioId,
            $vendedorId,
            $precio,
            $comisionPct,
            $comisionMonto,
            $input['estado'] ?? 'activo',
            $input['fecha_inicio'] ?? date('Y-m-d'),
            $input['fecha_renovacion'] ?? '',
            trim($input['notas'] ?? '')
        ]);
        echo json_encode(["ok" => true, "id" => $pdo->lastInsertId()]);
        exit;
    }

    if ($method === 'PUT') {
        $csid = $id ?? (int)($input['id'] ?? 0);
        $stmt = $pdo->prepare("
            UPDATE cliente_servicios
            SET estado = ?, precio_acordado = ?, fecha_renovacion = ?, notas = ?
            WHERE id = ?
        ");
        $stmt->execute([
            $input['estado'] ?? 'activo',
            (float)($input['precio_acordado'] ?? 0),
            $input['fecha_renovacion'] ?? '',
            trim($input['notas'] ?? ''),
            $csid
        ]);
        echo json_encode(["ok" => true]);
        exit;
    }

    if ($method === 'DELETE' && $id) {
        $pdo->prepare("DELETE FROM cliente_servicios WHERE id = ?")->execute([$id]);
        echo json_encode(["ok" => true]);
        exit;
    }
}

http_response_code(404);
echo json_encode(["error" => "Recurso no encontrado"]);