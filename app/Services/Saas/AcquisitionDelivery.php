<?php
namespace App\Services\Saas;

use App\Services\MailPulse\MailPulseClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AcquisitionDelivery
{
    public const LABELS=['queued'=>'En file','processing'=>'En traitement','retrying'=>'Nouvelle tentative','submission_unknown'=>'Soumission incertaine','sent'=>'Envoyé — délivrance non confirmée','delivered'=>'Délivré','read'=>'Lu (selon MailPulse)','failed'=>'Échec confirmé','cancelled'=>'Annulé par MailPulse','reconciled'=>'Réconcilié — délivrance non confirmée','duplicate_confirmed'=>'Doublon confirmé','template_required'=>'Modèle requis'];
    public function reconcile(int $limit=10):int
    {
        if(!config('acquisition.delivery_tracking_enabled')||!config('services.mailpulse.enabled'))return 0;
        $now=now()->utc();
        $due=DB::table('acquisition_outbox')->where('state','submitted')->whereNotNull('submitted_at')->where('next_check_at','<=',$now)->orderBy('next_check_at')->orderBy('id')->limit(max(1,min(10,$limit)))->get(['id']);
        $count=0;
        foreach($due as $candidate){
            // Atomic lease, no network call under a SQL lock; stale workers
            // cannot overwrite the result of a later successful claim.
            $lease=(string)Str::uuid();
            $claimed=DB::table('acquisition_outbox')->where('id',$candidate->id)->where('state','submitted')->where('next_check_at','<=',now()->utc())->update(['check_lease'=>$lease,'next_check_at'=>now()->utc()->addMinutes(5),'last_checked_at'=>now()->utc()]);
            if(!$claimed)continue;
            $count++;
            $row=DB::table('acquisition_outbox')->where('id',$candidate->id)->where('check_lease',$lease)->first();
            if(!$row)continue;
            $query=fn()=>DB::table('acquisition_outbox')->where('id',$row->id)->where('check_lease',$lease);
            if(CarbonImmutable::parse($row->submitted_at,'UTC')->addDays(7)->lte(now())){
                $query()->update(['next_check_at'=>null,'check_lease'=>null,'tracking_error'=>'tracking_window_ended']);continue;
            }
            $result=app(MailPulseClient::class)->readEmailStatus((string)$row->provider_id,$row->event_key);
            if(!$result['ok']){
                $query()->update(['check_lease'=>null,'tracking_error'=>$result['error'],'next_check_at'=>now()->utc()->addMinutes(30)]);continue;
            }
            // ISO UTC milliseconds: stable lexical comparison; refuse regressions.
            if($row->provider_updated_at!==null && strcmp($result['updated_at'],$row->provider_updated_at)<=0){
                $query()->update(['check_lease'=>null,'next_check_at'=>now()->utc()->addMinutes(30),'tracking_error'=>null]);continue;
            }
            $terminal=in_array($result['status'],['delivered','read','failed','cancelled','duplicate_confirmed','template_required'],true);
            $query()->update(['delivery_status'=>$result['status'],'provider_updated_at'=>$result['updated_at'],'tracking_error'=>null,'check_lease'=>null,'next_check_at'=>$terminal?null:now()->utc()->addMinutes(30)]);
        }
        return $count;
    }
}
