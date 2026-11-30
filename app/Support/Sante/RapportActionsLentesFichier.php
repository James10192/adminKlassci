<?php

namespace App\Support\Sante;

use App\Models\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Lecture distante, strictement bornée, de l'agrégat technique d'une école. */
final class RapportActionsLentesFichier
{
    public const LIMITE = 100;

    public function lire(Tenant $tenant, mixed $jeton): ?array
    {
        // Utiliser l'hôte canonique du parc, jamais une URL fournie par
        // le rapport. Ne pas suivre de redirection avec un Bearer.
        $hote = $tenant->hote;
        if (! is_string($jeton) || $jeton === '' || preg_match('/\s/', $jeton)
            || ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD', $hote)) {
            return null;
        }

        try {
            $reponse = Http::acceptJson()->withToken($jeton)
                ->connectTimeout(2)->timeout(5)->withOptions(['allow_redirects' => false])
                ->get('https://'.$hote.'/api/cli/traces/lentes', ['heures' => 24, 'limite' => self::LIMITE]);
            if (! $reponse->successful()) {
                return null;
            }
            $json = $reponse->json();
            $data = $json['data'] ?? null;
            if (($json['success'] ?? false) !== true || ! is_array($data)
                || ($data['source'] ?? null) !== 'fichier' || ($data['actif'] ?? null) !== true
                || ! is_bool($data['tronque'] ?? null) || ! is_int($data['lignes_lues'] ?? null)
                || $data['lignes_lues'] < 0 || ! is_int($data['http_429'] ?? null) || $data['http_429'] < 0
                || ! is_array($data['actions'] ?? null) || ! array_is_list($data['actions'])
                || count($data['actions']) > self::LIMITE || ! is_array($data['seuils'] ?? null)) {
                return null;
            }
            // Ne garder que les champs techniques attendus, jamais le corps brut.
            $actions = [];
            foreach ($data['actions'] as $action) {
                if (! is_array($action) || ! in_array($action['type'] ?? null, ['requete', 'travail', 'commande'], true)
                    || ! is_string($action['nom'] ?? null) || ! preg_match('/^[A-Za-z0-9_.:\\\\-]{1,191}$/D', $action['nom'])) {
                    return null;
                }
                foreach (['nombre', 'mediane_ms', 'p95_ms', 'max_ms', 'mediane_sql', 'echecs', 'echantillons'] as $cle) {
                    if (! is_int($action[$cle] ?? null) || $action[$cle] < 0) {
                        return null;
                    }
                }
                if ($action['nombre'] < 1 || $action['echecs'] + $action['echantillons'] > $action['nombre']
                    || ! is_string($action['derniere'] ?? null)
                    || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $action['derniere'])) {
                    return null;
                }
                $actions[] = array_intersect_key($action, array_flip([
                    'type', 'nom', 'nombre', 'mediane_ms', 'p95_ms', 'max_ms',
                    'mediane_sql', 'echecs', 'echantillons', 'derniere',
                ]));
            }
            $seuils = [];
            foreach (['duree_ms', 'requetes_sql', 'temps_sql_ms', 'sql_max_ms', 'repetitions', 'echantillon_pct'] as $cle) {
                if (is_int($data['seuils'][$cle] ?? null) && $data['seuils'][$cle] >= 0) {
                    $seuils[$cle] = $data['seuils'][$cle];
                }
            }

            return [
                'actions' => $actions, 'seuils' => $seuils,
                'tronque' => $data['tronque'], 'lignes_lues' => $data['lignes_lues'], 'http_429' => $data['http_429'],
            ];
        } catch (\Throwable $e) {
            Log::warning('sante.actions_lentes.fichier_indisponible', ['tenant' => $tenant->code, 'erreur' => class_basename($e)]);

            return null;
        }
    }
}
