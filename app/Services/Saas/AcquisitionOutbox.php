<?php
namespace App\Services\Saas;

use App\Services\MailPulse\MailPulseClient;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class AcquisitionOutbox
{
    // Opt-in at event creation as well as dispatch; never backfill old leads.
    public static function enqueue(string $lead,string $kind,string $key,?string $slot=null,?int $event=null,?CarbonInterface $due=null):void
    {
        if(!config('acquisition.notifications_enabled'))return;
        $due=($due??now())->copy()->utc();
        DB::table('acquisition_outbox')->insert([
            'lead_id'=>$lead,'kind'=>$kind,'event_key'=>'klassci-acq:'.$key,'slot_id'=>$slot,'demo_event_id'=>$event,
            'state'=>'pending','available_at'=>$due->format('Y-m-d H:i:s'),'expires_at'=>$due->copy()->addHours(24)->format('Y-m-d H:i:s'),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
    }
    public function dispatch(int $limit=10):int
    {
        if(!config('acquisition.notifications_enabled')||!config('services.mailpulse.enabled'))return 0;
        $ids=DB::table('acquisition_outbox')->where('state','pending')->where('available_at','<=',now()->utc()->format('Y-m-d H:i:s'))->orderBy('id')->limit(max(1,min(10,$limit)))->get(['id','lead_id']);
        $count=0;
        foreach($ids as $candidate){
            // Same lock order as booking/cancellation. Hold the lead during the
            // bounded provider call to avoid racing cancellation. No transaction retry.
            DB::transaction(function()use($candidate,&$count){
                $lead=DB::table('acquisition_leads')->where('id',$candidate->lead_id)->lockForUpdate()->first();
                $row=DB::table('acquisition_outbox')->where('id',$candidate->id)->lockForUpdate()->first();
                if(!$row||$row->state!=='pending'||CarbonImmutable::parse($row->available_at,'UTC')->gt(now()))return;
                $count++;
                if(!$lead||CarbonImmutable::parse($row->expires_at,'UTC')->lte(now())){
                    $this->mark($row->id,'expired','expired');return;
                }
                if(!$this->relevant($row,$lead)){$this->mark($row->id,'skipped','obsolete');return;}
                try{$contact=json_decode(Crypt::decryptString($lead->contact_payload),true,512,JSON_THROW_ON_ERROR);}
                catch(\Throwable){$this->mark($row->id,'failed','invalid_contact');return;}
                if(($contact['consent']??false)!==true||!filter_var($contact['email']??null,FILTER_VALIDATE_EMAIL)){
                    $this->mark($row->id,'skipped','consent_or_contact');return;
                }
                if($row->kind==='invitation'){
                    $message=app(DemoInvitation::class)->mail($row,($contact['locale']??'fr')==='en');
                    if(!$message){$this->mark($row->id,'skipped','obsolete');return;}
                    [$subject,$body]=$message;
                }else [$subject,$body]=$this->message($row,($contact['locale']??'fr')==='en');
                $result=app(MailPulseClient::class)->sendEmail($contact['email'],$subject,$body,$row->event_key);
                $attempts=$row->attempts+1;
                if($result['ok']&&is_string($result['message_id'])&&strlen($result['message_id'])<=191&&$result['message_id']!==''){
                    if($row->kind==='invitation')DB::table('acquisition_demo_invitations')->where('event_key',$row->event_key)->update(['secret_cipher'=>null]);
                    DB::table('acquisition_outbox')->where('id',$row->id)->update(['state'=>'submitted','attempts'=>$attempts,'provider_id'=>$result['message_id'],'provider_status'=>substr($result['status'],0,32),'submitted_at'=>now()->utc(),'next_check_at'=>now()->utc(),'error_code'=>null,'updated_at'=>now()]);return;
                }
                $code=$result['error_code']??'ambiguous_response';
                $retry=in_array($code,['transport_unavailable','rate_limited','transient_failure','ambiguous_response'],true)&&$attempts<5;
                DB::table('acquisition_outbox')->where('id',$row->id)->update(['state'=>$retry?'pending':'failed','attempts'=>$attempts,'error_code'=>$code,'available_at'=>now()->utc()->addMinutes(2**$attempts)->format('Y-m-d H:i:s'),'updated_at'=>now()]);
            },1);
        }
        return $count;
    }
    private function relevant(object $row,object $lead):bool
    {
        if($row->kind==='invitation')return DemoInvitation::enabled();
        if($row->kind==='requested')return $lead->status!=='closed_lost';
        $slot=DB::table('acquisition_demo_slots')->where('id',$row->slot_id)->first();
        if(!$slot)return false;
        $last=DB::table('acquisition_demo_events')->where('slot_id',$row->slot_id)->where('lead_id',$lead->id)->orderByDesc('id')->first();
        if(!$last||$last->id!=$row->demo_event_id)return false;
        if(in_array($row->kind,['booked','reminder'],true)){
            return $lead->status!=='closed_lost'&&$slot->state==='booked'&&$slot->lead_id===$lead->id&&CarbonImmutable::parse($slot->starts_at,'UTC')->gt(now());
        }
        return $last->action===$row->kind;
    }
    private function message(object $row,bool $en):array
    {
        $time='';
        if($row->slot_id){
            $slot=DB::table('acquisition_demo_slots')->where('id',$row->slot_id)->first();
            $time=CarbonImmutable::parse($slot->starts_at,'UTC')->setTimezone(DemoScheduling::ZONE)->format('d/m/Y H:i').' (Abidjan, UTC)';
        }
        $ref=$row->lead_id;
        return match($row->kind){
            'requested'=>$en?['KLASSCI — Request received',"Your demonstration request was recorded. Our team will contact you to arrange a time. No appointment is booked yet. Reference: $ref."]:['KLASSCI — Demande reçue',"Votre demande de démonstration est enregistrée. Notre équipe vous contactera pour convenir d’un rendez-vous. Aucun créneau n’est réservé. Référence : $ref."],
            'booked'=>$en?['KLASSCI — Demonstration scheduled',"Your 15-minute demonstration is scheduled for $time. Our team will provide connection details separately. Reference: $ref."]:['KLASSCI — Démonstration planifiée',"Votre démonstration de 15 minutes est prévue le $time. Notre équipe vous communiquera séparément les modalités de connexion. Référence : $ref."],
            'reminder'=>$en?['KLASSCI — Demonstration reminder',"Reminder: your demonstration is scheduled for $time. Reference: $ref."]:['KLASSCI — Rappel de démonstration',"Rappel : votre démonstration est prévue le $time. Référence : $ref."],
            'cancelled'=>$en?['KLASSCI — Appointment cancelled',"Your appointment for $time has been cancelled. Our team can arrange another time. Reference: $ref."]:['KLASSCI — Rendez-vous annulé',"Votre rendez-vous du $time est annulé. Notre équipe peut convenir d’un nouveau créneau. Référence : $ref."],
            'no_show'=>$en?['KLASSCI — Arrange another demonstration',"If you would like another demonstration following your appointment on $time, please contact our team. Reference: $ref."]:['KLASSCI — Reprogrammer une démonstration',"Si vous souhaitez une nouvelle démonstration à la suite du rendez-vous du $time, contactez notre équipe. Référence : $ref."],
        };
    }
    private function mark(int $id,string $state,string $code):void{
        DB::table('acquisition_outbox')->where('id',$id)->update(['state'=>$state,'error_code'=>$code,'updated_at'=>now()]);
    }
}
