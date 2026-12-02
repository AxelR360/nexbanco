<?php

require_once __DIR__ . '/../DesembolsoPrestamo.php';

class PrestamoController {
    public static function index(): void {
        $currentUser = Auth::requireAuth();
        $db = Database::getConnection();

        if ($currentUser['rol'] === 'CLIENTE') {
            $stmt = $db->prepare("
                SELECT p.*, c.nombres, c.apellidos
                FROM prestamos p
                JOIN clientes c ON p.id_cliente = c.id_cliente
                WHERE p.id_cliente = :id
                ORDER BY p.id_prestamo DESC
            ");
            $stmt->execute(['id' => $currentUser['id_cliente']]);
        } else {
            $stmt = $db->query("
                SELECT p.*, c.nombres, c.apellidos, c.identificacion
                FROM prestamos p
                JOIN clientes c ON p.id_cliente = c.id_cliente
                ORDER BY p.id_prestamo DESC
            ");
        }

        Response::json($stmt->fetchAll(), 200);
    }

    public static function create(): void {
        $currentUser = Auth::requireAuth(['CLIENTE', 'ADMIN', 'ASESOR', 'SUPERADMIN']);
        $body = Router::getJsonBody();

        $idCliente = $currentUser['rol'] === 'CLIENTE' ? $currentUser['id_cliente'] : (int)($body['id_cliente'] ?? 0);
        $monto = Router::getDecimalAmount($body['monto'] ?? null);
        $plazo = (int)($body['plazo_meses'] ?? 12);

        if ($idCliente <= 0) {
            Response::error('Identificador de cliente no válido', 400);
        }
        if ($monto === null) {
            Response::error('El monto debe ser positivo, tener máximo dos decimales y no superar 9999999999999.99', 400);
        }
        if ($plazo <= 0 || $plazo > 120) {
            Response::error('El plazo en meses debe estar entre 1 y 120 meses', 400);
        }

        $db = Database::getConnection();
        $stmt = $db->prepare("
            INSERT INTO prestamos (id_cliente, monto, plazo_meses, tasa_anual, estado, solicitado_en)
            VALUES (:id_cliente, :monto, :plazo, 14.50, 'SOLICITADO', NOW())
        ");
        $stmt->execute([
            'id_cliente' => $idCliente,
            'monto'      => $monto,
            'plazo'      => $plazo
        ]);

        $idPrestamo = (int)$db->lastInsertId();
        Response::json(['id_prestamo' => $idPrestamo, 'estado' => 'SOLICITADO'], 201, 'Solicitud de préstamo enviada para revisión');
    }

    public static function updateEstado(array $params): void {
        $currentUser = Auth::requireAuth(['ADMIN', 'ASESOR', 'SUPERADMIN']);
        $id = (int)$params['id'];
        $body = Router::getJsonBody();

        $nuevoEstado = strtoupper(trim($body['estado'] ?? ''));
        $observacion = trim($body['observacion'] ?? '');

        $estadosValidos = ['SOLICITADO', 'EN_REVISION', 'APROBADO', 'RECHAZADO', 'CANCELADO'];
        if (!in_array($nuevoEstado, $estadosValidos, true)) {
            Response::error('Estado no válido. Opciones: ' . implode(', ', $estadosValidos), 400);
        }

        $db = Database::getConnection();
        if ($nuevoEstado === 'APROBADO') {
            try {
                $cuenta = DesembolsoPrestamo::aprobar($db, $id, (int)$currentUser['id_usuario'], $observacion ?: null);
            } catch (DomainException $error) {
                Response::error($error->getMessage(), 409);
                return;
            }
            Response::json(['id_prestamo' => $id, 'estado' => 'APROBADO', 'id_cuenta' => $cuenta], 200, 'Préstamo aprobado y desembolsado');
            return;
        }
        $stmt = $db->prepare("
            UPDATE prestamos
            SET estado = :estado,
                id_evaluador = :evaluador,
                observacion = :obs,
                resuelto_en = NOW()
            WHERE id_prestamo = :id AND estado <> 'APROBADO'
        ");
        $stmt->execute([
            'estado'    => $nuevoEstado,
            'evaluador' => $currentUser['id_usuario'],
            'obs'       => $observacion ?: null,
            'id'        => $id
        ]);

        if ($stmt->rowCount() === 0) {
            Response::error('El préstamo no existe, ya fue aprobado o no cambió de estado.', 409);
        }
        Response::json(['id_prestamo' => $id, 'estado' => $nuevoEstado], 200, 'Estado del préstamo actualizado');
    }
}
