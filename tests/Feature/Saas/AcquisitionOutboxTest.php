<?php
use App\Models\User;
use App\Services\Saas\AcquisitionOutbox;
use App\Services\Saas\DemoScheduling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Http\Client\Request;

beforeEach(function(){
    $this->travelTo(\Carbon\Carbon::parse('2026-12-11 10:00:00','UTC'));
    config(['acquisition.enabled'=>true,'acquisition.token'=>str_repeat('x',40),'acquisition.notifications_enabled'=>true,'services.mailpulse'=>['enabled'=>true,'base_url'=>'https://mailpulse.example','api_key'=>'test-secret','timeout'=>2]]);
    Http::preventStrayRequests();
});
function outboxLead():string{
    $body=['product'=>'college','school'=>'Fictional school','name'=>'Fictional person','email'=>'lead@example.com','role'=>'direction','size'=>'101-500','needs'=>['finance'],'locale'=>'en','consent'=>true];
    $key=(string)Str::uuid();
    $headers=['Authorization'=>'Bearer '.str_repeat('x',40),'Idempotency-Key'=>$key];
    $response=test()->postJson('/api/v1/acquisition/leads',$body,$headers)->assertCreated();
    test()->postJson('/api/v1/acquisition/leads',$body,$headers)->assertOk();
    return $response->json('id');
}
function outboxOwner(string $role):User {
    return User::create(['name'=>'Fictional operator','email'=>Str::uuid().'@example.invalid','password'=>'fictional-password','role'=>$role,'is_active'=>true]);
}
function outboxBooked():array{
    $id=outboxLead();$admin=outboxOwner('super_admin');$sales=outboxOwner('sales');
    DB::table('acquisition_leads')->where('id',$id)->update(['assigned_to'=>$sales->id,'status'=>'contacted']);
    $s=app(DemoScheduling::class);$slot=$s->publish($admin,$sales->id,'2026-12-13 09:00');
    $s->book($sales,$id,0,$slot);return [$id,$sales,$slot];
}
it('creates one notification atomically and submits it once using stable MailPulse key',function(){
    $id=outboxLead();
    expect(DB::table('acquisition_outbox')->count())->toBe(1);
    Http::fake(['https://mailpulse.example/api/v1/messages'=>Http::response(['message'=>['id'=>'msg-1','status'=>'queued']],202)]);
    $outbox=app(AcquisitionOutbox::class);expect($outbox->dispatch())->toBe(1)->and($outbox->dispatch())->toBe(0);
    Http::assertSent(fn(Request $r)=>$r->hasHeader('Idempotency-Key','klassci-acq:request:'.$id)&&$r['recipient']['value']==='lead@example.com'&&str_contains($r['content']['text'],'No appointment is booked yet'));
    Http::assertSentCount(1);
    expect(DB::table('acquisition_outbox')->first()->state)->toBe('submitted');
});
it('never sends with either flag off and does not backfill historical requests',function(){
    config(['acquisition.notifications_enabled'=>false]);outboxLead();
    expect(DB::table('acquisition_outbox')->count())->toBe(0);
    config(['acquisition.notifications_enabled'=>true,'services.mailpulse.enabled'=>false]);outboxLead();
    expect(app(AcquisitionOutbox::class)->dispatch())->toBe(0);
    Http::assertNothingSent();
});
it('retries transient failures with same key and expires late notifications',function(){
    $id=outboxLead();
    Http::fake(['https://mailpulse.example/api/v1/messages'=>Http::sequence()->push([],503)->push(['message'=>['id'=>'msg-2','status'=>'sent']],202)]);
    $o=app(AcquisitionOutbox::class);$o->dispatch();
    expect(DB::table('acquisition_outbox')->first()->state)->toBe('pending')->and($o->dispatch())->toBe(0);
    $this->travel(3)->minutes();$o->dispatch();
    expect(DB::table('acquisition_outbox')->first()->attempts)->toBe(2);
    Http::assertSentCount(2);
    foreach(Http::recorded() as [$request,$response])expect($request->header('Idempotency-Key')[0])->toBe('klassci-acq:request:'.$id);
    outboxLead();$this->travel(25)->hours();$o->dispatch();Http::assertSentCount(2);
    expect(DB::table('acquisition_outbox')->where('state','expired')->count())->toBe(1);
});
it('suppresses obsolete booking and reminder after cancellation',function(){
    [$id,$sales,$slot]=outboxBooked();
    expect(DB::table('acquisition_outbox')->count())->toBe(3);
    app(DemoScheduling::class)->resolve($sales,$id,1,$slot,'cancelled');
    Http::fake(['https://mailpulse.example/api/v1/messages'=>Http::response(['message'=>['id'=>'msg-3','status'=>'queued']],202)]);
    $o=app(AcquisitionOutbox::class);$o->dispatch();
    expect(DB::table('acquisition_outbox')->where('kind','booked')->value('state'))->toBe('skipped');
    expect(DB::table('acquisition_outbox')->where('kind','cancelled')->value('state'))->toBe('submitted');
    $this->travelTo(\Carbon\Carbon::parse('2026-12-12 09:00:00','UTC'));$o->dispatch();
    expect(DB::table('acquisition_outbox')->where('kind','reminder')->value('state'))->toBe('skipped');
    Http::assertSentCount(2);
});
it('refuses transport without stored transactional consent',function(){
    $id=outboxLead();
    DB::table('acquisition_leads')->where('id',$id)->update(['contact_payload'=>Crypt::encryptString(json_encode(['email'=>'lead@example.com','locale'=>'en','consent'=>false]))]);
    app(AcquisitionOutbox::class)->dispatch();
    expect(DB::table('acquisition_outbox')->first()->state)->toBe('skipped');
    Http::assertNothingSent();
});
