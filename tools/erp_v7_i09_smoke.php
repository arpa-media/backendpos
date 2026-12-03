<?php

declare(strict_types=1);

namespace Illuminate\Database\Migrations { abstract class Migration {} }
namespace Illuminate\Http { class Request {} }
namespace Illuminate\Support\Facades {
    final class Schema { public static bool $exists=true; public static function hasTable(string $table): bool { return self::$exists && $table === 'access_menus'; } }
    final class DB {
        public static array $calls=[];
        public static function table(string $table): object { return new class($table) {
            private array $codes=[];
            public function __construct(private string $table) {}
            public function whereIn(string $key, array $codes): self { if ($key !== 'code') throw new \RuntimeException('Wrong query column'); $this->codes=$codes;return $this; }
            public function update(array $values): int { \Illuminate\Support\Facades\DB::$calls[]=['table'=>$this->table,'codes'=>$this->codes,'values'=>$values]; return 3; }
        }; }
    }
}
namespace App\Http\Middleware {
    function abort(int $code,string $message): never { throw new \RuntimeException("{$code}:{$message}"); }
}
namespace {
    function now(): string { return '2026-11-10 09:09:00'; }
    $project = dirname(__DIR__,2);
    $migration = require $project.'/backend/database/migrations/2026_11_10_090900_erp_v7_i09_retire_v17_hierarchy_menus.php';
    $checks=0;
    $expect = static function(bool $ok,string $name) use (&$checks): void { $checks++; if (!$ok) throw new \RuntimeException('FAILED '.$name); };
    $expect($migration instanceof \Illuminate\Database\Migrations\Migration, 'migration object');
    $migration->up(); $migration->up();
    foreach (\Illuminate\Support\Facades\DB::$calls as $call) {
       $expect($call['table']==='access_menus', 'only access menus');
       $expect($call['codes']===['v17-chamber-assignment','v17-chamber-approval','v17-executive-hierarchy'], 'exactly three retired codes');
       $expect(($call['values']['is_active']??null)===false, 'disable only');
       $expect(isset($call['values']['updated_at']), 'timestamp updated');
       $expect(!in_array('pur-v2-approval-chamber-operation',$call['codes'],true), 'not v7 menu');
    }
    $expect(count(\Illuminate\Support\Facades\DB::$calls)===2, 'idempotent migration');
    \Illuminate\Support\Facades\Schema::$exists=false;
    try { $migration->up(); throw new \RuntimeException('must fail'); }
    catch (\RuntimeException $error) { $expect(str_contains($error->getMessage(),'access_menus'), 'fail closed absent table'); }
    \Illuminate\Support\Facades\Schema::$exists=true;
    $classPath=$project.'/backend/app/Http/Middleware/ErpV7I09RetiredHierarchyEndpoint.php';
    require $classPath;
    $guard=new \App\Http\Middleware\ErpV7I09RetiredHierarchyEndpoint();
    foreach ([0,1,2] as $attempt) {
      try { $guard->handle(new \Illuminate\Http\Request(), static fn()=>throw new \RuntimeException('bypassed')); throw new \RuntimeException('must block'); }
      catch (\RuntimeException $error) { $expect(str_starts_with($error->getMessage(),'410:'), 'retired endpoint 410'); }
    }
    foreach (['02_chamber_access.php','03_executive_hierarchy.php'] as $route) {
      $source=file_get_contents($project.'/backend/routes/v17_modules/'.$route);
      $expect(str_contains($source,'ErpV7I09RetiredHierarchyEndpoint::class'), 'route middleware '.$route);
    }
    $untouched=file_get_contents($project.'/backend/routes/v17_modules/01_navigation.php');
    $expect(!str_contains($untouched,'ErpV7I09RetiredHierarchyEndpoint'), 'PT navigation not retired');
    $expect(!str_contains(file_get_contents($classPath),'\\App\\Services\\Backoffice\\V17NavigationContextResolver'), 'no PT context changes');
    echo 'ERP V7 I09 PHP smoke: '.$checks." PASS\n";
}
