<?php
require_once __DIR__ . '/../config/database.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $usuarioId = $_GET['usuario_id'] ?? null;

    $sql = "
        SELECT d.*, u.nombre AS cliente_nombre, u.email AS cliente_email,
               u.telefono AS cliente_telefono, u.direccion AS direccion_facturacion
        FROM documentos d
        INNER JOIN usuarios u ON u.id = d.usuario_id
    ";
    if ($usuarioId) {
        $sql .= " WHERE d.usuario_id = :uid ORDER BY d.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':uid' => $usuarioId]);
    } else {
        $sql .= " ORDER BY d.id DESC";
        $stmt = $pdo->query($sql);
    }

    echo json_encode($stmt->fetchAll());
    exit();
}

if ($method === 'POST') {
    $data = json_decode(file_get_contents("php://input"), true);

    $usuarioId   = (int)($data['usuario_id'] ?? 0);
    $titulo      = trim($data['titulo'] ?? 'Presupuesto de Servicios');
    $tipo        = $data['tipo'] ?? 'presupuesto'; // 'presupuesto' o 'factura'
    $estado      = $data['estado'] ?? 'pendiente';
    $items       = $data['items'] ?? [];

    if ($usuarioId <= 0) {
        http_response_code(400);
        echo json_encode(["error" => "Debes asociar un cliente al presupuesto."]);
        exit();
    }

    // Verificar que el cliente exista y tenga datos completos
    $stmtCliente = $pdo->prepare("SELECT id, nombre, email, telefono, direccion FROM usuarios WHERE id = :id");
    $stmtCliente->execute([':id' => $usuarioId]);
    $cliente = $stmtCliente->fetch();

    if (!$cliente) {
        http_response_code(404);
        echo json_encode(["error" => "El cliente seleccionado no existe."]);
        exit();
    }

    $total = 0.0;
    foreach ($items as $item) {
        $cant = (float)($item['cantidad'] ?? 1);
        $precio = (float)($item['precio_unitario'] ?? 0);
        $total += ($cant * $precio);
    }

    try {
        $pdo->beginTransaction();

        $stmtDoc = $pdo->prepare("
            INSERT INTO documentos (usuario_id, tipo, titulo, total, estado, creado_en)
            VALUES (:uid, :tipo, :titulo, :total, :estado, NOW())
        ");
        $stmtDoc->execute([
            ':uid'    => $usuarioId,
            ':tipo'   => $tipo,
            ':titulo' => $titulo,
            ':total'  => $total,
            ':estado' => $estado,
        ]);

        $docId = $pdo->lastInsertId();

        if (!empty($items)) {
            $stmtItem = $pdo->prepare("
                INSERT INTO documento_items (documento_id, descripcion, cantidad, precio_unitario, subtotal)
                VALUES (:doc_id, :desc, :cant, :precio, :sub)
            ");
            foreach ($items as $item) {
                $cant = (float)($item['cantidad'] ?? 1);
                $precio = (float)($item['precio_unitario'] ?? 0);
                $stmtItem->execute([
                    ':doc_id' => $docId,
                    ':desc'   => trim($item['descripcion'] ?? ''),
                    ':cant'   => $cant,
                    ':precio' => $precio,
                    ':sub'    => $cant * $precio,
                ]);
            }
        }

        $pdo->commit();
        http_response_code(201);
        echo json_encode([
            "id" => $docId,
            "cliente" => $cliente,
            "total" => $total,
            "mensaje" => "Presupuesto creado y asociado al cliente"
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(["error" => "Error al guardar presupuesto: " . $e->getMessage()]);
    }
    exit();
}