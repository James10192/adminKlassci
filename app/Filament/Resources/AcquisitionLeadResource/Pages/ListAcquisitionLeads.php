<?php
namespace App\Filament\Resources\AcquisitionLeadResource\Pages;
use App\Filament\Resources\AcquisitionLeadResource;
use App\Models\AcquisitionLead;
use App\Services\Saas\AcquisitionWorkflow;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Components\Tab;
final class ListAcquisitionLeads extends ListRecords
{
    protected static string $resource=AcquisitionLeadResource::class;
    protected function getHeaderActions():array {
        return [
            \Filament\Actions\Action::make('publishDemo')->label('Publier un créneau')->icon('heroicon-o-calendar-days')
                ->visible(fn()=>\Illuminate\Support\Facades\Gate::allows(\App\Services\Saas\SaasCapabilities::ACQUISITION_ASSIGN))
                ->form([\Filament\Forms\Components\Select::make('owner')->label('Responsable')->options(fn()=>AcquisitionLeadResource::ownerOptions())->searchable()->required(),
                    \Filament\Forms\Components\DateTimePicker::make('start')->label('Début (heure Abidjan)')->seconds(false)->minutesStep(15)->format('Y-m-d H:i')->required()])
                ->action(function(array $data){app(\App\Services\Saas\DemoScheduling::class)->publish(auth()->user(),(int)$data['owner'],$data['start']);\Filament\Notifications\Notification::make()->title('Créneau publié')->success()->send();}),
            \Filament\Actions\Action::make('withdrawDemo')->label('Retirer un créneau')
                ->visible(fn()=>\Illuminate\Support\Facades\Gate::allows(\App\Services\Saas\SaasCapabilities::ACQUISITION_ASSIGN))
                ->form([\Filament\Forms\Components\Select::make('slot')->label('Créneau libre (Abidjan)')->options(fn()=>app(\App\Services\Saas\DemoScheduling::class)->openOptions(auth()->user()))->searchable()->required()])
                ->action(function(array $data){app(\App\Services\Saas\DemoScheduling::class)->withdraw(auth()->user(),$data['slot']);\Filament\Notifications\Notification::make()->title('Créneau retiré')->success()->send();}),
        ];
    }
    public function getTabs():array{
        abort_unless(AcquisitionLeadResource::canViewAny(),403);
        $counts=AcquisitionWorkflow::scope(AcquisitionLead::query(),auth()->user())->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total','status');
        $tabs=['all'=>Tab::make('Toutes')];
        foreach(AcquisitionWorkflow::LABELS as $status=>$label){
            $tabs[$status]=Tab::make($label)->badge((string)($counts[$status]??0))->modifyQueryUsing(fn($query)=>$query->where('status',$status));
        }
        return $tabs;
    }
}
