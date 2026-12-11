<?php
namespace App\Filament\Support;
use App\Models\AcquisitionLead;
use App\Services\Saas\PilotWorkflow;
use App\Services\Saas\SaasCapabilities;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Tables\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;

final class PilotActions
{
    private static function enabled(AcquisitionLead $record):bool{
        return config('acquisition.pilots_enabled')&&Gate::allows(SaasCapabilities::ACQUISITION_MANAGE)&&$record->status==='qualified';
    }
    private static function supervisor(AcquisitionLead $record):bool{return self::enabled($record)&&Gate::allows(SaasCapabilities::ACQUISITION_ASSIGN);}
    private static function done():void{Notification::make()->title('Dossier pilote enregistré')->success()->send();}
    public static function make():array{
        return [
            Action::make('proposePilot')->label('Proposer un pilote')->icon('heroicon-o-clipboard-document-check')
                ->visible(fn(AcquisitionLead $record)=>self::enabled($record)&&!$record->pilot&&!$record->demoSlot)
                ->form([Select::make('metric')->label('Critère de réussite')->options(PilotWorkflow::METRICS)->required(),TextInput::make('target')->label('Cible')->integer()->minValue(1)->maxValue(100000)->required(),Textarea::make('scope')->label('Périmètre convenu (sans données personnelles)')->minLength(10)->maxLength(1000)->required(),Hidden::make('revision')->required()])
                ->fillForm(fn(AcquisitionLead $record)=>['revision'=>$record->revision])
                ->action(function(AcquisitionLead $record,array $data){app(PilotWorkflow::class)->propose(auth()->user(),$record->id,(int)$data['revision'],$data['metric'],(int)$data['target'],$data['scope']);self::done();}),
            Action::make('approvePilot')->label('Approuver le pilote')->icon('heroicon-o-shield-check')
                ->visible(fn(AcquisitionLead $record)=>self::supervisor($record)&&$record->pilot?->state==='proposed')
                ->form([Hidden::make('revision')->required()])->fillForm(fn(AcquisitionLead $record)=>['revision'=>$record->pilot?->revision])
                ->requiresConfirmation()->action(function(AcquisitionLead $record,array $data){app(PilotWorkflow::class)->approve(auth()->user(),$record->id,(int)$data['revision']);self::done();}),
            Action::make('startPilot')->label('Démarrer le suivi')->icon('heroicon-o-play')
                ->visible(fn(AcquisitionLead $record)=>self::supervisor($record)&&$record->pilot?->state==='approved')
                ->form([Checkbox::make('ready')->label('J’atteste que l’environnement dédié est prêt et autorisé (aucun accès n’est créé par cette action).')->accepted(),Hidden::make('revision')->required()])
                ->fillForm(fn(AcquisitionLead $record)=>['revision'=>$record->pilot?->revision])
                ->action(function(AcquisitionLead $record,array $data){app(PilotWorkflow::class)->start(auth()->user(),$record->id,(int)$data['revision'],(bool)$data['ready']);self::done();}),
            Action::make('reviewPilot')->label('Saisir un bilan')->icon('heroicon-o-chart-bar')
                ->visible(fn(AcquisitionLead $record)=>self::enabled($record)&&$record->pilot?->state==='active')
                ->form([Select::make('checkpoint')->label('Jalon')->options(['j7'=>'J7','j15'=>'J15','j30'=>'J30','j60'=>'J60','j75'=>'J75','final'=>'Final (3 mois)'])->required(),TextInput::make('observed')->label('Valeur constatée (déclarative)')->integer()->minValue(0)->maxValue(100000)->required(),Select::make('assessment')->label('Évaluation')->options(PilotWorkflow::ASSESSMENTS)->required(),Hidden::make('revision')->required()])
                ->fillForm(fn(AcquisitionLead $record)=>['revision'=>$record->pilot?->revision])
                ->action(function(AcquisitionLead $record,array $data){app(PilotWorkflow::class)->checkpoint(auth()->user(),$record->id,(int)$data['revision'],$data['checkpoint'],(int)$data['observed'],$data['assessment']);self::done();}),
            Action::make('decidePilot')->label('Décision commerciale')->icon('heroicon-o-flag')
                ->visible(fn(AcquisitionLead $record)=>self::supervisor($record)&&in_array($record->pilot?->state,['proposed','approved','active'],true))
                ->form([Select::make('outcome')->label('Résultat')->options(['accepted'=>'Intérêt confirmé, contrat à traiter','declined'=>'Non retenu'])->required(),Hidden::make('revision')->required()])
                ->fillForm(fn(AcquisitionLead $record)=>['revision'=>$record->pilot?->revision])
                ->action(function(AcquisitionLead $record,array $data){app(PilotWorkflow::class)->decide(auth()->user(),$record->id,(int)$data['revision'],$data['outcome']);self::done();}),
        ];
    }
}
