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
