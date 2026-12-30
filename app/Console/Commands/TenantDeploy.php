<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\TenantDeployment;
use App\Support\Git\NomDeBranche;
use App\Support\Shell\BinairePhp;
use App\Support\Shell\EnvironnementEcole;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

class TenantDeploy extends Command
{
    // Le worker dispose de 1 800 s. Deux dumps de 420 s et Composer
    // laissent encore 240 s pour Git, les caches et les autres étapes.
    private const DELAI_COMPOSER = 720;

    protected $signature = 'tenant:deploy
                            {tenant? : Code du tenant (si omis, déploie tous les tenants actifs)}
                            {--branch= : Branche Git à déployer (si différente de celle configurée)}
                            {--skip-backup : Ne pas créer de backup avant le déploiement}
                            {--skip-migrations : Ne pas exécuter les migrations}
                            {--all : Forcer le déploiement de tous les tenants (actifs + suspendus)}
                            {--par= : Identifiant du membre qui a demandé le déploiement (file d\'attente, CLI)}';

    protected $description = 'Déployer les mises à jour d\'un tenant (Git pull + Composer + Migrations + Cache)';

    public function handle(): int
    {
        $tenantCode = $this->argument('tenant');
        $branchOverride = $this->option('branch');
        $skipBackup = $this->option('skip-backup');
        $skipMigrations = $this->option('skip-migrations');
        $deployAll = $this->option('all');

        // Avant toute autre chose, et surtout avant tout processus : ce nom finit
        // dans un appel a git sur le serveur qui heberge tous les tenants.
        if ($branchOverride !== null && ($motif = NomDeBranche::motifDeRefus($branchOverride)) !== null) {
            $this->error("❌ Branche refusée : {$motif}");
            return 1;
        }

        // Validate required env variables
        $productionPath = config('app.production_path', env('PRODUCTION_PATH'));
        if (!$productionPath) {
            $this->error('❌ La variable PRODUCTION_PATH n\'est pas définie dans le .env.');
            $this->line('   Exemple: PRODUCTION_PATH=/home/c2569688c/public_html/');
            return 1;
        }

        if ($tenantCode) {
            $tenant = Tenant::where('code', $tenantCode)->first();

            if (!$tenant) {
                $this->error("❌ Tenant '{$tenantCode}' introuvable.");
                return 1;
            }

            return $this->deployTenant($tenant, $branchOverride, $skipBackup, $skipMigrations);
        }

        // Deploy multiple tenants
        $query = Tenant::query();
        if (!$deployAll) {
            $query->active();
        }

        $tenants = $query->get();

        if ($tenants->isEmpty()) {
            $this->warn('⚠️  Aucun tenant à déployer.');
            return 0;
        }

        $this->info("🚀 Déploiement de {$tenants->count()} tenant(s)...");
        $this->newLine();

        $bar = $this->output->createProgressBar($tenants->count());
        $bar->start();

        $successCount = 0;
        $failureCount = 0;

        foreach ($tenants as $tenant) {
            $result = $this->deployTenant($tenant, $branchOverride, $skipBackup, $skipMigrations, false);
            if ($result === 0) {
                $successCount++;
            } else {
                $failureCount++;
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);
        $this->info("✅ Déploiements terminés : {$successCount} réussis, {$failureCount} échoués");

        return $failureCount > 0 ? 1 : 0;
    }

    private function deployTenant(
        Tenant $tenant,
        ?string $branchOverride = null,
        bool $skipBackup = false,
        bool $skipMigrations = false,
        bool $verbose = true
    ): int {
        $startTime = microtime(true);
        $branch = $branchOverride ?? $tenant->git_branch ?? 'presentation';
        $tenantPath = (string) ($tenant->cheminInstallation() ?? $tenant->dossierInstallation());

        if ($verbose) {
            $this->info("🚀 Déploiement de '{$tenant->code}' sur '{$tenantPath}' (branche: {$branch})...");
            $this->newLine();
        }

        // La branche configuree (tenants.git_branch) passe la meme garde que --branch :
        // elle s'ecrit aussi depuis Filament et depuis tenant:discover.
        if (($motif = NomDeBranche::motifDeRefus($branch)) !== null) {
            $this->error("❌ Branche refusée pour '{$tenant->code}' : {$motif}");
            \Log::warning("Déploiement refusé : branche invalide pour {$tenant->code}", ['motif' => $motif]);
            return 1;
        }

        // Verify directory exists before proceeding
        if (($introuvable = $tenant->motifDossierIntrouvable()) !== null) {
            $this->error("❌ Déploiement impossible : {$introuvable}");
            $this->line("   Renseignez « Dossier sur le serveur » dans la fiche, ou lancez « Actualiser les tenants ».");
            return 1;
        }

        // La branche doit exister sur origin — verifie avant la mise en maintenance,
        // pour ne pas couper un site sur une faute de frappe.
        if (!$this->brancheExisteSurOrigin($tenantPath, $branch)) {
            $this->error("❌ Branche '{$branch}' introuvable sur origin pour '{$tenant->code}'.");
            \Log::warning("Déploiement refusé : branche absente d'origin pour {$tenant->code}", ['branch' => $branch]);
            return 1;
        }

        // Detect PHP binary (cPanel uses versioned paths)
        $phpBin = BinairePhp::detecter();
        // Detect Composer binary
        $composerBin = $this->detectComposerBinary($tenantPath);

        if ($verbose) {
            $this->line("   PHP : {$phpBin}");
            $this->line('   Composer : ' . implode(' ', $composerBin));
        }

        $deployment = TenantDeployment::create([
            'tenant_id' => $tenant->id,
            'git_branch' => $branch,
            'git_commit_hash' => null,
            'status' => 'in_progress',
            // Depuis la file (CLI, webhook), personne n'est connecté : l'auteur arrive par --par.
            'deployed_by_user_id' => $this->option('par') ?: auth()->id(),
            'started_at' => now(),
            'deployment_log' => [],
        ]);

        $steps = [];
        $maintenance = false;

        try {
            // Step 1: Backup (optional)
            if (!$skipBackup) {
                if ($verbose) $this->line('📦 Création d\'un backup...');
                $t = microtime(true);
                if ($this->call('tenant:backup', ['tenant' => $tenant->code, '--type' => 'database_only']) !== self::SUCCESS) {
                    $steps[] = ['step' => 'backup', 'status' => 'failed', 'output' => 'Sauvegarde échouée.', 'duration_ms' => (int)((microtime(true) - $t) * 1000)];
                    throw new \RuntimeException('Sauvegarde impossible. Déploiement interrompu avant la maintenance.');
                }
                $steps[] = ['step' => 'backup', 'status' => 'ok', 'output' => 'Backup BDD créé avec succès.', 'duration_ms' => (int)((microtime(true) - $t) * 1000)];
                $deployment->update(['deployment_log' => $steps]);
            }

            // Step 2: Maintenance mode ON
            if ($verbose) $this->line('🔧 Activation du mode maintenance...');
            $t = microtime(true);
            $out = $this->runProcess($tenantPath, [$phpBin, 'artisan', 'down', '--retry=60', '--secret=klassci-deploy'], true);
            $maintenance = true;
            $steps[] = ['step' => 'maintenance_on', 'status' => 'ok', 'output' => trim($out) ?: 'Mode maintenance activé.', 'duration_ms' => (int)((microtime(true) - $t) * 1000)];
            $deployment->update(['deployment_log' => $steps]);

            // Step 3: Git checkout + pull
            // On s'assure d'abord d'être sur la bonne branche avant de pull,
            // pour éviter un merge cross-branch (ex: git pull origin presentation dans hetec/).
            if ($verbose) $this->line('📥 Git checkout + pull...');
            $t = microtime(true);
            // argv, jamais une chaine : aucun shell ne relit le nom de branche.
            // Pas de `--` apres la branche : il couperait le DWIM qui cree la branche
            // locale de suivi au premier deploiement. Un nom en `-…` est refuse plus haut.
            $checkoutOut = $this->runProcess($tenantPath, ['git', 'fetch', 'origin'], true)
                . $this->runProcess($tenantPath, ['git', 'checkout', $branch], true);
            $out = $this->runProcess($tenantPath, ['git', 'pull', 'origin', $branch], true);
            $steps[] = ['step' => 'git_pull', 'status' => 'ok', 'output' => trim($checkoutOut . "\n" . $out), 'duration_ms' => (int)((microtime(true) - $t) * 1000)];
            $deployment->update(['deployment_log' => $steps]);

            // Get commit info
            $commitHash = trim($this->runProcess($tenantPath, ['git', 'rev-parse', 'HEAD'], true));
            $commitInfo = trim($this->runProcess($tenantPath, ['git', 'log', '-1', '--format=%H|%an|%ae|%s|%ai'], true));
            $commitParts = explode('|', $commitInfo);
            $steps[] = [
                'step' => 'commit_info',
                'status' => 'ok',
                'output' => $commitInfo,
                'commit' => [
                    'hash'    => $commitParts[0] ?? $commitHash,
                    'author'  => $commitParts[1] ?? 'N/A',
                    'email'   => $commitParts[2] ?? '',
                    'message' => $commitParts[3] ?? 'N/A',
                    'date'    => $commitParts[4] ?? '',
                ],
                'duration_ms' => 0,
            ];
            $deployment->update(['deployment_log' => $steps]);

            // Step 4: Composer install
            if ($verbose) $this->line('📦 Composer install...');
            $t = microtime(true);
            $out = $this->runProcess($tenantPath, [...$composerBin, 'install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--ignore-platform-reqs'], true, self::DELAI_COMPOSER);
            $steps[] = ['step' => 'composer_install', 'status' => 'ok', 'output' => trim($out), 'duration_ms' => (int)((microtime(true) - $t) * 1000)];
            $deployment->update(['deployment_log' => $steps]);

            // Step 5: Migrations
            if (!$skipMigrations) {
                if ($verbose) $this->line('🗄️  Exécution des migrations...');
                $t = microtime(true);
                [$migrateStatus, $migrateOut] = $this->runMigrations($tenantPath, $phpBin);
                $steps[] = ['step' => 'migrations', 'status' => $migrateStatus, 'output' => trim($migrateOut), 'duration_ms' => (int)((microtime(true) - $t) * 1000)];
                $deployment->update(['deployment_log' => $steps]);
                // Only abort if it's a real failure (not "table already exists")
                if ($migrateStatus === 'failed') {
                    throw new \Exception("Migration échouée :\n{$migrateOut}");
                }
            }

            // Step 6: Clear all caches
            if ($verbose) $this->line('🧹 Nettoyage des caches...');
            $t = microtime(true);
            foreach (['config:clear', 'cache:clear', 'view:clear', 'route:clear', 'event:clear'] as $cmd) {
                $this->runProcess($tenantPath, [$phpBin, 'artisan', $cmd]);
            }
            $steps[] = ['step' => 'cache_clear', 'status' => 'ok', 'output' => 'config:clear, cache:clear, view:clear, route:clear, event:clear', 'duration_ms' => (int)((microtime(true) - $t) * 1000)];
            $deployment->update(['deployment_log' => $steps]);

            // Les produits sans registre ne suivent pas le modèle KLASSCIv2.
            if (!$skipMigrations && is_file($tenantPath.'/app/Services/PermissionRegistry.php')) {
                $t = microtime(true);
                $status = \Illuminate\Support\Facades\Artisan::call('tenant:catalogue', [
                    'code' => $tenant->code, '--appliquer' => true,
                ]);
                $steps[] = [
                    'step' => 'catalogue', 'status' => $status === 0 ? 'ok' : 'failed',
                    'output' => trim(\Illuminate\Support\Facades\Artisan::output()),
                    'duration_ms' => (int) ((microtime(true) - $t) * 1000),
                ];
                $deployment->update(['deployment_log' => $steps]);
                if ($status !== 0) {
                    throw new \RuntimeException('Échec du contrôle du catalogue des permissions.');
                }
            }

            // Step 7: Rebuild optimized caches
            // NOTE: config:cache et route:cache sont volontairement omis :
            // - config:cache : InstallationHelper vérifie l'état de la BDD dynamiquement
            // - route:cache  : incompatible avec les routes définies via closures (InvalidSignatureException)
            if ($verbose) $this->line('🔄 Reconstruction des caches...');
            $t = microtime(true);
            $steps[] = ['step' => 'cache_rebuild', 'status' => 'ok', 'output' => 'config:cache et route:cache omis intentionnellement (closures + InstallationHelper)', 'duration_ms' => (int)((microtime(true) - $t) * 1000)];
            $deployment->update(['deployment_log' => $steps]);

            // Step 8: Fix permissions
            if ($verbose) $this->line('🔐 Correction des permissions...');
            $t = microtime(true);
            $this->runProcess($tenantPath, ['chmod', '-R', '775', 'storage', 'bootstrap/cache']);
            $steps[] = ['step' => 'permissions', 'status' => 'ok', 'output' => 'chmod -R 775 storage bootstrap/cache', 'duration_ms' => (int)((microtime(true) - $t) * 1000)];
            $deployment->update(['deployment_log' => $steps]);

            // Step 9: Maintenance mode OFF
            if ($verbose) $this->line('✅ Désactivation du mode maintenance...');
            $t = microtime(true);
            $out = $this->runProcess($tenantPath, [$phpBin, 'artisan', 'up'], true);
            $maintenance = false;
            $steps[] = ['step' => 'maintenance_off', 'status' => 'ok', 'output' => trim($out) ?: 'Site remis en ligne.', 'duration_ms' => (int)((microtime(true) - $t) * 1000)];
            $deployment->update(['deployment_log' => $steps]);

            $duration = (int) (microtime(true) - $startTime);

            $deployment->update([
                'git_commit_hash' => $commitHash,
                'status' => 'success',
                'completed_at' => now(),
                'duration_seconds' => $duration,
                'deployment_log' => $steps,
            ]);

            $tenant->update([
                'git_commit_hash' => $commitHash,
                'last_deployed_at' => now(),
            ]);

            if ($verbose) {
                $this->newLine();
                $this->displayDeploymentInfo($deployment, $tenant);
            }

            return 0;

        } catch (\Exception $e) {
            // Un échec de sauvegarde ne doit pas changer l’état du site.
            try {
                if ($maintenance) {
                    $this->runProcess($tenantPath, [$phpBin, 'artisan', 'up']);
                }
            } catch (\Exception) {
                // Ignore — site may already be up or path wrong
            }

            $duration = (int) (microtime(true) - $startTime);

            $steps[] = ['step' => 'error', 'status' => 'failed', 'output' => $e->getMessage(), 'duration_ms' => 0];

            $deployment->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
                'duration_seconds' => $duration,
                'deployment_log' => $steps,
            ]);

            if ($verbose) {
                $this->newLine();
                $this->error("❌ Erreur de déploiement : {$e->getMessage()}");
                $this->newLine();
            }

            \Log::error("Erreur déploiement tenant {$tenant->code}", [
                'error' => $e->getMessage(),
                'path' => $tenantPath,
                'branch' => $branch,
            ]);

            return 1;
        }
    }

    /**
     * Run migrations, tolerating "table already exists" errors.
     * Returns ['ok'|'warning'|'failed', output].
     */
    private function runMigrations(string $directory, string $phpBin): array
    {
        $result = Process::path($directory)->env($this->environnement())->run([$phpBin, 'artisan', 'migrate', '--force']);
        $output = trim($result->output() . $result->errorOutput());

        if ($result->successful()) {
            return ['ok', $output];
        }

        // "Table already exists" means migrations ran but some are already applied outside
        // the migrations table — treat as warning, not fatal error.
        if (str_contains($output, 'already exists') || str_contains($output, 'Base table or view already exists')) {
            return ['warning', $output];
        }

        return ['failed', $output];
    }

    /**
     * Run a command in the given directory, as an argv array: no shell parses it,
     * so no argument can inject another command. stdout and stderr are both
     * returned (git writes its progress to stderr, which `2>&1` used to merge).
     * Throws an exception if the command fails.
     *
     * @param list<string> $command
     */
    private function runProcess(string $directory, array $command, bool $returnOutput = false, int $timeout = 60): string
    {
        $env = $this->environnement();
        if ($timeout === self::DELAI_COMPOSER) {
            $env['COMPOSER_PROCESS_TIMEOUT'] = (string) $timeout;
        }
        $result = Process::path($directory)->timeout($timeout)->env($env)->run($command);

        if (!$result->successful()) {
            throw new \Exception(
                "Commande échouée dans {$directory}:\n"
                . '  CMD : ' . implode(' ', $command) . "\n"
                . "  STDOUT : " . trim($result->output()) . "\n"
                . "  STDERR : " . trim($result->errorOutput())
            );
        }

        return $returnOutput ? $result->output() . $result->errorOutput() : '';
    }

    /**
     * `git ls-remote --exit-code` rend 2 quand aucune reference ne correspond.
     * On passe la reference complete : un motif nu matcherait aussi un suffixe
     * (`main` trouverait `feat/main`).
     */
    private function brancheExisteSurOrigin(string $directory, string $branch): bool
    {
        return Process::path($directory)->env($this->environnement())
            ->run(['git', 'ls-remote', '--exit-code', '--heads', 'origin', "refs/heads/{$branch}"])
            ->successful();
    }

    /**
     * Environnement de l'école, sans celui d'adminKlassci (voir EnvironnementEcole).
     *
     * @return array<string, string|false>
     */
    private function environnement(): array
    {
        return EnvironnementEcole::pour();
    }

    /**
     * Detect Composer binary: prefer composer.phar in tenant dir, then system.
     * Returned as argv (the tenant path is never re-read by a shell).
     *
     * @return list<string>
     */
    private function detectComposerBinary(string $tenantPath): array
    {
        if (file_exists("{$tenantPath}/composer.phar")) {
            return [BinairePhp::detecter(), "{$tenantPath}/composer.phar"];
        }

        foreach (['/usr/local/bin/composer', '/usr/bin/composer'] as $file) {
            if (file_exists($file)) {
                return [$file];
            }
        }

        return ['composer']; // PATH fallback
    }

    private function displayDeploymentInfo(TenantDeployment $deployment, Tenant $tenant): void
    {
        $this->table(
            ['Propriété', 'Valeur'],
            [
                ['ID Déploiement', $deployment->id],
                ['Tenant', $tenant->name . ' (' . $tenant->code . ')'],
                ['Branche', $deployment->git_branch],
                ['Commit', $deployment->git_commit_hash ? substr($deployment->git_commit_hash, 0, 8) : 'N/A'],
                ['Statut', '✅ ' . $deployment->status],
                ['Durée', $deployment->duration_seconds . ' secondes'],
                ['Démarré', $deployment->started_at->format('Y-m-d H:i:s')],
                ['Terminé', $deployment->completed_at->format('Y-m-d H:i:s')],
            ]
        );

        $this->newLine();
        $this->info("✅ Déploiement de '{$tenant->code}' terminé avec succès !");
        $this->newLine();
    }
}
