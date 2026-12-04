<?php
declare(strict_types=1);
require_once __DIR__.'/../../configuracion/inicializacion.php';
asesconExigirLogin();if(!array_filter(['CLIENTES','DECLARACIONES','SIRE','BUZON_SOL'],fn($m)=>asesconTienePermiso($conexion,$m,'ver'))){http_response_code(403);exit('No autorizado.');}
$archivos=['manifest.json','coordinador.js','puente_asescon.js','acceso_sol.js','LEEME.txt'];
$nombre=$_GET['archivo']??'';
if(!is_string($nombre)||!in_array($nombre,$archivos,true)){http_response_code(400);exit('Selecciona un archivo de instalación.');}
$ruta=dirname(__DIR__,2).'/complementos/navegador/'.$nombre;
if(!is_file($ruta)){http_response_code(404);exit('Archivo no disponible.');}
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="'.$nombre.'"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($ruta);
