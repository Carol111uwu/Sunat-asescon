(() => {
  'use strict';
                                                                        
  document.querySelectorAll('.spot-disclosure[data-toggle-label]').forEach(detalle => {
    const texto = detalle.querySelector('.spot-summary-text');
    const icono = detalle.querySelector('.spot-summary-indicator');
    const actualizar = () => {
      if (texto) texto.textContent = detalle.open ? 'Ocultar importación de archivos SUNAT' : 'Mostrar importación de archivos SUNAT';
      if (icono) icono.textContent = detalle.open ? '−' : '+';
    };
    detalle.addEventListener('toggle', actualizar);
    actualizar();
  });

  const boton = document.getElementById('spotExportarBorrador');
  if (!boton) return;
  const concepto = document.getElementById('spotConcepto');
  const porcentaje = document.getElementById('spotPorcentaje');
  const resumen = document.getElementById('spotSeleccionResumen');
  const controles = [...document.querySelectorAll('#spotCandidatos input.spot-pick')];
  const seleccionadas = () => controles.filter(entrada => entrada.checked);

  function actualizar() {
    const n = seleccionadas().length;
    const tasa = Number(porcentaje?.value);
    const valido = n > 0 && concepto?.value.trim() && Number.isFinite(tasa) && tasa > 0 && tasa <= 100 && /^\d{1,3}(?:\.\d{1,2})?$/.test(porcentaje.value.trim());
    boton.disabled = !valido;
    if (resumen) resumen.textContent = n
      ? `${n} CPE seleccionado(s). ${valido ? 'Estimación lista. Revisa antes de pagar.' : 'Ingresa el concepto y un porcentaje válido.'}`
      : 'Selecciona los comprobantes.';
  }
  controles.forEach(c => c.addEventListener('change', actualizar));
  [concepto, porcentaje].forEach(c => c?.addEventListener('input', actualizar));

  boton.addEventListener('click', async () => {
    actualizar();
    if (boton.disabled) return;
    const tasa = Number(porcentaje.value);
    const nombre = concepto.value.trim();
    const cabeceras = ['Periodo SIRE', 'Fecha emisión', 'Tipo CPE', 'Serie', 'Número', 'RUC proveedor', 'Razón social proveedor', 'Total CPE', 'Código o concepto SPOT por revisar', 'Tasa estimada %', 'Monto estimado', 'Estado'];
    const filas = seleccionadas().map(input => {
      const d = JSON.parse(input.dataset.registro || '{}');
      const total = Number(d.importe_total);
      const importe = Number.isFinite(total) && total > 0 ? (Math.round(total * tasa) / 100).toFixed(2) : '';
      return [d.periodo, d.fecha_emision, d.tipo_comprobante, d.serie, d.numero, d.ruc_proveedor, d.razon_social_proveedor, d.importe_total, nombre, tasa.toFixed(2), importe, 'ESTIMACIÓN SIN PAGO'];
    });
    boton.disabled = true;
    try {
      const visor = await window.AsesconAbrirVisor();
      visor.tabla({head:cabeceras,rows:filas,title:'Detracciones estimadas',subtitle:'Pendiente de revisión. No se realizó ningún pago.',nombre:'detracciones_estimadas.xlsx'});
    } catch(e) { if(resumen) resumen.textContent='No se pudo preparar el Excel. Vuelve a intentar.'; }
    finally { actualizar(); }
  });
  actualizar();
})();
