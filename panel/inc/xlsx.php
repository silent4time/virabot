<?php
// Stream rows to a temporary worksheet, keeping long identifiers as literal text.
function vp_excel(PDOStatement $rows,string $name): void {
    $sheet=tmpfile();
    $out=tmpfile();
    if (!$sheet || !$out) throw new RuntimeException('Temporary storage unavailable');
    $main='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rel='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $pr='http://schemas.openxmlformats.org/package/2006/relationships';
    fwrite($sheet,'<worksheet xmlns="'.$main.'"><sheetViews><sheetView workbookViewId="0" rightToLeft="1"/></sheetViews><cols><col min="1" max="10" width="24" customWidth="1"/></cols><sheetData>');
    $write=static function($row)use($sheet){
        fwrite($sheet,'<row>');
        foreach($row as $key=>$val){
            $text=htmlspecialchars((string)$val, ENT_XML1|ENT_SUBSTITUTE|ENT_DISALLOWED,'UTF-8');
            $number=in_array($key,['toman','Balance','price_product'],true) && is_numeric($val);
            fwrite($sheet,$number?'<c><v>'.$text.'</v></c>':'<c t="inlineStr"><is><t>'.$text.'</t></is></c>');
        }
        fwrite($sheet,'</row>');
    };
    $first=true;
    while($row=$rows->fetch(PDO::FETCH_ASSOC)){
        foreach(['time','time_sell','register'] as $field)if(isset($row[$field]))$row[$field]=safe_date($row[$field],'Y/m/d H:i:s');
        if($first) $write(array_keys($row));
        $first=false;
        $write($row);
    }
    fwrite($sheet,'</sheetData></worksheet>');
    fflush($sheet);
    $zip=new ZipArchive();
    $path=stream_get_meta_data($out)['uri'];
    if($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Workbook unavailable');
    $zip->addFromString('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
    $zip->addFromString('_rels/.rels','<Relationships xmlns="'.$pr.'"><Relationship Id="rId1" Type="'.$rel.'/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml','<workbook xmlns="'.$main.'" xmlns:r="'.$rel.'"><sheets><sheet name="'.$name.'" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships xmlns="'.$pr.'"><Relationship Id="rId1" Type="'.$rel.'/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFile(stream_get_meta_data($sheet)['uri'],'xl/worksheets/sheet1.xml');
    if(!$zip->close())throw new RuntimeException('Workbook write failed');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$name.'.xlsx"');
    header('Cache-Control: no-store');
    readfile($path);
}
