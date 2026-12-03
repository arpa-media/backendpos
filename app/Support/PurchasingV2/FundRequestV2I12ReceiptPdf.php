<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

use DomainException;

/** Private, immutable GR/SA representation of a verified I12 completion. No warehouse or GL side effect. */
final class FundRequestV2I12ReceiptPdf
{
    public function render(array $record):string
    {
        $snapshot=$record['snapshot']??[];
        if(!is_array($snapshot)||!is_array($snapshot['lines']??null)||!$snapshot['lines']) {
            throw new DomainException('Rincian GR/SA tidak tersedia.');
        }
        if(($record['type']??'')==='REIMBURSE_RECEIPT') {
            $lines=[
                'TANDA TERIMA REIMBURSE / GOODS RECEIPT ADMINISTRATIF',
                'Dokumen akhir reimbursement. Tidak mem-post GL atau stok.',
                str_repeat('-',90),
                'Nomor dokumen    : '.($record['number']??''),
                'Tanggal selesai  : '.($record['completed_on']??''),
                'PT               : '.($record['company_code']??''),
                'Nomor pengajuan  : '.($record['request_number']??''),
                'Requester        : '.($snapshot['requester_name']??''),
                'Kategori         : '.($snapshot['category_code']??''),
                'Bank penerima    : '.($snapshot['payee_bank']??''),
                'Nama penerima    : '.($snapshot['payee_name']??''),
                'Tanggal dibayar  : '.($snapshot['transferred_on']??''),
                'Referensi bank   : '.($snapshot['bank_reference']??''),
                str_repeat('-',90),
                sprintf('%-4s %-37s %15s %20s','No','Biaya aktual','Qty','Jumlah (Rp)'),
            ];
            foreach($snapshot['lines'] as $row) $lines[]=sprintf('%-4d %-37s %15s %20s',
                (int)($row['no']??0),$this->cut((string)($row['name']??''),37),
                $this->cut((string)($row['qty']??'').' '.(string)($row['uom']??''),15),(string)($row['amount']??''));
            $lines[]=str_repeat('-',90);
            $lines[]='Total reimbursed : Rp '.($snapshot['total_paid']??'0.00');
            $lines[]='Lampiran klaim dan bukti pembayaran:';
            foreach($snapshot['documents']??[] as $d) $lines[]=$this->cut((string)($d['type']??'').' - '.(string)($d['name']??''),90);
            $lines[]='Bukti transfer  : SHA-256 '.($snapshot['proof_sha256']??'');
            $lines[]=str_repeat('-',90);
            $lines[]='Dikonfirmasi requester, direview Finance, disetujui Finance Approver.';
            $lines[]='Fingerprint     : '.($record['snapshot_sha256']??'');
            return $this->pdf($lines);
        }
        $isService=($record['type']??'')==='SERVICE_ACCEPTANCE';
        $kind=$isService?'SERVICE ACCEPTANCE':'GOODS RECEIPT';
        $lines=[
            $kind.' - PENGAJUAN DANA',
            'Dokumen penerimaan administratif. Bukan mutasi persediaan atau jurnal GL.',
            str_repeat('-',90),
            'Nomor penerimaan : '.($record['number']??''),
            'Tanggal          : '.($record['completed_on']??''),
            'Perusahaan       : '.($record['company_code']??''),
            'Nomor PR         : '.($record['request_number']??''),
            'Nomor PO         : '.($snapshot['po_number']??''),
            'Vendor           : '.($snapshot['vendor_name']??''),
            'Requester        : '.($snapshot['requester_name']??''),
            'Kategori         : '.($snapshot['category_code']??''),
            str_repeat('-',90),
            sprintf('%-4s %-37s %15s %20s','No','Barang / jasa','Qty','Aktual (Rp)'),
            str_repeat('-',90),
        ];
        foreach($snapshot['lines'] as $row){
            $lines[]=sprintf('%-4d %-37s %15s %20s',(int)($row['no']??0),
                $this->cut((string)($row['name']??''),37),
                $this->cut((string)($row['qty']??'').' '.(string)($row['uom']??''),15),
                (string)($row['amount']??'0.00'));
        }
        $lines[]=str_repeat('-',90);
        foreach(['released_amount'=>'Dana awal','actual_total'=>'Total realisasi',
            'additional_amount'=>'Dana tambahan','refund_amount'=>'Pengembalian',
            'dpp'=>'DPP','ppn'=>'PPN','pph'=>'PPh (informasi)'] as $key=>$label){
            $lines[]=str_pad($label,24).' : Rp '.(string)($snapshot[$key]??'0.00');
        }
        $lines[]='Hasil realisasi: '.(string)($snapshot['classification']??'');
        $lines[]=str_repeat('-',90);
        $lines[]='Bukti pendukung yang terkunci';
        foreach($snapshot['documents']??[] as $doc){
            $lines[]=$this->cut((string)($doc['type']??'').' - '.(string)($doc['name']??''),90);
        }
        $lines[]=str_repeat('-',90);
        $lines[]='Catatan pemeriksaan penerimaan:';
        foreach(explode("\n",wordwrap((string)($record['note']??''),88,"\n",true)) as $part){
            $lines[]=$this->cut($part,90);
        }
        $lines[]=str_repeat('-',90);
        $lines[]='Dokumen final sah berdasarkan completion dan persetujuan Finance yang tersimpan.';
        $lines[]='SHA-256 snapshot: '.(string)($record['snapshot_sha256']??'');
        return $this->pdf($lines);
    }

    private function cut(string $text,int $max):string
    {
        $ascii=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$text);
        $plain=$ascii===false?$text:$ascii;
        return strlen($plain)<=$max?$plain:substr($plain,0,$max-1).'~';
    }

    /** Minimal embedded-font PDF generator; no external renderer, public storage or remote dependency. */
    private function pdf(array $lines):string
    {
        $pages=array_chunk($lines,48);
        $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>'];$refs=[];
        foreach($pages as $i=>$_)$refs[]=(4+2*$i).' 0 R';
        $objects[2]='<< /Type /Pages /Kids ['.implode(' ',$refs).'] /Count '.count($pages).' >>';
        $objects[3]='<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>';
        foreach($pages as $i=>$page){
            $pageId=4+2*$i;$contentId=$pageId+1;
            $objects[$pageId]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $cmd=['BT','/F1 8 Tf','42 790 Td','12 TL'];
            foreach($page as $line){
                $encoded=@iconv('UTF-8','Windows-1252//TRANSLIT//IGNORE',$line);
                $safe=str_replace(['\\','(',')',"\r","\n"],['\\\\','\\(','\\)','',''],
                    $encoded===false?(string)$line:$encoded);
                $cmd[]='('.$safe.') Tj T*';
            }
            $cmd[]='ET';
            $cmd[]='BT /F1 8 Tf 42 42 Td (Halaman '.($i+1).'/'.count($pages).') Tj ET';
            $stream=implode("\n",$cmd)."\n";
            $objects[$contentId]='<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
        }
        ksort($objects);$output="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";$offset=[0=>0];
        foreach($objects as $id=>$object){$offset[$id]=strlen($output);$output.=$id." 0 obj\n".$object."\nendobj\n";}
        $xref=strlen($output);
        $output.="xref\n0 ".(count($objects)+1)."\n0000000000 65535 f \n";
        foreach(array_keys($objects) as $id)$output.=sprintf('%010d 00000 n ',$offset[$id])."\n";
        return $output."trailer\n<< /Size ".(count($objects)+1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }
}
