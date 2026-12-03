<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpPdFixV1\ErpPdFlowV2I12Hf03SemanticCrosswalkService;
use Illuminate\Console\Command;
use Throwable;

final class ErpPdFlowV2I12Hf03SemanticAuditCommand extends Command
{
    protected $signature='erp-pd:v2-i12-hf03-semantic-audit
        {--company= : BKJB or MDMF}
        {--request= : Exact PRv2 request ULID}
        {--role=ALL : ALL|AP_PO|PO_COST_OR_ASSET|BANK_CASH}
        {--search= : Optional 50-character account name/code filter}
        {--limit=12 : Top candidate pairs per selected role (max 30)}
        {--json : JSON output}';
    protected $description='Read-only CoA V11 source versus live legacy GL semantic crosswalk review; never writes I10/GP/GL.';

    public function handle(ErpPdFlowV2I12Hf03SemanticCrosswalkService $service):int
    {
        try {
            $data=$service->cli(strtoupper(trim((string)$this->option('company'))),
                trim((string)$this->option('request')),
                strtoupper(trim((string)$this->option('role'))),
                (int)$this->option('limit'),trim((string)$this->option('search')));
            $this->line(json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('I12-HF03 READ_ONLY SAFE STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
