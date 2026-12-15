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
$tiposPermitidos = ['Hosting', 'VPS', 'Servidor Dedicado', 'Cloud Hosting', 'Dominios'];
$modalidadesPermitidas = ['unico', 'periodico', 'inicial_y_periodico'];

if ($method === 'GET') {
    $usuarioId = $_GET['usuario_id'] ?? null;

    if ($usuarioId) {
        $stmt = $pdo->prepare("
            SELECT s.*, u.nombre AS cliente_nombre, u.email AS cliente_email
            FROM servicios_activos s
            INNER JOIN usuarios u ON u.id = s.usuario_id
            WHERE s.usuario_id = :uid
            ORDER BY s.id DESC
        ");
        $stmt->execute([':uid' => $usuarioId]);
    } else {
        $stmt = $pdo->query("
            SELECT s.*, u.nombre AS cliente_nombre, u.email AS cliente_email
            FROM servicios_activos s
            INNER JOIN usuarios u ON u.id = s.usuario_id
            ORDER BY s.id DESC
        ");
    }

    echo json_encode($stmt->fetchAll());
    exit();
}

if ($method === 'POST') {
    $data = json_decode(file_get_contents("php://input"), true);

    $usuarioId       = (int)($data['usuario_id'] ?? 0);
    $nombreServicio  = trim($data['nombre_servicio'] ?? '');
    $dominio         = trim($data['dominio_asociado'] ?? '');
    $tipoServicio    = $data['tipo_servicio'] ?? 'Hosting';
    $modalidadPago   = $data['modalidad_pago'] ?? 'periodico';
    $montoInicial    = (float)($data['monto_inicial'] ?? 0);
    $montoPeriodico  = (float)($data['monto_periodico'] ?? 0);
    $ciclo           = $data['ciclo_facturacion'] ?? 'mensual';
    $activo          = isset($data['activo']) ? (int)$data['activo'] : 1;

    if ($usuarioId <= 0 || empty($nombreServicio)) {
        http_response_code(400);
        echo json_encode(["error" => "Cliente asociado y nombre del servicio son obligatorios."]);
        exit();
    }

    if (!in_array($tipoServicio, $tiposPermitidos, true) || !in_array($modalidadPago, $modalidadesPermitidas, true)) {
        http_response_code(400);
        echo json_encode(["error" => "Tipo de servicio o modalidad de pago inválida."]);
        exit();
    }

    if ($modalidadPago === 'unico') {
        $montoPeriodico = 0.00;
        $ciclo = 'ninguno';
    } elseif ($modalidadPago === 'periodico') {
        $montoInicial = 0.00;
    }

    $stmt = $pdo->prepare("
        INSERT INTO servicios_activos
        (usuario_id, tipo_servicio, nombre_servicio, dominio_asociado, modalidad_pago, monto_inicial, monto_periodico, ciclo_facturacion, activo)
        VALUES
        (:uid, :tipo, :nombre, :dominio, :modalidad, :inicial, :periodico, :ciclo, :activo)
    ");
    $stmt->execute([
        ':uid'       => $usuarioId,
        ':tipo'      => $tipoServicio,
        ':nombre'    => $nombreServicio,
        ':dominio'   => $dominio,
        ':modalidad' => $modalidadPago,
        ':inicial'   => $montoInicial,
        ':periodico' => $montoPeriodico,
        ':ciclo'     => $ciclo,
        ':activo'    => $activo,
    ]);

    http_response_code(201);
    echo json_encode(["id" => $pdo->lastInsertId(), "mensaje" => "Servicio registrado correctamente"]);
    exit();
}

if ($method === 'PATCH' || $method === 'PUT') {
    $data = json_decode(file_get_contents("php://input"), true);
    $id     = (int)($data['id'] ?? 0);
    $activo = isset($data['activo']) ? (int)$data['activo'] : 0;

    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(["error" => "ID de servicio requerido."]);
        exit();
    }

    $stmt = $pdo->prepare("UPDATE servicios_activos SET activo = :activo WHERE id = :id");
    $stmt->execute([':activo' => $activo, ':id' => $id]);

    echo json_encode(["mensaje" => "Estado actualizado", "activo" => $activo]);
    exit();
}