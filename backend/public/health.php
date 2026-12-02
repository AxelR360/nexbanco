<?php
require_once __DIR__ . '/../src/Database.php';
Database::getConnection()->query('SELECT id_usuario FROM usuarios LIMIT 0');
http_response_code(204);
