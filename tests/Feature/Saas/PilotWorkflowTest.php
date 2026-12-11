<?php
use App\Models\User;
use App\Models\AcquisitionPilot;
use App\Services\Saas\PilotWorkflow;
use App\Services\Saas\DemoScheduling;
use App\Services\Saas\AcquisitionWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

beforeEach(function(){
    config(['acquisition.pilots_enabled'=>true]);
    $this->travelTo(\Carbon\Carbon::parse('2026-12-11 10:00:00','UTC'));
});
function pilotUser(string $role):User{return User::create(['name'=>'Fixture','email'=>Str::uuid().'@example.invalid','password'=>'fictional-password','role'=>$role,'is_active'=>true]);}
function pilotFixture(bool $completed=true):array{
    $admin=pilotUser('super_admin');$sales=pilotUser('sales');$id=(string)Str::uuid();
    DB::table('acquisition_leads')->insert(['id'=>$id,'request_key'=>(string)Str::uuid(),'payload_digest'=>str_repeat('a',64),'product'=>'college','status'=>'qualified','assigned_to'=>$sales->id,'contact_payload'=>Crypt::encryptString('{}'),'created_at'=>now(),'updated_at'=>now()]);
    if($completed){
        $s=app(DemoScheduling::class);$slot=$s->publish($admin,$sales->id,'2026-12-11 10:15');
        $s->book($sales,$id,0,$slot);
        test()->travelTo(\Carbon\Carbon::parse('2026-12-11 10:30:00','UTC'));
        $s->resolve($sales,$id,1,$slot,'completed');
    }
    return [$id,$sales,$admin,$completed?2:0];
}
it('requires a completed demonstration and qualified prospect, and prevents duplicate pilot',function(){
    [$id,$sales,$admin,$rev]=pilotFixture(false);
    $p=app(PilotWorkflow::class);
    expect(fn()=>$p->propose($sales,$id,$rev,'active_staff',5,'Scope with no personal data'))->toThrow(ValidationException::class);
    [$id,$sales,$admin,$rev]=pilotFixture();
    $p->propose($sales,$id,$rev,'active_staff',5,'Scope with no personal data');
    expect(fn()=>$p->propose($sales,$id,$rev,'active_staff',5,'Scope with no personal data'))->toThrow(ValidationException::class);
    $row=AcquisitionPilot::where('lead_id',$id)->firstOrFail();
    expect($row->scope_cipher)->not->toContain('Scope with no personal data')->and($row->state)->toBe('proposed');
    expect(fn()=>$p->details(pilotUser('sales'),$id))->toThrow(ModelNotFoundException::class);
    expect(fn()=>$p->approve($sales,$id,0))->toThrow(AuthorizationException::class);
    expect(fn()=>app(AcquisitionWorkflow::class)->transition($sales,$id,$rev,'closed_lost'))->toThrow(ValidationException::class);
});
it('requires independent approval and an attested environment before start',function(){
    [$id,$sales,$admin,$rev]=pilotFixture();$p=app(PilotWorkflow::class);
    $p->propose($admin,$id,$rev,'trained_staff',5,'Scope with no personal data');
    expect(fn()=>$p->approve($admin,$id,0))->toThrow(ValidationException::class);
    $other=pilotUser('super_admin');$p->approve($other,$id,0);
    expect(fn()=>$p->start($other,$id,1,false))->toThrow(ValidationException::class);
    $p->start($other,$id,1,true);
    $row=AcquisitionPilot::where('lead_id',$id)->firstOrFail();
    expect($row->starts_on->toDateString())->toBe('2026-12-11')->and($row->ends_on->toDateString())->toBe('2027-03-11');
});
it('records declared checkpoints and requires a favorable final review without invoicing or provisioning',function(){
    [$id,$sales,$admin,$rev]=pilotFixture();$p=app(PilotWorkflow::class);
    $before=[DB::table('tenants')->count(),DB::table('invoices')->count(),DB::table('saas_product_instances')->count()];
    $p->propose($sales,$id,$rev,'active_staff',5,'Scope with no personal data');
    $p->approve($admin,$id,0);$p->start($admin,$id,1,true);
    expect(fn()=>$p->checkpoint($sales,$id,2,'j7',2,'on_track'))->toThrow(ValidationException::class);
    $this->travel(7)->days();$p->checkpoint($sales,$id,2,'j7',2,'at_risk');
    expect(fn()=>$p->checkpoint($sales,$id,2,'j15',3,'on_track'))->toThrow(ValidationException::class);
    expect(fn()=>$p->checkpoint($sales,$id,3,'j7',3,'on_track'))->toThrow(ValidationException::class);
    expect(fn()=>$p->decide($admin,$id,3,'accepted'))->toThrow(ValidationException::class);
    $this->travelTo(\Carbon\Carbon::parse('2027-03-11 10:00:00','UTC'));
    $p->checkpoint($sales,$id,3,'final',5,'on_track');
    $p->decide($admin,$id,4,'accepted');
    expect($p->details($sales,$id)['state'])->toBe('accepted')->and($p->details($sales,$id)['events'])->toHaveCount(6);
    expect([DB::table('tenants')->count(),DB::table('invoices')->count(),DB::table('saas_product_instances')->count()])->toBe($before);
});
it('permits rejection before starting and prevents changes when feature is disabled',function(){
    [$id,$sales,$admin,$rev]=pilotFixture();$p=app(PilotWorkflow::class);
    $p->propose($sales,$id,$rev,'active_staff',5,'Scope with no personal data');
    config(['acquisition.pilots_enabled'=>false]);
    expect(fn()=>$p->approve($admin,$id,0))->toThrow(ValidationException::class);
    config(['acquisition.pilots_enabled'=>true]);
    $p->decide($admin,$id,0,'declined');
    app(AcquisitionWorkflow::class)->transition($sales,$id,$rev,'closed_lost');
    expect($p->details($sales,$id)['state'])->toBe('declined');
});
