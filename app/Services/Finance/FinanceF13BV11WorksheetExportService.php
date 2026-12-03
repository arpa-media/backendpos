<?php

namespace App\Services\Finance;

use InvalidArgumentException;

/** Exports the exact same F13 posted-only worksheet model as A4 preview. */
final class FinanceF13BV11WorksheetExportService
{
    public function __construct(
        private readonly FinanceF13WorksheetService $worksheets,
        private readonly FinanceOpenXmlXlsxWriter $writer,
    ) {}

    public function export(string $kind,array $filters): array
    {
        $r=$this->worksheets->report($kind,$filters);
        if(!in_array($r['status'],['V11_WORKSHEET_REVIEW_REQUIRED','OPENING_AND_CLOSING_REVIEW_REQUIRED',
            'V11_CASH_FLOW_WORKSHEET_REVIEW_REQUIRED','CASH_FLOW_UNRESOLVED_REVIEW'],true)) {
            throw new InvalidArgumentException('Ekspor V11 ditahan: sumber POSTED atau mapping akuntansi belum lengkap.');
        }
        $x=FinanceOpenXmlXlsxWriter::class;
        $c=fn($text,$style=FinanceOpenXmlXlsxWriter::STYLE_TEXT,$type=null)=>$x::cell($text,$style,$type);
        $titles=['profit-loss'=>'PROFIT & LOSS','balance-sheet'=>'BALANCE SHEET','cash-flow'=>'CASH FLOW'];
        $rows=[];$merges=[];
        $rows[]=['cells'=>[$c('TOKO KOPI JAYA · FINANCE',$x::STYLE_TITLE)]];$merges[]='A1:E1';
        $rows[]=['cells'=>[$c($titles[$kind].' | V11 POSTED-ONLY',$x::STYLE_TITLE)]];$merges[]='A2:E2';
        $rows[]=['cells'=>[$c('INTERNAL WORKSHEET · UNVERIFIED',$x::STYLE_NOTE)]];$merges[]='A3:E3';
        $rows[]=['cells'=>[$c('Scope: '.$r['scope']['label'])]];$merges[]='A4:E4';
        $rows[]=['cells'=>[$c('Filter: '.json_encode($r['filters'],JSON_UNESCAPED_UNICODE))]];$merges[]='A5:E5';
        $rows[]=['cells'=>[$c('Status: '.$r['status'])]];$merges[]='A6:E6';
        $rows[]=['cells'=>[$c('Akun / Transaksi',$x::STYLE_HEADER),$c('PT',$x::STYLE_HEADER),
            $c('Periode Ini',$x::STYLE_HEADER),$c('Pembanding',$x::STYLE_HEADER),$c('Selisih',$x::STYLE_HEADER)]];
        foreach($r['sections'] as $section) {
            $rows[]=['cells'=>[$c($section['label'],$x::STYLE_SECTION)]];
            $position=count($rows);$merges[]='A'.$position.':E'.$position;
            foreach($section['items'] as $item) {
                $rows[]=['cells'=>[$c($item['account_code'].' · '.$item['account_name']),
                    $c($item['company_code']),$c((float)$item['current'],$x::STYLE_NUMBER,'n'),
                    $c((float)$item['comparative'],$x::STYLE_NUMBER,'n'),
                    $c((float)$item['variance'],$x::STYLE_NUMBER,'n')]];
            }
            $rows[]=['cells'=>[$c('SUBTOTAL '.$section['label'],$x::STYLE_SUBTOTAL_TEXT),$c('', $x::STYLE_SUBTOTAL_TEXT),
                $c((float)$section['current'],$x::STYLE_SUBTOTAL_NUMBER,'n'),
                $c((float)$section['comparative'],$x::STYLE_SUBTOTAL_NUMBER,'n'),
                $c((float)$section['variance'],$x::STYLE_SUBTOTAL_NUMBER,'n')]];
        }
        $summary=$r['summary'];
        foreach(($summary['current']??[]) as $key=>$value) {
            if(is_bool($value)||!is_numeric($value)) continue;
            $comp=$summary['comparative'][$key]??0;
            $rows[]=['cells'=>[$c(strtoupper(str_replace('_',' ',$key)),$x::STYLE_TOTAL_TEXT),
                $c('', $x::STYLE_TOTAL_TEXT),$c((float)$value,$x::STYLE_TOTAL_NUMBER,'n'),
                $c((float)$comp,$x::STYLE_TOTAL_NUMBER,'n'),
                $c((float)$value-(float)$comp,$x::STYLE_TOTAL_NUMBER,'n')]];
        }
        $rows[]=['cells'=>[$c('CATATAN: '.$r['notice'],$x::STYLE_NOTE)]];
        $noteRow=count($rows);$merges[]='A'.$noteRow.':E'.$noteRow;
        foreach(array_slice($r['findings']??[],0,30) as $finding) {
            $rows[]=['cells'=>[$c('PERLU REVIEW: '.$finding,$x::STYLE_NOTE)]];
            $merges[]='A'.count($rows).':E'.count($rows);
        }
        $filename='V11_WORKSHEET_UNVERIFIED_'.strtoupper(str_replace('-','_',$kind)).'_'.date('Ymd_His').'.xlsx';
        $path=tempnam(sys_get_temp_dir(),'erp_f13b_');
        if($path===false) throw new InvalidArgumentException('Direktori sementara XLSX tidak dapat diakses.');
        try { $this->writer->write($path,'V11 '.$titles[$kind],$rows,$merges,[1=>45,2=>16,3=>22,4=>22,5=>22],7); }
        catch(\Throwable $e) { @unlink($path);throw $e; }
        return ['path'=>$path,'filename'=>$filename,'status'=>$r['status']];
    }
}
