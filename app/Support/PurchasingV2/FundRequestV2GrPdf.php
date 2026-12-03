<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

use DomainException;

/** A4 GR PDF from immutable I14 snapshot. Administrative realisation receipt, not warehouse stock movement. */
final class FundRequestV2GrPdf
{
    public function render(object $gr): string
    {
        $data = is_array($gr->financial_snapshot) ? $gr->financial_snapshot
            : json_decode((string)$gr->financial_snapshot,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($data) || empty($data['lines'])) throw new DomainException('Snapshot dokumen GR tidak valid.');
        $lines=[
            'GOODS RECEIPT / REALISASI DANA',
            'GR ADMINISTRATIF: bukan bukti mutasi/penerimaan stok fisik Warehouse.',
            str_repeat('-',94),
            'Nomor GR        : '.(string)$gr->goods_receipt_number,
            'Nomor PO        : '.(string)($data['po_number']??''),
            'Nomor PR        : '.(string)($data['request_number']??''),
            'PT              : '.(string)$gr->company_code,
            'Chamber         : '.(string)($data['source_chamber']??''),
            'Kategori        : '.(string)$gr->category_code,
            'Vendor          : '.(string)($data['vendor_name']??''),
            'Requester       : '.(string)($data['requester_name']??''),
            'GR Completed    : '.(string)$gr->completed_at,
            'Status dokumen  : '.(string)$gr->status,
            str_repeat('-',94),
            sprintf('%-4s %-40s %13s %20s','No','Item / Kebutuhan','Qty','Realisasi'),
            str_repeat('-',94),
        ];
        foreach($data['lines'] as $item){
            $lines[]=sprintf('%-4d %-40s %13s %20s',(int)($item['line_no']??0),
                $this->cut((string)($item['name']??''),40),$this->cut((string)($item['qty']??'').' '.(string)($item['uom']??''),13),
                (string)($item['amount']??'0.00'));
        }
        $lines[] = str_repeat('-',94);
        foreach(['initial_amount'=>'Dana Awal','shortfall_amount'=>'Tambahan','surplus_amount'=>'Pengembalian',
            'dpp'=>'DPP','ppn'=>'PPN','pph'=>'PPh (memo)','actual_total'=>'TOTAL REALISASI'] as $key=>$label){
            $lines[]=str_pad($label,22).' : IDR '.(string)($data[$key]??'0.00');
        }
        $lines[]='Klasifikasi dana: '.(string)($data['classification']??'');
        $lines[]=str_repeat('-',94);
        $lines[]='LAMPIRAN PRIVAT (akses aplikasi terautentikasi)';
        foreach(($data['documents']??[]) as $d){
            $lines[]=$this->cut((string)($d['type']??'').' : '.(string)($d['name']??''),94);
        }
        foreach(($data['tax_documents']??[]) as $d){
            $lines[]=$this->cut('PAJAK '.(string)($d['type']??'').' v'.(string)($d['version']??'').' '.(string)($d['status']??''),94);
        }
        $lines[]=str_repeat('-',94);
        $lines[]='GR dikunci oleh keputusan Finance Approver. Settlement GL diverifikasi terpisah.';
        $lines[]='SHA-256 snapshot: '.(string)$gr->snapshot_sha256;
        return $this->pdf($lines);
    }
    private function cut(string $text,int $max):string
    {
        $ascii=(string)@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$text);
        return strlen($ascii)<=$max?$ascii:substr($ascii,0,$max-1).'~';
    }
    private function pdf(array $lines):string
    {
        $pages=array_chunk($lines,48);$objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>'];$refs=[];
        foreach($pages as $i=>$_)$refs[]=(4+2*$i).' 0 R';
        $objects[2]='<< /Type /Pages /Kids ['.implode(' ',$refs).'] /Count '.count($pages).' >>';
        $objects[3]='<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>';
        foreach($pages as $i=>$page){
            $pageId=4+2*$i;$contentId=$pageId+1;
            $objects[$pageId]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $cmd=['BT','/F1 8 Tf','42 790 Td','12 TL'];
            foreach($page as $line){
                $str=(string)@iconv('UTF-8','Windows-1252//TRANSLIT//IGNORE',$line);
                $str=str_replace(['\\','(',')',"\r","\n"],['\\\\','\\(','\\)','',''],$str);
                $cmd[]='('.$str.') Tj T*';
            }
            $cmd[]='ET';
            $cmd[]='BT /F1 8 Tf 42 42 Td (Pengajuan Dana | Halaman '.($i+1).'/'.count($pages).') Tj ET';
            $stream=implode("\n",$cmd)."\n";
            $objects[$contentId]='<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
        }
        ksort($objects);$out="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";$offset=[0=>0];
        foreach($objects as $id=>$obj){$offset[$id]=strlen($out);$out.=$id." 0 obj\n".$obj."\nendobj\n";}
        $xref=strlen($out);$out.="xref\n0 ".(count($objects)+1)."\n0000000000 65535 f \n";
        foreach(array_keys($objects) as $id)$out.=sprintf('%010d 00000 n ',$offset[$id])."\n";
        return $out."trailer\n<< /Size ".(count($objects)+1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }
}
