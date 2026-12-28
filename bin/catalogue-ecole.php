<?php

// Processus CLI isolé, lancé depuis le répertoire de l'école par Master.
use App\Domain\Deploiement\CataloguePermissions;
use App\Services\PermissionRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

if (PHP_SAPI !== 'cli' || $argc !== 4 || !in_array($argv[2], ['simulation', 'appliquer'], true)
    || !in_array($argv[3], ['registre', 'jury'], true)) {
    exit(1);
}

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/../app/Domain/Deploiement/CataloguePermissions.php';

try {
    $db = DB::connection();
    if ($argv[1] === '' || $db->getDatabaseName() !== $argv[1]) {
        throw new RuntimeException('Base inattendue.');
    }
    $noms = app(PermissionRegistry::class)->all()->keys();
    if ($argv[3] === 'jury') {
        $noms = $noms->filter(fn ($nom) => str_starts_with($nom, 'lmd.departements.')
            || str_starts_with($nom, 'lmd.harmonisation.'))->sort()->values();
        if ($noms->count() !== 23 || hash('sha256', $noms->implode("\n")) !== '6c251a9dc1e7710e48e62b24e2bfb7aedd1b2f483c92b322a5550476c83a4ece') {
            throw new RuntimeException('Périmètre inattendu.');
        }
    }
    $simulation = $argv[2] === 'simulation';
    $ajouts = (new CataloguePermissions)->ajouter($db, $noms->all(), $simulation);
    if (!$simulation) {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    echo json_encode(['total' => $noms->count(), 'simulation' => $simulation, 'ajouts' => $ajouts], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    report($e);
    fwrite(STDERR, "Échec du contrôle du catalogue de l’école.\n");
    exit(1);
}
