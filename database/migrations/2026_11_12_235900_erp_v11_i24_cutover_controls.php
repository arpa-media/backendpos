<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_v11_i24_cutover_modules', function (Blueprint $table): void {
            $table->string('module_key', 32)->primary();
            $table->boolean('enabled')->default(false);
            $table->string('changed_by', 100)->nullable();
            $table->string('evidence_sha256', 64)->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
        });
        Schema::create('finance_v11_i24_cutover_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('module_key', 32);
            $table->string('action', 20);
            $table->string('actor', 100);
            $table->string('evidence_sha256', 64)->nullable();
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['module_key','created_at'], 'i24_cutover_events_module_date');
        });
        $modules = \App\Support\ErpV11\I24CutoverPolicy::MODULES;
        foreach ($modules as $module) {
            DB::table('finance_v11_i24_cutover_modules')->insert([
                'module_key'=>$module, 'enabled'=>false,
                'created_at'=>now(), 'updated_at'=>now(),
            ]);
        }
    }

    public function down(): void
    {
        // A down migration could silently remove the kill switch and unlock writes.
        throw new \RuntimeException('I24 migration is intentionally irreversible. Disable all modules; retain audit records.');
    }
};
