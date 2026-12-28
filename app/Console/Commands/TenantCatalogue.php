<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\Shell\BinairePhp;
use App\Support\Shell\EnvironnementEcole;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

class TenantCatalogue extends Command
{
    protected $signature = 'tenant:catalogue {code} {--jury : Limiter aux 23 clés du lot 0160e5891} {--appliquer : Insérer les clés absentes}';

    protected $description = 'Contrôler le registre des permissions sans modifier les affectations';

    public function handle(): int
    {
        $tenant = Tenant::where('code', $this->argument('code'))->firstOrFail();
        $path = $tenant->cheminInstallationExistant();
        if (!$path || !is_file($path.'/app/Services/PermissionRegistry.php')
            || !$tenant->database_name || $tenant->database_name === config('database.connections.'.config('database.default').'.database')) {
            $this->error('Installation ou base de l’école non vérifiable.');
            return self::FAILURE;
        }

        $result = Process::path($path)->env(EnvironnementEcole::pour())->run([
            BinairePhp::detecter(), base_path('bin/catalogue-ecole.php'), $tenant->database_name,
            $this->option('appliquer') ? 'appliquer' : 'simulation',
            $this->option('jury') ? 'jury' : 'registre',
        ]);
        $data = json_decode($result->output(), true);
        if (!$result->successful() || !is_array($data['ajouts'] ?? null) || empty($data['total'])
            || ($data['simulation'] ?? null) !== !$this->option('appliquer')) {
            $this->error('Contrôle du registre impossible. Consulter les journaux de l’école.');
            return self::FAILURE;
        }

        $this->line(sprintf('%d clés contrôlées, %d %s.', $data['total'], count($data['ajouts']),
            $data['simulation'] ? 'manquantes' : 'ajoutées'));
        if ($data['simulation']) {
            foreach ($data['ajouts'] as $name) {
                $this->line($name);
            }
        }

        return self::SUCCESS;
    }
}
