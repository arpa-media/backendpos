<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * ERP-FIX-V1-I01: Resolve the actual login identifier, then delegate the ONLY
 * mutation to the pre-existing, transactionally guarded ERP-AF-V1-I02 policy
 * writer. This command never writes a permission, role, Matrix or approval row.
 * It has no HTTP route, job, login hook or hard-coded user exemption.
 */
final class ErpFixV1I01AdminHrCommand extends Command
{
    protected $signature = 'erp-fix:i01-admin-hr
        {--login= : Existing exact username or NISJ (required)}
        {--apply : Invoke the existing guarded HR/UM repair after confirmation}
        {--confirm-sha= : Exact plan_sha256 reported by the current dry-run}
        {--ack-backup : Operator confirms a restorable database backup exists}
        {--verify : Read-only verification using the existing command}
        {--rollback : Guarded rollback of journal-owned changes only}';

    protected $description = 'I01 ADMIN/DEFAULT HR + User Management recovery through canonical Matrix policy (no login sync)';

    public function handle(): int
    {
        try {
            $identifier = trim((string) $this->option('login'));
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $identifier)) {
                throw new RuntimeException('Provide one exact --login=<username-or-NISJ> (letters/digits/_/-).');
            }

            $apply = (bool) $this->option('apply');
            $verify = (bool) $this->option('verify');
            $rollback = (bool) $this->option('rollback');
            if ((int) $apply + (int) $verify + (int) $rollback > 1) {
                throw new RuntimeException('Choose one mode: default dry-run, --apply, --verify, or --rollback.');
            }
            $confirmation = strtolower(trim((string) $this->option('confirm-sha')));
            if (! $apply && $confirmation !== '') {
                throw new RuntimeException('--confirm-sha is only accepted together with --apply.');
            }
            if (($apply || $rollback) && ! (bool) $this->option('ack-backup')) {
                throw new RuntimeException('A restorable DB backup is mandatory. Pass --ack-backup after verifying it exists.');
            }
            if ($apply && ! preg_match('/^[a-f0-9]{64}$/D', $confirmation)) {
                throw new RuntimeException('First run the dry-run and pass its exact --confirm-sha=64-character hash.');
            }

            if ((string) config('auth.defaults.guard', 'web') !== 'web'
                || (bool) config('permission.teams', false)) {
                throw new RuntimeException('Unsupported auth guard or Spatie teams; safe stop. Expected web/teams=false.');
            }

            $matched = User::query()->where(function ($query) use ($identifier): void {
                $query->where('username', $identifier)->orWhere('nisj', $identifier);
            })->limit(2)->get();
            if ($matched->count() !== 1) {
                throw new RuntimeException('Exact login must resolve to exactly one existing user; found '.$matched->count().'.');
            }
            /** @var User $user */
            $user = $matched->first();
            if (! (bool) $user->is_active) {
                throw new RuntimeException('Target user is inactive; no changes allowed.');
            }
            $nisj = trim((string) $user->nisj);
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $nisj)) {
                throw new RuntimeException('Resolved account does not have a valid NISJ. No username-based bypass.');
            }

            $assignments = DB::table('user_access_assignments as a')
                ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
                ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
                ->where('a.user_id', (string) $user->getKey())
                ->limit(2)
                ->get(['a.access_role_id', 'a.access_level_id', 'r.code as role_code',
                    'r.is_active as role_active', 'l.code as level_code',
                    'l.is_active as level_active']);
            if ($assignments->count() !== 1) {
                throw new RuntimeException('Expected exactly one existing user Access Matrix assignment.');
            }
            $assignment = $assignments->first();
            if (strtoupper((string) $assignment->role_code) !== 'ADMIN'
                || strtoupper((string) $assignment->level_code) !== 'DEFAULT'
                || ! (bool) $assignment->role_active
                || ! (bool) $assignment->level_active) {
                throw new RuntimeException('Access Matrix assignment must be active ADMIN/DEFAULT; no privilege escalation.');
            }

            $mode = $apply ? 'APPLY' : ($verify ? 'VERIFY' : ($rollback ? 'ROLLBACK' : 'DRY_RUN'));
            $this->line((string) json_encode([
                'contract' => 'ERP-FIX-V1-I01',
                'mode' => $mode,
                'resolved_by' => $user->username === $identifier ? 'username' : 'nisj',
                'account_sha256' => hash('sha256', (string) $user->getKey()),
                'role' => 'ADMIN', 'level' => 'DEFAULT',
                'changes_to_approval_policy' => false,
                'permission_writer' => 'erp-af:i02-admin-hr',
                'note' => 'Only the existing guarded writer can change HR/UM Matrix + matching direct grants.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            $arguments = ['--nisj' => $nisj];
            if ($apply) {
                $arguments['--apply'] = true;
                $arguments['--confirm-sha'] = $confirmation;
            } elseif ($verify) {
                $arguments['--verify'] = true;
            } elseif ($rollback) {
                $arguments['--rollback'] = true;
            }
            $result = Artisan::call('erp-af:i02-admin-hr', $arguments);
            $output = trim(Artisan::output());
            if ($output !== '') $this->line($output);
            if ($result !== 0) $this->error('I01 safe stop: delegated guarded command returned failure.');
            return $result === 0 ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            $this->error('ERP-FIX-V1-I01 SAFE STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
