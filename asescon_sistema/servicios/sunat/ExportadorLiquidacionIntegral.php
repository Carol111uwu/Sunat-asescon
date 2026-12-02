<?php
declare(strict_types=1);
final class ExportadorLiquidacionIntegral {
    private static function x($v):string {return htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u','',(string)$v)??'',ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function col(int $i):string {$s='';for(;$i>0;$i=intdiv($i-1,26))$s=chr(65+(($i-1)%26)).$s;return $s;}
    // OOXML con valores numéricos, texto literal y varias hojas. No ejecuta fórmulas de datos externos.
    public function excel(array $hojas):string {
        $ns='http://schemas.openxmlformats.org/spreadsheetml/2006/main';$rel='http://schemas.openxmlformats.org/officeDocument/2006/relationships';$pn='http://schemas.openxmlformats.org/package/2006/relationships';$xml='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';$parts=[];$sheets='';$rels='';$over='';$n=0;
        foreach($hojas as $nombre=>$h){$n++;$c=count($h['head']);if($c<1||count($h['rows'])>60050)throw new DomainException('Demasiados registros para esta exportación.');$last=self::col($c);$rows='';$rowNum=0;
            foreach([[$h['title']],[$h['subtitle']],[], $h['head'],...$h['rows']] as $row){$rowNum++;$rows.='<row r="'.$rowNum.'"'.($rowNum===1?' ht="26" customHeight="1"':'').'>';foreach($row as $j=>$v){if($v===null||$v==='')continue;$cell=self::col($j+1).$rowNum;$isNum=$rowNum>4&&(is_int($v)||is_float($v))&&is_finite((float)$v);$style=$rowNum===1?1:($rowNum===4?2:($isNum?(($c===12&&$j===11)||($c===2&&$j===1&&($row[0]??'')==='Tasa efectiva (%)')?4:3):0));if($isNum)$rows.='<c r="'.$cell.'" s="'.$style.'"><v>'.self::x((string)$v).'</v></c>';else $rows.='<c r="'.$cell.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.self::x($v).'</t></is></c>';}$rows.='</row>';}
            $cols='';for($j=1;$j<=$c;$j++){$w=$h['widths'][$j-1]??18;$cols.='<col min="'.$j.'" max="'.$j.'" width="'.$w.'" customWidth="1"/>';}
            $parts['xl/worksheets/sheet'.$n.'.xml']=$xml.'<worksheet xmlns="'.$ns.'"><dimension ref="A1:'.$last.max(4,$rowNum).'"/><sheetViews><sheetView workbookViewId="0"><pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>'.$cols.'</cols><sheetData>'.$rows.'</sheetData>'.(!empty($h['filter'])&&$rowNum>4?'<autoFilter ref="A4:'.$last.$rowNum.'"/>':'').'<mergeCells count="2"><mergeCell ref="A1:'.$last.'1"/><mergeCell ref="A2:'.$last.'2"/></mergeCells><pageMargins left="0.3" right="0.3" top="0.4" bottom="0.4" header="0.2" footer="0.2"/><pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>';
            $sheets.='<sheet name="'.self::x($nombre).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';$rels.='<Relationship Id="rId'.$n.'" Type="'.$rel.'/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';$over.='<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $parts['[Content_Types].xml']=$xml.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$over.'</Types>';
        $parts['_rels/.rels']=$xml.'<Relationships xmlns="'.$pn.'"><Relationship Id="rId1" Type="'.$rel.'/officeDocument" Target="xl/workbook.xml"/></Relationships>';
        $parts['xl/workbook.xml']=$xml.'<workbook xmlns="'.$ns.'" xmlns:r="'.$rel.'"><bookViews><workbookView activeTab="0"/></bookViews><sheets>'.$sheets.'</sheets></workbook>';
        $parts['xl/_rels/workbook.xml.rels']=$xml.'<Relationships xmlns="'.$pn.'">'.$rels.'<Relationship Id="rId'.($n+1).'" Type="'.$rel.'/styles" Target="styles.xml"/></Relationships>';
        $parts['xl/styles.xml']=$xml.'<styleSheet xmlns="'.$ns.'"><numFmts count="2"><numFmt numFmtId="165" formatCode="0.########"/><numFmt numFmtId="164" formatCode="#,##0.00;[Red]-#,##0.00;0.00"/></numFmts><fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="16"/><color rgb="FF14304D"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF14304D"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="2" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
        $local='';$central='';$offset=0;foreach($parts as $name=>$body){$compressed=gzdeflate($body,6);if($compressed===false)throw new RuntimeException('No se pudo comprimir Excel.');$crc=crc32($body);$cs=strlen($compressed);$size=strlen($body);$nl=strlen($name);$header=pack('VvvvvvVVVvv',0x04034b50,20,0,8,0,33,$crc,$cs,$size,$nl,0).$name;$local.=$header.$compressed;$central.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0,8,0,33,$crc,$cs,$size,$nl,0,0,0,0,0,$offset).$name;$offset+=strlen($header)+$cs;}
        return $local.$central.pack('VvvvvVVv',0x06054b50,0,0,count($parts),count($parts),strlen($central),strlen($local),0);
    }
    private static function pdfText(int $x,int $y,string $t,int $size=11,bool $bold=false,string $color='0.08 0.16 0.25'):string {$t=iconv('UTF-8','Windows-1252//TRANSLIT',$t)?:'';$t=strtr($t,['\\'=>'\\\\','('=>'\\(',')'=>'\\)',"\n"=>' ',"\r"=>' ']);return "$color rg BT /".($bold?'F2':'F1')." $size Tf 1 0 0 1 $x $y Tm ($t) Tj ET\n";}
    private function paginaCliente(array $d):array {
        $t=static fn($v)=>$v===null?'Sin confirmar':'S/ '.number_format((float)$v,2,'.',',');$c=$d['calc'];$revisado=$d['pdf_revisado']??false;$p="0.08 0.19 0.31 rg 0 710 595 132 re f\n0.78 0.64 0.28 rg 0 704 595 6 re f\n";
        $p.=self::pdfText(44,797,'ASESCON',25,true,'1 1 1').self::pdfText(45,773,'ASESORÍA CONTABLE',11,false,'1 1 1').self::pdfText(45,735,$revisado?'RESUMEN DE IMPUESTOS POR PAGAR':'BORRADOR - IMPUESTOS POR REVISAR',14,true,'1 1 1');$y=675;
        foreach(explode("\n",wordwrap((string)$d['cliente']['razon_social'],58,"\n",true)) as $l){$p.=self::pdfText(44,$y,$l,12,true);$y-=17;}$p.=self::pdfText(44,$y,'RUC '.$d['cliente']['ruc'].'  |  Período '.$d['periodo'],10);$y-=44;
        foreach(['igv'=>'IGV por pagar','renta_pagar'=>'Renta por pagar','essalud'=>'EsSalud','renta_quinta'=>'Renta de quinta','onp'=>'ONP','itan'=>'ITAN por pagar','otros'=>'Otros tributos'] as $k=>$label){$p.=self::pdfText(44,$y,$label,12).self::pdfText(389,$y,$t($c[$k]),12,true)."0.83 0.87 0.91 RG 44 ".($y-12)." m 551 ".($y-12)." l S\n";$y-=38;}
        $p.="0.08 0.19 0.31 rg 44 ".($y-48)." 507 66 re f\n".self::pdfText(59,$y-7,'TOTAL POR PAGAR',13,true,'1 1 1').self::pdfText(315,$y-26,$t($c['total_pagar']),21,true,'1 1 1');$y-=78;$p.=self::pdfText(44,$y,'Crédito fiscal a favor: '.$t($c['favor']),11).self::pdfText(44,65,$revisado?'Preliquidación revisada. No constituye una declaración presentada.':'BORRADOR: No usar para pagar ni declarar. Requiere revisión contable.',9).self::pdfText(44,49,'Emitido: '.PeriodosSire::ahoraPeru()->format('d/m/Y H:i'),9);
        return ['w'=>595,'h'=>842,'content'=>gzcompress($p,6)];
    }
    public function clientePdf(array $d):string { return $this->pdfDocumento([$this->paginaCliente($d)]); }
    public function agregarCliente(array &$paginas,array $d):void { $paginas[]=$this->paginaCliente($d); }

    // Cada sección empieza en una página nueva; las tablas continúan sin omitir filas.
    private static function lineasPdf($v,int $ancho):array {
        $v=$v===null?'—':(is_float($v)?number_format($v,2,'.',','):(string)$v);
        $v=preg_replace('/\s+/u',' ',trim($v))??'';
        $chars=preg_split('//u',$v,-1,PREG_SPLIT_NO_EMPTY)?:[];
        return array_map(static fn($a)=>implode('',$a),array_chunk($chars,max(1,intdiv($ancho-8,5))))?:[''];
    }
    private static function textoTabla(int $x,int $y,string $v,bool $bold=false):string {
        // Courier de ancho fijo para que el texto no invada otras columnas.
        $conv=iconv('UTF-8','Windows-1252//TRANSLIT',$v);$v=$conv===false?'':$conv;
        $v=strtr($v,['\\'=>'\\\\','('=>'\\(',')'=>'\\)',"\n"=>' ',"\r"=>' ']);
        return '0 0 0 rg BT /'.($bold?'F4':'F3')." 8 Tf 1 0 0 1 $x $y Tm ($v) Tj ET\n";
    }
    public function agregarSeccion(array &$paginas,array $h):void {
        $n=count($h['head']);if(!$n)throw new DomainException('Sección sin columnas.');
        if($n===12){$h['head']=['Tipo','Serie','Número','Fecha','RUC / doc.','Razón social','Base imp.','IGV','Exon./Inaf.','Total','Moneda','T.C.'];$h['subtitle'].=' | Importes en soles';}
        $pesos=$n===12?[32,42,56,56,65,144,66,57,60,66,43,35]:($n===5?[250,128,128,128,128]:[200,562]);
        if(count($pesos)!==$n) $pesos=array_fill(0,$n,1);
        $anchos=array_map(static fn($p)=>(int)floor(762*$p/array_sum($pesos)),$pesos);$anchos[$n-1]+=762-array_sum($anchos);
        $p='';$y=0;
        $fila=function(array $lineas,bool $head=false)use(&$p,&$y,$anchos):void{
            $alto=max(array_map('count',$lineas))*10+8;$x=40;
            if($head)$p.='0.94 0.95 0.96 rg 40 '.($y-$alto)." 762 $alto re f\n";
            foreach($lineas as $i=>$ls){foreach($ls as $j=>$line)$p.=self::textoTabla($x+4,$y-11-$j*10,$line,$head);$x+=$anchos[$i];}
            $p.='0.84 0.86 0.88 RG 40 '.($y-$alto).' m 802 '.($y-$alto)." l S\n";$y-=$alto;
        };
        $nueva=function()use(&$p,&$y,&$paginas,$h,$anchos,$fila):void{
            if($p!=='')$paginas[]=['w'=>842,'h'=>595,'content'=>gzcompress($p,6)];
            $p='';$y=567;foreach(self::lineasPdf($h['title'],570) as $l){$p.=self::pdfText(40,$y,$l,12,true,'0 0 0');$y-=15;}
            foreach(self::lineasPdf($h['subtitle'],762) as $l){$p.=self::textoTabla(40,$y,$l);$y-=11;}$y-=9;
            $fila(array_map(static fn($v,$a)=>self::lineasPdf($v,$a),$h['head'],$anchos),true);
        };
        $nueva();
        foreach($h['rows'] as $r){
            $ls=[];foreach($anchos as $i=>$a)$ls[]=self::lineasPdf(($n===12&&$i===11||$n===2&&$i===1&&($r[0]??'')==='Tasa efectiva (%)')&&isset($r[$i])?(string)$r[$i]:($r[$i]??null),$a);
            // Incluso observaciones largas pueden continuar en páginas sucesivas.
            while(max(array_map('count',$ls))>0){
                $cap=(int)floor(($y-38-8)/10);if($cap<1){$nueva();continue;}
                $part=[];foreach($ls as &$l)$part[]=array_splice($l,0,$cap);unset($l);
                $fila($part);if(max(array_map('count',$ls))>0)$nueva();
            }
        }
        $paginas[]=['w'=>842,'h'=>595,'content'=>gzcompress($p,6)];
    }
    public function pdfDocumento(array $paginas):string {
        if(!$paginas)throw new DomainException('No hay páginas para exportar.');
        $objs=[1=>'<< /Type /Catalog /Pages 2 0 R >>',2=>'',3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',4=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',5=>'<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',6=>'<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>'];$kids=[];
        foreach($paginas as $i=>$page){$id=7+2*$i;$stream=$id+1;$w=$page['w'];$h=$page['h'];$p=gzuncompress($page['content']).self::pdfText(40,20,'ASESCON | '.($i+1).' / '.count($paginas),8,false,'0 0 0');$z=gzcompress($p,6);if($z===false)throw new RuntimeException('No se pudo generar PDF.');$kids[]="$id 0 R";$objs[$id]="<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $w $h] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R /F4 6 0 R >> >> /Contents $stream 0 R >>";$objs[$stream]='<< /Filter /FlateDecode /Length '.strlen($z)." >>\nstream\n".$z."\nendstream";}
        $objs[2]='<< /Type /Pages /Kids ['.implode(' ',$kids).'] /Count '.count($kids).' >>';$pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";$offs=[];foreach($objs as $id=>$o){$offs[$id]=strlen($pdf);$pdf.="$id 0 obj\n$o\nendobj\n";}$xref=strlen($pdf);$n=count($objs)+1;$pdf.="xref\n0 $n\n0000000000 65535 f \n";foreach($offs as $off)$pdf.=sprintf('%010d 00000 n ',$off)."\n";return $pdf."trailer << /Size $n /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
