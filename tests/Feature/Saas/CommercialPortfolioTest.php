<?php
use App\Filament\Resources\AcquisitionLeadResource;
use App\Models\AcquisitionLead;
use App\Models\User;
use App\Services\Saas\AcquisitionWorkflow;
use App\Domain\Cli\CapacitesCli;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function portfolioUser(string $role='sales'):User {
    return User::create(['name'=>'Fictitious operator','email'=>Str::uuid().'@example.invalid','password'=>'fictional-test-password','role'=>$role,'is_active'=>true]);
}
function portfolioLead(?User $owner=null):AcquisitionLead {
    $id=(string)Str::uuid();
    DB::table('acquisition_leads')->insert(['id'=>$id,'request_key'=>(string)Str::uuid(),'payload_digest'=>str_repeat('a',64),'product'=>'college','status'=>'requested','assigned_to'=>$owner?->id,'contact_payload'=>Crypt::encryptString(json_encode(['school'=>'Test school','email'=>'fictional@example.invalid','name'=>'Test'])),'created_at'=>now(),'updated_at'=>now()]);
    return AcquisitionLead::findOrFail($id);
}
it('exposes only the commercial resource in its own panel and denies master and CLI access',function(){
    $sales=portfolioUser();
    expect($sales->canAccessPanel(Filament::getPanel('commercial')))->toBeTrue()
        ->and($sales->canAccessPanel(Filament::getPanel('admin')))->toBeFalse()
        ->and(Filament::getPanel('commercial')->getResources())->toBe([AcquisitionLeadResource::class])
        ->and(CapacitesCli::duRole('sales'))->toBe([]);
    $this->actingAs($sales,'web')->get('/admin/prospects')->assertForbidden();
});
it('isolates scoped rows, details, counts and write actions by owner',function(){
    $sales=portfolioUser();$other=portfolioUser();$admin=portfolioUser('super_admin');
    $mine=portfolioLead($sales);$theirs=portfolioLead($other);$unassigned=portfolioLead();
    $workflow=app(AcquisitionWorkflow::class);
    expect(AcquisitionWorkflow::scope(AcquisitionLead::query(),$sales)->pluck('id')->all())->toBe([$mine->id]);
    expect(AcquisitionWorkflow::scope(AcquisitionLead::query(),$admin)->count())->toBe(3);
    expect($workflow->details($sales,$mine->id)['email'])->toBe('fictional@example.invalid');
    foreach([$theirs,$unassigned] as $lead){
        expect(fn()=>$workflow->details($sales,$lead->id))->toThrow(ModelNotFoundException::class);
        expect(fn()=>$workflow->transition($sales,$lead->id,0,'contacted'))->toThrow(ModelNotFoundException::class);
    }
    expect(fn()=>$workflow->assign($sales,$mine->id,0,$other->id))->toThrow(AuthorizationException::class);
    $workflow->transition($sales,$mine->id,0,'contacted');
    $workflow->assign($admin,$mine->id,1,$other->id);
    expect(fn()=>$workflow->details($sales,$mine->id))->toThrow(ModelNotFoundException::class);
    expect(fn()=>$workflow->transition($sales,$mine->id,2,'qualified'))->toThrow(ModelNotFoundException::class);
    expect($mine->fresh()->revision)->toBe(2);
});
it('renders only assigned records in commercial panel',function(){
    $sales=portfolioUser();$mine=portfolioLead($sales);$other=portfolioLead(portfolioUser());$unassigned=portfolioLead();
    $this->actingAs($sales,'commercial')->get('/commercial/prospects')->assertOk()->assertSee(substr($mine->id,0,12))->assertDontSee(substr($other->id,0,12))->assertDontSee(substr($unassigned->id,0,12))->assertDontSee('fictional@example.invalid');
});
it('denies inactive commercial accounts',function(){
    $sales=portfolioUser();$lead=portfolioLead($sales);$sales->update(['is_active'=>false]);
    expect($sales->canAccessPanel(Filament::getPanel('commercial')))->toBeFalse();
    expect(AcquisitionWorkflow::scope(AcquisitionLead::query(),$sales)->count())->toBe(0);
    expect(fn()=>app(AcquisitionWorkflow::class)->details($sales,$lead->id))->toThrow(AuthorizationException::class);
});

it('checks actual Filament table actions for the commercial portfolio',function(){
    $sales=portfolioUser();$mine=portfolioLead($sales);$theirs=portfolioLead(portfolioUser());
    Filament::setCurrentPanel(Filament::getPanel('commercial'));
    $this->actingAs($sales,'commercial');
    \Livewire\Livewire::test(\App\Filament\Resources\AcquisitionLeadResource\Pages\ListAcquisitionLeads::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs])
        ->assertTableActionHidden('assign',$mine)
        ->callTableAction('advance',$mine,data:['status'=>'contacted','revision'=>0])
        ->assertHasNoTableActionErrors();
    expect($mine->fresh()->status)->toBe('contacted')
        ->and($theirs->fresh()->status)->toBe('requested');
});
