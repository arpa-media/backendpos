<?php

namespace App\Support\ErpV11;

/**
 * ERP V11 I24 production cutover policy.
 * Pure route classification: no DB, no write, no authorization grants.
 * GET/HEAD/OPTIONS and explicitly known preview POSTs are always read-only.
 */
final class I24CutoverPolicy
{
    public const MODULES = [
        'general_posting','sales_recon','settlement','payroll',
        'fund_expense','intercompany','outlet_shopping','hpp','petty_cash','manual_journal',
    ];

    /** @return array{module:string,general_posting:bool,posting_id:?string}|null */
    public static function mutation(string $method, string $path): ?array
    {
        $method = strtoupper($method);
        $path = trim($path, '/');
        if (in_array($method, ['GET','HEAD','OPTIONS'],true)) return null;
        if (!in_array($method,['POST','PUT','PATCH','DELETE'],true)) return null;
        if (!str_starts_with($path,'api/v1/finance/')) return null;

        $routes = [
            'api/v1/finance/settlements/v11' => 'settlement',
            'api/v1/finance/payroll-posting/v11' => 'payroll',
            'api/v1/finance/fund-expense/v11' => 'fund_expense',
            'api/v1/finance/stock-request/v11' => 'intercompany',
            'api/v1/finance/outlet-shopping/v11' => 'outlet_shopping',
            'api/v1/finance/hpp-posting/v11' => 'hpp',
            'api/v1/finance/petty-cash/v11' => 'petty_cash',
            'api/v1/finance/manual-journal/v11' => 'manual_journal',
            'api/v1/finance/v11-general-posting' => 'general_posting',
        ];
        foreach ($routes as $prefix => $module) {
            if ($path !== $prefix && !str_starts_with($path, $prefix.'/')) continue;
            $tail = ltrim(substr($path, strlen($prefix)), '/');
            // Explicit POST previews only; never use generic "contains preview" matching.
            if ($method === 'POST' && $tail === 'preview'
                && in_array($module,['settlement','outlet_shopping','hpp','petty_cash','manual_journal','general_posting'],true)) return null;
            $id = null;
            if ($module === 'general_posting' && preg_match('~^([^/]+)(?:/(?:lines|post|unpost))?$~',$tail,$m)
                && $m[1] !== 'preview' && $m[1] !== 'stage') $id = $m[1];
            return ['module'=>$module,'general_posting'=>$module==='general_posting' ? false : true,'posting_id'=>$id];
        }

        if (preg_match('~^api/v1/finance/reconciliations/[^/]+/v11-(stage|preview)$~',$path,$m))
            return $m[1]==='preview'?null:['module'=>'sales_recon','general_posting'=>true,'posting_id'=>null];

        // Legacy General Posting routes can edit/post ERP11 drafts.
        // Middleware must look up source_key (and only then block ERP11, not legacy).
        if (preg_match('~^api/v1/finance/general-posting/([^/]+)(?:/(post|reopen|refresh|correction))?$~',$path,$m)) {
            if (!in_array($method,['POST','PUT','PATCH','DELETE'],true)) return null;
            if ($m[1]==='reconcile-historical') return null;
            return ['module'=>'_legacy_gp','general_posting'=>false,'posting_id'=>$m[1]];
        }
        return null;
    }

    public static function moduleFromSource(?string $identity): ?string
    {
        $identity = strtoupper((string)$identity);
        if (str_starts_with($identity,'I11:')) return 'sales_recon';
        if (str_starts_with($identity,'I12:')) return 'settlement';
        if (str_starts_with($identity,'HR-ACC:') || str_starts_with($identity,'HR-PAY:')) return 'payroll';
        if (str_starts_with($identity,'PRV2-I14:')) return 'fund_expense';
        if (str_starts_with($identity,'I15:')) return 'intercompany';
        if (str_starts_with($identity,'I16:')) return 'outlet_shopping';
        if (str_starts_with($identity,'I17:')) return 'hpp';
        if (str_starts_with($identity,'I18:')) return 'petty_cash';
        if (str_starts_with($identity,'I19:')) return 'manual_journal';
        return null;
    }

    public static function moduleEnabled(string $module, array $flags): bool
    {
        return in_array($module, self::MODULES, true) && ($flags[$module] ?? false) === true;
    }
}
