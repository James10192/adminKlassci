<?php
namespace App\Filament\Resources;

use App\Filament\Resources\AcquisitionLeadResource\Pages;
use App\Models\AcquisitionLead;
use App\Models\User;
use App\Services\Saas\AcquisitionWorkflow;
use App\Services\Saas\DemoScheduling;
use App\Services\Saas\SaasCapabilities;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

final class AcquisitionLeadResource extends Resource
{
    protected static ?string $model=AcquisitionLead::class;
    protected static ?string $navigationGroup='Commercial';
    protected static ?string $navigationLabel='Demandes de démonstration';
    protected static ?string $navigationIcon='heroicon-o-user-group';
    protected static ?string $modelLabel='demande';
    protected static ?string $pluralModelLabel='Demandes de démonstration';
    protected static ?string $slug='prospects';
    public static function canViewAny():bool {return Gate::allows(SaasCapabilities::ACQUISITION_VIEW)&&Schema::hasTable('acquisition_lead_events')&&Schema::hasTable('acquisition_demo_slots')&&Schema::hasTable('acquisition_pilots');}
    public static function canView(Model $record):bool {return static::canViewAny() && AcquisitionWorkflow::scope(AcquisitionLead::query(),auth()->user())->whereKey($record->getKey())->exists();}
    public static function canCreate():bool{return false;}
    public static function canEdit(Model $record):bool{return false;}
    public static function canDelete(Model $record):bool{return false;}
    public static function canDeleteAny():bool{return false;}
    public static function getGloballySearchableAttributes():array{return [];}
    public static function getEloquentQuery():Builder {
        // Never hydrate the encrypted contact fields into the table.
        return AcquisitionWorkflow::scope(parent::getEloquentQuery(),auth()->user())->select(['id','product','status','assigned_to','revision','created_at','updated_at'])->with(['owner:id,name','demoSlot:id,lead_id,starts_at','pilot:id,lead_id,state,revision,ends_on']);
    }
    public static function form(Form $form):Form{return $form->schema([]);}
    public static function ownerOptions():array{
        $roles=array_keys(array_filter(config('saas.capabilities_by_role',[]),fn($caps)=>in_array(SaasCapabilities::ACQUISITION_VIEW,$caps,true)&&in_array(SaasCapabilities::ACQUISITION_MANAGE,$caps,true)));
        return User::query()->where('is_active',true)->whereNull('deleted_at')->whereIn('role',$roles)->orderBy('name')->limit(100)->pluck('name','id')->all();
    }
    public static function table(Table $table):Table{
        return $table->defaultSort('created_at','desc')->emptyStateHeading('Aucune demande de démonstration')->emptyStateDescription('Les demandes reçues par le formulaire sécurisé apparaîtront ici.')->columns([
            Tables\Columns\TextColumn::make('id')->label('Référence')->limit(12)->searchable()->copyable(),
            Tables\Columns\TextColumn::make('product')->label('Solution')->badge()->sortable(),
            Tables\Columns\TextColumn::make('status')->label('Étape')->badge()->formatStateUsing(fn(string $state)=>AcquisitionWorkflow::LABELS[$state]??$state)->color(fn(string $state)=>match($state){'requested'=>'warning','qualified'=>'success','closed_lost'=>'gray',default=>'info'}),
            Tables\Columns\TextColumn::make('owner.name')->label('Responsable')->placeholder('À attribuer'),
            Tables\Columns\TextColumn::make('demoSlot.starts_at')->label('Démo (Abidjan)')->formatStateUsing(fn(AcquisitionLead $record)=>$record->demoSlot?app(DemoScheduling::class)->label($record->demoSlot):null)->placeholder('—'),
            Tables\Columns\TextColumn::make('pilot.state')->label('Pilote')->badge()->formatStateUsing(fn(string $state)=>\App\Services\Saas\PilotWorkflow::LABELS[$state]??$state)->placeholder('—')->toggleable(),
            Tables\Columns\TextColumn::make('pilot.ends_on')->label('Échéance')->date('d/m/Y')->placeholder('—')->toggleable(),
            Tables\Columns\TextColumn::make('created_at')->label('Reçue')->dateTime('d/m/Y H:i')->sortable(),
        ])->filters([
            Tables\Filters\SelectFilter::make('status')->label('Étape')->options(AcquisitionWorkflow::LABELS),
            Tables\Filters\SelectFilter::make('product')->label('Produit')->options(['universite'=>'Université','grande-ecole'=>'Grande École','college'=>'Collège','lms'=>'LMS','autre'=>'Autre']),
            Tables\Filters\Filter::make('unassigned')->label('Sans responsable')->visible(fn()=>Gate::allows(SaasCapabilities::ACQUISITION_ALL))->query(fn(Builder $query)=>$query->whereNull('assigned_to')),
        ])->actions([
            Tables\Actions\Action::make('details')->label('Fiche')->icon('heroicon-o-eye')->modalHeading('Coordonnées et historique')->modalSubmitAction(false)->modalCancelActionLabel('Fermer')
              ->modalContent(function(AcquisitionLead $record){
                  abort_unless(static::canView($record),403);
                  $details=app(AcquisitionWorkflow::class)->details(auth()->user(),$record->id);
                  $events=DB::table('acquisition_lead_events')->where('lead_id',$record->id)->orderByDesc('revision')->limit(50)->get();
                  $demoEvents=DB::table('acquisition_demo_events as e')->join('acquisition_demo_slots as s','s.id','=','e.slot_id')->where('e.lead_id',$record->id)->orderByDesc('e.id')->limit(50)->get(['e.action','e.created_at','s.starts_at']);
                  $notifications=DB::table('acquisition_outbox')->where('lead_id',$record->id)->orderByDesc('id')->limit(50)->get(['kind','state','attempts','provider_status','created_at','delivery_status','tracking_error','last_checked_at']);
                  $pilot=config('acquisition.pilots_enabled')?app(\App\Services\Saas\PilotWorkflow::class)->details(auth()->user(),$record->id):null;
                  return view('filament.acquisition.lead-details',compact('details','events','demoEvents','notifications','pilot'));
              }),
            Tables\Actions\Action::make('assign')->label('Attribuer')->icon('heroicon-o-user-plus')->visible(fn(AcquisitionLead $record)=>Gate::allows(SaasCapabilities::ACQUISITION_ASSIGN)&&$record->status!=='closed_lost')
              ->form([Forms\Components\Select::make('owner')->label('Responsable habilité')->options(fn()=>static::ownerOptions())->searchable()->required(),Forms\Components\Hidden::make('revision')->required()])
              ->fillForm(fn(AcquisitionLead $record)=>['owner'=>$record->assigned_to,'revision'=>$record->revision])
              ->action(function(AcquisitionLead $record,array $data){app(AcquisitionWorkflow::class)->assign(auth()->user(),$record->id,(int)$data['revision'],(int)$data['owner']);Notification::make()->title('Responsable enregistré')->success()->send();}),
            Tables\Actions\Action::make('inviteDemo')->label('Inviter à réserver')->icon('heroicon-o-envelope')
              ->visible(fn(AcquisitionLead $record)=>\App\Services\Saas\DemoInvitation::enabled()&&Gate::allows(SaasCapabilities::ACQUISITION_MANAGE)&&$record->assigned_to&&in_array($record->status,['contacted','qualified'],true)&&!$record->demoSlot)
              ->requiresConfirmation()->modalDescription('Une nouvelle invitation remplace la précédente. Le lien expire après 48 heures.')
              ->action(function(AcquisitionLead $record){app(\App\Services\Saas\DemoInvitation::class)->issue(auth()->user(),$record->id,$record->revision);Notification::make()->title('Invitation mise en file MailPulse')->success()->send();}),
            Tables\Actions\Action::make('bookDemo')->label('Planifier une démo')->icon('heroicon-o-calendar-days')
              ->visible(fn(AcquisitionLead $record)=>Gate::allows(SaasCapabilities::ACQUISITION_MANAGE)&&$record->assigned_to&&in_array($record->status,['contacted','qualified'],true)&&!$record->demoSlot)
              ->form([Forms\Components\Select::make('slot')->label('Créneau disponible (Abidjan)')->options(fn(AcquisitionLead $record)=>app(DemoScheduling::class)->options(auth()->user(),$record->id))->required()->searchable(),Forms\Components\Hidden::make('revision')->required()])
              ->fillForm(fn(AcquisitionLead $record)=>['revision'=>$record->revision])
              ->action(function(AcquisitionLead $record,array $data){app(DemoScheduling::class)->book(auth()->user(),$record->id,(int)$data['revision'],$data['slot']);Notification::make()->title('Rendez-vous enregistré — confirmation au prospect à effectuer')->success()->send();}),
            Tables\Actions\Action::make('resolveDemo')->label('Traiter la démo')->icon('heroicon-o-calendar')
              ->visible(fn(AcquisitionLead $record)=>Gate::allows(SaasCapabilities::ACQUISITION_MANAGE)&&$record->demoSlot!==null)
              ->form([Forms\Components\Select::make('outcome')->label('Résultat')->options(['cancelled'=>'Annulée','completed'=>'Effectuée','no_show'=>'Absent'])->required(),Forms\Components\Hidden::make('revision')->required(),Forms\Components\Hidden::make('slot')->required()])
              ->fillForm(fn(AcquisitionLead $record)=>['revision'=>$record->revision,'slot'=>$record->demoSlot?->id])
              ->action(function(AcquisitionLead $record,array $data){app(DemoScheduling::class)->resolve(auth()->user(),$record->id,(int)$data['revision'],$data['slot'],$data['outcome']);Notification::make()->title('Rendez-vous traité')->success()->send();}),
            ...\App\Filament\Support\PilotActions::make(),
            Tables\Actions\Action::make('advance')->label('Changer d’étape')->icon('heroicon-o-arrow-right')->visible(fn(AcquisitionLead $record)=>Gate::allows(SaasCapabilities::ACQUISITION_MANAGE)&&AcquisitionWorkflow::transitions($record->status)!==[])
              ->form(fn(AcquisitionLead $record)=>[Forms\Components\Select::make('status')->label('Étape suivante')->options(AcquisitionWorkflow::transitions($record->status))->required(),Forms\Components\Hidden::make('revision')->required()])
              ->fillForm(fn(AcquisitionLead $record)=>['revision'=>$record->revision])
              ->action(function(AcquisitionLead $record,array $data){app(AcquisitionWorkflow::class)->transition(auth()->user(),$record->id,(int)$data['revision'],$data['status']);Notification::make()->title('Étape enregistrée')->success()->send();}),
        ])->bulkActions([]);
    }
    public static function getPages():array{return ['index'=>Pages\ListAcquisitionLeads::route('/')];}
}
