(() => {
 const boton=document.getElementById('exportarBuzonSunafilCsv');
 const tabla=document.getElementById('tablaSunafil');
 if(!boton||!tabla)return;
 const columnas=Array.from(tabla.querySelectorAll('thead th')).map(th=>th.textContent.trim()).filter(c=>c!=='PDF / acción');
 boton.addEventListener('click',async()=>{
  const rows=[];
  for(const fila of tabla.querySelectorAll('tbody tr')){
   if(fila.hidden)continue;
   const celdas=columnas.map(c=>Array.from(fila.cells).find(td=>td.dataset.label===c));
   if(celdas.some(c=>!c))continue;
   rows.push(celdas.map(c=>c.textContent.replace(/\s+/g,' ').trim()));
  }
  if(!rows.length){alert('No hay notificaciones para exportar.');return;}
  boton.disabled=true;
  try{const visor=window.AsesconVisorArchivos||await window.AsesconAbrirVisor();visor.tabla({head:columnas,rows,title:'Buzón SUNAFIL',subtitle:'Notificaciones de la página actual',nombre:'asescon_buzon_sunafil_requerimientos.xlsx'});}
  catch(e){alert('No se pudo abrir el Excel.');}finally{boton.disabled=false;}
 });
})();
