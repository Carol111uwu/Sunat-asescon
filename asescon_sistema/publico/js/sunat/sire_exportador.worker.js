/* Generador de registros SIRE, reutiliza el escritor local de Liquidación. */
'use strict';
importScripts('liquidacion_exportador.worker.js');
async function generarRegistro(url, vista) {
  const endpoint=new URL(url);
  if(endpoint.origin!==self.location.origin) throw Error('Dirección no válida.');
  const esIndividual=/\/comprobante_(rce|rvie)\.php$/.test(endpoint.pathname);
  const excel=new Excel();
  const emitir=(rows)=>{if(vista)self.postMessage({tipo:'filas',rows});};
  let h, nombre, cuenta=0, fin=false;
  if(esIndividual){
    endpoint.searchParams.set('datos','1');endpoint.searchParams.set('formato','xlsx');
    const res=await fetch(endpoint,{credentials:'same-origin',cache:'no-store'});
    if(!res.ok || !(res.headers.get('content-type')||'').includes('application/json'))throw Error('No se pudo abrir el comprobante.');
    const d=await res.json();if(!Array.isArray(d.cabeceras)||!Array.isArray(d.filas))throw Error('Comprobante no disponible.');
    h={head:d.cabeceras,n:d.filas.length,title:d.titulo,subtitle:d.subtitulo,filter:true};nombre=d.nombre;
    self.postMessage({tipo:'inicio',h,nombre});excel.start(h,d.hoja);
    const rows=d.filas.map(row=>row.map((v,i)=>v!==null&&v!==''&&['money','int'].includes(d.tipos[i])&&Number.isFinite(Number(v))?Number(v):v));
    if(rows.some(r=>r.length!==h.head.length))throw Error('Detalle incompleto.');
    excel.rows(rows);emitir(rows);cuenta=rows.length;fin=true;
  }else{
    const res=await fetch(endpoint,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/x-ndjson'}});
    for await(const m of ndjson(res)){
      if(fin)throw Error('Respuesta de exportación no válida.');
      if(m.tipo==='error')throw Error(m.mensaje||'No se pudo leer el registro.');
      if(m.tipo==='inicio'){
        if(h||!Array.isArray(m.head)||!m.head.length||!Number.isSafeInteger(m.n)||m.n<0||m.libro!==endpoint.searchParams.get('libro')||m.modo!==endpoint.searchParams.get('modo')||String(m.id_cliente)!==endpoint.searchParams.get('id_cliente')||m.periodo!==endpoint.searchParams.get('periodo'))throw Error('Empresa o período incorrecto.');
        h=m;nombre=m.nombre;self.postMessage({tipo:'inicio',h,nombre});excel.start(h,m.modo==='original'?'Original':m.modo==='detalle'?'Detalle':'Resumen');
      }else if(m.tipo==='filas'){
        if(!h||!Array.isArray(m.rows)||m.rows.some(r=>!Array.isArray(r)||r.length!==h.head.length)||cuenta+m.rows.length>h.n)throw Error('Bloque incompleto.');
        excel.rows(m.rows);emitir(m.rows);cuenta+=m.rows.length;
        self.postMessage({tipo:'progreso',cuenta,total:h.n});
      }else if(m.tipo==='fin'){if(!h||cuenta!==h.n||cuenta!==m.n)throw Error('Archivo incompleto.');fin=true;}
      else throw Error('Respuesta no válida.');
    }
  }
  if(!fin||!h||cuenta!==h.n)throw Error('La conexión se interrumpió.');
  await excel.end();const blob=await excel.finish();self.postMessage({tipo:'archivo',blob,nombre,cuenta});
}
async function obtenerComprobante(url) {
 const endpoint=new URL(url);if(endpoint.origin!==self.location.origin||!/\/comprobante_(rce|rvie)\.php$/.test(endpoint.pathname))throw Error('Dirección no válida.');
 endpoint.searchParams.set('datos','1');endpoint.searchParams.set('formato','pdf');const res=await fetch(endpoint,{credentials:'same-origin',cache:'no-store'});
 if(!res.ok||!(res.headers.get('content-type')||'').includes('application/json'))throw Error('No se pudo abrir el comprobante.');
 const {documento:d,nombre}=await res.json();if(!d||!Array.isArray(d.items)||!d.importes)throw Error('Comprobante no disponible.');
 return {d,nombre};
}
function agregarComprobante(pdf,d) {
 let p='',y=0;
 const start=()=>{p=ptext(36,802,'ASESCON',14,'F2')+ptext(36,781,({ '01':'Factura','03':'Boleta de venta','07':'Nota de crédito','08':'Nota de débito'}[d.tipo]||'Comprobante')+' '+d.numero,13,'F2')+ptext(36,761,d.xml?'Representación del XML':'Reporte SIRE',9,'F1');y=738;};
 const page=()=>{pdf.page(p,595,842);start();};start();
 const line=(t,bold=false)=>{for(const l of lines(t,520,10,bold)){if(y<45)page();p+=ptext(36,y,l,10,bold?'F2':'F1');y-=14;}};
 const field=(k,v)=>{if(v!==null&&v!==undefined&&String(v)!=='')line(k+': '+v);};
 line('Emisor',true);field('RUC',d.ruc_emisor);field('Razón social',d.emisor);field('Dirección',d.direccion_emisor);y-=6;line('Receptor',true);field('Documento',d.doc_receptor);field('Nombre',d.receptor);field('Dirección',d.direccion_receptor);field('Fecha',d.fecha);field('Moneda',d.moneda);field('Pago',d.pago);y-=8;
 line('Detalle',true);
 if(!d.items.length)line('Detalle de productos no disponible');
 for(const a of d.items){if(y<120)page();line([a[2],a[3]].filter(Boolean).join(' · '),true);line([a[0]!==''?'Cantidad: '+a[0]+' '+(a[1]||''):'',a[4]!==''?'V. unitario: '+a[4]:'',a[6]?'Subtotal: '+a[6]:''].filter(Boolean).join(' | '));line([[8,'IGV'],[5,'ICBPER'],[9,'Descuento'],[10,'Cargos'],[7,'Precio unitario']].filter(([i])=>a[i]!==undefined&&a[i]!=='').map(([i,l])=>l+': '+a[i]).join(' | '));y-=5;}
 y-=6;line('Importes '+(d.moneda_importes||''),true);
 const labels={gravado:'Gravado',exonerado:'Exonerado',inafecto:'Inafecto',gratuito:'Gratuito',exportacion:'Exportación',no_gravada:'No gravadas',descuento_gravado:'Descuento gravado',descuento_no_gravado:'Descuento no gravado',descuentos:'Descuentos',cargos:'Cargos',tributos:'Otros tributos',isc:'ISC',igv:'IGV',icbper:'ICBPER',anticipo:'Anticipo',redondeo:'Redondeo',total:'Total'};
 for(const [k,l] of Object.entries(labels)){const v=d.importes[k];if(v===undefined||v===null||v===''||!Number.isFinite(Number(v)))continue;if(y<50)page();const t=money(Number(v));p+=ptext(36,y,l,10,k==='total'?'F2':'F1')+ptext(559-width(t,10,k==='total'),y,t,10,k==='total'?'F2':'F1');y-=16;}
 field('Son',d.total_letras);field('Observaciones',d.observaciones);pdf.page(p,595,842);
}
async function generarPdfIndividual(url){const {d,nombre}=await obtenerComprobante(url);const pdf=new PDF();agregarComprobante(pdf,d);self.postMessage({tipo:'archivo',blob:await pdf.finish(),nombre,cuenta:1});}
async function generarPdfLote(data){
 const pdf=new PDF();let cuenta=0,nombre='ASESCON-comprobantes.pdf';
 if(Array.isArray(data.urls)){
   if(!data.urls.length)throw Error('Selecciona comprobantes.');
   for(const url of [...new Set(data.urls)]){const {d}=await obtenerComprobante(url);agregarComprobante(pdf,d);self.postMessage({tipo:'progreso',cuenta:++cuenta,total:new Set(data.urls).size});}
 }else{
   const u=new URL(data.url);if(u.origin!==self.location.origin||!u.pathname.endsWith('/datos_pdf_periodo_sire.php'))throw Error('Dirección no válida.');
   const res=await fetch(u,{credentials:'same-origin',cache:'no-store'});let h=null,fin=false;
   for await(const m of ndjson(res)){
     if(fin)throw Error('Respuesta no válida.');
     if(m.tipo==='error')throw Error(m.mensaje);
     if(m.tipo==='inicio'){if(h||m.libro!==u.searchParams.get('libro')||m.periodo!==u.searchParams.get('periodo')||String(m.cliente)!==u.searchParams.get('cliente')||!Number.isSafeInteger(m.n)||m.n<1)throw Error('Consulta incorrecta o sin registros.');h=m;nombre=m.nombre;}
     else if(m.tipo==='documentos'){if(!h||!Array.isArray(m.rows)||cuenta+m.rows.length>h.n)throw Error('Respuesta incompleta.');for(const d of m.rows){if(!d||!Array.isArray(d.items)||!d.importes)throw Error('Comprobante incompleto.');agregarComprobante(pdf,d);cuenta++;}self.postMessage({tipo:'progreso',cuenta,total:h.n});}
     else if(m.tipo==='fin'){if(!h||m.n!==cuenta||h.n!==cuenta)throw Error('Archivo incompleto.');fin=true;}else throw Error('Respuesta no válida.');
   }if(!fin)throw Error('La conexión se interrumpió.');
 }
 self.postMessage({tipo:'archivo',blob:await pdf.finish(),nombre,cuenta});
}
async function generarTabla(data){let t=data.tabla;if(data.url){const u=new URL(data.url);if(u.origin!==self.location.origin||!u.pathname.endsWith('/comprobantes_rce_lote.php'))throw Error('Dirección no válida.');const r=await fetch(u,{method:'POST',body:new URLSearchParams(data.campos),credentials:'same-origin'});t=await r.json();if(!r.ok||!t.ok)throw Error(t.mensaje||'No se pudo abrir el Excel.');}if(!Array.isArray(t.head)||!Array.isArray(t.rows)||t.rows.some(r=>r.length!==t.head.length))throw Error('Registro incompleto.');const e=new Excel(),h={...t,n:t.rows.length,filter:true};self.postMessage({tipo:'inicio',h,nombre:t.nombre});e.start(h,'Detalle');for(let i=0;i<t.rows.length;i+=100){const r=t.rows.slice(i,i+100);e.rows(r);self.postMessage({tipo:'filas',rows:r});}await e.end();self.postMessage({tipo:'archivo',blob:await e.finish(),nombre:t.nombre,cuenta:t.rows.length});}
self.onmessage=async ({data})=>{try{if(data.formato==='tabla')await generarTabla(data);else if(data.formato==='pdf-lote')await generarPdfLote(data);else if(data.formato==='pdf')await generarPdfIndividual(data.url);else await generarRegistro(data.url,!!data.vista);}catch(e){self.postMessage({tipo:'error',mensaje:e.message||'No se pudo generar el archivo.'});}};
