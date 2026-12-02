<?php
declare(strict_types=1);
final class DocumentosSinZip
{
    public static function leer(string $ruta,bool $xml=false):array
    {
        $z=new ZipArchive();if($z->open($ruta,ZipArchive::RDONLY)!==true)throw new DomainException('No se pudo abrir el archivo oficial.');
        $docs=[];$otros=[];$total=0;
        try{
            if($z->numFiles>500)throw new DomainException('Demasiados archivos en el documento oficial.');
            for($i=0;$i<$z->numFiles;$i++){
                $s=$z->statIndex($i);if(!$s)throw new DomainException('Archivo oficial no válido.');
                $n=basename(str_replace('\\','/',$s['name']));if($n===''||str_ends_with($s['name'],'/'))continue;
                $n=preg_replace('/[^A-Za-z0-9_.-]/','_',$n);$ext=strtolower(pathinfo($n,PATHINFO_EXTENSION));
                $tipo=match($ext){'pdf'=>'application/pdf','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','xls'=>'application/vnd.ms-excel','xml'=>$xml?'application/xml':null,default=>null};
                if(!$tipo){$otros[]=$n;continue;}
                $size=(int)$s['size'];if($size<1||$size>15*1024*1024||$total+$size>25*1024*1024)throw new DomainException('Los adjuntos superan el tamaño disponible.');
                $b=$z->getFromIndex($i,$size);if($b===false||strlen($b)!==$size)throw new DomainException('Adjunto incompleto.');
                $valido=match($ext){'pdf'=>str_starts_with($b,'%PDF-'),'xlsx'=>str_starts_with($b,"PK\x03\x04"),'xls'=>str_starts_with($b,"\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1"),'xml'=>str_starts_with(ltrim($b,"\xef\xbb\xbf \r\n\t"),'<'),default=>false};
                if(!$valido){$otros[]=$n;continue;}$total+=$size;$docs[]=['nombre'=>$n,'tipo'=>$tipo,'base64'=>base64_encode($b)];
            }
        }finally{$z->close();}
        return ['documentos'=>$docs,'otros'=>$otros];
    }
    public static function desdeBytes(string $bytes,bool $xml=false):array
    {
        if(strlen($bytes)>25*1024*1024)throw new DomainException('El archivo oficial supera el tamaño disponible.');
        $tmp=tempnam(sys_get_temp_dir(),'asescon_adj_');if($tmp===false)throw new RuntimeException('Archivo no disponible.');
        try{if(file_put_contents($tmp,$bytes)!==strlen($bytes))throw new RuntimeException('Archivo incompleto.');return self::leer($tmp,$xml);}finally{@unlink($tmp);}
    }
    public static function mostrar(array $r):never
    {
        header('Content-Type: text/html; charset=utf-8');header('Cache-Control: private, no-store');header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'; base-uri 'none'");
        $e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        echo '<!doctype html><html lang="es"><meta charset="utf-8"><title>Documentos</title><body style="font:16px Arial;padding:24px"><h2>Documentos</h2>';
        foreach($r['documentos'] as $d){echo '<p><a download="'.$e($d['nombre']).'" href="data:'.$e($d['tipo']).';base64,'.$e($d['base64']).'">'.$e($d['nombre']).'</a></p>';}
        foreach($r['otros'] as $n)echo '<p>'.$e($n).' — formato no disponible</p>';
        if(!$r['documentos'])echo '<p>No hay documentos en un formato disponible.</p>';exit('</body></html>');
    }
}
