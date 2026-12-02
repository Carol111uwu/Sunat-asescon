<form method="post" target="_blank" rel="noopener" action="<?=htmlspecialchars(asesconUrl('api/buzones/pdf_portal.php'))?>">
    <input type="hidden" name="buzon" value="<?=htmlspecialchars($buzonPdf)?>">
    <input type="hidden" name="id_documento" value="<?=(int)$idPdf?>">
    <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf, ENT_QUOTES)?>">
    <button class="reference-btn" type="submit" title="Abrir el documento oficial puede marcarlo como leído">Ver / descargar PDF</button>
</form>
