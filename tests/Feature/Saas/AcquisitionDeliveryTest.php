<?php
use App\Services\Saas\AcquisitionDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Http\Client\Request;

beforeEach(function(){
    $this->travelTo(\Carbon\Carbon::parse('2026-12-11 10:00:00','UTC'));
    config(['acquisition.delivery_tracking_enabled'=>true,'acquisition.webhook_secret'=>str_repeat('s',40),'acquisition.mailpulse_organization'=>'org-test','services.mailpulse'=>['enabled'=>true,'base_url'=>'https://mailpulse.example','api_key'=>'test-secret','timeout'=>2]]);
    Http::preventStrayRequests();
});
function deliveryRow():object{
    $id=(string)Str::uuid();
    DB::table('acquisition_leads')->insert(['id'=>$id,'request_key'=>(string)Str::uuid(),'payload_digest'=>str_repeat('a',64),'product'=>'college','status'=>'requested','contact_payload'=>Crypt::encryptString('{}'),'created_at'=>now(),'updated_at'=>now()]);
    $row=DB::table('acquisition_outbox')->insertGetId(['lead_id'=>$id,'event_key'=>'klassci-acq:request:'.$id,'kind'=>'requested','state'=>'submitted','provider_id'=>'msg-'.Str::uuid(),'provider_status'=>'queued','attempts'=>1,'available_at'=>now(),'expires_at'=>now()->addDay(),'submitted_at'=>now(),'next_check_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
    return DB::table('acquisition_outbox')->find($row);
}
function deliveryPayload(object $row,string $status,string $updated='2026-12-11T10:00:00.000Z'):array{
    return ['message'=>['id'=>$row->provider_id,'idempotency_key'=>$row->event_key,'channel'=>'email','direction'=>'outbound','status'=>$status,'updated_at'=>$updated,'recipient'=>['value'=>'private@example.invalid']]];
}
it('reads authoritative status without sending or storing personal payload',function(){
    $row=deliveryRow();$url='https://mailpulse.example/api/v1/messages/'.$row->provider_id;
    Http::fake([$url=>Http::sequence()->push(deliveryPayload($row,'sent'))->push(deliveryPayload($row,'delivered','2026-12-11T10:30:00.000Z'))]);
    $d=app(AcquisitionDelivery::class);expect($d->reconcile())->toBe(1);
    expect(DB::table('acquisition_outbox')->find($row->id)->delivery_status)->toBe('sent');
    expect($d->reconcile())->toBe(0);
    $this->travel(30)->minutes();$d->reconcile();
    $actual=DB::table('acquisition_outbox')->find($row->id);
    expect($actual->delivery_status)->toBe('delivered')->and($actual->next_check_at)->toBeNull()->and($actual->state)->toBe('submitted')->and(json_encode($actual))->not->toContain('private@example.invalid');
    Http::assertSentCount(2);
    Http::assertSent(fn(Request $r)=>$r->method()==='GET'&&$r->url()===$url&&$r->hasHeader('Authorization','Bearer test-secret'));
});
it('rejects wrong message identity and refuses stale status snapshots',function(){
    $row=deliveryRow();$bad=deliveryPayload($row,'delivered');$bad['message']['idempotency_key']='other';
    Http::fake(['https://mailpulse.example/*'=>Http::sequence()->push($bad)->push(deliveryPayload($row,'sent','2026-12-11T10:30:00.000Z'))->push(deliveryPayload($row,'queued','2026-12-11T10:00:00.000Z'))]);
    $d=app(AcquisitionDelivery::class);$d->reconcile();
    expect(DB::table('acquisition_outbox')->find($row->id)->tracking_error)->toBe('identity_mismatch');
    $this->travel(30)->minutes();$d->reconcile();
    $this->travel(30)->minutes();$d->reconcile();
    expect(DB::table('acquisition_outbox')->find($row->id)->delivery_status)->toBe('sent');
});
it('stops at the tracking window and does not call disabled providers',function(){
    $row=deliveryRow();config(['acquisition.delivery_tracking_enabled'=>false]);
    expect(app(AcquisitionDelivery::class)->reconcile())->toBe(0);
    config(['acquisition.delivery_tracking_enabled'=>true]);
    $this->travel(8)->days();app(AcquisitionDelivery::class)->reconcile();
    expect(DB::table('acquisition_outbox')->find($row->id)->tracking_error)->toBe('tracking_window_ended');
    Http::assertNothingSent();
});
it('validates signature and tenant and wakes only a known row without trusting event status',function(){
    $row=deliveryRow();DB::table('acquisition_outbox')->where('id',$row->id)->update(['next_check_at'=>now()->addMinutes(30)]);
    $event=['event_id'=>(string)Str::uuid(),'tenant_id'=>'org-test','type'=>'message.delivered','data'=>deliveryPayload($row,'delivered')];
    $body=json_encode($event);$time=(string)now()->timestamp;
    $signature='v1='.hash_hmac('sha256',$time.'.'.$body,str_repeat('s',40));
    $headers=['CONTENT_TYPE'=>'application/json','HTTP_MAILPULSE_TIMESTAMP'=>$time,'HTTP_MAILPULSE_EVENT_ID'=>$event['event_id'],'HTTP_MAILPULSE_SIGNATURE'=>$signature];
    $this->call('POST','/api/v1/acquisition/mailpulse-webhook',[],[],[],[...$headers,'HTTP_MAILPULSE_SIGNATURE'=>'v1=invalid'],$body)->assertUnauthorized();
    $this->call('POST','/api/v1/acquisition/mailpulse-webhook',[],[],[],[...$headers,'HTTP_MAILPULSE_TIMESTAMP'=>(string)(now()->timestamp-301)],$body)->assertUnauthorized();
    $this->call('POST','/api/v1/acquisition/mailpulse-webhook',[],[],[],[...$headers,'HTTP_MAILPULSE_SIGNATURE'=>'v1=old,'.$signature],$body)->assertStatus(202);
    $actual=DB::table('acquisition_outbox')->find($row->id);
    expect($actual->delivery_status)->toBeNull()->and($actual->next_check_at)->toBe(now()->format('Y-m-d H:i:s'));
    $this->call('POST','/api/v1/acquisition/mailpulse-webhook',[],[],[],$headers,$body)->assertStatus(202);
    $event['tenant_id']='foreign';$other=json_encode($event);$headers['HTTP_MAILPULSE_SIGNATURE']='v1='.hash_hmac('sha256',$time.'.'.$other,str_repeat('s',40));
    $this->call('POST','/api/v1/acquisition/mailpulse-webhook',[],[],[],$headers,$other)->assertUnprocessable();
    Http::assertNothingSent();
});
