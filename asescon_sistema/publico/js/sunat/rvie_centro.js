(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const cliente = $('rvieCliente');
  if (!cliente) return;
  const guardados = window.AsesconDatosGuardadosSire;
  if (!window.AsesconSireSync || !guardados) return;
  guardados.vincularInventario('RVIE', $('rvieVerGuardados'), $('rvieInventario'));

  const mes = $('rvieMes');
  const anio = $('rvieAnio');
  let excluir = $('toggleExcluirAnteriores');
  const consultar = $('rvieVerConsultar');
                                                                                            
  const proceso = $('rvieProceso');
  const estado = $('syncStatusRVIE');
  const barra = $('rvieBarraProgreso');
  const contadores = $('rvieContadores');
  const lista = $('rvieListaProcesos');
  const botonEstado = $('rvieVerEstado');
  const avisoSeleccion = $('rvieAvisoSeleccion');
  const pausar = $('rviePausar');
  const recuperarPendientes = $('rvieRecuperarPendientes');
  const formulario = $('rvieConsultaFormulario');
  let trabajando = false;
  let estadoOcultoPorUsuario = false;
  let recuperacionSolicitada = null;
  let reintentoSolicitado = null;
  let pausaSolicitada = false;
  let reanudarPausa = null;
  const registroPendientes = window.AsesconPendientesAnualesSire?.crear({
    libro: 'RVIE', formulario, cliente, mes, anio, panel: $('rviePendientesAnuales'),
    texto: $('rviePendientesTexto'), boton: recuperarPendientes,
    ocupado: () => trabajando, soloLectura: () => consultar.dataset.soloLectura === '1'
  });

  const periodo = () => String(anio.value) + String(mes.value);
  const esAnual = () => String(mes.value) === '00';
  const elementosClientes = () => [...cliente.options].filter(o => Number(o.value) > 0);
  const nombre = opcion => opcion.dataset.nombre || opcion.textContent.trim();
  const urlVista = () => {
    const url = new URL(window.location.href);
    url.searchParams.set('cliente', cliente.value);
    url.searchParams.set('mes', mes.value);
    url.searchParams.set('anio', anio.value);
    url.searchParams.set('excluir_anteriores', excluir?.checked ? '1' : '0');
    ['periodo', 'pagina', 'tipo', 'vista', 'fragmento'].forEach(k => url.searchParams.delete(k));
    return url;
  };
  const verSeleccion = () => { window.location.assign(urlVista().toString()); };
  const fechaLima = () => {
    const partes = new Intl.DateTimeFormat('en-US', {timeZone:'America/Lima',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date());
    const dato = tipo => partes.find(p => p.type === tipo)?.value || '';
    return `${dato('year')}-${dato('month')}-${dato('day')}`;
  };

  const actualizarResultados = (url, guardarFiltros) =>
    guardados.actualizarVista('rvieDatosVista', url, guardarFiltros);

  function mostrarProceso() {
    if (estadoOcultoPorUsuario) return;
    const estabaOculto = proceso.hidden;
    proceso.hidden = false;
    botonEstado?.setAttribute('aria-expanded', 'true');
    if (botonEstado) botonEstado.textContent = 'Ocultar estado de consultas';
    if (estabaOculto) proceso.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }
  function mensaje(texto) {
    mostrarProceso();
    estado.textContent = texto;
  }
  function tareaSeleccionada(tarea) {
    const id = String(cliente.value), p = String(tarea?.mesConsulta || '');
    return (id === '0' || id === String(tarea?.opcion?.value)) &&
      [...cliente.options].some(o => Number(o.value)>0 && o.value===String(tarea?.opcion?.value)) &&
      /^20\d{2}(0[1-9]|1[0-2])$/.test(p) && p.slice(0,4) === String(anio.value) &&
      (esAnual() || p === periodo());
  }
  function insertarEstado(etiqueta, resultado, clase, tarea, reintentar = false) {
    const elemento = document.createElement('li');
    elemento.className = clase;
    elemento.dataset.sireTarea = guardados.llave(tarea.opcion.value, tarea.mesConsulta);
    const mesNumero = Number(tarea?.mesConsulta?.slice(4) || (etiqueta.match(/(0[1-9]|1[0-2])\/20\d{2}$/) || [])[1] || 0);
    if (mesNumero >= 1 && mesNumero <= 12) elemento.value = mesNumero;
    const titulo = document.createElement('strong');
    titulo.textContent = etiqueta + ' — ';
    elemento.append(titulo, document.createTextNode(resultado));
    if (reintentar && consultar.dataset.soloLectura !== '1') {
      const boton = document.createElement('button');
      boton.type = 'button';
      boton.className = 'reference-btn sire-reintentar-mes';
      boton.textContent = `Reintentar solo mes ${mesNumero}`;
      boton.disabled = trabajando;
      boton.addEventListener('click', () => {
        if (trabajando || !tareaSeleccionada(tarea)) return;
        reintentoSolicitado = tarea;
        formulario.requestSubmit();
      });
      elemento.append(document.createTextNode(' · '), boton);
    }
    const anterior = [...lista.children].find(fila => fila.dataset.sireTarea === elemento.dataset.sireTarea);
    if (anterior) anterior.replaceWith(elemento);
    else lista.append(elemento);
  }
  function progreso(revisados, total, importados, errores, sinConfirmar = 0, guardados = 0) {
    const porcentaje = total ? Math.round(revisados * 100 / total) : 0;
    barra.value = porcentaje;
    contadores.textContent = `${revisados}/${total} períodos revisados · ${guardados} guardados · ${importados} consultas completadas · ${errores} errores · ${sinConfirmar} sin confirmar`;
  }
  botonEstado?.addEventListener('click', () => {
    if (!proceso.hidden) {
      estadoOcultoPorUsuario = true;
      proceso.hidden = true;
      botonEstado.textContent = 'Ver estado de consultas';
      botonEstado.setAttribute('aria-expanded', 'false');
    } else {
      estadoOcultoPorUsuario = false;
      mostrarProceso();
      if (!trabajando && !lista.children.length) estado.textContent = 'No hay una consulta en curso en esta pantalla.';
    }
  });

  recuperarPendientes?.addEventListener('click', () => {
    if (trabajando || consultar.dataset.soloLectura === '1') return;
    const tareas = registroPendientes?.seleccion() || [];
    if (!tareas.length) return;
    recuperacionSolicitada = tareas;
    formulario?.requestSubmit();
  });
  pausar?.addEventListener('click', () => {
    if (!trabajando) return;
    if (reanudarPausa) {
      const seguir = reanudarPausa;
      reanudarPausa = null;
      pausaSolicitada = false;
      pausar.textContent = 'Pausar';
      seguir();
      mensaje('Continuando con el próximo mes pendiente.');
      return;
    }
    pausaSolicitada = !pausaSolicitada;
    pausar.textContent = pausaSolicitada ? 'Cancelar pausa' : 'Pausar';
    mensaje(pausaSolicitada
      ? 'Se pausará al terminar la consulta actual. Los meses restantes quedarán disponibles para recuperar.'
      : 'Pausa cancelada. El lote continuará normalmente.');
  });
  async function esperarPausa() {
    if (!pausaSolicitada) return;
    pausar.textContent = 'Reanudar consultas';
    mensaje('Consulta pausada entre meses. Pulsa «Reanudar consultas» para continuar.');
    await new Promise(resolve => { reanudarPausa = resolve; });
  }

  function cambioSeleccion() {
    if (!trabajando) {
      verSeleccion();
      return;
    }
    if (trabajando && avisoSeleccion) {
      avisoSeleccion.hidden = false;
      avisoSeleccion.textContent = 'Cambiaste los filtros. El lote actual sigue con su selección original; cuando termine, pulsa «Consultar» para aplicar los nuevos filtros.';
    }
  }
  cliente.addEventListener('change', cambioSeleccion);
  mes.addEventListener('change', cambioSeleccion);
  anio.addEventListener('change', cambioSeleccion);
  function vincularFiltro() {
    excluir = $('toggleExcluirAnteriores');
    excluir?.addEventListener('change', () => {
      if (trabajando) cambioSeleccion();
      else verSeleccion();
    });
  }
  vincularFiltro();
  formulario?.addEventListener('submit', async event => {
    event.preventDefault();
    if (trabajando) return;
    const reintento = reintentoSolicitado;
    reintentoSolicitado = null;
    if (reintento && !tareaSeleccionada(reintento)) return;
    const urlResultados = reintento ? new URL(window.location.href) : urlVista();
    const loteRecuperacion = recuperacionSolicitada;
    recuperacionSolicitada = null;
    estadoOcultoPorUsuario = false;
    trabajando = true;
    const filtrosActivos = [cliente, mes, anio].filter(e => !e.disabled);
    filtrosActivos.forEach(e => { e.disabled = true; });
    consultar.disabled = true;
    consultar.textContent = 'Verificando datos…';
    if (avisoSeleccion) avisoSeleccion.hidden = true;
    barra.hidden = false;
    if (!reintento) lista.replaceChildren();
    lista.querySelectorAll('.sire-reintentar-mes').forEach(boton => { boton.disabled = true; });
    progreso(0, 0, 0, 0);
    const periodoElegido = periodo();
    const clienteElegido = String(cliente.value);
    const anioElegido = reintento?.mesConsulta.slice(0, 4) || String(anio.value);
    const anualElegido = esAnual();
    const opciones = (Number(cliente.value) > 0 ? [cliente.selectedOptions[0]] : elementosClientes())
      .map(opcion => ({value: opcion.value, nombre: nombre(opcion)}));
    try {
      if (!opciones.length) throw new Error('No hay empresas disponibles para consultar con tu cuenta.');
      if (!/^20\d{2}(00|0[1-9]|1[0-2])$/.test(periodoElegido)) throw new Error('Selecciona un año y mes válidos.');
      mensaje('Leyendo los resultados guardados…');
      if (!reintento) await actualizarResultados(urlResultados, true);
      if (consultar.dataset.soloLectura === '1') {
        mensaje('Resultados guardados disponibles. Tu cuenta tiene acceso de lectura.');
        return;
      }
      const mesActual = fechaLima().slice(0, 7).replace('-', '');
      if (!anualElegido && periodoElegido > mesActual && !loteRecuperacion && !reintento) {
        mensaje('El mes aún no comienza en Perú. Selecciona un período vigente para consultar SUNAT.');
        return;
      }
      const anioConsultado = Number(anioElegido);
      const anioVigente = Number(mesActual.slice(0, 4));
      if (anioConsultado < 2021 || anioConsultado > anioVigente) throw new Error('El año debe estar entre 2021 y el año actual de Perú.');
      const mesesElegidos = anualElegido
        ? Array.from({length: anioConsultado === anioVigente ? Number(mesActual.slice(4)) : 12}, (_, indice) => anioElegido + String(indice + 1).padStart(2, '0'))
        : [periodoElegido];
                                                                                    
      const propuestas = reintento ? [reintento] : loteRecuperacion
        || opciones.flatMap(opcion => mesesElegidos.map(mesConsulta => ({opcion, mesConsulta})));
      const tareas = [...new Map(propuestas.filter(tareaSeleccionada)
        .filter(t => t.mesConsulta <= mesActual)
        .map(t => [guardados.llave(t.opcion.value,t.mesConsulta),t])).values()];
      if (!tareas.length) { mensaje('No hay meses por consultar.'); return; }
      const filas = await guardados.leer('RVIE', {
        anio: anioElegido,
        id_cliente: reintento ? Number(reintento.opcion.value) : Number(clienteElegido)
      });
      const disponibles = new Map(filas.map(fila => [guardados.llave(fila.id_cliente, fila.periodo), fila]));
      const pendientes = [];
      let reutilizados = 0;
      const etiquetaDe = tarea => tarea.opcion.nombre + ' · ' + tarea.mesConsulta.slice(4) + '/' + tarea.mesConsulta.slice(0, 4);
      for (const tarea of tareas) {
        if (tarea.mesConsulta > mesActual) continue;
        const fila = disponibles.get(guardados.llave(tarea.opcion.value, tarea.mesConsulta));
        if (!fila) {
          pendientes.push(tarea);
          continue;
        }
        reutilizados++;
        registroPendientes?.resuelto(tarea);
        insertarEstado(etiquetaDe(tarea), Number(fila.cantidad_registros) === 0
          ? 'Resultado guardado: propuesta SUNAT con 0 comprobantes.'
          : `Resultado guardado: ${Number(fila.cantidad_registros)} comprobantes.`, 'rvie-ok', tarea);
      }
      if (reintento && reutilizados > 0) await actualizarResultados(urlResultados, false);
      if (!pendientes.length) {
        progreso(reutilizados, reutilizados, 0, 0, 0, reutilizados);
        mensaje(reutilizados
          ? `Se mostraron ${reutilizados} períodos guardados. No se consultó SUNAT.`
          : 'Los períodos seleccionados aún no están disponibles para consultar a SUNAT.');
        return;
      }
      if (pendientes.length > 1 && !window.confirm(
        `RVIE: se consultarán ${pendientes.length} períodos pendientes. ${reutilizados} ya estaban guardados. ¿Continuar?`
      )) {
        mensaje('La consulta a SUNAT fue cancelada. Los resultados guardados siguen disponibles.');
        return;
      }
      consultar.textContent = 'Consultando…';
      registroPendientes?.marcarTodos(pendientes);
      if (pausar) { pausar.hidden = pendientes.length <= 1; pausar.textContent = 'Pausar'; }
      let importados = 0, errores = 0, sinConfirmar = 0;
      progreso(reutilizados, reutilizados + pendientes.length, importados, errores, sinConfirmar, reutilizados);
      for (const tarea of pendientes) {
        await esperarPausa();
        const etiqueta = etiquetaDe(tarea);
        mensaje(`Consultando mes ${Number(tarea.mesConsulta.slice(4))} de ${tarea.mesConsulta.slice(0, 4)} · ${tarea.opcion.nombre} (${importados + errores + sinConfirmar + 1}/${pendientes.length})...`);
        try {
          const resultado = await AsesconSireSync.sincronizarLibro(Number(tarea.opcion.value), 'RVIE', tarea.mesConsulta, paso => {
            estado.textContent = etiqueta + ' · ' + paso;
          });
          const vacioConfirmado = resultado?.sin_comprobantes === true && resultado?.cantidad_registros === 0;
          if ((!vacioConfirmado && resultado?.descargado !== true) || resultado?.procesado !== true
              || !Number.isInteger(Number(resultado.cantidad_registros)) || Number(resultado.cantidad_registros) < 0
              || (Number(resultado.cantidad_registros) === 0 && resultado.sin_comprobantes !== true)) {
            throw new Error('El servidor no confirmó una importación válida de RVIE. No se marcará la empresa como procesada.');
          }
          importados++;
          registroPendientes?.resuelto(tarea);
          insertarEstado(etiqueta, resultado.sin_comprobantes
            ? 'Propuesta de SUNAT validada: 0 comprobantes (no significa presentación oficial).'
            : `${Number(resultado.cantidad_registros || 0)} comprobantes importados`, 'rvie-ok', tarea);
        } catch (error) {
          if (error.pendiente === true) {
            sinConfirmar++;
            registroPendientes?.marcarTodos([tarea], 'sin_confirmar');
            insertarEstado(etiqueta, `${String(error.message || error)} · Por confirmar.`, 'rvie-pendiente', tarea, true);
          } else {
            errores++;
            registroPendientes?.marcarTodos([tarea], 'error');
            insertarEstado(etiqueta, `${String(error.message || error)} · Reintentar.`, 'rvie-error', tarea, true);
          }
        }
        progreso(reutilizados + importados + errores + sinConfirmar, reutilizados + pendientes.length, importados, errores, sinConfirmar, reutilizados);
        if (pendientes.length > 1) await new Promise(r => setTimeout(r, 1200));
      }
      const resumen = `${reutilizados} guardados · ${importados} consultas completadas · ${errores} con error · ${sinConfirmar} sin confirmar.`;
      mensaje(resumen + (errores || sinConfirmar ? ' Puedes reintentar únicamente los períodos afectados.' : ''));
      if (importados > 0) {
        try {
          await actualizarResultados(urlResultados, false);
        } catch (error) {
          mensaje(resumen + ' Para cargar los resultados guardados, pulsa «Consultar» de nuevo.');
        }
      }
    } catch (error) {
      mensaje('No se pudo preparar la consulta: ' + String(error.message || error));
    } finally {
      filtrosActivos.forEach(e => { e.disabled = false; });
      trabajando = false;
      pausaSolicitada = false;
      reanudarPausa = null;
      if (pausar) { pausar.hidden = true; pausar.textContent = 'Pausar'; }
      consultar.disabled = false;
      consultar.textContent = 'Consultar';
      consultar.title = '';
      lista.querySelectorAll?.('.sire-reintentar-mes').forEach(boton => { boton.disabled = false; });
      registroPendientes?.actualizar();
      if (avisoSeleccion && !avisoSeleccion.hidden) avisoSeleccion.textContent = 'La consulta terminó. Pulsa «Consultar» para aplicar aquí los filtros que cambiaste.';
    }
  });

  let tabs = $('rvieResultados');
  function abrirDetalle(tipo = '') {
    if (!tabs) return;
    const global = $('rvieDatosVista').dataset.sireCliente === '0';
    if (global && tipo) {
      const url = new URL(window.location.href);
      url.searchParams.delete('pagina');
      url.searchParams.set('vista', 'detalle');
      url.searchParams.set('tipo', tipo);
      window.location.assign(url.toString());
      return;
    }
    tabs.querySelectorAll('[data-tab-target]').forEach(b => b.classList.toggle('active', b.dataset.tabTarget === 'rvie-detalle'));
    tabs.querySelectorAll('[data-tab-panel]').forEach(p => { p.hidden = p.dataset.tabPanel !== 'rvie-detalle'; });
    tabs.querySelectorAll('.sire-detail-row').forEach(fila => { fila.hidden = !!tipo && fila.dataset.sireTipo !== tipo; });
    const limpiar = tabs.querySelector('.sire-clear-filter');
    if (limpiar) { limpiar.hidden = !tipo; limpiar.textContent = tipo ? 'Ver todos · ' + tipo : 'Ver todos'; }
    tabs.querySelector('[data-tab-panel="rvie-detalle"]')?.scrollIntoView({behavior:'smooth',block:'start'});
  }
  function vincularResultados() {
    tabs = $('rvieResultados');
    tabs?.querySelectorAll('[data-tab-target]').forEach(btn => btn.addEventListener('click', () => {
      tabs.querySelectorAll('[data-tab-target]').forEach(b => b.classList.toggle('active', b === btn));
      tabs.querySelectorAll('[data-tab-panel]').forEach(p => { p.hidden = p.dataset.tabPanel !== btn.dataset.tabTarget; });
    }));
    tabs?.querySelectorAll('[data-open-sire-detail]').forEach(fila => {
      const abrir = () => abrirDetalle(fila.dataset.sireTipo || '');
      fila.addEventListener('click', abrir);
      fila.addEventListener('keydown', e => {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); abrir(); }
      });
    });
    tabs?.querySelector('.sire-clear-filter')?.addEventListener('click', () => abrirDetalle());
  }
  vincularResultados();
  document.addEventListener('asescon:sire-resultados', event => {
    if (event.detail.id !== 'rvieDatosVista') return;
    vincularFiltro();
    vincularResultados();
  });
})();
