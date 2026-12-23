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
// 1. TIPOS DE SERVICIO
// ========================
if ($recurso === 'tipos_servicio') {
    if ($method === 'GET') {
        $stmt = $pdo->query("SELECT * FROM tipos_servicio WHERE activo = 1 ORDER BY nombre ASC");
        echo json_encode($stmt->fetchAll());
        exit;
    }

    if ($method === 'POST') {
        $nombre = trim($input['nombre'] ?? '');
        if ($nombre === '') {
            http_response_code(400);
            echo json_encode(["error" => "El nombre del tipo de servicio es obligatorio"]);
            exit;
        }
        try {
            $stmt = $pdo->prepare("INSERT INTO tipos_servicio (nombre, activo) VALUES (?, 1)");
            $stmt->execute([$nombre]);
            echo json_encode(["ok" => true, "id" => $pdo->lastInsertId(), "nombre" => $nombre]);
        } catch (PDOException $e) {
            http_response_code(400);
            echo json_encode(["error" => "Ese tipo de servicio ya existe"]);
        }
        exit;
    }

    if ($method === 'DELETE' && $id) {
        $pdo->prepare("DELETE FROM tipos_servicio WHERE id = ?")->execute([$id]);
        echo json_encode(["ok" => true]);
        exit;
    }
}

// ========================
// 2. SERVICIOS (CON TIPO, LISTADO INCLUYE, LÍMITE Y COMISIÓN)
// ========================
if ($recurso === 'servicios') {
    if ($method === 'GET') {
        $stmt = $pdo->query("
            SELECT s.*,
                   t.nombre AS tipo_nombre,
                   (SELECT COUNT(*) FROM cliente_servicios cs WHERE cs.servicio_id = s.id AND cs.estado = 'activo') AS clientes_activos
            FROM servicios s
            LEFT JOIN tipos_servicio t ON t.id = s.tipo_servicio_id
            ORDER BY s.id DESC
        ");
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $decoded = !empty($r['incluye_json']) ? json_decode($r['incluye_json'], true) : [];
            $r['incluye'] = is_array($decoded) ? $decoded : [];
        }
        echo json_encode($rows);
        exit;
    }

    if ($method === 'POST') {
        $incluye = isset($input['incluye']) && is_array($input['incluye'])
            ? array_values(array_filter(array_map('trim', $input['incluye']), fn($i) => $i !== ''))
            : [];
        $tipoId = !empty($input['tipo_servicio_id']) ? (int)$input['tipo_servicio_id'] : null;
        $limite = (isset($input['limite_por_cliente']) && $input['limite_por_cliente'] !== '' && (int)$input['limite_por_cliente'] > 0)
            ? (int)$input['limite_por_cliente']
            : null;

        $categoria = trim($input['categoria'] ?? 'General');
        if ($tipoId) {
            $stT = $pdo->prepare("SELECT nombre FROM tipos_servicio WHERE id = ?");
            $stT->execute([$tipoId]);
            $tr = $stT->fetch();
            if ($tr) $categoria = $tr['nombre'];
        }

        $comisionPct = isset($input['comision_porcentaje']) && $input['comision_porcentaje'] !== ''
            ? (float)str_replace(',', '.', (string)$input['comision_porcentaje'])
            : 10.0;

        $stmt = $pdo->prepare("
            INSERT INTO servicios (nombre, categoria, tipo_servicio_id, descripcion, incluye_json, precio, comision_porcentaje, limite_por_cliente, ciclo, activo)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            trim($input['nombre'] ?? ''),
            $categoria,
            $tipoId,
            trim($input['descripcion'] ?? ''),
            json_encode($incluye, JSON_UNESCAPED_UNICODE),
            (float)str_replace(',', '.', (string)($input['precio'] ?? 0)),
            $comisionPct,
            $limite,
            $input['ciclo'] ?? 'mensual',
            isset($input['activo']) ? (int)$input['activo'] : 1
        ]);
        echo json_encode(["ok" => true, "id" => $pdo->lastInsertId()]);
        exit;
    }

    if ($method === 'PUT') {
        $sid = $id ?? (int)($input['id'] ?? 0);
        $incluye = isset($input['incluye']) && is_array($input['incluye'])
            ? array_values(array_filter(array_map('trim', $input['incluye']), fn($i) => $i !== ''))
            : [];
        $tipoId = !empty($input['tipo_servicio_id']) ? (int)$input['tipo_servicio_id'] : null;
        $limite = (isset($input['limite_por_cliente']) && $input['limite_por_cliente'] !== '' && (int)$input['limite_por_cliente'] > 0)
            ? (int)$input['limite_por_cliente']
            : null;

        $categoria = trim($input['categoria'] ?? 'General');
        if ($tipoId) {
            $stT = $pdo->prepare("SELECT nombre FROM tipos_servicio WHERE id = ?");
            $stT->execute([$tipoId]);
            $tr = $stT->fetch();
            if ($tr) $categoria = $tr['nombre'];
        }

        // Conservar la comisión actual si no se envía o llega vacía
        if (!isset($input['comision_porcentaje']) || $input['comision_porcentaje'] === '') {
            $stCom = $pdo->prepare("SELECT comision_porcentaje FROM servicios WHERE id = ?");
            $stCom->execute([$sid]);
            $comisionPct = (float)($stCom->fetchColumn() ?: 0);
        } else {
            $comisionPct = (float)str_replace(',', '.', (string)$input['comision_porcentaje']);
        }

        $stmt = $pdo->prepare("
            UPDATE servicios
            SET nombre = ?, categoria = ?, tipo_servicio_id = ?, descripcion = ?, incluye_json = ?,
                precio = ?, comision_porcentaje = ?, limite_por_cliente = ?, ciclo = ?, activo = ?
            WHERE id = ?
        ");
        $stmt->execute([
            trim($input['nombre'] ?? ''),
            $categoria,
            $tipoId,
            trim($input['descripcion'] ?? ''),
            json_encode($incluye, JSON_UNESCAPED_UNICODE),
            (float)str_replace(',', '.', (string)($input['precio'] ?? 0)),
            $comisionPct,
            $limite,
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
// 3. PROMOCIONES (PAQUETES CON MÚLTIPLES SERVICIOS, PRECIO FINAL, SECCIONES INTERNAS Y COMISIÓN)
// ========================
if ($recurso === 'promociones') {
    if ($method === 'GET') {
        $promos = $pdo->query("SELECT * FROM promociones ORDER BY id DESC")->fetchAll();
        $stmtSrv = $pdo->prepare("
            SELECT s.id, s.nombre, s.precio, s.ciclo
            FROM promocion_servicios ps
            INNER JOIN servicios s ON s.id = ps.servicio_id
            WHERE ps.promocion_id = ?
        ");
        foreach ($promos as &$p) {
            $stmtSrv->execute([$p['id']]);
            $serviciosIncluidos = $stmtSrv->fetchAll();
            $p['servicios'] = $serviciosIncluidos;
            $p['servicios_ids'] = array_map(fn($x) => (int)$x['id'], $serviciosIncluidos);
            $p['precio_regular_sumado'] = array_reduce($serviciosIncluidos, fn($acc, $x) => $acc + (float)$x['precio'], 0.0);
            $p['comision_monto'] = round((float)$p['precio_final'] * ((float)$p['comision_porcentaje'] / 100), 2);
        }
        echo json_encode($promos);
        exit;
    }

    if ($method === 'POST') {
        $nombre = trim($input['nombre'] ?? '');
        $serviciosIds = isset($input['servicios_ids']) && is_array($input['servicios_ids'])
            ? array_values(array_unique(array_map('intval', $input['servicios_ids'])))
            : [];
        $limite = (isset($input['limite_por_cliente']) && $input['limite_por_cliente'] !== '' && (int)$input['limite_por_cliente'] > 0)
            ? (int)$input['limite_por_cliente']
            : null;
        $seccionesInternas = (isset($input['secciones_internas']) && $input['secciones_internas'] !== '' && $input['secciones_internas'] !== null && (int)$input['secciones_internas'] > 0)
            ? (int)$input['secciones_internas']
            : null;

        if ($nombre === '') {
            http_response_code(400);
            echo json_encode(["error" => "El nombre de la promoción es obligatorio"]);
            exit;
        }

        $comisionPct = isset($input['comision_porcentaje']) && $input['comision_porcentaje'] !== ''
            ? (float)str_replace(',', '.', (string)$input['comision_porcentaje'])
            : 10.0;

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("
                INSERT INTO promociones (nombre, descripcion, precio_final, comision_porcentaje, ciclo, limite_por_cliente, secciones_internas, activo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $nombre,
                trim($input['descripcion'] ?? ''),
                (float)str_replace(',', '.', (string)($input['precio_final'] ?? 0)),
                $comisionPct,
                $input['ciclo'] ?? 'unico',
                $limite,
                $seccionesInternas,
                isset($input['activo']) ? (int)$input['activo'] : 1
            ]);
            $promoId = $pdo->lastInsertId();

            $stmtLink = $pdo->prepare("INSERT INTO promocion_servicios (promocion_id, servicio_id) VALUES (?, ?)");
            foreach ($serviciosIds as $sid) {
                if ($sid > 0)$stmtLink->execute([$promoId,$sid]);
            }

            $pdo->commit();
            echo json_encode(["ok" => true, "id" => $promoId]);
        } catch (PDOException $e) {$pdo->rollBack();
            http_response_code(500);
            echo json_encode(["error" => "Error al crear promoción: " . $e->getMessage()]);
        }
        exit;
    }

    if ($method === 'PUT') {
        $pid =$id ?? (int)($input['id'] ?? 0);$serviciosIds = isset($input['servicios_ids']) && is_array($input['servicios_ids'])
            ? array_values(array_unique(array_map('intval', $input['servicios_ids'])))
            : [];
        $limite = (isset($input['limite_por_cliente']) && $input['limite_por_cliente'] !== '' && (int)$input['limite_por_cliente'] > 0)
            ? (int)$input['limite_por_cliente']
            : null;
        $seccionesInternas = (isset($input['secciones_internas']) &&$input['secciones_internas'] !== '' && $input['secciones_internas'] !== null && (int)$input['secciones_internas'] > 0)
            ? (int)$input['secciones_internas']
            : null;

        // Conservar la comisión actual si no se envía o llega vacía
        if (!isset($input['comision_porcentaje']) ||$input['comision_porcentaje'] === '') {
            $stCom =$pdo->prepare("SELECT comision_porcentaje FROM promociones WHERE id = ?");
            $stCom->execute([$pid]);
            $comisionPct = (float)($stCom->fetchColumn() ?: 0);
        } else {
            $comisionPct = (float)str_replace(',', '.', (string)$input['comision_porcentaje']);
        }

        try {
            $pdo->beginTransaction();
            $stmt =$pdo->prepare("
                UPDATE promociones
                SET nombre = ?, descripcion = ?, precio_final = ?, comision_porcentaje = ?, ciclo = ?, limite_por_cliente = ?, secciones_internas = ?, activo = ?
                WHERE id = ?
            ");
            $stmt->execute([
                trim($input['nombre'] ?? ''),
                trim($input['descripcion'] ?? ''),
                (float)str_replace(',', '.', (string)($input['precio_final'] ?? 0)),
                $comisionPct,$input['ciclo'] ?? 'unico',
                $limite,$seccionesInternas,
                isset($input['activo']) ? (int)$input['activo'] : 1,$pid
            ]);

            $pdo->prepare("DELETE FROM promocion_servicios WHERE promocion_id = ?")->execute([$pid]);
            $stmtLink =$pdo->prepare("INSERT INTO promocion_servicios (promocion_id, servicio_id) VALUES (?, ?)");
            foreach ($serviciosIds as$sid) {
                if ($sid > 0)$stmtLink->execute([$pid,$sid]);
            }

            $pdo->commit();
            echo json_encode(["ok" => true]);
        } catch (PDOException $e) {$pdo->rollBack();
            http_response_code(500);
            echo json_encode(["error" => "Error al actualizar promoción"]);
        }
        exit;
    }

    if ($method === 'DELETE' &&$id) {
        $pdo->prepare("DELETE FROM promociones WHERE id = ?")->execute([$id]);
        echo json_encode(["ok" => true]);
        exit;
    }
}

// ========================
// 4. VENDEDORES (SIN % DE COMISIÓN PROPIO — SOLO CÓDIGO DE AFILIADO)
// ========================
if ($recurso === 'vendedores') {
    if ($method === 'GET') {
        $stmt =$pdo->query("
            SELECT v.*,
                   (SELECT COUNT(*) FROM cliente_servicios cs WHERE cs.vendedor_id = v.id AND cs.estado = 'activo') AS ventas_activas,
                   (SELECT COALESCE(SUM(cs.comision_monto), 0) FROM cliente_servicios cs WHERE cs.vendedor_id = v.id AND cs.estado = 'activo') AS comisiones_totales
            FROM vendedores v
            ORDER BY v.id DESC
        ");
        echo json_encode($stmt->fetchAll());
        exit;
    }

    if ($method === 'POST') {$nombre   = trim($input['nombre'] ?? '');$email    = trim($input['email'] ?? '');$telefono = trim($input['telefono'] ?? '');$codigo   = strtoupper(trim($input['codigo_afiliado'] ?? ''));$activo   = isset($input['activo']) ? (int)$input['activo'] : 1;
        $password = !empty($input['password']) ?$input['password'] : 'password';

        if ($nombre === '' ||$email === '') {
            http_response_code(400);
            echo json_encode(["error" => "Nombre y correo son obligatorios"]);
            exit;
        }
        if ($codigo === '') {
            $prefijo = strtoupper(substr(preg_replace('/[^a-zA-Z]/', '',$nombre), 0, 4) ?: 'VEND');
            $codigo =$prefijo . '-' . rand(100, 999);
        }

        try {
            $pdo->beginTransaction();
            $hash = password_hash($password, PASSWORD_BCRYPT);
            $stmtUser =$pdo->prepare("
                INSERT INTO usuarios (nombre, empresa, email, password_hash, rol, codigo_afiliado, telefono, direccion, activo, creado_en)
                VALUES (?, 'La Naranja Marketing', ?, ?, 'vendedor', ?, ?, 'Hazleton, PA', ?, NOW())
            ");
            $stmtUser->execute([$nombre,$email, $hash,$codigo, $telefono,$activo]);
            $usuarioId =$pdo->lastInsertId();

            $stmt =$pdo->prepare("
                INSERT INTO vendedores (usuario_id, nombre, email, telefono, codigo_afiliado, activo)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$usuarioId,$nombre, $email,$telefono, $codigo,$activo]);
            $vendedorId =$pdo->lastInsertId();

            $pdo->commit();
            echo json_encode(["ok" => true, "id" => $vendedorId, "codigo_afiliado" => $codigo]);
        } catch (PDOException $e) {$pdo->rollBack();
            http_response_code(400);
            echo json_encode(["error" => "El correo o código de afiliado ya está registrado"]);
        }
        exit;
    }

    if ($method === 'PUT') {
        $vid      =$id ?? (int)($input['id'] ?? 0);$nombre   = trim($input['nombre'] ?? '');$email    = trim($input['email'] ?? '');$telefono = trim($input['telefono'] ?? '');$codigo   = strtoupper(trim($input['codigo_afiliado'] ?? ''));$activo   = isset($input['activo']) ? (int)$input['activo'] : 1;

        try {
            $stmtGet =$pdo->prepare("SELECT usuario_id FROM vendedores WHERE id = ?");
            $stmtGet->execute([$vid]);
            $row =$stmtGet->fetch();

            $stmt =$pdo->prepare("
                UPDATE vendedores
                SET nombre = ?, email = ?, telefono = ?, codigo_afiliado = ?, activo = ?
                WHERE id = ?
            ");
            $stmt->execute([$nombre,$email, $telefono,$codigo, $activo,$vid]);

            if ($row && !empty($row['usuario_id'])) {
                $stmtUser =$pdo->prepare("
                    UPDATE usuarios SET nombre = ?, email = ?, telefono = ?, codigo_afiliado = ?, activo = ? WHERE id = ?
                ");
                $stmtUser->execute([$nombre,$email, $telefono,$codigo, $activo,$row['usuario_id']]);
            }
            echo json_encode(["ok" => true]);
        } catch (PDOException $e) {
            http_response_code(400);
            echo json_encode(["error" => "Error al actualizar vendedor (correo o código duplicado)"]);
        }
        exit;
    }

    if ($method === 'DELETE' &&$id) {
        $stmtGet =$pdo->prepare("SELECT usuario_id FROM vendedores WHERE id = ?");
        $stmtGet->execute([$id]);
        $row =$stmtGet->fetch();

        $pdo->prepare("DELETE FROM vendedores WHERE id = ?")->execute([$id]);
        if ($row && !empty($row['usuario_id'])) {
            $pdo->prepare("DELETE FROM usuarios WHERE id = ? AND rol = 'vendedor'")->execute([$row['usuario_id']]);
        }
        echo json_encode(["ok" => true]);
        exit;
    }
}

// ========================
// 5. CLIENTES
// ========================
if ($recurso === 'clientes') {
    if ($method === 'GET') {
        $stmt =$pdo->query("SELECT * FROM clientes ORDER BY id DESC");
        echo json_encode($stmt->fetchAll());
        exit;
    }
    if ($method === 'POST') {
        $stmt =$pdo->prepare("INSERT INTO clientes (nombre, empresa, email, telefono, direccion) VALUES (?, ?, ?, ?, ?)");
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
    if ($method === 'PUT') {$cid = $id ?? (int)($input['id'] ?? 0);
        $stmt =$pdo->prepare("UPDATE clientes SET nombre=?, empresa=?, email=?, telefono=?, direccion=? WHERE id=?");
        $stmt->execute([
            trim($input['nombre'] ?? ''),
            trim($input['empresa'] ?? ''),
            trim($input['email'] ?? ''),
            trim($input['telefono'] ?? ''),
            trim($input['direccion'] ?? ''),$cid
        ]);
        echo json_encode(["ok" => true]);
        exit;
    }
    if ($method === 'DELETE' &&$id) {
        $pdo->prepare("DELETE FROM clientes WHERE id = ?")->execute([$id]);
        echo json_encode(["ok" => true]);
        exit;
    }
}

// ========================
// 6. CLIENTE_SERVICIOS (VALIDA LÍMITE POR CLIENTE Y CALCULA COMISIÓN)
// ========================
if ($recurso === 'cliente_servicios') {
    if ($method === 'GET') {
        $stmt =$pdo->query("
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

    if ($method === 'POST') {$clienteId  = (int)$input['cliente_id'];$servicioId = (int)$input['servicio_id'];$precio     = (float)str_replace(',', '.', (string)($input['precio_acordado'] ?? 0));$vendedorId = !empty($input['vendedor_id']) ? (int)$input['vendedor_id'] : null;

        $stmtSrv =$pdo->prepare("SELECT nombre, comision_porcentaje, limite_por_cliente FROM servicios WHERE id = ? LIMIT 1");
        $stmtSrv->execute([$servicioId]);
        $srvRow =$stmtSrv->fetch();

        if (!$srvRow) {
            http_response_code(404);
            echo json_encode(["error" => "Servicio no encontrado"]);
            exit;
        }

        if (!empty($srvRow['limite_por_cliente']) && (int)$srvRow['limite_por_cliente'] > 0) {
            $limite = (int)$srvRow['limite_por_cliente'];
            $stmtCount =$pdo->prepare("
                SELECT COUNT(*) FROM cliente_servicios
                WHERE cliente_id = ? AND servicio_id = ? AND estado != 'cancelado'
            ");
            $stmtCount->execute([$clienteId,$servicioId]);
            $actual = (int)$stmtCount->fetchColumn();
            if ($actual >=$limite) {
                http_response_code(400);
                echo json_encode(["error" => "Este cliente ya alcanzó el límite máximo ($limite) para el servicio '{$srvRow['nombre']}'."]);
                exit;
            }
        }

        $comisionPct = (float)$srvRow['comision_porcentaje'];
        $comisionMonto =$vendedorId ? round($precio * ($comisionPct / 100), 2) : 0.0;

        $stmt =$pdo->prepare("
            INSERT INTO cliente_servicios (cliente_id, servicio_id, vendedor_id, precio_acordado, comision_porcentaje, comision_monto, estado, fecha_inicio, fecha_renovacion, notas)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $clienteId,$servicioId,
            $vendedorId,$precio,
            $comisionPct,$comisionMonto,
            $input['estado'] ?? 'activo',$input['fecha_inicio'] ?? date('Y-m-d'),
            $input['fecha_renovacion'] ?? '',
            trim($input['notas'] ?? '')
        ]);
        echo json_encode(["ok" => true, "id" => $pdo->lastInsertId()]);
        exit;
    }

    if ($method === 'PUT') {$csid = $id ?? (int)($input['id'] ?? 0);
        $stmt =$pdo->prepare("
            UPDATE cliente_servicios
            SET estado = ?, precio_acordado = ?, fecha_renovacion = ?, notas = ?
            WHERE id = ?
        ");
        $stmt->execute([$input['estado'] ?? 'activo',
            (float)str_replace(',', '.', (string)($input['precio_acordado'] ?? 0)),$input['fecha_renovacion'] ?? '',
            trim($input['notas'] ?? ''),$csid
        ]);
        echo json_encode(["ok" => true]);
        exit;
    }

    if ($method === 'DELETE' &&$id) {
        $pdo->prepare("DELETE FROM cliente_servicios WHERE id = ?")->execute([$id]);
        echo json_encode(["ok" => true]);
        exit;
    }
}

http_response_code(404);
echo json_encode(["error" => "Recurso no encontrado"]);