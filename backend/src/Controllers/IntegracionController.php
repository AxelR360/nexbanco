<?php

class IntegracionController {
    public static function resumen(): void {
        Auth::requireIntegrationRead('resumen');
        $db = Database::getConnection();

        Response::json([
            'generado_en' => gmdate(DATE_ATOM),
            'clientes' => $db->query(
                'SELECT estado, COUNT(*) AS total FROM clientes GROUP BY estado ORDER BY estado'
            )->fetchAll(),
            'cuentas' => $db->query(
                'SELECT tipo, moneda, estado, COUNT(*) AS total, SUM(saldo) AS saldo_total
                 FROM cuentas GROUP BY tipo, moneda, estado ORDER BY tipo, moneda, estado'
            )->fetchAll(),
            'movimientos' => $db->query(
                'SELECT tipo, estado, moneda, COUNT(*) AS total, SUM(monto) AS monto_total
                 FROM movimientos GROUP BY tipo, estado, moneda ORDER BY tipo, estado, moneda'
            )->fetchAll(),
            'prestamos' => $db->query(
                'SELECT estado, COUNT(*) AS total, SUM(monto) AS monto_total
                 FROM prestamos GROUP BY estado ORDER BY estado'
            )->fetchAll(),
            'tarjetas' => $db->query(
                'SELECT tipo, estado, COUNT(*) AS total
                 FROM tarjetas GROUP BY tipo, estado ORDER BY tipo, estado'
            )->fetchAll(),
        ]);
    }

    public static function clientes(): void {
        self::readPage(
            'clientes',
            'SELECT id_cliente, identificacion, nombres, apellidos, correo, telefono, direccion, estado, creado_en
             FROM clientes ORDER BY id_cliente ASC',
            'SELECT COUNT(*) FROM clientes'
        );
    }

    public static function cuentas(): void {
        self::readPage(
            'cuentas',
            'SELECT id_cuenta, numero_cuenta, id_cliente, tipo, moneda, saldo, estado, abierta_en
             FROM cuentas ORDER BY id_cuenta ASC',
            'SELECT COUNT(*) FROM cuentas'
        );
    }

    public static function movimientos(): void {
        self::readPage(
            'movimientos',
            'SELECT id_movimiento, referencia, tipo, id_cuenta_origen, id_cuenta_destino,
                    monto, moneda, descripcion, estado, fecha
             FROM movimientos ORDER BY id_movimiento ASC',
            'SELECT COUNT(*) FROM movimientos'
        );
    }

    public static function prestamos(): void {
        self::readPage(
            'prestamos',
            'SELECT id_prestamo, id_cliente, monto, plazo_meses, tasa_anual, estado, solicitado_en, resuelto_en
             FROM prestamos ORDER BY id_prestamo ASC',
            'SELECT COUNT(*) FROM prestamos'
        );
    }

    public static function tarjetas(): void {
        self::readPage(
            'tarjetas',
            'SELECT t.id_tarjeta, t.id_cuenta, c.id_cliente, t.ultimos4, t.tipo, t.vencimiento, t.estado, t.creada_en
             FROM tarjetas t
             INNER JOIN cuentas c ON c.id_cuenta = t.id_cuenta
             ORDER BY t.id_tarjeta ASC',
            'SELECT COUNT(*) FROM tarjetas'
        );
    }

    private static function readPage(string $resource, string $query, string $countQuery): void {
        Auth::requireIntegrationRead($resource);
        [$pagina, $limite] = self::pagination();
        $offset = ($pagina - 1) * $limite;
        $db = Database::getConnection();
        $total = (int)$db->query($countQuery)->fetchColumn();
        $stmt = $db->prepare($query . ' LIMIT :limite OFFSET :offset');
        $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        Response::json([
            'items' => $stmt->fetchAll(),
            'paginacion' => [
                'pagina' => $pagina,
                'limite' => $limite,
                'total' => $total,
                'paginas' => (int)ceil($total / $limite),
            ],
        ]);
    }

    private static function pagination(): array {
        $pagina = self::positiveQueryInt('pagina', 1, 1000000);
        $limite = self::positiveQueryInt('limite', 50, 100);
        return [$pagina, $limite];
    }

    private static function positiveQueryInt(string $name, int $default, int $max): int {
        $value = $_GET[$name] ?? (string)$default;
        if ((!is_string($value) && !is_int($value)) || filter_var($value, FILTER_VALIDATE_INT) === false) {
            Response::error("El parámetro {$name} debe ser un número entero", 400);
        }

        $number = (int)$value;
        if ($number < 1 || $number > $max) {
            Response::error("El parámetro {$name} debe estar entre 1 y {$max}", 400);
        }
        return $number;
    }
}
