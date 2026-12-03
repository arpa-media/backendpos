<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Backoffice\V17NavigationSessionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

final class ErpPosV17I04AuditCommand extends Command
{
    protected $signature = 'erp-pos-v17:i04-audit {--user= : Optional user ULID to inspect read-only V17 context}';
    protected $description = 'Non-destructive check of V17-I04 Sanctum navigation session and validation.';

    public function handle(V17NavigationSessionService $service): int
    {
        $checks = [];
        foreach (['finance_companies', 'v17_business_group_companies', 'v17_business_groups',
            'v17_chambers', 'v17_user_company_memberships', 'v17_user_company_chambers'] as $table) {
            $checks["schema:{$table}"] = Schema::hasTable($table);
        }
        $checks['route:context'] = Route::has('v17.backoffice.navigation-session.show');
        $checks['route:validate'] = Route::has('v17.backoffice.navigation-session.validate');
        $rows = collect($checks)->map(fn ($result, $check) => [
            'check' => $check,
            'result' => $result ? 'PASS' : 'FAIL',
        ])->values()->all();
        $this->table(['Check', 'Result'], $rows);
        if (in_array(false, $checks, true)) {
            $this->error('Prerequisites incomplete. No changes made.');
            return self::FAILURE;
        }
        $id = trim((string) $this->option('user'));
        if ($id !== '') {
            $user = User::find($id);
            if (! $user) {
                $this->error('User ULID tidak ditemukan.');
                return self::FAILURE;
            }
            $result = $service->context($user);
            $this->table(['Field', 'Value'], [
                ['mode', (string) $result['mode']],
                ['navigation_ready', $result['navigation_ready'] ? 'YES' : 'NO'],
                ['companies', implode(', ', array_column($result['allowed_companies'], 'code')) ?: '(none)'],
                ['chambers', implode(', ', array_column($result['allowed_chambers'], 'code')) ?: '(none)'],
                ['selection_required', $result['selection_required'] ? 'YES' : 'NO'],
            ]);
        }
        $this->info('I04 readiness checked; login/me and POS sync untouched.');
        return self::SUCCESS;
    }
}
