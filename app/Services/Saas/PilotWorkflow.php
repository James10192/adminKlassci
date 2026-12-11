<?php
namespace App\Services\Saas;
use App\Models\AcquisitionLead;
use App\Models\AcquisitionPilot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PilotWorkflow
{
    public const LABELS=['proposed'=>'Proposé','approved'=>'Approuvé','active'=>'En évaluation','accepted'=>'Intérêt confirmé — contrat à traiter','declined'=>'Non retenu'];
    public const METRICS=['active_staff'=>'Agents actifs (déclarés)','completed_workflows'=>'Opérations métier réalisées (déclarées)','trained_staff'=>'Agents formés (déclarés)'];
    public const CHECKPOINTS=['j7'=>7,'j15'=>15,'j30'=>30,'j60'=>60,'j75'=>75,'final'=>null];
    public const ASSESSMENTS=['on_track'=>'Conforme','at_risk'=>'À risque','blocked'=>'Bloqué'];
    private function fail(string $message):never {throw ValidationException::withMessages(['pilot'=>$message]);}
    private function lead(User $actor,string $id):AcquisitionLead{
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_MANAGE);
        if(!config('acquisition.pilots_enabled'))$this->fail('Pilotes désactivés.');
        $lead=AcquisitionWorkflow::scope(AcquisitionLead::query(),$actor)->lockForUpdate()->findOrFail($id);
        if($lead->status!=='qualified'||!$lead->assigned_to||!SaasCapabilities::allows(User::query()->whereNull('deleted_at')->lockForUpdate()->find($lead->assigned_to),SaasCapabilities::ACQUISITION_MANAGE))$this->fail('Prospect qualifié et responsable actif requis.');
        return $lead;
    }
    public function propose(User $actor,string $id,int $leadRevision,string $metric,int $target,string $scope):void{
        DB::transaction(function()use($actor,$id,$leadRevision,$metric,$target,$scope){
            $lead=$this->lead($actor,$id);
            if($lead->revision!==$leadRevision||AcquisitionPilot::query()->where('lead_id',$id)->exists())$this->fail('Dossier modifié ou pilote déjà existant.');
            if(!DB::table('acquisition_demo_events')->where('lead_id',$id)->where('action','completed')->exists()||DB::table('acquisition_demo_slots')->where('lead_id',$id)->exists())$this->fail('Une démonstration terminée et aucun rendez-vous actif sont requis.');
            $scope=trim($scope);
            if(!isset(self::METRICS[$metric])||$target<1||$target>100000||mb_strlen($scope)<10||mb_strlen($scope)>1000)$this->fail('Périmètre et cible mesurable requis.');
            $pilot=new AcquisitionPilot;
            $pilot->forceFill(['id'=>(string)Str::uuid(),'lead_id'=>$id,'proposed_by'=>$actor->id,'state'=>'proposed','metric'=>$metric,'target'=>$target,'scope_cipher'=>Crypt::encryptString($scope),'revision'=>0])->save();
            $this->event($pilot,$actor,'proposed');
        },3);
    }
    private function locked(User $actor,string $id,int $revision):AcquisitionPilot{
        $this->lead($actor,$id);
        $pilot=AcquisitionPilot::query()->where('lead_id',$id)->lockForUpdate()->firstOrFail();
        if($pilot->revision!==$revision)$this->fail('Pilote modifié. Actualisez la fiche.');
        return $pilot;
    }
    private function event(AcquisitionPilot $pilot,User $actor,string $action,?string $checkpoint=null,?int $observed=null,?string $assessment=null):void{
        DB::table('acquisition_pilot_events')->insert(['pilot_id'=>$pilot->id,'actor_id'=>$actor->id,'revision'=>$pilot->revision,'action'=>$action,'checkpoint'=>$checkpoint,'observed'=>$observed,'assessment'=>$assessment,'created_at'=>now()]);
    }
    private function mutate(AcquisitionPilot $pilot,User $actor,array $changes,string $action):void{
        $pilot->forceFill([...$changes,'revision'=>$pilot->revision+1])->save();
        $this->event($pilot,$actor,$action);
    }
    public function approve(User $actor,string $id,int $revision):void{
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_ASSIGN);
        DB::transaction(function()use($actor,$id,$revision){
            $pilot=$this->locked($actor,$id,$revision);
            if($pilot->state!=='proposed'||$pilot->proposed_by===$actor->id)$this->fail('Approbation par un autre responsable habilité requise.');
            $this->mutate($pilot,$actor,['state'=>'approved','approved_by'=>$actor->id],'approved');
        },3);
    }
    public function start(User $actor,string $id,int $revision,bool $environmentReady):void{
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_ASSIGN);
        DB::transaction(function()use($actor,$id,$revision,$environmentReady){
            $pilot=$this->locked($actor,$id,$revision);
            if($pilot->state!=='approved'||!$environmentReady)$this->fail('Approbation et attestation de préparation requises.');
            $start=CarbonImmutable::today(DemoScheduling::ZONE);
            $this->mutate($pilot,$actor,['state'=>'active','starts_on'=>$start->toDateString(),'ends_on'=>$start->addMonthsNoOverflow(3)->toDateString()],'started');
        },3);
    }
    public function checkpoint(User $actor,string $id,int $revision,string $checkpoint,int $observed,string $assessment):void{
        DB::transaction(function()use($actor,$id,$revision,$checkpoint,$observed,$assessment){
            $pilot=$this->locked($actor,$id,$revision);
            if($pilot->state!=='active'||!array_key_exists($checkpoint,self::CHECKPOINTS)||!isset(self::ASSESSMENTS[$assessment])||$observed<0||$observed>100000)$this->fail('Bilan invalide.');
            $today=CarbonImmutable::today(DemoScheduling::ZONE);
            $due=$checkpoint==='final'?$pilot->ends_on:$pilot->starts_on->addDays(self::CHECKPOINTS[$checkpoint]);
            if($today->lt($due))$this->fail('Jalon non échu.');
            if(DB::table('acquisition_pilot_events')->where('pilot_id',$pilot->id)->where('checkpoint',$checkpoint)->exists())$this->fail('Jalon déjà enregistré.');
            $pilot->forceFill(['revision'=>$pilot->revision+1])->save();
            $this->event($pilot,$actor,'checkpoint',$checkpoint,$observed,$assessment);
        },3);
    }
    public function decide(User $actor,string $id,int $revision,string $outcome):void{
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_ASSIGN);
        DB::transaction(function()use($actor,$id,$revision,$outcome){
            $pilot=$this->locked($actor,$id,$revision);
            if(!in_array($pilot->state,['proposed','approved','active'],true)||!in_array($outcome,['accepted','declined'],true))$this->fail('Décision interdite.');
            if($outcome==='accepted'){
                $final=DB::table('acquisition_pilot_events')->where('pilot_id',$pilot->id)->where('checkpoint','final')->first();
                if($pilot->state!=='active'||!$final||$final->observed<$pilot->target||$final->assessment!=='on_track')$this->fail('Bilan final favorable et cible atteinte requis.');
            }
            $this->mutate($pilot,$actor,['state'=>$outcome],$outcome);
        },3);
    }
    public function details(User $actor,string $id):?array{
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_VIEW);
        if(!config('acquisition.pilots_enabled'))return null;
        AcquisitionWorkflow::scope(AcquisitionLead::query(),$actor)->findOrFail($id);
        $p=AcquisitionPilot::query()->where('lead_id',$id)->first();
        if(!$p)return null;
        return ['state'=>$p->state,'metric'=>$p->metric,'target'=>$p->target,'scope'=>Crypt::decryptString($p->scope_cipher),'starts_on'=>$p->starts_on?->toDateString(),'ends_on'=>$p->ends_on?->toDateString(),'events'=>DB::table('acquisition_pilot_events')->where('pilot_id',$p->id)->orderBy('revision')->get(['action','checkpoint','observed','assessment','created_at'])];
    }
}
