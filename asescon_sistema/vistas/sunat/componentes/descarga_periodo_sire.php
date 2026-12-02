<div class="sire-descarga-masiva" data-sire-periodo-pdf="<?= $h(strtoupper($moduloActivo)) ?>"
     data-sire-periodo="<?= $h($periodo) ?>" data-sire-cliente="<?= (int)$idCliente ?>"
     data-sire-excluir="<?= $excluirAnteriores ? '1' : '0' ?>" data-sire-tipo="<?= $h($tipoFiltrado) ?>"
     data-sire-pdf-endpoint="<?= $h(asesconUrl('api/sunat/datos_pdf_periodo_sire.php')) ?>">
  <button type="button" class="reference-btn" data-sire-descargar-periodo>Ver PDF del período</button>
  <div class="sire-masiva-progreso" data-sire-progreso role="status" aria-live="polite"></div>
</div>
