<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

return new class extends Migration {
    public function up(): void
    {
        foreach (['users', 'access_portals', 'access_menus', 'finance_v11_company_coas',
            'finance_treasury_transactions', 'finance_general_postings',
            'finance_general_posting_journals', 'finance_journal_entries',
            'finance_journal_entry_lines', 'finance_chart_of_accounts',
            'finance_v11_i10_coa_gl_bridges', 'finance_v1_i06_period_controls'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I15 requires '.$table);
        }
        // Complete catalog/collision preflight BEFORE even creating sidecar tables.
        $portal = DB::table('access_portals')->where('code', 'bank')->where('is_active', true)->first(['id']);
        if (!$portal) throw new RuntimeException('I15 Cash & Bank Access Matrix portal missing.');
        foreach (['incoming', 'outgoing'] as $direction) {
            $code = 'bank-i15-'.$direction.'-invoice';
            $path = '/bank/'.$direction.'-invoices';
            $permission = 'finance.invoice.'.$direction.'.view';
            $collision = DB::table('access_menus')->where('code', $code)->first();
            if ($collision && ((string) $collision->portal_id !== (string) $portal->id
                || (string) $collision->path !== $path
                || (string) $collision->permission_view !== $permission)) {
                throw new RuntimeException('I15 conflicting Access Matrix menu '.$code);
            }
            if (DB::table('access_menus')->where('portal_id', $portal->id)
                ->where('path', $path)->where('code', '!=', $code)->exists()) {
                throw new RuntimeException('I15 Matrix path collision: '.$path);
            }
        }
        if (!Schema::hasTable('finance_i15_invoices')) {
            Schema::create('finance_i15_invoices', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16)->index();
                $t->char('outlet_id', 26)->nullable()->index();
                $t->string('direction', 10)->index();
                $t->string('invoice_number', 100);
                $t->string('counterparty_name', 180);
                $t->date('invoice_date');
                $t->date('due_date')->index();
                $t->unsignedSmallInteger('payment_terms_days')->default(0);
                $t->string('currency_code', 3)->default('IDR');
                $t->char('ap_ar_coa_id', 26)->nullable();
                $t->char('base_coa_id', 26)->nullable();
                $t->char('tax_coa_id', 26)->nullable();
                $t->char('withholding_coa_id', 26)->nullable();
                $t->char('recognition_gp_id', 26)->nullable()->index();
                $t->string('evidence_reference', 160)->nullable();
                $t->decimal('subtotal', 20, 2);
                $t->decimal('discount_amount', 20, 2)->default(0);
                $t->decimal('tax_amount', 20, 2)->default(0);
                $t->decimal('withholding_amount', 20, 2)->default(0);
                $t->decimal('total_amount', 20, 2);
                $t->text('notes')->nullable();
                $t->string('status', 16)->default('DRAFT')->index();
                $t->char('created_by_user_id', 26);
                $t->char('issued_by_user_id', 26)->nullable();
                $t->timestamp('issued_at')->nullable();
                $t->timestamps();
                $t->unique(['company_code', 'direction', 'invoice_number'], 'ra_i15_invoice_unique_pt_dir');
                $t->index(['company_code', 'direction', 'status', 'due_date'], 'ra_i15_invoice_aging_idx');
            });
        }
        if (!Schema::hasTable('finance_i15_invoice_lines')) {
            Schema::create('finance_i15_invoice_lines', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('invoice_id', 26)->index();
                $t->unsignedSmallInteger('line_no');
                $t->string('description', 220);
                $t->decimal('quantity', 14, 3);
                $t->decimal('unit_price', 20, 2);
                $t->decimal('line_subtotal', 20, 2);
                $t->timestamps();
                $t->unique(['invoice_id', 'line_no'], 'ra_i15_invoice_line_unique');
            });
        }
        if (!Schema::hasTable('finance_i15_invoice_payments')) {
            Schema::create('finance_i15_invoice_payments', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('invoice_id', 26)->index();
                $t->char('treasury_transaction_id', 26)->unique();
                $t->decimal('amount', 20, 2);
                $t->char('linked_by_user_id', 26);
                $t->timestamp('created_at');
            });
        }

        foreach (['incoming' => 'Incoming Invoice', 'outgoing' => 'Outgoing Invoice'] as $direction => $label) {
            $code = 'bank-i15-'.$direction.'-invoice';
            $path = '/bank/'.$direction.'-invoices';
            $perm = 'finance.invoice.'.$direction.'.';
            foreach (['view', 'create', 'update'] as $action) {
                Permission::findOrCreate($perm.$action, 'web');
            }
            $existing = DB::table('access_menus')->where('code', $code)->first();
            if ($existing && ((string) $existing->portal_id !== (string) $portal->id
                || (string) $existing->path !== $path
                || (string) $existing->permission_view !== $perm.'view')) {
                throw new RuntimeException('I15 conflicting Access Matrix menu '.$code);
            }
            if (!$existing) {
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'portal_id' => $portal->id,
                    'code' => $code, 'name' => $label, 'path' => $path,
                    'sort_order' => $direction === 'incoming' ? 175 : 176,
                    'permission_view' => $perm.'view', 'permission_create' => $perm.'create',
                    'permission_update' => $perm.'update', 'permission_delete' => null,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        // NEVER auto-grant a Spatie role or Access Matrix role/menu pivot.
    }

    public function down(): void
    {
        throw new RuntimeException('I15 invoices, payment links and Matrix grants are financial records; forward-only migration.');
    }
};
