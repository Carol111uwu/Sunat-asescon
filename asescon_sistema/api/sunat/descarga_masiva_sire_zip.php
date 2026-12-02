<?php
declare(strict_types=1);
http_response_code(410);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'mensaje'=>'Recarga la página para abrir el PDF del período.']);
