<?php

namespace App\Http\Controllers\Api\V1\HumanResource;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\HumanResource\HrRegionService;
use Illuminate\Http\Request;

class HrRegionController extends Controller
{
    public function __construct(private readonly HrRegionService $regions) {}

    public function index(Request $request)
    {
        $this->regions->authorize($request,'view');
        if(!$this->regions->ready()) return ApiResponse::error('Master Wilayah belum dimigrasikan.','SCHEMA_NOT_READY',503);
        $data=$request->validate(['search'=>['nullable','string','max:120']]);
        return ApiResponse::ok(['items'=>$this->regions->list($request,trim((string)($data['search']??'')))]);
    }

    public function lookup(Request $request)
    {
        $this->regions->authorizeLookup($request);
        if(!$this->regions->ready()) return ApiResponse::error('Master Wilayah belum dimigrasikan.','SCHEMA_NOT_READY',503);
        return ApiResponse::ok(['items'=>$this->regions->lookup()]);
    }

    /** Existing Dashboard HR menu governs this read-only panel.
     * It is not a second Access Matrix menu or a grant to edit regions. */
    public function dashboard(Request $request)
    {
        $this->regions->authorizeDashboard($request);
        return ApiResponse::ok($this->regions->dashboard($request));
    }

    public function store(Request $request)
    {
        $this->regions->authorize($request,'create');
        if(!$this->regions->ready()) return ApiResponse::error('Master Wilayah belum dimigrasikan.','SCHEMA_NOT_READY',503);
        $data=$request->validate(['name'=>['required','string','max:120']]);
        return ApiResponse::ok($this->regions->save($data),'Wilayah berhasil ditambahkan.',201);
    }

    public function update(Request $request,string $id)
    {
        $this->regions->authorize($request,'update');
        if(!$this->regions->ready()) return ApiResponse::error('Master Wilayah belum dimigrasikan.','SCHEMA_NOT_READY',503);
        $data=$request->validate(['name'=>['required','string','max:120'],'is_active'=>['sometimes','boolean']]);
        return ApiResponse::ok($this->regions->save($data,$id),'Wilayah berhasil diperbarui.');
    }

    public function destroy(Request $request,string $id)
    {
        $this->regions->authorize($request,'delete');
        if(!$this->regions->ready()) return ApiResponse::error('Master Wilayah belum dimigrasikan.','SCHEMA_NOT_READY',503);
        return ApiResponse::ok($this->regions->deactivate($id),'Wilayah dinonaktifkan. Referensi outlet tetap tersimpan.');
    }
}
