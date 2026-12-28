# Catalogue des permissions KLASSCIv2

Après les migrations et le nettoyage des caches, Master lit les clés canoniques du PermissionRegistry de la version installée. Le processus utilise l’environnement de l’école et vérifie le nom de sa base avant toute insertion. Seule la table permissions, garde web, reçoit les clés absentes. Les rôles, les affectations directes et les affectations par rôle restent inchangés. Aucun module n’est activé.

Le déploiement ignore cette étape avec --skip-migrations ou sur les produits dépourvus de PermissionRegistry. Une erreur pendant la synchronisation fait échouer le déploiement. Vérifier le journal de l’école avant de réessayer. Si la purge du cache échoue après validation des insertions, relancer la commande pour purger le cache sans créer de doublons.

## Rattrapage du lot 0160e5891

Depuis la racine de Master, après vérification de la sauvegarde, simuler d’abord sur presentation puis sur chaque code d’école. ISLG utilise le code islg. Remplacer CODE par le code de l’établissement.

```sh
php artisan tenant:catalogue CODE --jury
php artisan tenant:catalogue CODE --jury --appliquer
php artisan tenant:catalogue CODE --jury
```

L’option --jury vérifie l’empreinte des 23 noms du lot (9 départements et 14 harmonisations) avant toute écriture. Le dernier contrôle doit annoncer 23 clés contrôlées et 0 manquante. Vérifier ensuite le catalogue depuis Rôles et permissions dans Master sans enregistrer de rôle. Sans --jury, la commande vise tout le registre canonique.
