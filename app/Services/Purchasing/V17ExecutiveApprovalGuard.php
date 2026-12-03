<?php

namespace App\Services\Purchasing;

use App\Models\Purchasing\FundRequest;
use App\Models\User;
use App\Services\Security\ErpFixV1I10MatrixAuthority;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fail-closed approval of seven TKJ Chambers.
 * The Warehouse/OUTLET legacy workflows are deliberately outside this guard;
 * they retain their established route while V17 Warehouse policy is separate.
 * No admin/CEO/permission-only shortcut is accepted for governed Chambers.
 */
final class V17ExecutiveApprovalGuard
{
    private const CHAMBERS = ['OPERASIONAL','HUMAN_RESOURCE','FINANCE','GENERAL_AFFAIR','PURCHASING','BRAND','EXECUTIVE'];

    public static function canonicalChamber(?string $value): string
    {
        $code = strtoupper(trim((string)preg_replace('/[^a-zA-Z0-9]+/', '_', (string)$value), '_'));
        return match ($code) {
            'OPERATIONAL','OPERATIONS','OPERASIONAL' => 'OPERASIONAL',
            'HR', 'HUMAN_RESOURCES' => 'HUMAN_RESOURCE',
            'GA', 'GENERAL_AFFAIRS' => 'GENERAL_AFFAIR',
            'PROCUREMENT', 'PURCHASING_PROCUREMENT' => 'PURCHASING',
            default => $code,
        };
    }

    public static function isGovernedChamber(?string $value): bool
    {
        return in_array(self::canonicalChamber($value),self::CHAMBERS,true);
    }

    /** @return array{allowed:bool,reason:?string,context:array<string,mixed>} */
    public function evaluate(User $actor, FundRequest $document): array
    {
        $company=strtoupper(trim((string)$document->company_code));
        $chamber=self::canonicalChamber($document->chamber_code);
        $base=[
            'guard'=>'V17-I03-EXECUTIVE',
            'company_code'=>$company ?: null,'chamber_code'=>$chamber ?: null,
            'document_id'=>(string)$document->id, 'actor_user_id'=>(string)$actor->id,
            'approval_route'=>(string)$document->approval_route,
            'access_level'=>'EXECUTIVE',
            'evaluated_at'=>now('Asia/Makassar')->toIso8601String(),
        ];
        $deny=static fn(string $reason): array=>['allowed'=>false,'reason'=>$reason,'context'=>$base+['decision'=>'DENY']];
        if ((string)$document->approval_route!==FundRequest::APPROVAL_EXECUTIVE || !self::isGovernedChamber($chamber)) {
            return $deny('Approval route/Chamber V17 tidak dikenal.');
        }
        if (!in_array($company,['BKJB','MDMF'],true)) {
            return $deny('PT dokumen tidak valid/ambigu untuk Executive Chamber TKJ. Dokumen lama harus dipetakan ke PT dahulu.');
        }
        foreach (['v17_company_chamber_executives','v17_user_company_memberships',
            'v17_user_company_chambers','access_roles','access_levels'] as $table) {
            if (!Schema::hasTable($table)) { return $deny('Skema Executive I03 belum siap. Jalankan migrate dan audit.'); }
        }
        $matrix = app(ErpFixV1I10MatrixAuthority::class);
        if (!$matrix->hasMatrixPermission($actor, 'v17.chamber_approval.approve')
            || !$matrix->hasMatrixPermission($actor, 'purchasing.fund_request.view')) {
            return $deny('Permission approval V17 dan akses Fund Request belum diberikan di Access Matrix.');
        }
        $today=now('Asia/Makassar')->toDateString();
        $assigned=DB::table('v17_company_chamber_executives as e')
            ->join('v17_user_company_memberships as m', function($j): void {
                $j->on('m.user_id','=','e.user_id')->on('m.company_code','=','e.company_code');
            })
            ->join('v17_user_company_chambers as uc','uc.membership_id','=','m.id')
            ->join('access_roles as r','r.id','=','uc.access_role_id')
            ->join('access_levels as l','l.id','=','uc.access_level_id')
            ->join('users as u','u.id','=','e.user_id')
            ->join('finance_companies as f','f.code','=','e.company_code')
            ->join('v17_chambers as vc','vc.code','=','e.chamber_code')
            ->join('v17_business_group_companies as bc','bc.company_code','=','f.code')
            ->where('e.company_code',$company)->where('e.chamber_code',$chamber)
            ->where('e.user_id',$actor->id)->where('e.is_active',true)
            ->where('m.is_active',true)->where('uc.is_active',true)->where('u.is_active',true)
            ->where('f.is_active',true)->where('vc.is_active',true)->where('bc.group_code','TKJ')
            ->where('uc.chamber_code',$chamber)->where('r.code',$chamber)->where('l.code','EXECUTIVE')
            ->where(fn($q)=>$q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
            ->where(fn($q)=>$q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today))
            ->exists();
        if (!$assigned) {
            return $deny('Hanya Executive Chamber yang aktif pada PT dokumen dan level EXECUTIVE yang dapat menyetujui. CEO tidak otomatis mendapat bypass.');
        }
        return ['allowed'=>true,'reason'=>null,'context'=>$base+['decision'=>'ALLOW','assignment'=>'COMPANY_CHAMBER_EXECUTIVE']];
    }

    /**
     * Authorization-scoped document tuples for request inbox visibility.
     * This never grants visibility without explicit V17 approval AND purchasing view permissions.
     * @return array<int,array{company_code:string,chamber_code:string}>
     */
    public function approvableScopes(User $user): array
    {
        $matrix = app(ErpFixV1I10MatrixAuthority::class);
        if (!$matrix->hasMatrixPermission($user, 'v17.chamber_approval.approve')
            || !$matrix->hasMatrixPermission($user, 'purchasing.fund_request.view')) { return []; }
        if (!Schema::hasTable('v17_company_chamber_executives')) { return []; }
        $today=now('Asia/Makassar')->toDateString();
        return DB::table('v17_company_chamber_executives as e')
            ->join('v17_user_company_memberships as m',function($j):void {
                $j->on('m.user_id','=','e.user_id')->on('m.company_code','=','e.company_code');
            })
            ->join('v17_user_company_chambers as uc','uc.membership_id','=','m.id')
            ->join('access_roles as r','r.id','=','uc.access_role_id')
            ->join('access_levels as l','l.id','=','uc.access_level_id')
            ->join('finance_companies as f','f.code','=','e.company_code')
            ->join('v17_business_group_companies as bc','bc.company_code','=','f.code')
            ->join('v17_chambers as vc','vc.code','=','e.chamber_code')
            ->join('users as u','u.id','=','e.user_id')
            ->where('e.user_id',$user->id)->where('e.is_active',true)->where('m.is_active',true)
            ->where('uc.is_active',true)->where('u.is_active',true)->where('f.is_active',true)
            ->where('bc.group_code','TKJ')->where('vc.is_active',true)
            ->whereIn('e.company_code',['BKJB','MDMF'])
            ->whereColumn('uc.chamber_code','e.chamber_code')->whereColumn('r.code','uc.chamber_code')
            ->where('l.code','EXECUTIVE')
            ->where(fn($q)=>$q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
            ->where(fn($q)=>$q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today))
            ->get(['e.company_code','e.chamber_code'])
            ->map(fn($row)=>['company_code'=>$row->company_code,'chamber_code'=>$row->chamber_code])->all();
    }
}
