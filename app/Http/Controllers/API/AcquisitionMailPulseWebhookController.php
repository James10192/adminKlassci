<?php
namespace App\Http\Controllers\API;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
final class AcquisitionMailPulseWebhookController
{
    public function __invoke(Request $request):JsonResponse {
        $reply=static fn(int $status)=>response()->json(['ok'=>$status===202],$status)->header('Cache-Control','no-store');
        $secret=(string)config('acquisition.webhook_secret');
        $organization=(string)config('acquisition.mailpulse_organization');
        if(!config('acquisition.delivery_tracking_enabled')||!config('services.mailpulse.enabled')||strlen($secret)<32||$organization==='')return $reply(503);
        $raw=$request->getContent();
        if(strlen($raw)>65536)return $reply(413);
        $timestamp=(string)$request->header('mailpulse-timestamp','');
        $signature=(string)$request->header('mailpulse-signature','');
        if(!preg_match('/^[0-9]{10}$/D',$timestamp)||abs(now()->timestamp-(int)$timestamp)>300||strlen($signature)>512)return $reply(401);
        $expected='v1='.hash_hmac('sha256',$timestamp.'.'.$raw,$secret);
        $verified=false;
        foreach(explode(',',$signature) as $part)if(hash_equals($expected,trim($part)))$verified=true;
        if(!$verified)return $reply(401);
        try{$event=json_decode($raw,true,512,JSON_THROW_ON_ERROR);}catch(\Throwable){return $reply(422);}
        if(!is_array($event)||($event['tenant_id']??null)!==$organization||!is_string($event['event_id']??null)||$event['event_id']!==$request->header('mailpulse-event-id'))return $reply(422);
        $m=$event['data']['message']??null;
        if(!is_array($m)||!is_string($m['id']??null)||!is_string($m['idempotency_key']??null)||($m['channel']??null)!=='email'||($m['direction']??null)!=='outbound')return $reply(202);
        // Wake only a known, non-terminal row. No raw event or PII stored,
        // no direct status update; duplicates cannot accelerate more than once/5min.
        DB::table('acquisition_outbox')->where('state','submitted')->where('provider_id',$m['id'])->where('event_key',$m['idempotency_key'])
            ->whereNotNull('next_check_at')->whereNull('check_lease')
            ->where(function($q){$q->whereNull('last_checked_at')->orWhere('last_checked_at','<=',now()->utc()->subMinutes(5));})
            ->where('next_check_at','>',now()->utc())->update(['next_check_at'=>now()->utc()]);
        return $reply(202);
    }
}
