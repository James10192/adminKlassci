<?php
use App\Models\AcquisitionDemoSlot;
use App\Services\Saas\DemoScheduling;
use App\Services\Saas\AcquisitionWorkflow;
use App\Models\AcquisitionLead;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

function demoOperator(string $role):User {
    return User::create(['name'=>'Fictional operator','email'=>Str::uuid().'@example.invalid','password'=>'fictional-password','role'=>$role,'is_active'=>true]);
}
function demoLead(User $owner,string $status='contacted'):AcquisitionLead {
    $id=(string)Str::uuid();
    DB::table('acquisition_leads')->insert(['id'=>$id,'request_key'=>(string)Str::uuid(),'payload_digest'=>str_repeat('a',64),'product'=>'college','status'=>$status,'assigned_to'=>$owner->id,'contact_payload'=>Crypt::encryptString('{}'),'created_at'=>now(),'updated_at'=>now()]);
    return AcquisitionLead::findOrFail($id);
}
beforeEach(function(){ $this->travelTo(\Carbon\Carbon::parse('2026-12-11 10:00:00','UTC')); });
it('publishes only explicit future quarter-hour slots for eligible owners',function(){
    $s=app(DemoScheduling::class);$admin=demoOperator('super_admin');$sales=demoOperator('sales');
    expect(fn()=>$s->publish($sales,$sales->id,'2026-12-12 09:00'))->toThrow(AuthorizationException::class);
    foreach(['2026-12-12 09:01','2026-12-10 09:00','2027-03-01 09:00','2026-02-30 09:00'] as $bad){
        expect(fn()=>$s->publish($admin,$sales->id,$bad))->toThrow(ValidationException::class);
    }
    expect(fn()=>$s->publish($admin,demoOperator('support')->id,'2026-12-12 09:00'))->toThrow(ValidationException::class);
    $id=$s->publish($admin,$sales->id,'2026-12-12 09:00');
    expect(fn()=>$s->publish($admin,$sales->id,'2026-12-12 09:00'))->toThrow(ValidationException::class);
    expect($s->label(AcquisitionDemoSlot::findOrFail($id)))->toBe('12/12/2026 09:00 – 09:15');
    $s->withdraw($admin,$id);
    expect(AcquisitionDemoSlot::findOrFail($id)->state)->toBe('withdrawn');
});
it('protects slots and lead ownership and permits only one active booking per lead and slot',function(){
    $s=app(DemoScheduling::class);$admin=demoOperator('super_admin');$sales=demoOperator('sales');$other=demoOperator('sales');
    $lead=demoLead($sales);$second=demoLead($sales);$foreign=demoLead($other);$pending=demoLead($sales,'requested');
    $id=$s->publish($admin,$sales->id,'2026-12-12 09:00');
    $next=$s->publish($admin,$sales->id,'2026-12-12 09:15');
    $outside=$s->publish($admin,$other->id,'2026-12-12 09:00');
    expect(array_keys($s->options($sales,$lead->id)))->toBe([$id,$next]);
    expect(fn()=>$s->options($sales,$foreign->id))->toThrow(ModelNotFoundException::class);
    expect(fn()=>$s->book($sales,$foreign->id,0,$outside))->toThrow(ModelNotFoundException::class);
    expect(fn()=>$s->book($sales,$lead->id,0,$outside))->toThrow(ValidationException::class);
    expect(fn()=>$s->book($sales,$pending->id,0,$id))->toThrow(ValidationException::class);
    $s->book($sales,$lead->id,0,$id);
    expect($lead->fresh()->revision)->toBe(1);
    expect(fn()=>$s->book($sales,$second->id,0,$id))->toThrow(ValidationException::class);
    expect(fn()=>$s->book($sales,$lead->id,1,$next))->toThrow(ValidationException::class);
    expect(fn()=>$s->withdraw($admin,$id))->toThrow(ValidationException::class);
    expect(fn()=>app(AcquisitionWorkflow::class)->assign($admin,$lead->id,1,$other->id))->toThrow(ValidationException::class);
    expect(fn()=>app(AcquisitionWorkflow::class)->transition($sales,$lead->id,1,'closed_lost'))->toThrow(ValidationException::class);
    expect(fn()=>$s->resolve($sales,$lead->id,1,$id,'completed'))->toThrow(ValidationException::class);
    $s->resolve($sales,$lead->id,1,$id,'cancelled');
    expect(AcquisitionDemoSlot::findOrFail($id)->state)->toBe('open');
    $s->book($sales,$second->id,0,$id);
    $this->travelTo(\Carbon\Carbon::parse('2026-12-12 09:15:00','UTC'));
    $s->resolve($sales,$second->id,1,$id,'completed');
    expect(AcquisitionDemoSlot::findOrFail($id)->state)->toBe('closed');
    expect(DB::table('acquisition_demo_events')->where('slot_id',$id)->orderBy('id')->pluck('action')->all())->toBe(['published','booked','cancelled','booked','completed']);
});
it('requires a fresh revision and records no show only after the slot',function(){
    $s=app(DemoScheduling::class);$admin=demoOperator('super_admin');$sales=demoOperator('sales');$lead=demoLead($sales);
    $id=$s->publish($admin,$sales->id,'2026-12-12 09:00');
    $s->book($sales,$lead->id,0,$id);
    expect(fn()=>$s->resolve($sales,$lead->id,0,$id,'cancelled'))->toThrow(ValidationException::class);
    $this->travelTo(\Carbon\Carbon::parse('2026-12-12 09:15:00','UTC'));
    expect(fn()=>$s->resolve($sales,$lead->id,1,$id,'cancelled'))->toThrow(ValidationException::class);
    $s->resolve($sales,$lead->id,1,$id,'no_show');
    expect($lead->fresh()->revision)->toBe(2);
});

it('books and cancels through the actual Filament commercial table actions',function(){
    $s=app(DemoScheduling::class);$admin=demoOperator('super_admin');$sales=demoOperator('sales');$lead=demoLead($sales);
    $slot=$s->publish($admin,$sales->id,'2026-12-12 09:00');
    \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('commercial'));
    $this->actingAs($sales,'commercial');
    $component=\Livewire\Livewire::test(\App\Filament\Resources\AcquisitionLeadResource\Pages\ListAcquisitionLeads::class);
    $component->assertActionHidden('publishDemo')->assertActionHidden('withdrawDemo')
        ->callTableAction('bookDemo',$lead,data:['slot'=>$slot,'revision'=>0])
        ->assertHasNoTableActionErrors();
    expect($lead->fresh()->demoSlot?->id)->toBe($slot);
    $component->callTableAction('resolveDemo',$lead->fresh(),data:['slot'=>$slot,'revision'=>1,'outcome'=>'cancelled'])
        ->assertHasNoTableActionErrors();
    expect($lead->fresh()->demoSlot)->toBeNull();
});
