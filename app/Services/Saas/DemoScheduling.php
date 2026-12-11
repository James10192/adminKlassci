<?php
namespace App\Services\Saas;

use App\Models\AcquisitionDemoSlot;
use App\Models\AcquisitionLead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DemoScheduling
{
    public const ZONE='Africa/Abidjan';
    private function fail(string $field,string $message):never {throw ValidationException::withMessages([$field=>$message]);}
    private function owner(int $id):User {
        $owner=User::query()->whereNull('deleted_at')->lockForUpdate()->find($id);
        if(!SaasCapabilities::allows($owner,SaasCapabilities::ACQUISITION_MANAGE)) $this->fail('owner','Responsable non habilité.');
        return $owner;
    }
    private function start(string $value):CarbonImmutable {
        try {
            $date=CarbonImmutable::createFromFormat('!Y-m-d H:i',$value,self::ZONE);
            if(!$date || $date->format('Y-m-d H:i')!==$value || $date->minute%15!==0) $this->fail('start','Choisir un quart d’heure exact.');
        } catch(\Throwable $e) { $this->fail('start','Date invalide : choisir un quart d’heure exact.'); }
        if($date->lte(now())||$date->gt(now()->addDays(60))) $this->fail('start','Créneau futur dans les 60 prochains jours uniquement.');
        return $date->utc();
    }
    private function event(AcquisitionDemoSlot $slot, ?User $actor,string $action,?string $lead=null):int {
        return DB::table('acquisition_demo_events')->insertGetId(['slot_id'=>$slot->id,'lead_id'=>$lead,'actor_id'=>$actor?->id,'action'=>$action,'created_at'=>now()]);
    }
    public function publish(User $actor,int $ownerId,string $value):string {
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_ASSIGN);
        $start=$this->start($value);
        return DB::transaction(function()use($actor,$ownerId,$start){
            $this->owner($ownerId);
            if(AcquisitionDemoSlot::query()->where('owner_id',$ownerId)->where('starts_at',$start->format('Y-m-d H:i:s'))->exists()) $this->fail('start','Ce créneau existe déjà.');
            $slot=new AcquisitionDemoSlot;
            $slot->forceFill(['id'=>(string)Str::uuid(),'owner_id'=>$ownerId,'starts_at'=>$start->format('Y-m-d H:i:s'),'state'=>'open'])->save();
            $this->event($slot,$actor,'published');
            return $slot->id;
        },3);
    }
    public function withdraw(User $actor,string $id):void {
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_ASSIGN);
        DB::transaction(function()use($actor,$id){
            $slot=AcquisitionDemoSlot::query()->lockForUpdate()->findOrFail($id);
            if($slot->state!=='open'||$slot->lead_id) $this->fail('slot','Créneau non disponible au retrait.');
            $slot->forceFill(['state'=>'withdrawn'])->save();
            $this->event($slot,$actor,'withdrawn');
        },3);
    }
    public function options(User $actor,string $leadId):array {
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_MANAGE);
        $lead=AcquisitionWorkflow::scope(AcquisitionLead::query(),$actor)->findOrFail($leadId);
        if(!$lead->assigned_to || !SaasCapabilities::allows($lead->owner,SaasCapabilities::ACQUISITION_MANAGE))return [];
        return AcquisitionDemoSlot::query()->where('owner_id',$lead->assigned_to)->where('state','open')->whereNull('lead_id')->where('starts_at','>',now()->utc()->format('Y-m-d H:i:s'))->orderBy('starts_at')->limit(200)->get()->mapWithKeys(fn($slot)=>[$slot->id=>$this->label($slot)])->all();
    }
    public function label(AcquisitionDemoSlot $slot):string {
        $start=CarbonImmutable::parse($slot->getRawOriginal('starts_at'),'UTC')->setTimezone(self::ZONE);
        return $start->format('d/m/Y H:i').' – '.$start->addMinutes(15)->format('H:i');
    }
    public function openOptions(User $actor):array {
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_ASSIGN);
        return AcquisitionDemoSlot::query()->where('state','open')->whereNull('lead_id')->where('starts_at','>',now()->utc()->format('Y-m-d H:i:s'))->orderBy('starts_at')->limit(200)->get()->mapWithKeys(fn($slot)=>[$slot->id=>'#'.$slot->owner_id.' · '.$this->label($slot)])->all();
    }
    private function lead(User $actor,string $id,int $revision):AcquisitionLead {
        $lead=AcquisitionWorkflow::scope(AcquisitionLead::query(),$actor)->lockForUpdate()->findOrFail($id);
        if($lead->revision!==$revision)$this->fail('revision','Dossier modifié. Actualisez la liste.');
        return $lead;
    }
    public function book(User $actor,string $id,int $revision,string $slotId):void {
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_MANAGE);
        DB::transaction(function()use($actor,$id,$revision,$slotId){
            $lead=$this->lead($actor,$id,$revision);
            $this->reserve($lead,$slotId,$actor);
        },3);
    }
    private function reserve(AcquisitionLead $lead,string $slotId,?User $actor):void {
            if(!$lead->assigned_to||!in_array($lead->status,['contacted','qualified'],true))$this->fail('slot','Contact établi et responsable requis.');
            $this->owner($lead->assigned_to);
            $slot=AcquisitionDemoSlot::query()->lockForUpdate()->findOrFail($slotId);
            if($slot->owner_id!==$lead->assigned_to||$slot->state!=='open'||$slot->lead_id||CarbonImmutable::parse($slot->getRawOriginal('starts_at'),'UTC')->lte(now())||AcquisitionDemoSlot::query()->where('lead_id',$lead->id)->exists())$this->fail('slot','Créneau indisponible ou rendez-vous déjà actif.');
            $slot->forceFill(['state'=>'booked','lead_id'=>$lead->id])->save();
            $lead->forceFill(['revision'=>$lead->revision+1])->save();
            $event=$this->event($slot,$actor,'booked',$lead->id);
            AcquisitionOutbox::enqueue($lead->id,'booked','demo:'.$event.':booked',$slot->id,$event);
            $start=CarbonImmutable::parse($slot->getRawOriginal('starts_at'),'UTC');
            if($start->subDay()->gt(now())) AcquisitionOutbox::enqueue($lead->id,'reminder','demo:'.$event.':reminder',$slot->id,$event,$start->subDay());
    }

    public function bookInvited(string $token,string $slotId):array {
        return DB::transaction(function()use($token,$slotId){
            $invitation=app(\App\Services\Saas\DemoInvitation::class)->lockValid($token);
            $lead=$invitation['lead'];
            $slot=AcquisitionDemoSlot::query()->whereKey($slotId)->where('owner_id',$lead->assigned_to)->where('starts_at','>=',now()->utc()->addHours(2))->where('starts_at','<=',now()->utc()->addDays(30))->first();
            if(!$slot)$this->fail('slot','Créneau indisponible.');
            $this->reserve($lead,$slotId,null);
            DB::table('acquisition_demo_invitations')->where('id',$invitation['row']->id)->update(['used_at'=>now()->utc(),'secret_cipher'=>null]);
            return ['label'=>$this->label($slot)];
        },3);
    }

    public function resolve(User $actor,string $id,int $revision,string $slotId,string $outcome):void {
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_MANAGE);
        DB::transaction(function()use($actor,$id,$revision,$slotId,$outcome){
            $lead=$this->lead($actor,$id,$revision);
            $slot=AcquisitionDemoSlot::query()->where('lead_id',$id)->lockForUpdate()->findOrFail($slotId);
            if($slot->state!=='booked'||!in_array($outcome,['cancelled','completed','no_show'],true))$this->fail('outcome','Action indisponible.');
            $start=CarbonImmutable::parse($slot->getRawOriginal('starts_at'),'UTC');
            if($outcome!=='cancelled'&&$start->addMinutes(15)->gt(now()))$this->fail('outcome','Le rendez-vous n’est pas terminé.');
            if($outcome==='cancelled'&&$start->lte(now()))$this->fail('outcome','Créneau commencé : renseignez le résultat après la fin.');
            $slot->forceFill(['state'=>$outcome==='cancelled'?'open':'closed','lead_id'=>null])->save();
            $lead->forceFill(['revision'=>$revision+1])->save();
            $event=$this->event($slot,$actor,$outcome,$id);
            if($outcome==='cancelled') AcquisitionOutbox::enqueue($id,'cancelled','demo:'.$event.':cancelled',$slot->id,$event);
            if($outcome==='no_show') AcquisitionOutbox::enqueue($id,'no_show','demo:'.$event.':no_show',$slot->id,$event);
        },3);
    }
}
