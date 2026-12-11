<?php
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

function acquisitionPayload(): array {
    return ['product'=>'grande-ecole','school'=>'École fictive','name'=>'Contact fictif','email'=>'test@example.com','role'=>'direction','size'=>'101-500','needs'=>['finance','scolarite'],'locale'=>'fr','consent'=>true];
}
beforeEach(function () {
    config(['acquisition.enabled'=>true,'acquisition.token'=>str_repeat('x',40)]);
});
it('refuses disabled service and wrong credential',function(){
    $this->postJson('/api/v1/acquisition/leads',acquisitionPayload())->assertUnauthorized();
    config(['acquisition.enabled'=>false]);
    $this->withToken(str_repeat('x',40))->postJson('/api/v1/acquisition/leads',acquisitionPayload())->assertStatus(503);
    expect(DB::table('acquisition_leads')->count())->toBe(0);
});
it('stores encrypted contact once and replays the same reference',function(){
    $key=(string)Str::uuid();
    $headers=['Authorization'=>'Bearer '.str_repeat('x',40),'Idempotency-Key'=>$key];
    $first=$this->postJson('/api/v1/acquisition/leads',acquisitionPayload(),$headers)->assertCreated()->json('id');
    $this->postJson('/api/v1/acquisition/leads',acquisitionPayload(),$headers)->assertOk()->assertJson(['id'=>$first,'status'=>'requested']);
    $row=DB::table('acquisition_leads')->first();
    expect(DB::table('acquisition_leads')->count())->toBe(1)
        ->and($row->contact_payload)->not->toContain('test@example.com')
        ->and(json_decode(Crypt::decryptString($row->contact_payload),true)['email'])->toBe('test@example.com');
    $this->postJson('/api/v1/acquisition/leads',[...acquisitionPayload(),'school'=>'Different'], $headers)->assertConflict();
    expect(DB::table('acquisition_leads')->count())->toBe(1);
});
it('rejects malformed keys products and absent consent',function(){
    $headers=['Authorization'=>'Bearer '.str_repeat('x',40),'Idempotency-Key'=>(string)Str::uuid()];
    $this->postJson('/api/v1/acquisition/leads',[...acquisitionPayload(),'consent'=>false],$headers)->assertUnprocessable();
    $this->postJson('/api/v1/acquisition/leads',[...acquisitionPayload(),'product'=>'invalid'],$headers)->assertUnprocessable();
    $this->postJson('/api/v1/acquisition/leads',acquisitionPayload(),['Authorization'=>'Bearer '.str_repeat('x',40)])->assertUnprocessable();
    expect(DB::table('acquisition_leads')->count())->toBe(0);
});
