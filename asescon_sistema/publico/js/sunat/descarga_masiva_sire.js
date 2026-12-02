/* Seleccion y descarga independiente de reportes PDF SIRE (RCE/RVIE). */
(() => {
function iniciarSeleccion() {
  'use strict';
  document.querySelectorAll('[data-sire-masiva]').forEach(panel => {
    const seccion = panel.closest('[data-tab-panel]');
    const filas = [...seccion.querySelectorAll('tr.sire-detail-row')];
    const todos = seccion.querySelector('[data-sire-todos]');
    const elegir = panel.querySelector('[data-sire-cantidad]');
    const contador = panel.querySelector('[data-sire-contador]');
    const descargar = panel.querySelector('[data-sire-descargar]');
    const limpiar = panel.querySelector('[data-sire-limpiar]');
    const progreso = panel.querySelector('[data-sire-progreso]');
    let trabajando = false;

    const visibles = () => filas.filter(f => !f.hidden && f.style.display !== 'none');
    const marcadas = () => visibles().filter(f => f.querySelector('.sire-seleccion-fila')?.checked);
    const actualizar = () => {
      const n = marcadas().length;
      const cantidad = visibles().length;
      contador.textContent = `${n} seleccionado${n === 1 ? '' : 's'} de ${cantidad} visibles`;
      descargar.textContent = `Ver PDF seleccionados (${n})`;
      descargar.disabled = trabajando || !n;
      limpiar.disabled = trabajando || !n;
      elegir.disabled = trabajando;
      todos.disabled = trabajando || !cantidad;
      todos.checked = cantidad > 0 && n === cantidad;
      todos.indeterminate = n > 0 && n < cantidad;
      filas.forEach(f => { const c = f.querySelector('.sire-seleccion-fila'); if(c) c.disabled = trabajando; });
    };
    filas.forEach(f => f.querySelector('.sire-seleccion-fila')?.addEventListener('change', actualizar));
    todos.addEventListener('change', () => {
      visibles().forEach(f => { f.querySelector('.sire-seleccion-fila').checked = todos.checked; });
      actualizar();
    });
    elegir.addEventListener('change', () => {
      if (!elegir.value) return;
      const lista = visibles();
      const n = elegir.value === 'todos' ? lista.length : Number(elegir.value);
      lista.forEach((f, i) => { f.querySelector('.sire-seleccion-fila').checked = i < n; });
      actualizar();
    });
    limpiar.addEventListener('click', () => {
      filas.forEach(f => { f.querySelector('.sire-seleccion-fila').checked = false; });
      elegir.value = '';
      progreso.textContent = '';
      actualizar();
    });

    descargar.addEventListener('click', () => {
      const urls=marcadas().map(f=>f.querySelector('[data-sire-pdf-url]')?.dataset.sirePdfUrl).filter(Boolean);
      if(urls.length)window.AsesconVisorArchivos.pdfLote({urls});
    });
    // Actualizar contador si los filtros existentes ocultan filas.
    const observador = new MutationObserver(actualizar);
    filas.forEach(f => observador.observe(f, { attributes: true, attributeFilter: ['style', 'hidden'] }));
    actualizar();
  });
}

function iniciarPeriodo(){
 document.querySelectorAll('[data-sire-periodo-pdf]').forEach(panel=>{
   if(panel.dataset.pdfListo)return;panel.dataset.pdfListo='1';
   panel.querySelector('[data-sire-descargar-periodo]').addEventListener('click',()=>{
     const u=new URL(panel.dataset.sirePdfEndpoint,location.href);
     const d=panel.dataset;u.search=new URLSearchParams({libro:d.sirePeriodoPdf,cliente:d.sireCliente,periodo:d.sirePeriodo,excluir_anteriores:d.sireExcluir,tipo:d.sireTipo||''});
     window.AsesconVisorArchivos.pdfLote({url:u.href});
   });
 });
}
function iniciar() {
  iniciarSeleccion();
  iniciarPeriodo();
}
iniciar();
document.addEventListener('asescon:sire-resultados', iniciar);
})();
