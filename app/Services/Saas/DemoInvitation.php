<?php
namespace App\Services\Saas;
use App\Models\AcquisitionLead;
use App\Models\AcquisitionDemoSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DemoInvitation
{
    public static function enabled():bool {
        $origin=(string)config('acquisition.booking_origin');
        return config('acquisition.public_booking_enabled')&&config('acquisition.notifications_enabled')&&config('services.mailpulse.enabled')
            &&preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?$~D',$origin)===1;
    }
    private function fail():never {throw ValidationException::withMessages(['token'=>'Invitation indisponible.']);}
    private function valid(object $row,AcquisitionLead $lead):bool{
        try{$contact=json_decode(Crypt::decryptString($lead->contact_payload),true,512,JSON_THROW_ON_ERROR);}catch(\Throwable){return false;}
        if(($contact['consent']??false)!==true)return false;
        return !$row->used_at&&CarbonImmutable::parse($row->expires_at,'UTC')->gt(now())&&(int)$row->revision===$lead->revision
            &&in_array($lead->status,['contacted','qualified'],true)&&$lead->assigned_to
            &&SaasCapabilities::allows($lead->owner,SaasCapabilities::ACQUISITION_MANAGE)
            &&!AcquisitionDemoSlot::query()->where('lead_id',$lead->id)->exists();
    }
    public function issue(User $actor,string $id,int $revision):void{
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_MANAGE);
        if(!self::enabled())$this->fail();
        DB::transaction(function()use($actor,$id,$revision){
            $lead=AcquisitionWorkflow::scope(AcquisitionLead::query(),$actor)->lockForUpdate()->findOrFail($id);
            if($lead->revision!==$revision||!in_array($lead->status,['contacted','qualified'],true)||!$lead->assigned_to||!SaasCapabilities::allows($lead->owner,SaasCapabilities::ACQUISITION_MANAGE)||AcquisitionDemoSlot::query()->where('lead_id',$id)->exists())$this->fail();
            $contact=json_decode(Crypt::decryptString($lead->contact_payload),true,512,JSON_THROW_ON_ERROR);
            if(($contact['consent']??false)!==true||!filter_var($contact['email']??null,FILTER_VALIDATE_EMAIL))$this->fail();
            $old=DB::table('acquisition_demo_invitations')->where('lead_id',$id)->first();
            if($old&&CarbonImmutable::parse($old->created_at,'UTC')->addMinutes(5)->gt(now()))$this->fail();
            $uuid=(string)Str::uuid();$token=bin2hex(random_bytes(32));$key='invite:'.$uuid;
            DB::table('acquisition_demo_invitations')->updateOrInsert(['lead_id'=>$id],['id'=>$uuid,'issued_by'=>$actor->id,'revision'=>$revision,'token_hash'=>hash('sha256',$token),'secret_cipher'=>Crypt::encryptString($token),'event_key'=>'klassci-acq:'.$key,'expires_at'=>now()->utc()->addHours(48),'used_at'=>null,'created_at'=>now()->utc(),'updated_at'=>now()->utc()]);
            AcquisitionOutbox::enqueue($id,'invitation',$key);
        },3);
    }
    public function lockValid(string $token):array{
        if(!self::enabled()||!preg_match('/^[a-f0-9]{64}$/D',$token))$this->fail();
        $digest=hash('sha256',$token);
        $candidate=DB::table('acquisition_demo_invitations')->where('token_hash',$digest)->first();
        if(!$candidate)$this->fail();
        $lead=AcquisitionLead::query()->lockForUpdate()->find($candidate->lead_id);
        $row=DB::table('acquisition_demo_invitations')->where('lead_id',$candidate->lead_id)->where('token_hash',$digest)->lockForUpdate()->first();
        if(!$lead||!$row||!$this->valid($row,$lead))$this->fail();
        return ['row'=>$row,'lead'=>$lead];
    }
    public function slots(string $token):array{
        return DB::transaction(function()use($token){
            $lead=$this->lockValid($token)['lead'];
            return AcquisitionDemoSlot::query()->where('owner_id',$lead->assigned_to)->where('state','open')->whereNull('lead_id')->where('starts_at','>=',now()->utc()->addHours(2))->where('starts_at','<=',now()->utc()->addDays(30))->orderBy('starts_at')->limit(100)->get()->mapWithKeys(fn($slot)=>[$slot->id=>app(DemoScheduling::class)->label($slot)])->all();
        });
    }
    public function mail(object $outbox,bool $en):?array{
        if(!self::enabled())return null;
        $lead=AcquisitionLead::find($outbox->lead_id);
        $row=DB::table('acquisition_demo_invitations')->where('lead_id',$outbox->lead_id)->where('event_key',$outbox->event_key)->first();
        if(!$row||!$lead||!$row->secret_cipher||!$this->valid($row,$lead))return null;
        try{$token=Crypt::decryptString($row->secret_cipher);}catch(\Throwable){return null;}
        $link=config('acquisition.booking_origin').'/reservation-demonstration#'.$token;
        return $en?['KLASSCI — Choose your demo time',"Choose a 15-minute demonstration time within 48 hours: $link"]:['KLASSCI — Choisissez votre créneau',"Choisissez un créneau de démonstration de 15 minutes dans les 48 heures : $link"];
    }
}
