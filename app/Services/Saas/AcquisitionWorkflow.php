<?php
namespace App\Services\Saas;

use App\Models\AcquisitionLead;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class AcquisitionWorkflow
{
    public const LABELS=['requested'=>'Nouvelle demande','contacted'=>'Contact établi','qualified'=>'Qualifié','closed_lost'=>'Sans suite'];
    private const NEXT=['requested'=>['contacted','closed_lost'],'contacted'=>['qualified','closed_lost'],'qualified'=>['closed_lost'],'closed_lost'=>[]];

    public function details(User $actor,string $id): array
    {
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_VIEW);
        $lead=AcquisitionLead::query()->findOrFail($id);
        $payload=json_decode(Crypt::decryptString($lead->contact_payload),true,512,JSON_THROW_ON_ERROR);
        // Only explicit contact fields; never expose ciphertext, request key or digest.
        return array_intersect_key($payload,array_flip(['school','name','email','role','size','needs','locale']));
    }

    public static function transitions(string $state): array
    {
        return array_intersect_key(self::LABELS,array_flip(self::NEXT[$state]??[]));
    }

    public function assign(User $actor,string $id,int $revision,int $ownerId): void
    {
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_MANAGE);
        DB::transaction(function()use($actor,$id,$revision,$ownerId){
            $lead=$this->locked($id,$revision);
            $owner=User::query()->whereNull('deleted_at')->lockForUpdate()->find($ownerId);
            if(!SaasCapabilities::allows($owner,SaasCapabilities::ACQUISITION_VIEW)||!SaasCapabilities::allows($owner,SaasCapabilities::ACQUISITION_MANAGE)){
                throw ValidationException::withMessages(['owner'=>'Responsable non habilité.']);
            }
            if($lead->status==='closed_lost')throw ValidationException::withMessages(['owner'=>'Demande clôturée.']);
            if($lead->assigned_to===$ownerId)return;
            $this->record($lead,$actor,'assigned',$lead->status,$ownerId);
        });
    }

    public function transition(User $actor,string $id,int $revision,string $next): void
    {
        Gate::forUser($actor)->authorize(SaasCapabilities::ACQUISITION_MANAGE);
        DB::transaction(function()use($actor,$id,$revision,$next){
            $lead=$this->locked($id,$revision);
            $owner=$lead->assigned_to ? User::query()->whereNull('deleted_at')->lockForUpdate()->find($lead->assigned_to) : null;
            if(!array_key_exists($next,self::transitions($lead->status)) || ($next!=='closed_lost' && (!SaasCapabilities::allows($owner,SaasCapabilities::ACQUISITION_VIEW)||!SaasCapabilities::allows($owner,SaasCapabilities::ACQUISITION_MANAGE)))){
                throw ValidationException::withMessages(['status'=>'Transition interdite ou responsable absent.']);
            }
            $this->record($lead,$actor,'status_changed',$next,$lead->assigned_to);
        });
    }

    private function locked(string $id,int $revision): AcquisitionLead
    {
        $lead=AcquisitionLead::query()->lockForUpdate()->findOrFail($id);
        if($lead->revision!==$revision)throw ValidationException::withMessages(['revision'=>'Dossier modifié. Actualisez la liste.']);
        return $lead;
    }
    private function record(AcquisitionLead $lead,User $actor,string $action,string $next,?int $owner): void
    {
        $revision=$lead->revision+1;
        DB::table('acquisition_lead_events')->insert([
            'lead_id'=>$lead->id,'actor_id'=>$actor->id,'action'=>$action,
            'previous_status'=>$lead->status,'next_status'=>$next,
            'previous_owner'=>$lead->assigned_to,'next_owner'=>$owner,'revision'=>$revision,'created_at'=>now(),
        ]);
        $lead->forceFill(['status'=>$next,'assigned_to'=>$owner,'revision'=>$revision])->save();
    }
}
