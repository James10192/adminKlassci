<?php
namespace App\Console\Commands;
use App\Services\Saas\AcquisitionOutbox;
use Illuminate\Console\Command;
final class DispatchAcquisitionNotifications extends Command
{
    protected $signature='acquisition:dispatch-notifications {--limit=10}';
    protected $description='Traiter les notifications transactionnelles d’acquisition autorisées';
    public function handle(AcquisitionOutbox $outbox):int
    {
        $count=$outbox->dispatch((int)$this->option('limit'));
        $this->info("Notifications traitées : $count");
        return self::SUCCESS;
    }
}
