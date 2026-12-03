<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spoil evidence only: never writes stk_inventory_movements or physical stock.
 * A source_key is an immutable idempotency key for one SKU/document line.
 */
final class I08SpoilEvidenceService
{
    private const TABLE = 'cogs_v10_i08_spoil_evidences';
    private const AUDIT = 'cogs_v10_i08_spoil_audits';

    public function __construct(private readonly I08VarianceReadService $read) {}

    public function register(string $outletId, string $opnameId, array $input, string $actor): array
    {
        $this->read->assertReady();
        $quantity = ExactDecimal::normalize((string) $input['quantity_base'], 8);
        if (! ExactDecimal::greaterThanZero($quantity)) {
            throw ValidationException::withMessages(['quantity_base' => ['Spoil wajib lebih besar dari nol.']]);
        }
        return DB::transaction(function () use ($outletId, $opnameId, $input, $actor, $quantity): array {
            // Lock the anchor BEFORE reading status/opening to avoid a race
            // with an opname cancellation/re-submission.
            DB::table('stk_stock_opnames')->where('id', $opnameId)
                ->where('outlet_id', $outletId)->lockForUpdate()->first(['id']);
            [$opname, $previous] = $this->read->anchored($outletId, $opnameId);
            $date = $input['business_date'];
            $closing = $opname->opname_date->toDateString();
            $opening = $previous?->opname_date?->toDateString();
            if ($date > $closing || ($opening !== null && $date <= $opening)) {
                throw ValidationException::withMessages(['business_date' => ['Tanggal spoil harus setelah opname pembuka dan tidak melewati opname penutup.']]);
            }
            $validSku = $opname->items->contains(fn ($item) => (string) $item->sku_id === $input['sku_id']);
            if (! $validSku) {
                throw ValidationException::withMessages(['sku_id' => ['SKU tidak terdapat pada opname penutup.']]);
            }
            $key = trim($input['source_key']);
            $row = DB::table(self::TABLE)->where('outlet_id', $outletId)
                ->where('source_key', $key)->lockForUpdate()->first();
            if ($row) {
                $same = (string) $row->stock_opname_id === $opnameId
                    && (string) $row->sku_id === $input['sku_id']
                    && (string) $row->business_date === $date
                    && (string) $row->quantity_base === $quantity
                    && (string) $row->source_note === trim((string) ($input['source_note'] ?? ''))
                    && $row->status === 'active';
                if (! $same) {
                    throw ValidationException::withMessages(['source_key' => ['Source key sudah digunakan oleh bukti lain atau sudah dibatalkan.']]);
                }
                return ['id' => (string) $row->id, 'idempotent' => true, 'status' => 'active'];
            }
            $id = (string) Str::ulid();
            DB::table(self::TABLE)->insert([
                'id' => $id, 'outlet_id' => $outletId, 'stock_opname_id' => $opnameId,
                'sku_id' => $input['sku_id'], 'business_date' => $date,
                'quantity_base' => $quantity, 'source_key' => $key,
                'source_note' => trim((string) ($input['source_note'] ?? '')),
                'status' => 'active', 'created_by_user_id' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($id, 'registered', $actor, [
                'stock_opname_id' => $opnameId, 'sku_id' => $input['sku_id'],
                'quantity_base' => $quantity, 'business_date' => $date, 'source_key' => $key,
            ]);
            return ['id' => $id, 'idempotent' => false, 'status' => 'active'];
        }, 3);
    }

    public function cancel(string $outletId, string $id, string $reason, string $actor): array
    {
        $this->read->assertReady();
        return DB::transaction(function () use ($outletId, $id, $reason, $actor): array {
            $row = DB::table(self::TABLE)->where('id', $id)->where('outlet_id', $outletId)
                ->lockForUpdate()->first();
            if (! $row) abort(404);
            if ($row->status === 'cancelled') return ['id' => $id, 'status' => 'cancelled', 'idempotent' => true];
            DB::table(self::TABLE)->where('id', $id)->update([
                'status' => 'cancelled', 'cancel_reason' => $reason,
                'cancelled_by_user_id' => $actor, 'cancelled_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($id, 'cancelled', $actor, ['reason' => $reason]);
            return ['id' => $id, 'status' => 'cancelled', 'idempotent' => false];
        }, 3);
    }

    private function audit(string $evidenceId, string $action, string $actor, array $payload): void
    {
        DB::table(self::AUDIT)->insert([
            'id' => (string) Str::ulid(), 'spoil_evidence_id' => $evidenceId,
            'action' => $action, 'actor_user_id' => $actor,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
