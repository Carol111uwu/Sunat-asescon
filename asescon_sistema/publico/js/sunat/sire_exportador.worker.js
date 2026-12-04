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
// Formato de comprobante A4: misma estructura para vista previa y descarga.
class PDFComprobante extends PDF {
 page(p,w,h){const id=7+this.kids.length*2,stream=id+1;this.kids.push(`${id} 0 R`);this.obj(id,`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${w} ${h}] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R /F4 6 0 R >> >> /Contents ${stream} 0 R >>`);this.obj(stream,`<< /Length ${u(p).length} >>\nstream\n${p}endstream`);}
}
function agregarComprobante(pdf,d) {
 const tipo=String(d.tipo||'').padStart(2,'0');
 const titulo=({'01':'FACTURA ELECTRÓNICA','03':'BOLETA DE VENTA ELECTRÓNICA','07':'NOTA DE CRÉDITO','08':'NOTA DE DÉBITO'})[tipo]||'COMPROBANTE';
 const present=v=>v!==null&&v!==undefined&&String(v).trim()!=='';
 const valor=v=>present(v)?String(v):'—';
 const dec=(v,n)=>{if(!present(v))return '';const s=String(v),m=s.match(/^(-?\d+)(?:\.(\d+))?$/);return m?m[1]+'.'+(m[2]||'').padEnd(n,'0'):s;};
 const divisa=String(d.moneda_importes||d.moneda||'');
 const simbolo=({PEN:'S/',USD:'US$',EUR:'EUR'})[divisa]||divisa;
 const importe=v=>present(v)&&Number.isFinite(Number(v))?`${simbolo} ${money(Number(v))}`.trim():'—';
 const fecha=String(d.fecha||'').replace(/^(\d{4})-(\d{2})-(\d{2})(?:$| .*)/,'$3/$2/$1');
 let p='',y=0;const paginas=[];
 const text=(x,yy,t,size=9,b=false,align='L')=>{const s=String(t);p+=ptext(x-(align==='R'?width(s,size,b):align==='C'?width(s,size,b)/2:0),yy,s,size,b?'F2':'F1');};
 const rect=(x,yy,w,h)=>{p+=`${x} ${yy} ${w} ${h} re S\n`;};
 const regla=yy=>{p+=`36 ${yy} m 559 ${yy} l S\n`;};
 const header=(cont=false)=>{p='0 g 0.25 G 0.5 w\n';y=797;
   const nombres=[d.nombre_comercial,d.emisor].filter(present).filter((s,i,a)=>i===0||s!==a[i-1]);
   for(const [s,b] of [...nombres.map(v=>[v,true]),[d.direccion_emisor,false]]){if(!present(s))continue;for(const l of lines(s,302,10,b)){text(36,y,l,10,b);y-=12;}y-=4;}
   if(y<420)throw Error('Datos del emisor demasiado extensos para el formato A4.');
   rect(350,747,209,65);text(454.5,796,titulo,titulo.length>28?8:9,true,'C');text(454.5,777,'RUC: '+valor(d.ruc_emisor),10,true,'C');text(454.5,758,valor(d.numero),11,true,'C');
   y=Math.min(718,y-7);regla(y);y-=17;if(cont){text(36,y,'Continuación',9,true);y-=19;}
 };
 const guardar=()=>{rect(36,43,523,30);text(297.5,61,d.xml?'Representación del comprobante electrónico a partir del XML vinculado.':'Reporte informativo de ASESCON basado en el registro SIRE.',8,false,'C');text(297.5,51,'Para verificar el documento, consulta el comprobante electrónico original con tu Clave SOL.',8,false,'C');paginas.push(p);};
 const page=()=>{guardar();header(true);};header();
 text(380,y,'Forma de Pago:',9);const pago=String(d.pago||'').replace(/^Credito$/i,'Crédito');text(460,y,valor(pago),9);
 for(const [k,v] of [['Fecha de Emisión',fecha],['Señor(es)',d.receptor],[tipo==='03'?'Documento':'RUC',d.doc_receptor],['Dirección del Cliente',d.direccion_receptor],['Tipo de Moneda',({PEN:'SOL',USD:'DÓLAR ESTADOUNIDENSE',EUR:'EURO'})[d.moneda]||d.moneda],['Observaciones',d.observaciones]]){
   if(y<100)page();text(36,y,k);text(140,y,':');for(const l of lines(valor(v),230,9)){if(y<90){page();text(36,y,k+' (cont.)',8);}text(150,y,l);y-=12;}y-=3;
 }
 const cabecera=()=>{rect(36,y-20,523,20);for(const [x,t] of [[64,'Cantidad'],[126,'Unidad Medida'],[199,'Código'],[321,'Descripción'],[454,'Valor Unitario'],[535,'ICBPER']])text(x,y-13,t,8,true,'C');y-=30;};
 y-=12;if(y<120)page();cabecera();
 if(!d.items.length){text(42,y,'Detalle de productos no disponible.',9);y-=20;}
 for(const a of d.items){const cols=[[92,54,dec(a[0],4),'R'],[103,57,a[1],'L'],[167,70,a[2],'L'],[236,192,a[3],'L'],[500,74,dec(a[4],6),'R'],[550,45,dec(a[5],2),'R']];const ls=cols.map(c=>lines(c[2]??'',c[1],8));const n=Math.max(...ls.map(v=>v.length));for(let i=0;i<n;i++){if(y<95){page();cabecera();}cols.forEach(([x,, ,align],j)=>{if(ls[j][i]!==undefined)text(x,y,ls[j][i],8,false,align);});y-=12;}y-=5;}
 regla(y);y-=18;if(y<382)page();
 const filas=[['descuento_gravado','Descuento Global'],['gravado','Total valor venta gravado'],['inafecto','Total valor venta inafecto'],['exonerado','Total valor venta exonerado'],['gratuito','Total valor venta gratuito'],['exportacion','Total valor venta exportación'],['descuento_no_gravado','Descuento Global no afecto'],['descuentos','Total descuentos'],['tributos','Sumatoria otros tributos'],['cargos','Sumatoria otros cargos'],['isc','Sumatoria ISC'],['igv','Sumatoria IGV'],['icbper','Sumatoria ICBPER'],['anticipo','Monto total del anticipo'],['redondeo','Monto de redondeo'],['total','Importe total']];
 if(present(d.importes.no_gravada))filas.splice(4,0,['no_gravada','Operaciones no gravadas (SIRE)']);
 const alto=filas.length*17+14;if(y-alto<84)page();
 let ly=y-20;for(const l of lines('SON: '+valor(String(d.total_letras||'').replace(/^SON\s*:\s*/i,'')),225,10,true)){if(ly<y-alto+5)throw Error('Monto en letras demasiado extenso.');text(36,ly,l,10,true);ly-=13;}
 rect(280,y-alto,279,alto);for(const [k,t] of filas){y-=17;rect(427,y-6,125,15);text(416,y-1,t+':',8,k==='total','R');text(548,y-1,importe(d.importes[k]),9,k==='total','R');}
 guardar();paginas.forEach((s,i)=>pdf.page(s+ptext(559-width(`${i+1} / ${paginas.length}`,8),29,`${i+1} / ${paginas.length}`,8,'F1'),595,842));
}
async function generarPdfIndividual(url){const {d,nombre}=await obtenerComprobante(url);const pdf=new PDFComprobante();agregarComprobante(pdf,d);self.postMessage({tipo:'archivo',blob:await pdf.finish(),nombre,cuenta:1});}
async function generarPdfLote(data){
 const pdf=new PDFComprobante();let cuenta=0,nombre='ASESCON-comprobantes.pdf';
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
