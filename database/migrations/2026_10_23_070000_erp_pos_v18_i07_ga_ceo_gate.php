<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
return new class extends Migration {
    public function up(): void {
        if (!Schema::hasTable('pur_v18_ga_request_reviews')) Schema::create('pur_v18_ga_request_reviews', function(Blueprint $t):void {
            $t->ulid('id')->primary();
            $t->foreignUlid('fund_request_id')->unique()->constrained('pur_fund_requests')->restrictOnDelete();
            $t->string('stage', 40)->index();
            $t->foreignUlid('ceo_approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('ceo_approved_at')->nullable();
            $t->foreignUlid('ga_reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('ga_reviewed_at')->nullable();
            $t->foreignUlid('costing_category_id')->nullable()->constrained('ga_costing_categories')->nullOnDelete();
            $t->string('category_code_snapshot',60)->nullable(); $t->string('category_name_snapshot',180)->nullable();
            $t->string('vendor_name',200)->nullable(); $t->decimal('unit_price_quote',20,2)->nullable();
            $t->string('linked_kind',20)->nullable(); $t->ulid('linked_id')->nullable();
            $t->string('linked_code_snapshot',100)->nullable(); $t->string('linked_name_snapshot',200)->nullable();
            $t->text('review_notes')->nullable(); $t->timestamps();
        });
        $permissionTable = config('permission.table_names.permissions', 'permissions');
        if (Schema::hasTable($permissionTable)) foreach (['purchasing.fund_request.approve_ceo','purchasing.fund_request.review_ga'] as $name) DB::table($permissionTable)->insertOrIgnore(['name'=>$name,'guard_name'=>'web','created_at'=>now(),'updated_at'=>now()]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void { /* Non-destructive audit records. */ }
};
