<?php
require_once 'config.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $usuarioId = isset($_GET['usuario_id']) ? intval($_GET['usuario_id']) : 0;
    $tipo = $_GET['tipo'] ?? null;

    if ($usuarioId <= 0) {
        http_response_code(400);
        echo json_encode(["error" => "ID de usuario inválido"]);
        exit;
    }

    $sql = "
        SELECT d.*, u.nombre AS cliente_nombre, u.empresa AS cliente_empresa, u.email AS cliente_email
        FROM documentos d
        INNER JOIN usuarios u ON u.id = d.usuario_id
        WHERE d.usuario_id = :usuario_id
    ";
    $params = ['usuario_id' => $usuarioId];

    if ($tipo === 'factura' || $tipo === 'presupuesto') {
        $sql .= " AND d.tipo = :tipo";
        $params['tipo'] = $tipo;
    }

    $sql .= " ORDER BY d.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $documentos = $stmt->fetchAll();

    $stmtItems = $pdo->prepare("SELECT * FROM documento_items WHERE documento_id = :doc_id");
    foreach ($documentos as &$doc) {
        $stmtItems->execute(['doc_id' => $doc['id']]);
        $doc['items'] = $stmtItems->fetchAll();
    }

    echo json_encode($documentos);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents("php://input"), true);

    $usuarioId         = intval($input['usuario_id'] ?? 0);
    $tipo              = $input['tipo'] ?? 'factura';
    $numeroCorrelativo = trim($input['numero_correlativo'] ?? '');
    $estado            = $input['estado'] ?? 'Pendiente';
    $subtotal          = floatval($input['subtotal'] ?? 0);
    $impuesto          = floatval($input['impuesto'] ?? 0);
    $total             = floatval($input['total'] ?? 0);
    $notas             = $input['notas'] ?? '';
    $fechaEmision      = $input['fecha_emision'] ?? date('Y-m-d');
    $fechaVencimiento  = $input['fecha_vencimiento'] ?? null;
    $items             = $input['items'] ?? [];

    if ($usuarioId <= 0 || empty($numeroCorrelativo) || empty($items)) {
        http_response_code(400);
        echo json_encode(["error" => "Datos incompletos para generar el documento"]);
        exit;
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO documentos
            (usuario_id, tipo, numero_correlativo, estado, subtotal, impuesto, total, notas, fecha_emision, fecha_vencimiento)
            VALUES
            (:usuario_id, :tipo, :numero_correlativo, :estado, :subtotal, :impuesto, :total, :notas, :fecha_emision, :fecha_vencimiento)
        ");
        $stmt->execute([
            'usuario_id'         => $usuarioId,
            'tipo'               => $tipo,
            'numero_correlativo' => $numeroCorrelativo,
            'estado'             => $estado,
            'subtotal'           => $subtotal,
            'impuesto'           => $impuesto,
            'total'              => $total,
            'notas'              => $notas,
            'fecha_emision'      => $fechaEmision,
            'fecha_vencimiento'  => $fechaVencimiento
        ]);

        $documentoId = $pdo->lastInsertId();

        $stmtItem = $pdo->prepare("
            INSERT INTO documento_items (documento_id, descripcion, cantidad, precio_unitario, total_linea)
            VALUES (:documento_id, :descripcion, :cantidad, :precio_unitario, :total_linea)
        ");

        foreach ($items as $item) {
            $cant = intval($item['cantidad'] ?? 1);
            $precio = floatval($item['precio_unitario'] ?? 0);
            $stmtItem->execute([
                'documento_id'    => $documentoId,
                'descripcion'     => trim($item['descripcion']),
                'cantidad'        => $cant,
                'precio_unitario' => $precio,
                'total_linea'     => $cant * $precio
            ]);
        }

        $pdo->commit();

        // Recuperar el documento completo recién insertado
        $stmtGet = $pdo->prepare("
            SELECT d.*, u.nombre AS cliente_nombre, u.empresa AS cliente_empresa, u.email AS cliente_email
            FROM documentos d
            INNER JOIN usuarios u ON u.id = d.usuario_id
            WHERE d.id = :id
        ");
        $stmtGet->execute(['id' => $documentoId]);
        $docCreado = $stmtGet->fetch();

        $stmtItems = $pdo->prepare("SELECT * FROM documento_items WHERE documento_id = :doc_id");
        $stmtItems->execute(['doc_id' => $documentoId]);
        $docCreado['items'] = $stmtItems->fetchAll();

        http_response_code(201);
        echo json_encode([
            "success" => true,
            "documento" => $docCreado
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode([
            "error" => "Error al registrar el documento: " . $e->getMessage()
        ]);
    }
    exit;
}

http_response_code(405);
echo json_encode(["error" => "Método no permitido"]);