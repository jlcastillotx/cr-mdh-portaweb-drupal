<?php
// Salud del contenedor para el ALB interno. No consulta dependencias para no tumbar el servicio por ellas.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['estado' => 'ok']);
