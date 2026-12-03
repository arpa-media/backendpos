<?php

declare(strict_types=1);

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Bounded read projection over a frozen snapshot; NEVER recomputes POS on modal open. */
final class Fz07SalesEvidenceService
{
    private const TABLE = 'finance_fz07_sales_evidence';

    public function replaceInsideTransaction(string $reconId,string $fingerprint,array $sales): void
    {
        $this->assertReady();
        if (!DB::transactionLevel()) throw new InvalidArgumentException('FZ07 requires the existing Reconciliation transaction.');
        if (!preg_match('/^[a-f0-9]{64}$/D',$fingerprint)) throw new InvalidArgumentException('FZ07 source SHA tidak valid.');
        DB::table(self::TABLE)->where('reconciliation_id',$reconId)->delete();
        foreach (array_chunk($sales,100,true) as $part) {
            $rows=[];
            foreach ($part as $order=>$sale) {
                $id=(string)($sale['id']??'');
                $marking=((int)($sale['marking']??0))===1?'MARKING':'UNMARKING';
                if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$id)) throw new InvalidArgumentException('FZ07 sale ID tidak sah.');
                $rows[]=[
                    'id'=>(string)Str::ulid(),'reconciliation_id'=>$reconId,'sale_id'=>$id,
                    'sale_number'=>(string)($sale['sale_number']??''),
                    'sale_at'=>!empty($sale['created_at'])?$sale['created_at']:null,
                    'marking'=>$marking,
                    'subtotal'=>(float)($sale['subtotal']??0),
                    'service_charge_total'=>(float)($sale['service_charge_total']??0),
                    'discount_total'=>(float)($sale['discount_total']??0),
                    'tax_total'=>(float)($sale['tax_total']??0),
                    'rounding_total'=>(float)($sale['rounding_total']??0),
                    'grand_total'=>(float)($sale['grand_total']??0),
                    'payments_json'=>json_encode($sale['payments']??[],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
                    'source_fingerprint'=>$fingerprint,'source_order'=>$order,
                    'created_at'=>now(),'updated_at'=>now(),
                ];
            }
            DB::table(self::TABLE)->insert($rows);
        }
    }

    public function page(string $reconId,string $marking,int $page,int $perPage): array
    {
        $this->assertReady();
        $r=DB::table('finance_reconciliations')->where('id',$reconId)
            ->first(['id','source_fingerprint','source_snapshot','business_date','outlet_id']);
        if (!$r) throw new InvalidArgumentException('Dokumen Reconciliation tidak ditemukan.');
        $snapshot=json_decode((string)$r->source_snapshot,true);
        $captured=(bool)($snapshot['fz07_detail_captured']??false);
        if (!$captured) return ['available'=>false,'needs_refresh'=>true,'items'=>[],
            'pagination'=>['current_page'=>1,'last_page'=>1,'total'=>0],
            'message'=>'Rincian transaksi belum tersimpan. Refresh Source hanya jika DRAFT dan belum memiliki GP.'];
        $expected=(int)($snapshot['fz07_detail_count']??-1);
        $total=DB::table(self::TABLE)->where('reconciliation_id',$reconId)
            ->where('source_fingerprint',$r->source_fingerprint)->count();
        if ($expected<0 || $total!==$expected) throw new InvalidArgumentException('FZ07 bukti sale tidak lengkap, jangan pakai untuk jurnal.');
        $q=DB::table(self::TABLE)->where('reconciliation_id',$reconId)
            ->where('source_fingerprint',$r->source_fingerprint);
        if ($marking!=='ALL') $q->where('marking',$marking);
        $p=$q->orderBy('source_order')->paginate($perPage,['*'],'page',$page);
        return ['available'=>true,'needs_refresh'=>false,'business_date'=>(string)$r->business_date,
            'marking'=>$marking,'items'=>collect($p->items())->map(static fn($s)=>[
                'id'=>(string)$s->sale_id,'number'=>(string)($s->sale_number?:$s->sale_id),
                'at'=>$s->sale_at,'marking'=>(string)$s->marking,
                'subtotal'=>(string)$s->subtotal,'service_charge'=>(string)$s->service_charge_total,
                'discount'=>(string)$s->discount_total,'tax'=>(string)$s->tax_total,
                'rounding'=>(string)$s->rounding_total,'total'=>(string)$s->grand_total,
                'payments'=>json_decode((string)$s->payments_json,true)?:[],
            ])->all(),
            'pagination'=>['current_page'=>$p->currentPage(),'last_page'=>$p->lastPage(),
                'per_page'=>$p->perPage(),'total'=>$p->total()],
            'source_fingerprint'=>(string)$r->source_fingerprint];
    }

    private function assertReady(): void
    {
        if (!Schema::hasTable(self::TABLE)) throw new InvalidArgumentException('FZ07 migration belum dipasang.');
    }
}
