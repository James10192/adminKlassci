<?php
use App\Models\User;
use App\Services\Saas\DemoInvitation;
use App\Services\Saas\DemoScheduling;
use App\Services\Saas\AcquisitionOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function(){
    $this->travelTo(\Carbon\Carbon::parse('2026-12-11 10:00:00','UTC'));
    config(['acquisition.public_booking_enabled'=>true,'acquisition.booking_origin'=>'https://booking.example.com','acquisition.notifications_enabled'=>true,'services.mailpulse'=>['enabled'=>true,'base_url'=>'https://mailpulse.example','api_key'=>'test-secret','timeout'=>2]]);
    Http::preventStrayRequests();
});
function invitationUser(string $role):User{return User::create(['name'=>'Fixture','email'=>Str::uuid().'@example.invalid','password'=>'fictional-password','role'=>$role,'is_active'=>true]);}
function invitationFixture():array{
    $admin=invitationUser('super_admin');$sales=invitationUser('sales');
    $id=(string)Str::uuid();
    DB::table('acquisition_leads')->insert(['id'=>$id,'request_key'=>(string)Str::uuid(),'payload_digest'=>str_repeat('a',64),'product'=>'college','status'=>'contacted','assigned_to'=>$sales->id,'contact_payload'=>Crypt::encryptString(json_encode(['email'=>'lead@example.com','locale'=>'fr','consent'=>true])),'created_at'=>now(),'updated_at'=>now()]);
    $slot=app(DemoScheduling::class)->publish($admin,$sales->id,'2026-12-12 09:00');
    app(DemoInvitation::class)->issue($sales,$id,0);
    $row=DB::table('acquisition_demo_invitations')->where('lead_id',$id)->first();
    return [$id,$sales,$admin,$slot,Crypt::decryptString($row->secret_cipher)];
}
it('sends a one-time invitation without exposing the token in the CRM or database plaintext',function(){
    [$id,$sales,$admin,$slot,$token]=invitationFixture();
    $row=DB::table('acquisition_demo_invitations')->first();
    expect($row->token_hash)->toBe(hash('sha256',$token))->and($row->secret_cipher)->not->toContain($token);
    Http::fake(['https://mailpulse.example/*'=>Http::response(['message'=>['id'=>'msg-invite','status'=>'queued']],202)]);
    app(AcquisitionOutbox::class)->dispatch();
    expect(DB::table('acquisition_demo_invitations')->first()->secret_cipher)->toBeNull();
    Http::assertSent(fn($r)=>str_contains($r['content']['text'],'https://booking.example.com/reservation-demonstration#'.$token));
    expect(array_keys(app(DemoInvitation::class)->slots($token)))->toBe([$slot]);
});
it('lists only published owner slots and consumes the token only after booking',function(){
    [$id,$sales,$admin,$slot,$token]=invitationFixture();
    $foreign=app(DemoScheduling::class)->publish($admin,invitationUser('sales')->id,'2026-12-12 09:00');
    $far=app(DemoScheduling::class)->publish($admin,$sales->id,'2027-01-20 09:00');
    $this->get('/reservation-demonstration')->assertOk()->assertHeader('Referrer-Policy','no-referrer')->assertHeader('X-Robots-Tag','noindex, nofollow, noarchive');
    $this->post('/reservation-demonstration',['operation'=>'slots','token'=>$token])->assertOk()->assertSee($slot)->assertDontSee($foreign)->assertDontSee($far);
    foreach([$foreign,$far] as $bad) $this->post('/reservation-demonstration',['operation'=>'book','token'=>$token,'slot'=>$bad])->assertUnprocessable();
    $this->post('/reservation-demonstration',['operation'=>'book','token'=>$token,'slot'=>$slot])->assertOk()->assertSee('Rendez-vous enregistré');
    expect(DB::table('acquisition_demo_slots')->where('id',$slot)->value('lead_id'))->toBe($id);
    expect(DB::table('acquisition_demo_events')->where('action','booked')->first()->actor_id)->toBeNull();
    $this->post('/reservation-demonstration',['operation'=>'book','token'=>$token,'slot'=>$slot])->assertUnprocessable();
    expect(DB::table('acquisition_demo_events')->where('action','booked')->count())->toBe(1);
});
it('rejects expired, replaced and reassigned invitations',function(){
    [$id,$sales,$admin,$slot,$token]=invitationFixture();
    $d=app(DemoInvitation::class);
    expect(fn()=>$d->issue($sales,$id,0))->toThrow(ValidationException::class);
    $this->travel(6)->minutes();$d->issue($sales,$id,0);
    expect(fn()=>$d->slots($token))->toThrow(ValidationException::class);
    $new=Crypt::decryptString(DB::table('acquisition_demo_invitations')->first()->secret_cipher);
    DB::table('acquisition_leads')->where('id',$id)->update(['revision'=>1]);
    expect(fn()=>$d->slots($new))->toThrow(ValidationException::class);
    $this->travel(6)->minutes();$d->issue($sales,$id,1);
    $new=Crypt::decryptString(DB::table('acquisition_demo_invitations')->first()->secret_cipher);
    $this->travel(49)->hours();expect(fn()=>$d->slots($new))->toThrow(ValidationException::class);
});
it('fails closed on disabled configuration and invalid invitation',function(){
    [$id,$sales,$admin,$slot,$token]=invitationFixture();
    $this->post('/reservation-demonstration',['operation'=>'slots','token'=>str_repeat('a',64)])->assertUnprocessable();
    config(['acquisition.public_booking_enabled'=>false]);
    $this->get('/reservation-demonstration')->assertStatus(503);
    $this->post('/reservation-demonstration',['operation'=>'book','token'=>$token,'slot'=>$slot])->assertStatus(503);
    expect(DB::table('acquisition_demo_events')->where('action','booked')->count())->toBe(0);
});
