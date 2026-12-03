<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('finance_overhandle_reports')) {
            throw new \RuntimeException('Jalankan migrasi Finance Iterasi 04 sebelum I16.');
        }
        if (! Schema::hasColumn('finance_overhandle_reports', 'report_name')) {
            Schema::table('finance_overhandle_reports', function (Blueprint $table): void {
                $table->string('report_name', 120)->nullable();
            });
        }
        // Only backfill the NEW title column. Never rewrite legacy shift_type/financial values.
        foreach (['opening' => 'Report 1', 'over' => 'Report 2', 'closing' => 'Report 4',
                  'report_1' => 'Report 1', 'report_2' => 'Report 2',
                  'report_3' => 'Report 3', 'report_4' => 'Report 4'] as $key => $label) {
            DB::table('finance_overhandle_reports')
                ->where('shift_type', $key)
                ->where(function ($q): void { $q->whereNull('report_name')->orWhere('report_name', ''); })
                ->update(['report_name' => $label]);
        }
    }

    public function down(): void
    {
        // A conservative rollback keeps the report names and historical records intact.
        // Do not drop this column if subsequent app deployments have started using it.
    }
};
