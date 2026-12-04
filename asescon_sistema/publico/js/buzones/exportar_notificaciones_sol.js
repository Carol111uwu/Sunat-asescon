(() => {
 const boton=document.getElementById('exportarBuzonSolCsv');
 const tabla=document.getElementById('tablaBuzonSol');
 if(!boton||!tabla)return;
 const celdas=['F. notificación','Cliente','Estado','F. consultado','Categoría','Asunto','Prioridad'];
 boton.addEventListener('click',async()=>{
  const rows=[];
  for(const fila of tabla.querySelectorAll('tbody tr')){
   if(fila.hidden)continue;
   const datos=celdas.map(c=>fila.querySelector('td[data-label="'+c+'"]'));
   if(datos.some(d=>!d))continue;
   rows.push(datos.map(d=>d.textContent.replace(/\s+/g,' ').trim()));
  }
  if(!rows.length){alert('No hay notificaciones para exportar.');return;}
  boton.disabled=true;
  try{const visor=window.AsesconVisorArchivos||await window.AsesconAbrirVisor();visor.tabla({head:celdas,rows,title:'Buzón SOL',subtitle:'Notificaciones de la página actual',nombre:'asescon_buzon_sol_notificaciones.xlsx'});}
  catch(e){alert('No se pudo abrir el Excel.');}finally{boton.disabled=false;}
 });
})();
