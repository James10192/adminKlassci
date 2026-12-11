<?php
use App\Filament\Resources\AcquisitionLeadResource;
use App\Models\AcquisitionLead;
use App\Models\User;
use App\Services\Saas\AcquisitionWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function acquisitionOperator(string $role='super_admin',bool $active=true):User {
    return User::create(['name'=>'Test operator','email'=>Str::uuid().'@example.invalid','password'=>'fictional-test-password','role'=>$role,'is_active'=>$active]);
}
function acquisitionWorkspaceLead():AcquisitionLead {
    $id=(string)Str::uuid();
    DB::table('acquisition_leads')->insert(['id'=>$id,'request_key'=>(string)Str::uuid(),'payload_digest'=>str_repeat('a',64),'product'=>'college','status'=>'requested','contact_payload'=>Crypt::encryptString(json_encode(['school'=>'École fictive','email'=>'lead@example.invalid','name'=>'Test','role'=>'direction','size'=>'101-500','needs'=>['finance'],'locale'=>'fr'])),'created_at'=>now(),'updated_at'=>now()]);
    return AcquisitionLead::findOrFail($id);
}
it('restricts the workspace and decrypts only for authorised staff',function(){
    $lead=acquisitionWorkspaceLead();
    $support=acquisitionOperator('support');
    $billing=acquisitionOperator('billing');
    $inactive=acquisitionOperator('super_admin',false);
    $workflow=app(AcquisitionWorkflow::class);
    foreach([$support,$billing,$inactive] as $actor){
        expect(fn()=>$workflow->details($actor,$lead->id))->toThrow(AuthorizationException::class);
        expect(fn()=>$workflow->assign($actor,$lead->id,0,$actor->id))->toThrow(AuthorizationException::class);
    }
    $admin=acquisitionOperator();
    expect($workflow->details($admin,$lead->id)['email'])->toBe('lead@example.invalid');
    expect($lead->toArray())->not->toHaveKey('contact_payload')->not->toHaveKey('request_key')->not->toHaveKey('payload_digest');
    $this->actingAs($support);
    expect(AcquisitionLeadResource::canViewAny())->toBeFalse();
    $this->actingAs($admin);
    expect(AcquisitionLeadResource::canViewAny())->toBeTrue();
    expect(AcquisitionLeadResource::getEloquentQuery()->first()->getAttributes())->not->toHaveKey('contact_payload');
    $this->get('/admin/prospects')->assertOk()->assertDontSee('lead@example.invalid');
});
it('denies direct route access to support in a separate request',function(){
    $this->actingAs(acquisitionOperator('support'));
    $this->get('/admin/prospects')->assertForbidden();
});
it('assigns then advances in order and records each revision',function(){
    $lead=acquisitionWorkspaceLead();$admin=acquisitionOperator();$owner=acquisitionOperator();
    $workflow=app(AcquisitionWorkflow::class);
    expect(fn()=>$workflow->transition($admin,$lead->id,0,'contacted'))->toThrow(ValidationException::class);
    $workflow->assign($admin,$lead->id,0,$owner->id);
    expect($lead->fresh()->assigned_to)->toBe($owner->id);
    expect(fn()=>$workflow->transition($admin,$lead->id,0,'contacted'))->toThrow(ValidationException::class);
    expect(fn()=>$workflow->transition($admin,$lead->id,1,'qualified'))->toThrow(ValidationException::class);
    $workflow->transition($admin,$lead->id,1,'contacted');
    $workflow->transition($admin,$lead->id,2,'qualified');
    $workflow->transition($admin,$lead->id,3,'closed_lost');
    expect($lead->fresh()->revision)->toBe(4)->and($lead->fresh()->status)->toBe('closed_lost');
    expect(DB::table('acquisition_lead_events')->where('lead_id',$lead->id)->orderBy('revision')->pluck('action')->all())->toBe(['assigned','status_changed','status_changed','status_changed']);
    expect(fn()=>$workflow->transition($admin,$lead->id,4,'requested'))->toThrow(ValidationException::class);
    expect(fn()=>$workflow->assign($admin,$lead->id,4,$admin->id))->toThrow(ValidationException::class);
});
it('rejects ineligible owners and inactive owners before progression',function(){
    $lead=acquisitionWorkspaceLead();$admin=acquisitionOperator();$workflow=app(AcquisitionWorkflow::class);
    foreach([acquisitionOperator('support'),acquisitionOperator('super_admin',false)] as $owner){
        expect(fn()=>$workflow->assign($admin,$lead->id,0,$owner->id))->toThrow(ValidationException::class);
    }
    $owner=acquisitionOperator();$workflow->assign($admin,$lead->id,0,$owner->id);
    $owner->update(['is_active'=>false]);
    expect(fn()=>$workflow->transition($admin,$lead->id,1,'contacted'))->toThrow(ValidationException::class);
    expect($lead->fresh()->revision)->toBe(1);
});
