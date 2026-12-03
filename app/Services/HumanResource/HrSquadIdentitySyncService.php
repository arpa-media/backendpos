<?php

namespace App\Services\HumanResource;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ERP UPDATE V4 I06 — Data Squad is the sole writer of edited NISJ.
 * Called under HrSquadController's row lock and DB transaction.
 * Does NOT change credentials, username or historic document snapshots.
 */
class HrSquadIdentitySyncService
{
    public function synchronize(object $squad, string $newNisj): array
    {
        $old = trim((string) ($squad->nisj ?? ''));
        $new = trim($newNisj);
        if ($old === '' || $new === '') $this->fail('NISJ lama dan baru wajib terisi untuk perubahan identitas.');
        if (mb_strlen($new) > 32) $this->fail('NISJ baru maksimal 32 karakter.');
        $oldKey = mb_strtolower($old);
        $newKey = mb_strtolower($new);
        if ($old === $new) return ['changed' => false, 'old_nisj' => $old, 'new_nisj' => $new, 'user_id' => $squad->user_id ?? null, 'employee_id' => null];

        // Check ALL Squad records, including soft deleted; unique NISJ protects both.
        if (DB::table('HR_squads')->where('id', '<>', $squad->id)
            ->whereRaw('LOWER(TRIM(`nisj`)) = ?', [$newKey])->exists()) {
            $this->fail('NISJ baru sudah digunakan pada Data Squad lain (termasuk arsip).');
        }
        $linkedId = trim((string) ($squad->user_id ?? ''));
        $usersByOld = DB::table('users')->whereRaw('LOWER(TRIM(`nisj`)) = ?', [$oldKey])->lockForUpdate()->limit(3)->get(['id', 'nisj']);
        if ($usersByOld->count() > 1) $this->fail('NISJ lama dimiliki beberapa akun User. Periksa duplikasi terlebih dahulu.');
        $userByLink = $linkedId !== '' ? DB::table('users')->where('id', $linkedId)->lockForUpdate()->first(['id', 'nisj']) : null;
        if ($linkedId !== '' && ! $userByLink) $this->fail('Data Squad memiliki user_id yang tidak ditemukan.');
        $userByNisj = $usersByOld->first();
        // Legacy Employee may own an account whose users.nisj was left empty.
        // Recover that exact owner, never create/switch to an unrelated account.
        $employeeOwner = DB::table('employees')->whereRaw('LOWER(TRIM(`nisj`)) = ?', [$oldKey])
            ->whereNotNull('user_id')->lockForUpdate()->limit(2)->get(['user_id']);
        if ($employeeOwner->count() > 1) $this->fail('Beberapa Employee memiliki NISJ lama yang sama.');
        $employeeUserId = $employeeOwner->first()?->user_id;
        if ($employeeUserId) {
            if ($userByLink && (string) $userByLink->id !== (string) $employeeUserId) $this->fail('Employee dan Squad terhubung ke akun berbeda.');
            if ($userByNisj && (string) $userByNisj->id !== (string) $employeeUserId) $this->fail('Employee dan pemilik NISJ lama berbeda.');
            if (! $userByLink && ! $userByNisj) {
                $userByLink = DB::table('users')->where('id', $employeeUserId)->lockForUpdate()->first(['id', 'nisj']);
                if (! $userByLink) $this->fail('Employee menunjuk User yang tidak ditemukan.');
            }
        }
        if ($userByLink && $userByNisj && (string) $userByLink->id !== (string) $userByNisj->id) {
            $this->fail('User yang terhubung berbeda dari pemilik NISJ lama.');
        }
        $user = $userByLink ?: $userByNisj;
        $userId = $user ? (string) $user->id : null;
        if ($user) {
            $userCurrent = trim((string) ($user->nisj ?? ''));
            if ($userCurrent !== '' && mb_strtolower($userCurrent) !== $oldKey) {
                $this->fail('NISJ Data User yang terhubung tidak cocok dengan NISJ lama Squad.');
            }
        }

        if (DB::table('users')->whereRaw('LOWER(TRIM(`nisj`)) = ?', [$newKey])
            ->when($userId, fn ($q) => $q->where('id', '<>', $userId))->exists()) {
            $this->fail('NISJ baru sudah digunakan Data User lain.');
        }
        $employees = DB::table('employees')->where(function ($q) use ($oldKey, $userId) {
            $q->whereRaw('LOWER(TRIM(`nisj`)) = ?', [$oldKey]);
            if ($userId) $q->orWhere('user_id', $userId);
        })->lockForUpdate()->limit(3)->get(['id', 'user_id', 'nisj']);
        if ($employees->count() > 1) $this->fail('Lebih dari satu Employee terhubung dengan NISJ/User lama.');
        $employee = $employees->first();
        if ($employee) {
            $employeeNisj = trim((string) ($employee->nisj ?? ''));
            if ($employeeNisj !== '' && mb_strtolower($employeeNisj) !== $oldKey) {
                $this->fail('Identitas NISJ Employee yang terhubung berbeda.');
            }
            if ($employee->user_id && (string) $employee->user_id !== (string) $userId) {
                $this->fail('Employee dengan NISJ lama dimiliki User lain.');
            }
        }
        if (DB::table('employees')->whereRaw('LOWER(TRIM(`nisj`)) = ?', [$newKey])
            ->when($employee, fn ($q) => $q->where('id', '<>', $employee->id))->exists()) {
            $this->fail('NISJ baru sudah digunakan Employee lain.');
        }
        // Laravel transaction in controller commits or rolls back all these updates together.
        if ($user) DB::table('users')->where('id', $userId)->update(['nisj' => $new, 'updated_at' => now()]);
        if ($employee) DB::table('employees')->where('id', $employee->id)->update(['nisj' => $new, 'updated_at' => now()]);

        return ['changed' => true, 'old_nisj' => $old, 'new_nisj' => $new,
            'user_id' => $userId, 'employee_id' => $employee?->id];
    }

    private function fail(string $reason): never
    {
        throw ValidationException::withMessages(['nisj' => [$reason]]);
    }
}
