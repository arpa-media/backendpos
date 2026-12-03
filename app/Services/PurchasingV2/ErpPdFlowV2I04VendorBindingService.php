<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** I04 sidecar: requester proposal is immutable after DRAFT; reviewer binding is a separate snapshot. */
final class ErpPdFlowV2I04VendorBindingService
{
    public function __construct(
        private readonly FundRequestV2DraftService $drafts,
        private readonly FundRequestV2FinanceReviewerService $reviews,
        private readonly FundRequestV2MatrixAccessService $matrix,
        private readonly ErpPdFlowV2I03VendorService $vendors,
    ) {}

    public function requesterShow(User $actor, string $slug, string $id): array
    {
        $this->drafts->show($actor, $slug, $id);
        return $this->publicBinding(DB::table('pd_v2_request_vendor_bindings')->where('request_id', $id)->first());
    }

    public function requesterSave(User $actor, string $slug, string $id, array $input): array
    {
        $this->drafts->show($actor, $slug, $id);
        return DB::transaction(function () use ($actor, $id, $input): array {
            $doc = DB::table('pur_v2_requests')->where('id', $id)->lockForUpdate()->first();
            if (!$doc || (string)$doc->requester_user_id !== (string)$actor->getKey()) {
                throw new AuthorizationException('Requester tidak sesuai.');
            }
            $this->matrix->assertCanCreate($actor, (string)$doc->source_chamber, (string)$doc->company_code,
                (string)$doc->scope_type, $doc->outlet_id);
            if ((string)$doc->status !== 'DRAFT') throw new ConflictHttpException('Vendor requester terkunci setelah draft disubmit.');

            $key = (string)$input['idempotency_key'];
            $fingerprint = $this->fingerprint($input);
            $event = DB::table('pd_v2_request_vendor_events')->where('request_id', $id)->where('idempotency_key', $key)->first();
            if ($event) {
                if (!hash_equals((string)$event->operation_fingerprint, $fingerprint)) {
                    throw new ConflictHttpException('Idempotency key telah digunakan untuk perubahan lain.');
                }
                return $this->publicBinding(DB::table('pd_v2_request_vendor_bindings')->where('request_id', $id)->first());
            }
            $old = DB::table('pd_v2_request_vendor_bindings')->where('request_id', $id)->lockForUpdate()->first();
            if ((int)$input['expected_vendor_version'] !== (int)($old->version ?? 0)) {
                throw new ConflictHttpException('Versi data vendor berubah. Muat ulang draft.');
            }
            $selectedId = trim((string)($input['vendor_id'] ?? ''));
            $selected = null;
            if ($selectedId !== '') {
                $this->requireMasterAccess($actor, 'view');
                $selected = $this->vendors->show($selectedId);
                if (!($selected['is_active'] ?? false)) throw ValidationException::withMessages(['vendor_id' => 'Vendor tidak aktif.']);
            }
            $proposal = $selected ? $this->onlyProposal($selected) : $this->onlyProposal($input);
            if ($selected) $proposal['bank_account_masked'] = $selected['bank_account_masked'] ?? null;
            if (!$selected && !empty($proposal['email']) && !filter_var($proposal['email'], FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['email' => 'Email vendor tidak valid.']);
            }
            $bank = trim((string)($input['vendor_bank_pin'] ?? ''));
            $npwp = trim((string)($input['vendor_npwp_pin'] ?? ''));
            if ($selected && $bank !== '') {
                throw ValidationException::withMessages(['vendor_bank_pin' => 'Rekening vendor existing berasal dari master, bukan input ulang requester.']);
            }
            if ($bank !== '' && !preg_match('/^[0-9\s-]{6,64}$/', $bank)) {
                throw ValidationException::withMessages(['vendor_bank_pin' => 'Nomor rekening tidak valid.']);
            }
            $bankDigits = preg_replace('/\D/', '', $bank);
            if ($bank !== '' && (strlen($bankDigits) < 6 || strlen($bankDigits) > 34 || !$proposal['bank_name'])) {
                throw ValidationException::withMessages(['vendor_bank_pin' => 'Rekening 6–34 angka dan nama bank wajib diisi.']);
            }
            $npwpDigits = preg_replace('/\D/', '', $npwp);
            if ($npwp !== '' && (strlen($npwpDigits) < 15 || strlen($npwpDigits) > 16 || !preg_match('/^[0-9.\-\s]+$/', $npwp))) {
                throw ValidationException::withMessages(['vendor_npwp_pin' => 'NPWP harus 15 atau 16 digit.']);
            }
            $clearBank = (bool)($input['clear_bank_account'] ?? false);
            $clearNpwp = (bool)($input['clear_npwp'] ?? false);
            if (($clearBank && $bank !== '') || ($clearNpwp && $npwp !== '')) {
                throw ValidationException::withMessages(['vendor_bank_pin' => 'Hapus dan ganti tidak dapat digabung.']);
            }
            $oldProposal = $old ? (json_decode((string)$old->requester_snapshot, true) ?: []) : [];
            $sameParty = $old && (string)($old->requester_vendor_id ?? '') === $selectedId
                && Str::lower(trim((string)($oldProposal['name'] ?? ''))) === Str::lower(trim((string)($proposal['name'] ?? '')));
            // Changing the vendor/bank cannot inherit another party's encrypted bank number.
            $inheritBank = $sameParty && !$clearBank && !$selected && !$bank
                && (string)($proposal['bank_name'] ?? '') === (string)($oldProposal['bank_name'] ?? '');
            $bankCipher = $bank !== '' ? Crypt::encryptString($bankDigits) : ($inheritBank ? $old->requester_bank_ciphertext : null);
            $bankLast4 = $bank !== '' ? substr($bankDigits, -4) : ($inheritBank ? $old->requester_bank_last4 : null);
            $npwpCipher = $npwp !== '' ? Crypt::encryptString($npwpDigits) : (($sameParty && !$clearNpwp) ? $old->requester_npwp_ciphertext : null);
            $npwpLast4 = $npwp !== '' ? substr($npwpDigits, -4) : (($sameParty && !$clearNpwp) ? $old->requester_npwp_last4 : null);
            $nextVersion = (int)($old->version ?? 0) + 1;
            $fields = [
                'requester_vendor_id' => $selectedId !== '' ? $selectedId : null,
                'requester_snapshot' => json_encode($proposal, JSON_THROW_ON_ERROR),
                'requester_bank_ciphertext' => $bankCipher, 'requester_bank_last4' => $bankLast4,
                'requester_npwp_ciphertext' => $npwpCipher, 'requester_npwp_last4' => $npwpLast4,
                'version' => $nextVersion, 'updated_at' => now(),
            ];
            if ($old) {
                DB::table('pd_v2_request_vendor_bindings')->where('request_id', $id)->update($fields);
            } else {
                DB::table('pd_v2_request_vendor_bindings')->insert($fields + [
                    'id' => (string)Str::ulid(), 'request_id' => $id,
                    'requester_user_id' => (string)$actor->getKey(), 'created_at' => now(),
                ]);
            }
            $this->event($id, 'REQUESTER_CAPTURED', $old ? (int)$old->version : null, $nextVersion, $key, $fingerprint, $actor,
                ['requester' => $proposal, 'bank_masked' => $bankLast4 ? '••••'.$bankLast4 : null,
                    'npwp_masked' => $npwpLast4 ? '••••'.$npwpLast4 : null]);
            return $this->publicBinding(DB::table('pd_v2_request_vendor_bindings')->where('request_id', $id)->first());
        }, 3);
    }

    public function reviewerShow(User $actor, string $id): array
    {
        $this->reviews->show($actor, $id); // Finance reviewer exact PT + View gate.
        return $this->publicBinding(DB::table('pd_v2_request_vendor_bindings')->where('request_id', $id)->first());
    }

    public function reviewerVendors(User $actor, string $id, string $search): array
    {
        $this->reviews->show($actor, $id);
        $this->requireMasterAccess($actor, 'view');
        return $this->vendors->index($search, 'active', 30); // Finance Review View AND global Vendor View, sanitized.
    }

    public function reviewerResolve(User $actor, string $id, array $input): array
    {
        $view = $this->reviews->show($actor, $id);
        $this->requireReviewerDecision($view);
        if ($input['mode'] === 'CREATE_FROM_PROPOSAL') {
            $this->requireMasterAccess($actor, 'create');
            if (($input['reviewer_verified'] ?? false) !== true) {
                throw ValidationException::withMessages(['reviewer_verified' => 'Reviewer wajib mengonfirmasi verifikasi identitas vendor sebelum membuat master aktif.']);
            }
        }
        if ($input['mode'] === 'SELECT_EXISTING') $this->requireMasterAccess($actor, 'view');
        return DB::transaction(function () use ($actor, $id, $input): array {
            $doc = DB::table('pur_v2_requests')->where('id', $id)->lockForUpdate()->first();
            if (!$doc || (string)$doc->status !== 'FINANCE_REVIEW') {
                throw new ConflictHttpException('Pengajuan tidak berada pada Finance Review.');
            }
            // Recheck task and Matrix even after locking request to close the approval race.
            $this->requireReviewerDecision($this->reviews->show($actor, $id));
            $old = DB::table('pd_v2_request_vendor_bindings')->where('request_id', $id)->lockForUpdate()->first();
            $key = (string)$input['idempotency_key'];
            $fingerprint = $this->fingerprint($input);
            $event = DB::table('pd_v2_request_vendor_events')->where('request_id', $id)->where('idempotency_key', $key)->first();
            if ($event) {
                if (!hash_equals((string)$event->operation_fingerprint, $fingerprint)) throw new ConflictHttpException('Idempotency key digunakan ulang.');
                return $this->publicBinding($old);
            }
            if ((int)$input['expected_vendor_version'] !== (int)($old->version ?? 0)) {
                throw new ConflictHttpException('Versi vendor berubah. Refresh detail Finance Review.');
            }
            $proposal = $old ? (json_decode((string)$old->requester_snapshot, true) ?: []) : [];
            if ($input['mode'] === 'CREATE_FROM_PROPOSAL') {
                if (mb_strlen(trim((string)($proposal['name'] ?? ''))) < 2) {
                    throw ValidationException::withMessages(['mode' => 'Nama usulan vendor wajib diisi untuk membuat master.']);
                }
                $create = $proposal;
                if ($old && $old->requester_bank_ciphertext) {
                    $create['bank_account_number'] = Crypt::decryptString((string)$old->requester_bank_ciphertext);
                }
                $created = $this->vendors->store($actor, $create);
                $masterId = (string)$created['id'];
            } else {
                $masterId = (string)($input['vendor_id'] ?? '');
                if (!$masterId) throw ValidationException::withMessages(['vendor_id' => 'Pilih vendor existing.']);
            }
            $master = $this->vendors->show($masterId);
            if (!($master['is_active'] ?? false)) throw ValidationException::withMessages(['vendor_id' => 'Vendor master tidak aktif.']);
            $resolved = $this->onlyProposal($master) + [
                'bank_account_masked' => $master['bank_account_masked'] ?? null,
                'has_bank_account' => (bool)($master['has_bank_account'] ?? false),
            ];
            $version = (int)($old->version ?? 0) + 1;
            $fields = ['resolved_vendor_id' => $masterId, 'resolved_snapshot' => json_encode($resolved, JSON_THROW_ON_ERROR),
                'resolution_status' => 'RESOLVED', 'resolved_by_user_id' => (string)$actor->getKey(),
                'resolved_at' => now(), 'version' => $version, 'updated_at' => now()];
            if ($old) DB::table('pd_v2_request_vendor_bindings')->where('request_id', $id)->update($fields);
            else DB::table('pd_v2_request_vendor_bindings')->insert($fields + [
                'id' => (string)Str::ulid(), 'request_id' => $id,
                'requester_user_id' => (string)$doc->requester_user_id,
                'requester_snapshot' => json_encode([], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            $this->event($id, 'FINANCE_RESOLVED', $old ? (int)$old->version : null, $version, $key, $fingerprint, $actor,
                ['mode' => $input['mode'], 'reviewer_verified' => $input['mode'] === 'CREATE_FROM_PROPOSAL',
                    'resolved_vendor_id' => $masterId, 'resolved' => $resolved]);
            return $this->publicBinding(DB::table('pd_v2_request_vendor_bindings')->where('request_id', $id)->first());
        }, 3);
    }

    private function onlyProposal(array $source): array
    {
        $keys = ['name', 'address', 'pic_name', 'whatsapp', 'email', 'bank_name', 'bank_account_holder'];
        $result = [];
        foreach ($keys as $key) $result[$key] = trim((string)($source[$key] ?? '')) ?: null;
        return $result;
    }

    private function publicBinding(?object $row): array
    {
        if (!$row) return ['version' => 0, 'requester_vendor_id' => null, 'proposal' => null,
            'requester_bank_masked' => null, 'requester_npwp_masked' => null,
            'resolved_vendor_id' => null, 'resolved_snapshot' => null, 'resolution_status' => 'UNSET'];
        return [
            'version' => (int)$row->version, 'requester_vendor_id' => $row->requester_vendor_id,
            'proposal' => json_decode((string)$row->requester_snapshot, true),
            'requester_bank_masked' => $row->requester_bank_last4 ? '••••'.$row->requester_bank_last4 : null,
            'requester_npwp_masked' => $row->requester_npwp_last4 ? '••••'.$row->requester_npwp_last4 : null,
            'resolved_vendor_id' => $row->resolved_vendor_id,
            'resolved_snapshot' => $row->resolved_snapshot ? json_decode((string)$row->resolved_snapshot, true) : null,
            'resolution_status' => (string)$row->resolution_status,
        ];
    }

    private function requireReviewerDecision(array $view): void
    {
        if (!($view['can_decide'] ?? false) || !($view['handoff']['ready'] ?? false) || empty($view['pending_task'])) {
            throw new AuthorizationException('Finance Reviewer belum memiliki task/otorisasi Process yang aktif.');
        }
    }

    private function requireMasterAccess(User $actor, string $action): void
    {
        if (!$actor->can('purchasing.vendor.'.$action)) {
            throw new AuthorizationException('Spatie '.$action.' Vendor tidak tersedia.');
        }
        $snapshot = app(UserManagementService::class)->currentSessionSnapshot($actor);
        $portal = false;
        foreach ((array)data_get($snapshot, 'access.portals', []) as $p) {
            if (($p['code'] ?? '') === 'purchasing' && in_array($p['can_view'] ?? false, [true, 1, '1'], true)) $portal = true;
        }
        $menu = false;
        foreach ((array)data_get($snapshot, 'access.menus', []) as $m) {
            if (($m['path'] ?? '') === '/purchasing/vendors' && ($m['portal_code'] ?? '') === 'purchasing'
                && !in_array($m['is_active'] ?? true, [false, 0, '0'], true)
                && in_array($m['can_'.$action] ?? false, [true, 1, '1'], true)) $menu = true;
        }
        if (!$portal || !$menu) throw new AuthorizationException('Access Matrix '.$action.' Vendor belum diberikan.');
    }

    private function fingerprint(array $input): string
    {
        return hash_hmac('sha256', json_encode($input, JSON_THROW_ON_ERROR), (string)config('app.key'));
    }

    private function event(string $id, string $type, ?int $from, int $to, string $key,
        string $fingerprint, User $actor, array $safe): void
    {
        DB::table('pd_v2_request_vendor_events')->insert([
            'id' => (string)Str::ulid(), 'request_id' => $id, 'event_type' => $type,
            'from_version' => $from, 'to_version' => $to, 'idempotency_key' => $key,
            'operation_fingerprint' => $fingerprint, 'safe_snapshot' => json_encode($safe, JSON_THROW_ON_ERROR),
            'actor_user_id' => (string)$actor->getKey(), 'created_at' => now(),
        ]);
    }
}
