<?php if(asesconTienePermiso($conexion,'COMPROBANTES_SUNAT','ejecutar')):?>
<section class="reference-panel compact">
  <h2>Descarga por lista</h2>
  <p>Abre los documentos vinculados a la lista.</p>
  <form class="module-form" method="post" enctype="multipart/form-data" action="<?php echo htmlspecialchars(asesconUrl('controladores/sunat/ControladorArchivoComprobante.php'));?>">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(asesconCsrf('csrf_archivos_comprobantes'));?>">
    <input type="hidden" name="accion" value="descarga_masiva"><input type="hidden" name="modulo" value="COMPROBANTES_SUNAT">
    <div class="grid">
      <label>Cliente<select name="id_cliente" required><option value="">Seleccione</option><?php foreach($clientes as $c):?><option value="<?php echo (int)$c['id_cliente'];?>"><?php echo htmlspecialchars($c['razon_social'].' · '.$c['ruc']);?></option><?php endforeach;?></select></label>
      <label>Tipo de archivo<select name="tipo_archivo"><option>PDF</option><option>XML</option><option>CDR</option></select></label>
      <label>Lista CSV o XLSX<input type="file" name="lista" accept=".csv,.xlsx" required></label>
    </div>
    <div class="form-actions"><button type="button" class="reference-btn" data-export-plantilla="ruc_emisor,tipo_documento,serie,numero" data-filename="comprobantes_masivos">Ver plantilla Excel</button><button class="primary-btn">Ver documentos</button></div>
  </form>
</section>
<?php endif;?>
