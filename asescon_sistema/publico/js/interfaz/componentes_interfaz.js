(() => {
const asesconComponentesUrl = document.currentScript.src;
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('[data-tabs]').forEach(root => {
    const buttons = root.querySelectorAll('[data-tab-target]');
    buttons.forEach(btn => btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-tab-target');
      buttons.forEach(b => b.classList.toggle('active', b === btn));
      root.querySelectorAll('[data-tab-panel]').forEach(panel => {
        panel.hidden = panel.getAttribute('data-tab-panel') !== id;
      });
    }));
  });

  function resolveExportTable(rawSelector) {
    const value = (rawSelector || '').trim();
    if (!value) return null;

    const byId = document.getElementById(value.replace(/^#/, ''));
    if (byId) return byId;

    try {
      return document.querySelector(value);
    } catch (_) {
      return null;
    }
  }

  let visorPendiente;
  const rutaVisor = new URL('visor_archivos.js', asesconComponentesUrl);
  function abrirVisor() {
    if (window.AsesconVisorArchivos) return Promise.resolve(window.AsesconVisorArchivos);
    if (!visorPendiente) visorPendiente = new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.src = rutaVisor.href;
      script.onload = () => window.AsesconVisorArchivos ? resolve(window.AsesconVisorArchivos) : reject(Error('Visor no disponible.'));
      script.onerror = () => { script.remove(); reject(Error('No se pudo abrir el visor.')); };
      document.head.append(script);
    }).catch(e => { visorPendiente = null; throw e; });
    return visorPendiente;
  }
  window.AsesconAbrirVisor = abrirVisor;
  const textoCelda = celda => celda.textContent.replace(/\s+/g, ' ').trim();
  document.querySelectorAll('[data-export-table]').forEach(btn => {
    btn.addEventListener('click', async event => {
      event.preventDefault();
      const table = resolveExportTable(btn.getAttribute('data-export-table'));
      const cab = table?.tHead?.rows[table.tHead.rows.length-1];
      if (!cab) { alert('No hay una tabla disponible.'); return; }
      const columnas = [...cab.cells].map((c,i)=>({i,texto:textoCelda(c)})).filter(c=>c.texto && !/^(acciones?|opciones?|elegir|seleccionar)$/i.test(c.texto));
      const rows = [...table.tBodies].flatMap(t=>[...t.rows]).filter(r=>!r.hidden && r.style.display!=='none' && r.cells.length===cab.cells.length && [...r.cells].every(c=>c.colSpan===1)).map(r=>columnas.map(c=>textoCelda(r.cells[c.i])));
      if (!rows.length || !columnas.length) { alert('No hay registros para exportar.'); return; }
      btn.disabled = true;
      try {
        const visor = await abrirVisor();
        visor.tabla({head:columnas.map(c=>c.texto),rows,title:table.closest('section')?.querySelector('h2')?.textContent.trim()||'Reporte ASESCON',subtitle:'Registros de la página actual',nombre:(btn.dataset.filename||'asescon_exportacion')+'.xlsx'});
      } catch(e) { alert(e.message); }
      finally { btn.disabled = false; }
    });
  });

  document.querySelectorAll('[data-export-plantilla]').forEach(btn => {
    btn.addEventListener('click', async () => {
      btn.disabled = true;
      try {
        const visor = await abrirVisor();
        const head = btn.dataset.exportPlantilla.split(',');
        visor.tabla({head,rows:[head.map(()=>null)],title:'Plantilla ASESCON',subtitle:'Completa los datos en Excel.',nombre:btn.dataset.filename+'.xlsx'});
      } catch(e) { alert('No se pudo abrir la plantilla.'); }
      finally { btn.disabled = false; }
    });
  });
  document.querySelectorAll('[data-refresh]').forEach(btn => {
    btn.addEventListener('click', () => window.location.reload());
  });
});
})();
