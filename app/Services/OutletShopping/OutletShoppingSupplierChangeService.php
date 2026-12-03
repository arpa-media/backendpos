<?php

namespace App\Services\OutletShopping;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Replace approved PO supplier before any receiving/finance side effects. */
class OutletShoppingSupplierChangeService
{
    public function __construct(private readonly OutletShoppingPoExecutionService $execution,
        private readonly OutletShoppingDocumentService $documents)
    {
    }

    public function options(string $poId, string $outletId, ?string $search): array
    {
        $po = $this->findPo($poId, $outletId);
        if ($po->status !== 'approved') {
            $this->fail('status', 'Ganti supplier hanya tersedia untuk PO Approved yang belum diterima.');
        }
        $this->assertNoDownstream($poId, $outletId);
        $q = DB::table('fnb_os_suppliers')
            ->where('is_active', true)->whereNotNull('whatsapp_digits')
            ->where('whatsapp_digits', '!=', '')
            ->where('id', '!=', (string) $po->supplier_id)
            ->whereNotIn('id', DB::table('fnb_os_purchase_orders')
                ->select('supplier_id')->where('decision_id', $po->decision_id)->where('id', '!=', $poId));
        $search = trim((string) $search);
        if ($search !== '') {
            $like = addcslashes($search, '%_\\');
            $q->where(static function ($b) use ($like): void {
                $b->where('name', 'like', "%{$like}%")
                    ->orWhere('whatsapp_digits', 'like', "%{$like}%");
            });
        }
        return $q->orderBy('name')->orderBy('id')->limit(50)
            ->get(['id', 'name', 'pic_name', 'whatsapp_digits'])->map(static fn ($row) => (array) $row)->all();
    }

    public function change(string $poId, string $outletId, array $payload, ?User $actor): array
    {
        $reason = trim((string) $payload['reason']);
        $reasonLength = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
        if ($reasonLength < 5 || $reasonLength > 500) {
            $this->fail('reason', 'Alasan penggantian supplier wajib 5–500 karakter bermakna.');
        }
        $supplierId = (string) $payload['supplier_id'];
        $key = (string) $payload['client_change_key'];
        try {
            DB::transaction(function () use ($poId, $outletId, $payload, $actor, $reason, $supplierId, $key): void {
                $po = DB::table('fnb_os_purchase_orders')->where('id', $poId)
                    ->where('outlet_id', $outletId)->lockForUpdate()->first();
                abort_unless($po, 404, 'PO tidak ditemukan pada outlet ini.');

                $existing = DB::table('fnb_os_po_supplier_changes')->where('po_id', $poId)
                    ->where('client_change_key', $key)->first(['new_supplier_id', 'reason']);
                if ($existing) {
                    if ((string) $existing->new_supplier_id !== $supplierId || (string) $existing->reason !== $reason) {
                        $this->fail('client_change_key', 'Kunci perubahan ini telah dipakai untuk supplier/alasan berbeda.');
                    }
                    return; // Network retry, no second draft/version/event.
                }
                if ($po->status !== 'approved') {
                    $this->fail('status', 'Hanya PO Approved sebelum receiving yang dapat diganti supplier.');
                }
                if ((int) $po->lock_version !== (int) $payload['lock_version']) {
                    $this->fail('lock_version', 'PO telah berubah; muat ulang detail sebelum mengganti supplier.');
                }
                if ((string) $po->supplier_id === $supplierId) {
                    $this->fail('supplier_id', 'Pilih supplier yang berbeda dari supplier saat ini.');
                }
                $this->assertNoDownstream($poId, $outletId);
                // Must not collide with the unique (decision_id, supplier_id) constraint.
                if (DB::table('fnb_os_purchase_orders')->where('decision_id', $po->decision_id)
                    ->where('supplier_id', $supplierId)->where('id', '!=', $poId)->exists()) {
                    $this->fail('supplier_id', 'Supplier sudah memiliki PO pada approval request yang sama. Tidak dapat digabung otomatis.');
                }
                $supplier = DB::table('fnb_os_suppliers')->where('id', $supplierId)
                    ->lockForUpdate()->first(['id', 'name', 'address_or_notes', 'pic_name',
                        'whatsapp_digits', 'email', 'is_active']);
                if (! $supplier || ! (bool) $supplier->is_active
                    || trim((string) $supplier->whatsapp_digits) === '') {
                    $this->fail('supplier_id', 'Supplier baru tidak aktif/tidak memiliki nomor WhatsApp.');
                }

                $newMessage = $this->documents->messageForReplacement($po, (string) $supplier->name);
                $now = now();
                $nextVersion = (int) $po->lock_version + 1;
                $nextMessageVersion = (int) $po->wa_message_version + 1;
                $before = [
                    'supplier_id' => $po->supplier_id,
                    'supplier_name' => $po->supplier_name_snapshot,
                    'supplier_address' => $po->supplier_address_snapshot,
                    'supplier_pic' => $po->supplier_pic_snapshot,
                    'supplier_phone' => $po->supplier_phone_snapshot,
                    'supplier_email' => $po->supplier_email_snapshot,
                    'po_status' => $po->status,
                    'approved_by_user_id' => $po->approved_by_user_id,
                    'approved_at' => $po->approved_at,
                    'wa_version' => $po->wa_message_version,
                    'wa_message_hash' => hash('sha256', (string) $po->wa_message),
                ];
                $after = [
                    'supplier_id' => $supplier->id, 'supplier_name' => $supplier->name,
                    'supplier_address' => $supplier->address_or_notes,
                    'supplier_pic' => $supplier->pic_name, 'supplier_phone' => $supplier->whatsapp_digits,
                    'supplier_email' => $supplier->email,
                    'po_status' => 'draft', 'approved_by_user_id' => null,
                    'approved_at' => null, 'wa_version' => $nextMessageVersion,
                    'wa_message_hash' => hash('sha256', $newMessage),
                ];
                DB::table('fnb_os_purchase_orders')->where('id', $poId)->where('outlet_id', $outletId)->update([
                    'supplier_id' => (string) $supplier->id,
                    'supplier_name_snapshot' => $supplier->name,
                    'supplier_address_snapshot' => $supplier->address_or_notes,
                    'supplier_pic_snapshot' => $supplier->pic_name,
                    'supplier_phone_snapshot' => $supplier->whatsapp_digits,
                    'supplier_email_snapshot' => $supplier->email,
                    'status' => 'draft', 'approval_key' => null,
                    'approved_at' => null, 'approved_by_user_id' => null,
                    'wa_message' => $newMessage, 'wa_message_version' => $nextMessageVersion,
                    'wa_last_opened_at' => null,
                    'lock_version' => $nextVersion, 'updated_at' => $now,
                ]);
                DB::table('fnb_os_po_supplier_changes')->insert([
                    'id' => (string) Str::ulid(), 'po_id' => $poId, 'outlet_id' => $outletId,
                    'client_change_key' => $key, 'old_supplier_id' => $po->supplier_id,
                    'new_supplier_id' => $supplier->id, 'reason' => $reason,
                    'before_snapshot' => json_encode($before, JSON_THROW_ON_ERROR),
                    'after_snapshot' => json_encode($after, JSON_THROW_ON_ERROR),
                    'actor_user_id' => $actor?->id,
                    'old_lock_version' => $po->lock_version,
                    'new_lock_version' => $nextVersion,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('fnb_os_po_execution_events')->insert([
                    'id' => (string) Str::ulid(), 'po_id' => $poId,
                    'event_code' => 'supplier_changed_reapproval_required',
                    'actor_user_id' => $actor?->id,
                    'metadata' => json_encode([
                        'from_supplier_id' => $po->supplier_id,
                        'to_supplier_id' => $supplier->id,
                        'old_approval_actor_user_id' => $po->approved_by_user_id,
                        'reason' => $reason, 'wa_version' => $nextMessageVersion,
                        'new_status' => 'draft',
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->documents->recordReplacementMessage($poId, $nextMessageVersion, $newMessage, $actor);
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            $this->fail('supplier_id', 'Supplier sudah digunakan PO lain atau perubahan terjadi bersamaan. Muat ulang PO.');
        }
        return $this->detail($poId, $outletId);
    }

    public function detail(string $poId, string $outletId): array
    {
        return $this->execution->detail($poId, $outletId);
    }

    /** No changed supplier is permitted after receiving, invoice, or Finance processing. */
    private function assertNoDownstream(string $poId, string $outletId): void
    {
        foreach (['fnb_os_goods_receipts', 'fnb_os_po_invoices',
            'fnb_os_po_finance_outbox', 'fnb_os_finance_payments'] as $table) {
            // Finance payments were introduced in a later optional migration.
            if ($table === 'fnb_os_finance_payments' && ! Schema::hasTable($table)) continue;
            if (DB::table($table)->where('po_id', $poId)->exists()) {
                $this->fail('workflow', 'PO sudah terkait penerimaan, invoice, atau Finance; supplier tidak dapat diganti langsung.');
            }
        }
    }

    private function findPo(string $poId, string $outletId): object
    {
        $po = DB::table('fnb_os_purchase_orders')->where('id', $poId)
            ->where('outlet_id', $outletId)->first();
        abort_unless($po, 404, 'PO tidak ditemukan pada outlet ini.');
        return $po;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
