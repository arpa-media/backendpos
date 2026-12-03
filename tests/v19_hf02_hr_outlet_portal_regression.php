<?php
/**
 * No Composer or MySQL required. Exercises V19-HF02 real service with a fake
 * HR mapping query and several independent auth outlet scopes.
 * Run: php backend/tests/v19_hf02_hr_outlet_portal_regression.php
 */
namespace App\Models {
    class User {
        public string $id = 'example-user';
        public string $role = '';
        public function hasRole(string $role): bool { return $role === $this->role; }
    }
}
namespace App\Support\Auth {
    class UserAuthContextResolver {
        public array $context = [];
        public bool $fail = false;
        public function resolve(\App\Models\User $user): array {
            if ($this->fail) throw new \RuntimeException('independent outlet scope unavailable');
            return $this->context;
        }
    }
}
namespace Illuminate\Support\Facades {
    class Schema {
        public static array $tables = ['outlets' => true, 'finance_outlet_company_mappings' => true];
        public static function hasTable(string $table): bool { return self::$tables[$table] ?? false; }
        public static function hasColumn(string $table, string $column): bool { return true; }
    }
    class DB {
        public static array $rows = [];
        public static function table(string $name): FakeQuery { return new FakeQuery($name); }
    }
    class FakeQuery {
        private bool $activeOnly = false;
        public function __construct(private string $table) {}
        public function join(...$args): self { return $this; }
        public function where(string $name, mixed $operator, mixed $value = null): self {
            if (in_array($name, ['m.is_active', 'o.is_active'], true)) $this->activeOnly = true;
            return $this;
        }
        public function get(array $columns): array {
            return array_map(fn($r) => (object)$r, array_filter(DB::$rows, fn($r) =>
                (!$this->activeOnly || (($r['mapping_active'] ?? true) && ($r['outlet_active'] ?? true)))));
        }
    }
}
namespace {
    function data_get(array $data, string $key, mixed $default = null): mixed {
        $value = $data;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) return $default;
            $value = $value[$part];
        }
        return $value;
    }
    require_once __DIR__.'/../app/Services/Backoffice/V19FinanceCompanyScopePolicy.php';
    require_once __DIR__.'/../app/Services/Backoffice/V19FinancePortalScopeService.php';
    use App\Models\User;
    use App\Support\Auth\UserAuthContextResolver;
    use App\Services\Backoffice\V19FinancePortalScopeService;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Schema;
    function test(bool $ok, string $name): void { if (!$ok) {fwrite(STDERR,"FAIL $name\n");exit(1);} echo "PASS $name\n"; }
    DB::$rows = [
        ['outlet_id'=>'A','company_code'=>'BKJB'],
        ['outlet_id'=>'B','company_code'=>'MDMF'],
        ['outlet_id'=>'C','company_code'=>'APB'],
        ['outlet_id'=>'D','company_code'=>'APB','outlet_active'=>false],
        ['outlet_id'=>'E','company_code'=>'UNKNOWN'],
        ['outlet_id'=>'F','company_code'=>'BKJB','mapping_active'=>false],
    ];
    $user = new User();
    $auth = new UserAuthContextResolver();
    $service = new V19FinancePortalScopeService($auth);

    $admin = $service->forUser($user, true);
    test($admin['company_codes'] === ['BKJB','MDMF','APB'], 'admin cards follow HR Outlet edit PT values');
    test($admin['outlet_ids_by_company']['APB'] === ['C'], 'inactive outlet does not appear');
    test($admin['source'] === 'human_resource_outlet_company_code', 'source explicitly points to HR outlet PT');
    test($admin['authorized_company_codes'] === ['BKJB','MDMF','APB'], 'admin can filter all mapped PT outlets');

    $auth->context = ['scope_mode'=>'ONE', 'scope_locked'=>true, 'resolved_outlet_id'=>'A'];
    $staff = $service->forUser($user, false);
    test($staff['company_codes'] === ['BKJB','MDMF','APB'], 'scope ONE does not disable any HR PT cards');
    test($staff['authorized_company_codes'] === ['BKJB'], 'scope ONE limits outlet picker to BKJB');
    test($staff['outlet_ids_by_company']['APB'] === [], 'scope ONE never leaks APB outlet IDs');
    $auth->context = ['scope_mode'=>'NONE'];
    $corporate = $service->forUser($user, false);
    test($corporate['company_codes'] === ['BKJB','MDMF','APB'], 'unassigned corporate account still sees PT cards');
    test($corporate['authorized_company_codes'] === [], 'no outlet scope does not grant outlet selection');
    test($corporate['outlet_ids_by_company']['BKJB'] === [], 'no outlet IDs exposed when scope missing');

    $auth->fail = true;
    $failed = $service->forUser($user, false);
    test($failed['company_codes'] === ['BKJB','MDMF','APB'], 'outlet resolver exception cannot block PT carousel');
    test($failed['authorized_company_codes'] === [], 'outlet resolver exception never opens outlet access');
    $auth->fail = false;
    $auth->context = ['scope_mode'=>'ALL', 'can_adjust_scope'=>true, 'scope_locked'=>false];
    $all = $service->forUser($user, false);
    test($all['authorized_company_codes'] === ['BKJB','MDMF','APB'], 'trusted ALL scope can view mapped outlets');

    Schema::$tables['finance_outlet_company_mappings'] = false;
    $missing = $service->forUser($user, true);
    test($missing['company_codes'] === [] && $missing['authorized_company_codes'] === [], 'missing HR mapping never fabricates PT');

    $scopeController = file_get_contents(__DIR__.'/../app/Http/Controllers/Api/V1/Backoffice/V17CompanyScopeController.php');
    test(str_contains($scopeController, "['authorized_company_codes']"), 'outlet filter uses authorization not global PT list');
    test(!str_contains($scopeController, 'whereNull(\'m.effective_from\')'), 'outlet filter matches HR active mapping semantics');
    echo "V19-HF02 HR OUTLET PT PORTAL REGRESSION: PASS\n";
}
