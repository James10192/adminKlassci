<?php

namespace App\Console\Commands;

use App\Domain\Exploitation\Sauvegarde\BacRestauration;
use App\Domain\Exploitation\Sauvegarde\ControleCopie;
use App\Domain\Exploitation\Sauvegarde\ImportAutonome;
use App\Models\TenantBackup;
use App\Models\VerificationRestauration;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/** Chaque passage consomme un état durable. Aucun worker PHP ne doit attendre MySQL pendant l'import. */
class RestaurationsIsolees extends Command
{
    protected $signature = 'tenant:restaurations-isolees {--archive=*} {--reprendre}';

    protected $description = 'Planifier des relectures isolées par identifiant de sauvegarde ou reprendre le lot courant';

    public static function racine(): string
    {
        return storage_path('app/private/restaurations');
    }

    public function handle(BacRestauration $bac, ImportAutonome $import, ControleCopie $controle): int
    {
        $dir = self::racine();
        $etat = "$dir/lot.enc";
        $reprise = $this->option('reprendre');
        if ($reprise && ! is_file($etat)) {
            return self::SUCCESS;
        }
        $masque = umask(0077);
        File::ensureDirectoryExists($dir, 0700);
        $lock = fopen("$dir/lot.lock", 'ce');
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return $reprise ? self::SUCCESS : self::FAILURE;
            }
            clearstatcache();
            if (! $reprise) {
                $ids = array_unique(array_map('intval', $this->option('archive')));
                if (! $ids || is_file($etat)) {
                    $this->error('Lot actif ou liste vide.');

                    return self::FAILURE;
                }
                $lot = [];
                foreach ($ids as $id) {
                    $b = TenantBackup::completed()->findOrFail($id);
                    $lot[] = ['id' => $b->id, 'tenant' => $b->tenant_id, 'essai' => 1, 'debut' => time()];
                }
                $this->sauver($lot);
            }
            if (! is_file($etat)) {
                return self::SUCCESS;
            }
            $lot = Crypt::decrypt(file_get_contents($etat));
            $failed = false;
            while ($lot) {
                $job = $lot[0];
                $failed = $job['echec_precedent'] ?? false;
                $id = $job['id'];
                $d = "$dir/$id-".$job['essai'];
                if (! isset($job['identite'])) {
                    $identite = $bac->identite();
                    if ($bac->inventaire($identite['user']) !== [false, false]) {
                        throw new \RuntimeException('Collision de destination temporaire');
                    }
                    File::ensureDirectoryExists($d, 0700);
                    $job['identite'] = $identite;
                    $job['lance'] = time();
                    $lot[0] = $job;
                    $this->sauver($lot);
                    try {
                        $b = TenantBackup::completed()->where('tenant_id', $job['tenant'])->findOrFail($id);
                        if (! $b->est_chiffre || ! $b->est_authentifie || ! is_file($b->database_backup_path)) {
                            throw new \RuntimeException('Archive scellée requise');
                        }
                        $bac->creer($identite);
                        ImportAutonome::ecrire("$d/autorise", '1');
                        $import->lancer($d, $b->database_backup_path, $bac->cible($identite['user']), $identite);
                        $this->info("Archive $id en cours, tentative ".$job['essai']);

                        return self::SUCCESS;
                    } catch (Throwable $e) {
                        $this->error("Préparation impossible pour $id (".get_class($e).').');
                        ImportAutonome::ecrire("$d/fin", '125');
                    }
                }
                $code = $job['code'] ?? $import->resultat($d, time() - $job['lance']);
                if ($code === null) {
                    return self::SUCCESS;
                }
                if (! isset($job['rapport'])) {
                    $rapport = ['erreur' => "Import interrompu (code $code)"];
                    if ($code === 0) {
                        try {
                            $rapport = ControleCopie::avecReconnexion(fn () => $controle->examiner($bac->ouvrir($job['identite'])));
                            if ($rapport['orphelins']) {
                                $rapport['erreur'] = 'Références orphelines détectées';
                            }
                        } catch (Throwable $e) {
                            $rapport = ['erreur' => 'Contrôle impossible ('.get_class($e).' '.$e->getCode().')'];
                        }
                    }
                    $lot[0]['code'] = $job['code'] = $code;
                    $lot[0]['rapport'] = $job['rapport'] = $rapport;
                    $this->sauver($lot);
                }
                // Si cPanel est indisponible, le passage suivant reprend ici sans rejouer l’import.
                $bac->nettoyer($job['identite']['user']);
                $rapport = $job['rapport'];
                if ($code !== 0 && $job['essai'] < 2) {
                    unset($job['code'], $job['identite'], $job['rapport'], $job['lance']);
                    $job['essai']++;
                    $lot[0] = $job;
                } else {
                    if (DB::connection()->getDriverName() === 'mysql') {
                        DB::purge();
                    }
                    $raison = $rapport['erreur'] ?? null;
                    VerificationRestauration::updateOrCreate([
                        'tenant_id' => $job['tenant'], 'tenant_backup_id' => $id,
                        'verifiee_at' => date('Y-m-d H:i:s', $job['debut']),
                    ], [
                        'verdict' => $raison ? 'echouee' : 'reussie', 'raison' => $raison,
                        'tables_restaurees' => $rapport['tables'] ?? 0,
                        'lignes_par_table' => $rapport['lignes'] ?? [],
                        'duree_secondes' => time() - $job['debut'],
                    ]);
                    $bilan = [
                        'id' => $id, 'essai' => $job['essai'], 'tables' => $rapport['tables'] ?? 0,
                        'total' => array_sum($rapport['lignes'] ?? []), 'relations' => $rapport['relations'] ?? 0,
                        'orphelins' => $rapport['orphelins'] ?? null, 'sha256' => $rapport['empreinte'] ?? null,
                        'erreur' => $raison, 'nettoyage' => true,
                    ];
                    ImportAutonome::ecrire("$dir/$id.json", json_encode($bilan, JSON_THROW_ON_ERROR));
                    if ($raison) {
                        logger()->error('Restauration isolée échouée', $bilan);
                    }
                    $this->line(json_encode($bilan));
                    $failed = $failed || $raison !== null;
                    array_shift($lot);
                    if ($lot) {
                        $lot[0]['debut'] = time();
                        $lot[0]['echec_precedent'] = $failed;
                    }
                }
                if (is_dir($d) && ! File::deleteDirectory($d)) {
                    throw new \RuntimeException('Retrait du répertoire impossible');
                }
                $this->sauver($lot);
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        } finally {
            fclose($lock);
            umask($masque);
        }
    }

    private function sauver(array $lot): void
    {
        $path = self::racine().'/lot.enc';
        if ($lot) {
            ImportAutonome::ecrire($path, Crypt::encrypt($lot));
        } else {
            unlink($path);
        }
    }
}
