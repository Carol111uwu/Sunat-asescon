<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
chdir('/var/www/html/asescon_sistema');
require 'configuracion/conexion.php';
require 'servicios/sunat/CargadorCredencialesSunat.php';
require 'servicios/sunat/ClaveComprobante.php';
require 'servicios/sunat/LectorXmlImpresionSire.php';
require 'modelos/sunat/RepositorioLecturaSire.php';
require 'servicios/sunat/CamposRegistroSire.php';
require 'servicios/sunat/CacheDetalleCpe.php';

$python = <<<'PY'
import sys, json, time, os, base64, io, zipfile, re, unicodedata
from urllib.parse import urlsplit
sys.path.insert(0, '/var/www/html/asescon_sistema/python/sunat')
from acceso_sol import campos, origen_sol, click_text, find_input, PATRON_VERIFICACION, PATRON_CREDENCIALES, body_text, frames, _codigo_navegacion
from playwright.sync_api import sync_playwright

def out(**x):
    print(json.dumps(x, separators=(',', ':')), flush=True)

def official(u, host=None):
    p=urlsplit(u)
    return p.scheme=='https' and (p.hostname==host if host else origen_sol(u)) and p.port in (None,443) and not p.username

def xml_bytes(raw):
    if len(raw)>10_000_000: raise ValueError('size')
    if not raw.startswith(b'PK'):
        return [raw] if len(raw)<=5_000_000 else []
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        members=[m for m in z.infolist() if not m.is_dir() and m.filename.lower().endswith('.xml')]
        if len(members)>10 or sum(m.file_size for m in members)>5_000_000: raise ValueError('size')
        return [z.read(m) for m in members]

def run():
    a=json.load(sys.stdin); etapa='navegador'
    try:
        with sync_playwright() as p:
            opts={'headless':True,'args':['--no-sandbox','--disable-dev-shm-usage']}
            if os.environ.get('ASESCON_CHROMIUM'):opts['executable_path']=os.environ['ASESCON_CHROMIUM']
            browser=p.chromium.launch(**opts)
            try:
                ctx=browser.new_context(locale='es-PE',ignore_https_errors=False, user_agent='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36')
                ctx.set_default_timeout(6000)
                tokens=[]
                def request(req):
                    try:
                        if official(req.url,'api-cpe.sunat.gob.pe') and urlsplit(req.url).path.startswith('/v1/contribuyente/consultacpe/'):
                            auth=req.all_headers().get('authorization','')
                            if auth.startswith('Bearer ') and 20<len(auth)<16000 and auth not in tokens:tokens.append(auth)
                    except Exception:pass
                ctx.on('request',request)
                etapa='entrada_SOL'
                page=ctx.new_page()
                diagnostico=[]
                eventos=[]
                def evento(tipo, url, **extra):
                    try:
                        if not official(url):return
                        u=urlsplit(url)
                        # No exponer parámetros, rutas de OAuth, cabeceras o cuerpos.
                        ruta=('menu' if 'menuinternet' in u.path.lower() else
                              'autenticacion' if u.hostname=='api-seguridad.sunat.gob.pe' else
                              'cpe' if u.hostname=='api-cpe.sunat.gob.pe' else 'otra')
                        dato={'tipo':tipo,'host':u.hostname,'ruta':ruta,**extra}
                        if len(eventos)<100 and (not eventos or eventos[-1]!=dato):eventos.append(dato)
                    except Exception:pass
                def respuesta(resp):
                    try:
                        if resp.request.is_navigation_request() or resp.status>=400:
                            evento('respuesta',resp.url,http=resp.status)
                    except Exception:pass
                def fallo(req):
                    try:
                        if req.is_navigation_request():
                            evento('fallo',req.url,causa=_codigo_navegacion(Exception(req.failure or '')))
                    except Exception:pass
                ctx.on('response',respuesta)
                ctx.on('requestfailed',fallo)
                def estado_pagina(pag):
                    u=urlsplit(pag.url)
                    return {'host':u.hostname if official(pag.url) else 'otro',
                            'ruta':u.path if official(pag.url) and re.fullmatch(r'/[A-Za-z0-9_./-]{0,160}',u.path) and ('MenuInternet' in u.path or 'login' in u.path.lower() or u.path=='/sol.html') else 'otra',
                            'marcos':len(pag.frames),
                            'menu_empresas':int(pag.locator('#divOpcionServicio2:visible').count()>0),
                            'ruc':int(find_input(pag,['#txtRuc','input[name="ruc" i]','input[placeholder*="ruc" i]']) is not None),
                            'usuario':int(find_input(pag,['#txtUsuario','#txtUser','input[name*="usuario" i]','input[autocomplete="username"]']) is not None),
                            'clave':int(find_input(pag,['input[type=password]']) is not None)}
                form=None
                entradas=['https://e-menu.sunat.gob.pe/cl-ti-itmenu/MenuInternet.htm',
                          'https://ww1.sunat.gob.pe/cl-ta-itmenuagrupa/MenuInternet.htm?agrupacion=1',
                          'https://www.sunat.gob.pe/sol.html']
                for entrada in entradas:
                    # Descartar páginas de intentos de entrada anteriores (aún sin enviar credenciales).
                    for anterior in list(ctx.pages):
                        if not anterior.is_closed():anterior.close()
                    page=ctx.new_page()
                    try:
                        resp=page.goto(entrada,wait_until='commit',timeout=12000)
                        diagnostico.append({'entrada':entradas.index(entrada)+1,'http':resp.status if resp else None})
                        try:page.wait_for_load_state('domcontentloaded',timeout=5000)
                        except Exception:pass
                        if resp is not None and resp.status>=400:
                            diagnostico.append({'entrada':entradas.index(entrada)+1,'http':resp.status});continue
                        if entrada.endswith('/sol.html'):
                            link=page.locator('a[href*="tramiteConsulta"]:visible')
                            if not link.count():continue
                            link.first.click(timeout=6000)
                    except Exception as error:
                        diagnostico.append({'entrada':entradas.index(entrada)+1,'estado':_codigo_navegacion(error)});continue
                    etapa='formulario_SOL'
                    deadline=time.monotonic()+15; modos=set()
                    while time.monotonic()<deadline:
                        for candidate in reversed(ctx.pages):
                            if candidate.is_closed() or not official(candidate.url):continue
                            if PATRON_VERIFICACION.search(body_text(candidate)):return out(estado='VERIFICACION_SOL')
                            fields=campos(candidate)
                            if all(x is not None for x in fields):
                                origins=[x.evaluate('(e)=>e.ownerDocument.location.href') for x in fields]
                                if len(set(origins))==1 and official(origins[0]):
                                    form=(candidate,fields);break
                            if candidate not in modos:
                                modos.add(candidate)
                                click_text(candidate,[r'^ruc$',r'^ingresar con ruc$',r'^ingresa por ruc$'])
                        if form:break
                        time.sleep(.4)
                    if form:break
                    diagnostico.extend(estado_pagina(pag) for pag in ctx.pages if not pag.is_closed())
                if not form:return out(estado='FORMULARIO_NO_ENCONTRADO',diagnostico=diagnostico[-12:])
                page,fields=form
                entrada_elegida=entradas.index(entrada)+1
                for element in fields:
                    if not official(element.evaluate('(e)=>e.ownerDocument.location.href')):return out(estado='ORIGEN_NO_VALIDO')
                if PATRON_VERIFICACION.search(body_text(page)):return out(estado='VERIFICACION_SOL')
                for element,value in zip(fields,[a['ruc'],a['usuario_sol'],a['clave_sol']]):element.fill(value)
                etapa='autenticacion_SOL'
                btn=find_input(page,['#btnAceptar'])
                if btn is not None and official(btn.evaluate('(e)=>e.ownerDocument.location.href')):btn.click()
                elif not click_text(page,[r'^iniciar\s+sesi[oó]n$',r'^ingresar$',r'^entrar$']):return out(estado='BOTON_ACCESO_NO_ENCONTRADO')
                deadline=time.monotonic()+65; menu=None; pantallas=[]
                while time.monotonic()<deadline:
                    for candidate in reversed(ctx.pages):
                        if candidate.is_closed() or not official(candidate.url):continue
                        try:
                            # Exigir el menú real de empresas, no solo la URL de redirección.
                            if official(candidate.url,'e-menu.sunat.gob.pe') and urlsplit(candidate.url).path.endswith('/MenuInternet.htm') and candidate.locator('#divOpcionServicio2:visible').count() and find_input(candidate,['input[type=password]']) is None:
                                menu=candidate;break
                            texto=body_text(candidate)
                            if PATRON_VERIFICACION.search(texto):return out(estado='VERIFICACION_SOL',entrada=entrada_elegida,eventos=eventos[-25:])
                            if PATRON_CREDENCIALES.search(texto):return out(estado='CREDENCIALES_RECHAZADAS',entrada=entrada_elegida,eventos=eventos[-25:])
                            if re.search(r'\b(forbidden|access denied|acceso denegado|too many requests|demasiadas solicitudes)\b',texto,re.I):
                                return out(estado='ACCESO_SOL_RECHAZADO',entrada=entrada_elegida,eventos=eventos[-25:])
                        except Exception:pass
                    if menu:break
                    vivas=[pag for pag in ctx.pages if not pag.is_closed()]
                    if vivas:
                        try:vivas[-1].wait_for_timeout(500)
                        except Exception:pass
                    else:break
                if not menu:return out(estado='MENU_SOL_NO_CONFIRMADO',entrada=entrada_elegida,diagnostico=[estado_pagina(pag) for pag in ctx.pages if not pag.is_closed()][-6:],eventos=eventos[-30:])
                etapa='menu_CPE'
                # Se recorren exclusivamente opciones de consulta y sus carpetas conocidas.
                def norm(t):
                    return ' '.join(''.join(c for c in unicodedata.normalize('NFKD',t.lower()) if not unicodedata.combining(c)).split())
                def labels(item):
                    values=[item.inner_text(timeout=1500), item.get_attribute('title') or '', item.get_attribute('aria-label') or '']
                    return list(dict.fromkeys(norm(line) for v in values for line in v.splitlines() if line.strip()))
                def safe_label(s):
                    # Solo nombres de las opciones del menú; no se imprime el cuerpo, URL ni formularios.
                    return s[:100] if re.fullmatch(r'[a-z .,/()&\-–—]{2,100}',s) else '(etiqueta no textual)'
                def menu_visible():
                    result=[]
                    for item in menu.locator('[id^="nivel"]:visible').all()[:150]:
                        try:
                            ident=item.get_attribute('id') or ''
                            if not re.fullmatch(r'nivel[1-5](?:_\d+){1,6}',ident):continue
                            result.append({'id':ident,'opcion':safe_label((labels(item) or [''])[0])})
                        except Exception:continue
                    return result[:80]
                pasos=[
                    ('#divOpcionServicio2', {'empresas'}),
                    ('#nivel1_11', {'comprobantes de pago','comprobante de pago'}),
                    ('#nivel2_11_38', {'factura electronica','comprobantes de pago','consulta de comprobantes de pago','consulta de comprobantes de pago electronicos','see - sol','see sol'}),
                    ('#nivel3_11_38_1', {'consultar facturas, boletas y notas','consultar facturas boletas y notas','consulta de comprobantes de pago','consulta de comprobantes de pago electronicos','consulta','consultas','consultar','factura electronica'}),
                    ('#nivel4_11_38_1_1_1', {'consulta de comprobantes de pago','consulta de comprobantes de pago electronicos','nueva consulta de comprobantes de pago','consulta de facturas, boletas y notas','consultar facturas, boletas y notas','consulta de facturas y notas','consulta de facturas electronicas','consultar comprobantes recibidos','consulta de comprobantes recibidos'})
                ]
                recorrido=[]
                for i,(sel,permitidas) in enumerate(pasos,1):
                    # No se navega a opciones de emisión, pagos, bajas o credenciales.
                    item=menu.locator(sel+':visible')
                    try:
                        item.first.wait_for(state='visible',timeout=6000)
                        if item.count()!=1:
                            # SUNAT duplica esta opción de consulta en el DOM.
                            if i!=5 or item.count()>4:
                                return out(estado='MENU_CPE_AMBIGUO',paso=i,recorrido=recorrido,menu=menu_visible())
                            candidates=item.all()
                            if not all((labels(c) or [''])[0]=='nueva consulta de comprobantes de pago' and official(c.evaluate('(e)=>e.ownerDocument.location.href'),'e-menu.sunat.gob.pe') for c in candidates):
                                return out(estado='MENU_CPE_AMBIGUO',paso=i,recorrido=recorrido,menu=menu_visible())
                            # Seleccionar una opción realmente accesible, sin forzar el clic.
                            ready=[]
                            for c in candidates:
                                try:
                                    c.click(trial=True,timeout=1800)
                                    ready.append(c)
                                except Exception:pass
                            if not ready:return out(estado='MENU_CPE_NO_DISPONIBLE',paso=i,recorrido=recorrido,menu=menu_visible())
                            item=ready[0]
                        else:item=item.first
                        nombres=labels(item)
                        if not nombres or nombres[0] not in permitidas:
                            return out(estado='RUTA_CPE_DISTINTA',paso=i,opcion=[safe_label(n) for n in nombres[:4]],recorrido=recorrido,menu=menu_visible())
                        if not official(item.evaluate('(e)=>e.ownerDocument.location.href'),'e-menu.sunat.gob.pe'):
                            return out(estado='ORIGEN_NO_VALIDO',paso=i)
                        item.click(timeout=6000)
                        recorrido.append(safe_label(nombres[0]))
                    except Exception as error:
                        return out(estado='MENU_CPE_NO_DISPONIBLE',paso=i,causa=_codigo_navegacion(error),recorrido=recorrido,menu=menu_visible())
                etapa='sesion_CPE'
                for _ in range(40):
                    if tokens:break
                    menu.wait_for_timeout(500)
                if not tokens:return out(estado='TOKEN_CPE_NO_DISPONIBLE',recorrido=recorrido,diagnostico=[estado_pagina(pag) for pag in ctx.pages if not pag.is_closed()][-6:],eventos=eventos[-30:])
                if len(tokens)!=1:return out(estado='SESION_CPE_AMBIGUA',recorrido=recorrido,eventos=eventos[-30:])
                etapa='consulta_XML'
                resultados=[]
                for caso in a['casos'][:5]:
                    k=caso['clave']; key='-'.join(k[t] for t in ('ruc_emisor','tipo_documento','serie','numero'))
                    sentido=caso['sentido']
                    if sentido not in ('1','2'):continue
                    url='https://api-cpe.sunat.gob.pe/v1/contribuyente/consultacpe/comprobantes/'+key+'-'+sentido+'/02'
                    r={'caso':caso['caso']}
                    try:
                        resp=ctx.request.get(url,headers={'Authorization':tokens[-1],'Accept':'application/json','Origin':'https://e-factura.sunat.gob.pe','Referer':'https://e-factura.sunat.gob.pe/'},timeout=20000,max_redirects=0)
                        r['http']=resp.status
                        if resp.status!=200:r['estado']='RESPUESTA_CPE'
                        else:
                            raw=resp.body()
                            if len(raw)>15_000_000:r['estado']='RESPUESTA_DEMASIADO_GRANDE'
                            else:
                                data=json.loads(raw);encoded=data.get('valArchivo')
                                if not isinstance(encoded,str) or not encoded:r['estado']='XML_NO_ENTREGADO'
                                else:
                                    xmls=xml_bytes(base64.b64decode(encoded,validate=True))
                                    r['estado']='XML_RECIBIDO' if xmls else 'XML_NO_ENTREGADO'
                                    if xmls:r['xml']=[base64.b64encode(x).decode('ascii') for x in xmls]
                        resp.dispose()
                    except Exception:r['estado']='CONSULTA_NO_COMPLETADA'
                    resultados.append(r)
                    if r.get('http') in (401,403,429) or r['estado']=='CONSULTA_NO_COMPLETADA':break
                    time.sleep(1.5)
                return out(estado='LOTE_PRUEBA_TERMINADO',resultados=resultados)
            finally:browser.close()
    except Exception:return out(estado='CONSULTA_NO_COMPLETADA',etapa=etapa)
if __name__=='__main__':run()
PY;

try {
    $ruc='20494626030';
    $q=$conexion->query("SELECT id_cliente FROM clientes WHERE ruc='20494626030' AND estado='ACTIVO' LIMIT 1");
    $id=(int)($q->fetch_assoc()['id_cliente']??0);
    if (!$id) {echo "CLIENTE_NO_DISPONIBLE\n";exit(1);}
    $repo=new RepositorioLecturaSire($conexion);
    $casos=[];$registros=[];
    $agregar=static function(string $nombre,string $libro,?array $f) use (&$casos,&$registros,$id,$ruc):void {
        if (!$f) {echo "$nombre: SIN_MUESTRA\n";return;}
        $compra=$libro==='RCE';
        try {
            $k=ClaveComprobante::normalizar(['id_cliente'=>$id,'ruc_emisor'=>$f[$compra?'ruc_proveedor':'ruc_empresa'],'tipo_documento'=>$f['tipo_comprobante'],'serie'=>$f['serie'],'numero'=>$f['numero']]);
        } catch (DomainException) {echo "$nombre: CLAVE_NO_VALIDA\n";return;}
        if (!in_array($k['tipo_documento'],['01','03','07','08'],true)) return;
        $receptor=trim((string)($f[$compra?'ruc_empresa':'documento_cliente']??''));
        $casos[]=['caso'=>$nombre,'clave'=>$k,'sentido'=>$compra?'2':'1'];
        $registros[$nombre]=[$libro,$f,$k,$receptor];
        echo "$nombre: MUESTRA_LISTA\n";
    };
    $q=$conexion->query("SELECT d.id_rce_detalle FROM rce_detalle d JOIN rce h ON h.id_rce=d.id_rce WHERE h.id_cliente=$id AND d.ruc_proveedor='20549068201' AND d.serie='FE44' AND d.numero='9194' AND d.tipo_comprobante IN ('01','1') LIMIT 1");
    $n=(int)($q->fetch_assoc()['id_rce_detalle']??0);
    $agregar('FACTURA_COMPRA','RCE',$n?$repo->obtenerComprobanteRce($id,$n,false):null);
    foreach (['BOLETA_VENTA'=>['RVIE','03','B']] as $nombre=>[$libro,$tipo,$serie]) {
        $t=strtolower($libro);$pk='id_'.$t;$pkd=$pk.'_detalle';
        $serieSql=$serie!==''?" AND d.serie LIKE '$serie%'":" AND (d.serie LIKE 'F%' OR d.serie LIKE 'B%')";
        $receptorSql=($libro==='RVIE' && $tipo!=='03')?" AND TRIM(COALESCE(d.documento_cliente,'')) NOT IN ('','-','0','00000000','00000000000')":"";
        $q=$conexion->query("SELECT d.$pkd FROM {$t}_detalle d JOIN $t h ON h.$pk=d.$pk WHERE h.id_cliente=$id AND d.tipo_comprobante IN ('$tipo','".(int)$tipo."') $serieSql $receptorSql ORDER BY d.fecha_emision DESC,d.$pkd DESC LIMIT 1");
        $n=(int)($q->fetch_assoc()[$pkd]??0);
        $f=$n?($libro==='RCE'?$repo->obtenerComprobanteRce($id,$n,false):$repo->obtenerComprobanteRvie($id,$n,false)):null;
        $agregar($nombre,$libro,$f);
    }
    if (!$casos) {echo "SIN_MUESTRAS\n";exit(1);}
    $cred=(new CargadorCredencialesSunat($conexion))->obtenerSolPorCliente($id);
    if ($cred['ruc']!==$ruc) {echo "CLIENTE_NO_COINCIDE\n";exit(1);}
    echo "\nUna empresa, una autenticacion, maximo dos consultas.\n";
    $p=proc_open(['timeout','420s','/opt/asescon-venv/bin/python','-c',$python],[0=>['pipe','r'],1=>['pipe','w'],2=>['file','/dev/null','a']],$pipes);
    if (!is_resource($p)) {echo "NAVEGADOR_NO_DISPONIBLE\n";exit(1);}
    fwrite($pipes[0],json_encode(['ruc'=>$cred['ruc'],'usuario_sol'=>$cred['usuario_sol'],'clave_sol'=>$cred['clave_sol'],'casos'=>$casos],JSON_THROW_ON_ERROR));fclose($pipes[0]);unset($cred);
    $s=stream_get_contents($pipes[1],36_000_001);fclose($pipes[1]);$ret=proc_close($p);
    if ($ret!==0||strlen($s)>36_000_000) {echo "CONSULTA_INTERRUMPIDA\n";exit(1);}
    $res=json_decode($s,true,512,JSON_THROW_ON_ERROR);
    echo 'Estado: '.($res['estado']??'NO_CONFIRMADO')."\n";
    if (($res['estado']??'')!=='LOTE_PRUEBA_TERMINADO') {
        foreach (['http','paso','etapa','entrada','causa','eventos','diagnostico'] as $campo) if (isset($res[$campo])) echo "$campo: ".json_encode($res[$campo],JSON_UNESCAPED_SLASHES)."\n";
        exit(1);
    }
    $hechos=[];
    foreach ($res['resultados']??[] as $rr) {
        $nombre=$rr['caso']??'';if(!isset($registros[$nombre])||isset($hechos[$nombre]))continue;
        $hechos[$nombre]=true;
        [$libro,$f,$clave,$receptor]=$registros[$nombre];
        echo "\n$nombre: ".($rr['estado']??'NO_CONFIRMADO').' HTTP '.($rr['http']??'--')."\n";
        if (($rr['estado']??'')!=='XML_RECIBIDO') continue;
        $validos=[];
        foreach ($rr['xml']??[] as $b64) {
            $xml=base64_decode($b64,true);if ($xml===false||strlen($xml)>5_000_000) continue;
            $tmp=tmpfile();if (!$tmp) continue;
            try {fwrite($tmp,$xml);fflush($tmp);$datos=(new LectorXmlImpresionSire())->leer(stream_get_meta_data($tmp)['uri'],$clave,$receptor,$libro==='RVIE');if ($datos) $validos[]=$datos;}
            finally {fclose($tmp);}
        }
        if (count($validos)!==1) {echo "IDENTIDAD_NO_CONFIRMADA - descartado\n";continue;}
        CacheDetalleCpe::guardarVerificado($clave,$receptor,$validos[0]);
        $idDetalle=(int)$f[$libro==='RCE'?'id_rce_detalle':'id_rvie_detalle'];
        $releido=$libro==='RCE'?$repo->obtenerComprobanteRce($id,$idDetalle,true):$repo->obtenerComprobanteRvie($id,$idDetalle,true);
        if (($releido['datos_xml']??[]) !== $validos[0]) {echo "CACHE_NO_CONFIRMADA\n";continue;}
        echo 'COMPROBANTE: '.$clave['serie'].'-'.$clave['numero']."\n";
        echo "INTEGRADO_EN_VISOR: SI (24 horas)\n";
        $f['datos_xml']=$validos[0];
        $doc=CamposRegistroSire::documento($f,$libro);
        echo "IDENTIDAD: SI\n";
        echo 'PRODUCTOS: '.count($doc['items']??[])."\n";
        echo 'PAGO: '.(!empty($doc['pago'])?'SI':'NO')."\n";
        echo 'DIRECCION EMISOR: '.(!empty($doc['direccion_emisor'])?'SI':'NO')."\n";
        echo 'DATOS PARA VISOR: '.(!empty($doc['xml'])?'SI':'NO')."\n";
    }
    foreach ($registros as $nombre=>$_) if (!isset($hechos[$nombre])) echo "$nombre: NO_EJECUTADA\n";
    echo "\nPILOTO TERMINADO - solo datos de impresion temporales, sin guardar XML o PDF ni modificar registros SIRE\n";
} catch (Throwable $e) {echo 'PRUEBA_NO_COMPLETADA: '.get_class($e)."\n";exit(1);}
