                                                                     
                                                                           
   
from __future__ import annotations

import hashlib
import json
import re
import sys
from datetime import datetime
from typing import Any
from urllib.parse import urlparse, parse_qsl

try:
    sys.stdin.reconfigure(encoding="utf-8")
    sys.stdout.reconfigure(encoding="utf-8")
    sys.stderr.reconfigure(encoding="utf-8")
except Exception:
    pass

from acceso_sol import login, frames, body_text, clean, ErrorAccesoSol
from navegacion_buzon_sol import siguiente_pagina_sol as _siguiente_pagina
from navegacion_buzon_sol import rango_pager_sol

                                                                           
                                                                              
                                                              
USER_AGENT_SOL_ANTIGUO = (
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) '
    'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 '
    'Safari/537.36 Edg/131.0.0.0'
)


def abrir_sol_compatible(browser, ruc: str, usuario: str, clave: str):
                                                                                 
    for intento, perfil_antiguo in enumerate((True, False)):
        opciones = {'locale': 'es-PE', 'ignore_https_errors': False}
        if perfil_antiguo:
            opciones['user_agent'] = USER_AGENT_SOL_ANTIGUO
        contexto = browser.new_context(**opciones)
        pagina = contexto.new_page()
        pagina.set_default_timeout(12000)
        try:
            pagina_bandeja = login(pagina, ruc, usuario, clave)
            return contexto, pagina_bandeja
        except ErrorAccesoSol as error:
            contexto.close()
            if intento > 0 or error.codigo != 'SOL_PORTAL_NO_DISPONIBLE':
                raise
        except Exception:
            contexto.close()
            raise
    raise ErrorAccesoSol('SOL_PORTAL_NO_DISPONIBLE', 'No se pudo abrir el portal SOL.')

def out(v: dict[str, Any]) -> None:
    sys.stdout.write(json.dumps(v, ensure_ascii=False, separators=(",", ":")))
    sys.stdout.flush()

def parse_date(value:str)->str:
    value=clean(value)
    for pattern in (r"(\d{2}/\d{2}/\d{4})(?:\s+(\d{1,2}:\d{2})(?::\d{2})?)?",r"(\d{4}-\d{2}-\d{2})(?:\s+(\d{1,2}:\d{2})(?::\d{2})?)?"):
        m=re.search(pattern,value)
        if not m: continue
        d,tm=m.group(1),m.group(2) or "00:00"
        for fmt in ("%d/%m/%Y %H:%M","%Y-%m-%d %H:%M"):
            try:return datetime.strptime(f"{d} {tm}",fmt).strftime("%Y-%m-%d %H:%M:%S")
            except ValueError:pass
    return ""

def category(text:str)->str:
    t=text.upper()
    for key,label in (("COACT","COACTIVA"),("ORDEN DE PAGO","ORDEN DE PAGO"),("ESQUELA","ESQUELA"),("FISCAL","FISCALIZACION"),("FRACCION","FRACCIONAMIENTO"),("EMBARGO","EMBARGO"),("INDUCT","INDUCTIVA"),("MULTA","MULTA")):
        if key in t:return label
    return "SUNAT"

def identificador(asunto:str,tipo:str,fecha:str,links=None,atributos=None)->tuple[str,bool]:
                                                                                  

                                                                              
                                                                              
                                                                                
       
    nombres={'idnotificacion','idnotifica','codnotificacion','numeronotificacion',
             'idmensaje','codmensaje','idcomunicacion','codcomunicacion'}
    claves=[]
    def considerar(k,v):
        nombre=re.sub(r'[^a-z0-9]','',clean(k).lower())
        if nombre.startswith('data') and nombre[4:] in nombres:nombre=nombre[4:]
        valor=clean(v)
        if nombre in nombres and re.fullmatch(r'[\w-]{3,90}',valor,re.UNICODE):
            claves.append(nombre+'='+valor)
    for k,v in (atributos or {}).items():considerar(k,v)
    for link in links or []:
        if not isinstance(link,dict):continue
        u=urlparse(clean(link.get('href','')))
        for k,v in parse_qsl(u.query,keep_blank_values=False):considerar(k,v)
        for k,v in (link.get('atributos') or {}).items():considerar(k,v)
                                                                             
                                                                  
    base='|'.join(sorted(set(claves))) if claves else '|'.join((clean(asunto).casefold(),clean(tipo).casefold(),fecha))
    return 'SUNAT2-'+hashlib.sha256(base.encode('utf-8')).hexdigest()[:40],bool(claves)

def huella_notificacion(fila:dict[str,Any])->str:
                                                                                   

                                                                                
                                                                
       
    contenido=clean(fila.get('observaciones','')).casefold()
    contenido=re.sub(r'\b(?:no\s+le[ií]do|le[ií]do|no\s+revisado|revisado)\b','',contenido)
    contenido=re.sub(r'\s+',' ',contenido).strip()
    return '|'.join((clean(fila.get('asunto','')).casefold(),
                     clean(fila.get('tipo_documento','')).casefold(),
                     clean(fila.get('fecha_recepcion','')),contenido))

def identificador_desambiguado(identidad_base:str,fila:dict[str,Any])->str:
                                                                                

                                                                              
       
    firma=identidad_base+'|'+huella_notificacion(fila)
    return 'SUNAT3-'+hashlib.sha256(firma.encode('utf-8')).hexdigest()[:40]

def desambiguar_notificaciones(filas:list[dict[str,Any]])->list[dict[str,Any]]:
    grupos:dict[str,list[dict[str,Any]]]={}
    for fila in filas:
        identidad=clean(fila.get('identificador_externo',''))
        if not identidad or not clean(fila.get('asunto','')):
            raise ErrorAccesoSol('SOL_NOTIFICACION_INCOMPLETA',
                'SUNAT devolvió una fila sin identidad o asunto. Se conserva la bandeja anterior.')
        grupos.setdefault(identidad,[]).append(fila)
    salida=[]
    for identidad,entradas in grupos.items():
        if len(entradas)==1:
            salida.append(entradas[0]);continue
        huellas=[huella_notificacion(fila) for fila in entradas]
        if len(set(huellas))!=len(huellas):
            raise ErrorAccesoSol('SOL_IDENTIDAD_IRRESOLUBLE',
                f'Filas recuperadas: {len(filas)}. '
                f'Grupo ambiguo: {len(entradas)} documentos. '
                f'Claves oficiales: {sum(bool(f.get("clave_oficial")) for f in entradas)}. '
                'Historial conservado.')
                                                                              
                                                                               
                                                          
        for fila in entradas:
            entrada=dict(fila)
            entrada['identificador_externo']=identificador_desambiguado(identidad,entrada)
            entrada['clave_oficial']=False
            entrada['identidad_derivada']=True
            salida.append(entrada)
    return salida

def table_records(page)->list[dict[str,Any]]:
    rec=[]
    for f in frames(page):
        try:
            tables=f.locator("table").evaluate_all("""tables => tables.filter(t => t.getClientRects().length && !t.closest('aside,nav,[role=navigation]')).map(t => ({headers:Array.from(t.querySelectorAll('thead th')).map(x=>(x.innerText||'').trim()),rows:Array.from(t.querySelectorAll('tbody tr')).map(tr=>({cells:Array.from(tr.querySelectorAll('td')).map(td=>(td.innerText||'').trim()),atributos:Object.fromEntries(Array.from(tr.attributes).filter(a=>a.name.startsWith('data-')).map(a=>[a.name,a.value])),links:Array.from(tr.querySelectorAll('a[href]')).map(a=>({text:(a.innerText||'').trim(),href:a.href||'',atributos:Object.fromEntries(Array.from(a.attributes).filter(x=>x.name.startsWith('data-')).map(x=>[x.name,x.value]))}))}))}))""")
        except Exception: continue
        for table in tables:
            headers=[clean(x).lower() for x in table.get("headers",[])]
            for row in table.get("rows",[]):
                cells=[clean(x) for x in row.get("cells",[])]
                if not cells or all(not x for x in cells): continue
                joined=" | ".join(cells)
                if re.search(r"no\s+hay|sin\s+registros|ning[uú]n\s+registro",joined,re.I):continue
                def cell(*keys):
                    for i,h in enumerate(headers):
                        if any(k in h for k in keys) and i<len(cells):return cells[i]
                    return ""
                asunto=cell("asunto","descrip","mensaje","documento","materia")
                tipo=cell("tipo","documento")
                fecha=cell("fecha de notific","fecha notific","fecha recep","fecha documento","fecha emisión")
                if not fecha:
                    fecha=next((cells[i] for i,h in enumerate(headers) if "fecha" in h and not any(k in h for k in ("consulta","lectura","revis")) and i<len(cells)),"")
                if not asunto:
                    candidates=[c for c in cells if len(c)>8 and not re.fullmatch(r"\d+",c)]
                    asunto=max(candidates,key=len) if candidates else joined[:255]
                fecha_iso=parse_date(fecha or joined)
                ident,oficial=identificador(asunto,tipo or 'Notificación SOL',fecha_iso,row.get('links'),row.get('atributos'))
                rec.append({"identificador_externo":ident,"clave_oficial":oficial,"asunto":asunto[:255],"tipo_documento":(tipo or "Notificación SOL")[:100],"categoria":category(joined),"fecha_recepcion":fecha_iso,"prioridad":"NORMAL","archivo":"","observaciones":joined})
    return rec

def generic_records(page, selectores=None, marco=None)->list[dict[str,Any]]:
                                                                    
    found=[]
    selectors=selectores or "[role=row], .mat-row, .p-datatable-tbody > tr, .list-group-item, [role=listitem], .notification-item, .inbox-item, .mensaje-item"
    for f in ([marco] if marco is not None else frames(page)):
        try:
            textos=f.locator(selectors).evaluate_all("""items => items.filter(x=>x.getClientRects().length&&!x.closest('nav,aside')).map(x=>({texto:(x.innerText||'').trim(),atributos:Object.fromEntries(Array.from(x.attributes).filter(a=>a.name.startsWith('data-')).map(a=>[a.name,a.value])),links:Array.from(x.querySelectorAll('a[href]')).map(a=>({href:a.href||'',atributos:Object.fromEntries(Array.from(a.attributes).filter(y=>y.name.startsWith('data-')).map(y=>[y.name,y.value]))}))}))""")
        except Exception: continue
        for item in textos:
            txt=clean(item.get('texto'))
            if not txt: continue
            if selectores != "#listaMensajes > li" and (len(txt) < 20 or not re.search(r"asunto\s*:|notific|resoluci[oó]n|orden|esquela|carta|comunicaci[oó]n|coactiv|multa",txt,re.I)):continue
            contenido=re.sub(r'\b(?:no\s+le[ií]do|le[ií]do|revisado|no\s+revisado)\b','',txt,flags=re.I)
            ident,oficial=identificador(contenido,'Notificación SOL',parse_date(txt),item.get('links'),item.get('atributos'))
            found.append({"identificador_externo":ident,"clave_oficial":oficial,"asunto":contenido[:255],"tipo_documento":"Notificación SOL","categoria":category(txt),"fecha_recepcion":parse_date(txt),"prioridad":"NORMAL","archivo":"","observaciones":txt})
    return found

def _registros_pagina(page)->list[dict[str,Any]]:
    for marco in frames(page):
        if marco.locator('#listaMensajes').count():
            return generic_records(page, '#listaMensajes > li')

    registros=table_records(page)
    return registros if registros else generic_records(page)

def _total_visible(page)->int|None:
                                                                                    
    texto=body_text(page)
    for patron in (r"\b\d{1,5}\s*[-–]\s*\d{1,5}\s*(?:de|of)\s*(\d{1,6})\b",
                   r"\b(?:mostrando|showing)\s+\d+\s*(?:a|to)\s*\d+\s*(?:de|of)\s*(\d{1,6})\b",
                   r"\bbuz[oó]n\s+notificaciones\s*\(\s*(\d{1,6})\s*\)",
                   r"\bnotificaciones\s*\(\s*(\d{1,6})\s*\)"):
        m=re.search(patron,texto,re.I)
        if m:return int(m.group(1))
    return None


def leer_pager_oficial(page, inicial):
    registros = []
    vistos = set()
    total = inicial[1][2]
    esperado = 1
    limite = 400

    for _ in range(limite):
        actual = rango_pager_sol(page)

        if actual is None:
            raise ErrorAccesoSol(
                'SOL_PAGER_NO_DISPONIBLE',
                'Desaparecio el contador oficial.'
            )

        marco, (inicio, fin, cantidad) = actual

        if cantidad != total or inicio != esperado or not inicio <= fin <= total:
            raise ErrorAccesoSol(
                'SOL_RANGO_INCONSISTENTE',
                'El rango oficial cambio inesperadamente.'
            )

        filas = generic_records(page, '#listaMensajes > li', marco)

        if len(filas) != fin - inicio + 1:
            raise ErrorAccesoSol(
                'SOL_FILAS_INCOMPLETAS',
                f'SUNAT anuncia {inicio}-{fin}, pero se leyeron {len(filas)} filas.'
            )

        firma = tuple(
            (r.get('identificador_externo', ''), huella_notificacion(r))
            for r in filas
        )

        if firma in vistos:
            raise ErrorAccesoSol(
                'SOL_PAGINA_REPETIDA',
                'SUNAT repitio una pagina.'
            )

        vistos.add(firma)
        registros.extend(filas)

        if fin == total:
            if len(registros) != total:
                raise ErrorAccesoSol(
                    'SOL_TOTAL_INCOMPLETO',
                    'No coincide el total recuperado.'
                )

            return desambiguar_notificaciones(registros)

        esperado = fin + 1
        siguiente = _siguiente_pagina(page)

        if siguiente is None:
            raise ErrorAccesoSol(
                'SOL_PAGINA_FALTANTE',
                'Todavia existen notificaciones pendientes.'
            )


        from playwright.sync_api import TimeoutError as TimeoutPlaywright

        try:
            siguiente.click(timeout=15000)

        except TimeoutPlaywright as error:
            detalle = str(error).lower()

            causas = (
                ('intercepts pointer events',
                 'Otro elemento intercepta el clic'),
                ('not stable',
                 'El boton sigue en movimiento'),
                ('not enabled',
                 'El boton esta deshabilitado'),
                ('not visible',
                 'El boton no esta visible'),
                ('outside of the viewport',
                 'El boton esta fuera del area visible'),
                ('detached',
                 'SUNAT reemplazo el boton durante la carga'),
            )

            causa = next(
                (mensaje for patron, mensaje in causas
                 if patron in detalle),
                'El boton no estuvo disponible dentro del tiempo permitido'
            )

            raise ErrorAccesoSol(
                'SOL_PAGER_CLIC_NO_DISPONIBLE',
                f'Pagina {inicio}-{fin} de {total}. '
                f'Causa: {causa}. '
                'Se conserva el historial anterior.'
            ) from None

        estable = None
        avanzo = False
        observacion = 'Sin cambio confirmado'

        for _ in range(60):
            page.wait_for_timeout(300)
            nuevo = rango_pager_sol(page)

            if nuevo is None:
                estable = None
                observacion = 'Contador no disponible'
                continue

            marco_nuevo, (a, b, n) = nuevo

            observacion = f'Contador {a}-{b} de {n}'

            if a != esperado or n != total or not a <= b <= n:
                estable = None
                continue

            nuevas = generic_records(page, '#listaMensajes > li', marco_nuevo)

            nueva_firma = tuple(
                (r.get('identificador_externo', ''), huella_notificacion(r))
                for r in nuevas
            )

            observacion += f', filas {len(nuevas)}'

            if nueva_firma == firma:
                observacion += ', contenido repetido'

            if len(nuevas) != b - a + 1 or nueva_firma == firma:
                estable = None
                continue

            if estable == nueva_firma:
                avanzo = True
                break

            estable = nueva_firma

        if not avanzo:
            raise ErrorAccesoSol(
                'SOL_PAGER_ESTANCADO',
                f'Esperado desde {esperado} de {total}. '
                f'{observacion}. Recuperados: {len(registros)}.'
            )

    raise ErrorAccesoSol(
        'SOL_LIMITE_COBERTURA',
        'Se alcanzo el limite de paginas sin completar el historial.'
    )


def read_inbox(page)->list[dict[str,Any]]:
    oficial = rango_pager_sol(page)

    if oficial is not None:
        return leer_pager_oficial(page, oficial)

    registros:list[dict[str,Any]]=[]
    vistos=set()
    total_esperado=_total_visible(page)
    limite_paginas=max(80,min(400,int(__import__("os").environ.get("ASESCON_SOL_MAX_PAGINAS","300"))))
    for _ in range(limite_paginas):
        filas=_registros_pagina(page)
        firma=tuple((r.get('identificador_externo',''),huella_notificacion(r)) for r in filas)
        if firma in vistos:
            raise ErrorAccesoSol('SOL_PAGINACION_SIN_AVANCE','El Buzón repitió una página. Se conservaron los datos anteriores para evitar una sincronización incompleta.')
        vistos.add(firma)
        registros.extend(filas)
        if len(registros)>10000:
            raise ErrorAccesoSol('SOL_LIMITE_COBERTURA','La bandeja supera el límite de seguridad de esta ejecución. Se conservaron los registros anteriores.')
        if total_esperado is not None:
            if len(registros)==total_esperado:
                if _siguiente_pagina(page) is not None:
                    raise ErrorAccesoSol(
                        'SOL_PAGINACION_INCONSISTENTE',
                        'El total anunciado coincide, pero existe otra pagina disponible.'
                    )
                return desambiguar_notificaciones(registros)
            if len(registros)>total_esperado:
                raise ErrorAccesoSol(
                    'SOL_PAGINACION_INCONSISTENTE',
                    'Se identificaron más filas que las anunciadas por SUNAT.'
                )
        siguiente=_siguiente_pagina(page)
        if siguiente is None:
            if total_esperado is None and len(filas)>=25:
                raise ErrorAccesoSol(
                    'SOL_PAGINACION_NO_CONFIRMADA',
                    'No se pudo confirmar el final de la bandeja. Se conserva el historial anterior.'
                )
            if total_esperado is not None and len(registros)<total_esperado:
                raise ErrorAccesoSol('SOL_PAGINACION_INCOMPLETA',f'La bandeja indica {total_esperado} resultados, pero solo se identificaron {len(registros)}. No se guardará una lectura incompleta.')
            return desambiguar_notificaciones(registros)
        siguiente.click(timeout=6000)
                                                                               
        avanzo=False
        for _ in range(40):
            page.wait_for_timeout(300)
            nueva=tuple((r.get('identificador_externo',''),huella_notificacion(r)) for r in _registros_pagina(page))
            if nueva and nueva!=firma:
                avanzo=True
                break
        if not avanzo:
            raise ErrorAccesoSol('SOL_PAGINACION_ESTANCADA','El navegador no pudo avanzar a la siguiente página del Buzón. No se guardaron datos parciales.')
    raise ErrorAccesoSol("SOL_PAGINACION_EXTENSA",f"La bandeja requiere más de {limite_paginas} páginas. Se conservaron los datos anteriores; faltan páginas por recuperar.")

def mensaje_seguro(error,req):
    mensaje=clean(error)
    for clave in ('clave_sol','usuario_sol','client_secret_sunat','access_token'):
        valor=str(req.get(clave,'') or '')
        if valor:mensaje=mensaje.replace(valor,'[OCULTO]')
    mensaje=re.sub(r'(idCache|token|password|j_password)=([^\s&\"\']+)',r'\1=[OCULTO]',mensaje,flags=re.I)
    return mensaje[:600]

def main()->None:
    req={}
    try:
        req=json.loads(sys.stdin.read() or "{}")
        ruc=re.sub(r"\D","",str(req.get("ruc","")));usuario=clean(req.get("usuario_sol",""));clave=str(req.get("clave_sol",""))
        if not re.fullmatch(r"\d{11}",ruc):raise RuntimeError("El RUC debe contener exactamente 11 dígitos.")
        if not usuario or not clave:raise RuntimeError("Usuario SOL y Clave SOL son obligatorios.")
        try:from playwright.sync_api import sync_playwright
        except Exception:out({"ok":False,"codigo":"PY_PLAYWRIGHT_NO_DISPONIBLE","mensaje":"Este intérprete de Python no tiene Playwright disponible."});return
        from progreso_descarga_sol import ProgresoDescargaSol
        progreso=ProgresoDescargaSol(str(req.get("ruta_progreso", "")),str(req.get("id_trabajo", "")))
        progreso.informar("acceso",forzar=True)
        with sync_playwright() as p:
            browser=None
            argumentos_servidor=["--no-sandbox","--disable-dev-shm-usage"]
            launch_sets=[]
            chromium_configurado=clean(__import__("os").environ.get("ASESCON_CHROMIUM",""))
            if chromium_configurado:
                launch_sets.append({"executable_path":chromium_configurado,"headless":True,"args":argumentos_servidor})
            launch_sets.append({"headless":True,"args":argumentos_servidor})
            errores_lanzamiento=[]
            for a in launch_sets:
                try:
                    browser=p.chromium.launch(**a);break
                except Exception as exc:
                    errores_lanzamiento.append(clean(exc)[:220])
            if browser is None:
                detalle=" | ".join(errores_lanzamiento[-2:])
                mensaje="No se pudo iniciar Chromium en el servidor para consultar el Buzón SOL."
                if detalle:
                    mensaje += " " + detalle
                out({"ok":False,"codigo":"PY_NAVEGADOR_NO_DISPONIBLE","mensaje":mensaje});return
            ctx=None
            try:
                ctx,page=abrir_sol_compatible(browser,ruc,usuario,clave)
                if isinstance(req.get("documento"),dict):
                    if req.get('modo_documento')=='DETALLE':
                        from consultar_detalle_oficial_sol import consultar
                        solicitud_detalle=dict(req['documento'],ruc_solicitado=ruc)
                        detalle=consultar(page,solicitud_detalle,progreso.informar)
                        data={"ruc":ruc,"sol_validado":True,"detalle":detalle}
                    else:
                        from obtener_pdf_sol import obtener
                        documento=obtener(page,req['documento'],str(req.get('directorio_adjuntos','')),str(req.get('id_trabajo','')),progreso.informar)
                        data={"ruc":ruc,"sol_validado":True,"documento":documento}
                else:
                    docs=[] if req.get('solo_adjuntos') else read_inbox(page)
                    if not req.get('solo_adjuntos') and not docs and not re.search(r"sin\s+(?:notificaciones|mensajes|documentos)|no\s+(?:hay|tiene)\s+(?:notificaciones|mensajes|documentos)|0\s+(?:notificaciones|mensajes|documentos)",body_text(page),re.I):
                        raise ErrorAccesoSol("SOL_FORMATO_BANDEJA_NO_RECONOCIDO","La bandeja respondió, pero no se pudo reconocer sus filas ni confirmar que esté vacía. Se conservan los registros anteriores.")
                    data={"ruc":ruc,"sol_validado":True,"fuente":"BUZON_ELECTRONICO_SOL","notificaciones":docs,"cantidad":len(docs),"cobertura":"PAGINAS_RECONOCIDAS_DE_BANDEJA"}
                    if req.get('documentos_adjuntos'):
                        try:
                            import time
                            from precargar_adjuntos_sol import precargar, preparar_bandeja
                            preparar_bandeja(page,page.url)
                            data['adjuntos']=precargar(page,req['documentos_adjuntos'],str(req.get('id_trabajo','')),time.monotonic()+600)
                        except Exception as error_adjuntos:
                                                                                      
                            if req.get('solo_adjuntos'):
                                raise
                            data['advertencia_adjuntos']=mensaje_seguro(error_adjuntos,req)

            finally:
                if ctx is not None:ctx.close()
                browser.close()
        out({"ok":True,"data":data})
    except Exception as exc:
        out({"ok":False,"codigo":getattr(exc,"codigo","BUZON_SOL_ACCESO_ERROR"),"mensaje":mensaje_seguro(exc,req)})
        sys.exit(1)

if __name__=="__main__":main()
