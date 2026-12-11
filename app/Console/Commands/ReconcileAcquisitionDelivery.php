<?php
namespace App\Console\Commands;
use App\Services\Saas\AcquisitionDelivery;
use Illuminate\Console\Command;
final class ReconcileAcquisitionDelivery extends Command
{
    protected $signature='acquisition:reconcile-delivery {--limit=10}';
    protected $description='Consulter les statuts MailPulse sans renvoyer de message';
    public function handle(AcquisitionDelivery $delivery):int{
        $this->info('Notifications vérifiées : '.$delivery->reconcile((int)$this->option('limit')));
        return self::SUCCESS;
    }
}
