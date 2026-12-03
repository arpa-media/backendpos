<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

/** A4 snapshot of one authorized, bounded monitoring page; not a global company financial report. */
final class FundRequestV2MonitorPdf
{
    public function render(array $payload): string
    {
        $filter=(array)($payload['filters']??[]);
        $meta=(array)($payload['pagination']??[]);
        $header=[
            'MONITORING PENGAJUAN DANA & REIMBURSE',
            'REKAP HALAMAN TEROTORISASI (BUKAN TOTAL SELURUH TRANSAKSI)',
            str_repeat('-',95),
            'Periode : '.($filter['date_from']??'-').' s/d '.($filter['date_to']??'-'),
            'PT      : '.($filter['company_code']?:'Semua terotorisasi'). ' | Chamber: '.($filter['source_chamber']?:'Semua'),
            'Mode    : '.($filter['mode']?:'Semua'). ' | Status: '.($filter['status']?:'Semua'),
            'Jumlah data pada halaman: '.(string)count($payload['items']??[]),
            'Halaman berikutnya: '.(!empty($meta['has_more'])?'ADA - TERBATAS OLEH PAGINASI':'TIDAK ADA'),
            str_repeat('-',95),
        ];
        $pages=[$header];
        foreach(($payload['items']??[]) as $r){
            $block=[];
            $block[]=$this->ascii((string)($r['request_number']?:$r['id']),38).' | '.
                $this->ascii((string)$r['company_code'],5).' | '.
                $this->ascii((string)$r['mode'],10).' | '.
                $this->ascii((string)$r['status'],28);
            $block[]='  '.$this->ascii((string)$r['source_chamber'],20).' / '.
                $this->ascii((string)$r['requester_name'],28).' / '.
                $this->ascii((string)($r['amount_kind']??'-'),13).' IDR '.
                $this->ascii((string)($r['amount']??'belum tersedia'),20);
            $block[]=str_repeat('-',95);
            $pageIndex=count($pages)-1;
            if(count($pages[$pageIndex])+count($block)>55){
                $pages[]=['MONITORING PENGAJUAN (LANJUTAN)',str_repeat('-',95)];
                $pageIndex++;
            }
            array_push($pages[$pageIndex],...$block);
        }
        $footer=[];
        if(empty($payload['items'])) $footer[]='TIDAK ADA TRANSAKSI YANG DAPAT DIAKSES PADA HALAMAN INI.';
        $footer[]='Nominal merupakan referensi monitoring, bukan jurnal GL atau mutasi bank.';
        $footer[]='Dokumen asli PR/PO/GR dilindungi autentikasi di halaman detail aplikasi.';
        $last=count($pages)-1;
        if(count($pages[$last])+count($footer)>55){$pages[]=['MONITORING - PENUTUP'];$last++;}
        array_push($pages[$last],...$footer);
        return $this->pdf($pages);
    }

    private function ascii(string $s,int $max): string
    {
        $text=trim((string)@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$s));
        $text=str_replace(["\r","\n",'|'],[' ',' ','/'],$text);
        return strlen($text)>$max?substr($text,0,$max-1).'~':$text;
    }

    private function pdf(array $pages):string
    {
        $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>'];$kids=[];
        foreach($pages as $i=>$_) $kids[]=(4+$i*2).' 0 R';
        $objects[2]='<< /Type /Pages /Kids ['.implode(' ',$kids).'] /Count '.count($pages).' >>';
        $objects[3]='<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>';
        foreach($pages as $i=>$page){
            $pageId=4+$i*2;$bodyId=$pageId+1;
            $objects[$pageId]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$bodyId.' 0 R >>';
            $body=['BT','/F1 8 Tf','30 800 Td','12 TL'];
            foreach($page as $line) {
                $s=(string)@iconv('UTF-8','Windows-1252//TRANSLIT//IGNORE',(string)$line);
                $s=str_replace(['\\','(',')',"\r","\n"],['\\\\','\\(','\\)','',''],$s);
                $body[]='('.$s.') Tj T*';
            }
            $body[]='ET';
            $body[]='BT /F1 8 Tf 30 40 Td (Monitoring Pengajuan - Halaman '.($i+1).'/'.count($pages).') Tj ET';
            $stream=implode("\n",$body)."\n";
            $objects[$bodyId]='<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
        }
        ksort($objects);
        $pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $offsets=[];
        foreach($objects as $id=>$object) {$offsets[$id]=strlen($pdf);$pdf.=$id." 0 obj\n".$object."\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 ".(count($objects)+1)."\n0000000000 65535 f \n";
        foreach(array_keys($objects) as $id) $pdf.=sprintf('%010d 00000 n ',$offsets[$id])."\n";
        return $pdf."trailer\n<< /Size ".(count($objects)+1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }
}
