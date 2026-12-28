<?php

namespace App\Domain\Deploiement;

use Illuminate\Database\Connection;
use RuntimeException;

final class CataloguePermissions
{
    /** Ne manipule que le catalogue, jamais les rôles ni les tables d'affectation. */
    public function ajouter(Connection $db, array $noms, bool $simulation): array
    {
        if (!$noms || count($noms) !== count(array_unique($noms))) {
            throw new RuntimeException('Registre vide ou ambigu.');
        }
        foreach ($noms as $nom) {
            if (!is_string($nom) || trim($nom) !== $nom || $nom === '') {
                throw new RuntimeException('Nom de permission invalide.');
            }
        }

        return $db->transaction(function () use ($db, $noms, $simulation) {
            $table = $db->table('permissions')->where('guard_name', 'web');
            $manquantes = array_values(array_diff($noms, $table->pluck('name')->all()));
            if (!$simulation && $manquantes) {
                $date = now();
                $db->table('permissions')->insert(array_map(fn ($nom) => [
                    'name' => $nom, 'guard_name' => 'web',
                    'created_at' => $date, 'updated_at' => $date,
                ], $manquantes));
                if (array_diff($noms, $table->pluck('name')->all())) {
                    throw new RuntimeException('Catalogue incomplet après insertion.');
                }
            }

            return $manquantes;
        }, 3);
    }
}
