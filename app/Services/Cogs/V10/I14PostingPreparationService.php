<?php

declare(strict_types=1);
namespace App\Services\Cogs\V10;

use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Records a non-posting snapshot with a unique company/outlet/day key. */
final class I14PostingPreparationService
{
    public function __construct(private readonly I14HppValueReadService $read) {}

    public function prepare(string $outlet, string $date, string $fingerprint, string $expectedKey, ?string $actor): array
    {
        $first=$this->read->preview($outlet,$date);
        self::assertExpected($first,$fingerprint,$expectedKey);
        if (!($first['can_prepare'] ?? false)) throw new DomainException('PREPARATION_BLOCKED:'.implode(',',array_slice($first['blockers'],0,6)));
        try {
            return DB::transaction(function() use ($outlet,$date,$fingerprint,$expectedKey,$actor): array {
                // The preceding preview can be stale; recompute inside the transaction before the write.
                $fresh=$this->read->preview($outlet,$date);
                self::assertExpected($fresh,$fingerprint,$expectedKey);
                if (!($fresh['can_prepare'] ?? false)) throw new DomainException('PREPARATION_BLOCKED');
                $existing=DB::table('cogs_v10_i14_posting_preparations')
                    ->where('outlet_id',$outlet)->where('business_date',$date)->lockForUpdate()->first();
                if ($existing) {
                    if ((string)$existing->status !== 'PREPARED') throw new DomainException('PREPARATION_NOT_ACTIVE');
                    if (!hash_equals((string)$existing->source_fingerprint,$fingerprint) ||
                        !hash_equals((string)$existing->idempotency_key,$expectedKey))
                        throw new DomainException('PREPARATION_ALREADY_EXISTS_WITH_OTHER_SOURCE');
                    return ['id'=>(string)$existing->id,'status'=>(string)$existing->status,
                        'idempotent_replay'=>true,'journal_posted'=>false,'idempotency_key'=>$expectedKey];
                }
                $id=(string) Str::ulid();
                $snapshot=[
                    'engine'=>$fresh['engine'],'outlet_id'=>$outlet,'business_date'=>$date,
                    'company_code'=>$fresh['company_code'], 'stock_opname_id'=>$fresh['stock_opname_id'],
                    'source_fingerprint'=>$fingerprint,'i13_source_fingerprint'=>$fresh['i13_source_fingerprint'],
                    'i09_allocation_fingerprint'=>$fresh['i09_allocation_fingerprint'],
                    'summary'=>$fresh['summary'],'items'=>$fresh['items'], 'journal_preview'=>$fresh['journal_preview'],
                    'accounts'=>$fresh['accounts'], 'coverage'=>$fresh['coverage'],
                ];
                $json=json_encode($snapshot,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $now=now();
                DB::table('cogs_v10_i14_posting_preparations')->insert([
                    'id'=>$id,'company_code'=>$fresh['company_code'],'outlet_id'=>$outlet,'business_date'=>$date,
                    'status'=>'PREPARED','source_fingerprint'=>$fingerprint,'idempotency_key'=>$expectedKey,
                    'snapshot_sha256'=>hash('sha256',$json),'snapshot_json'=>$json,
                    'prepared_by_user_id'=>$actor,'created_at'=>$now,'updated_at'=>$now,
                ]);
                DB::table('cogs_v10_i14_preparation_events')->insert([
                    'id'=>(string) Str::ulid(), 'preparation_id'=>$id,'action'=>'PREPARED',
                    'actor_user_id'=>$actor,'source_fingerprint'=>$fingerprint,'created_at'=>$now,
                ]);
                return ['id'=>$id,'status'=>'PREPARED','idempotent_replay'=>false,
                    'journal_posted'=>false,'idempotency_key'=>$expectedKey];
            },3);
        } catch (QueryException $error) {
            // A concurrent unique-key race must not silently overwrite the winner.
            throw new DomainException('CONCURRENT_PREPARATION_CONFLICT',0,$error);
        }
    }
    private static function assertExpected(array $source, string $fingerprint, string $key): void
    {
        if (!hash_equals((string)$source['source_fingerprint'],$fingerprint) ||
            !hash_equals((string)$source['idempotency_key'],$key))
            throw new DomainException('STALE_SOURCE_FINGERPRINT');
    }
}
