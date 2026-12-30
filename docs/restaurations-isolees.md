# Relecture automatique sur cPanel

Le dimanche, la commande `tenant:verifier-restauration --all` prépare une liste de sauvegardes. Sur cPanel, chaque archive de base doit être chiffrée et scellée. La commande ne vide plus la cible partagée. Chaque tentative crée une base et un compte jetables. Le contrôle refuse une identité qui voit une autre base métier. L’option de conservation est désactivée.

Pour relire une sélection précise, utiliser `php artisan tenant:restaurations-isolees --archive=123 --archive=456` en remplaçant les identifiants par ceux de sauvegardes complètes ou de bases. Un seul lot peut tourner à la fois. Le retour initial confirme la prise en charge. Seul le registre des vérifications donne le verdict de chaque archive.

Le planificateur Laravel doit tourner chaque minute. Tant que le lot existe, il appelle `php artisan tenant:restaurations-isolees --reprendre`. La même commande permet une reprise manuelle. Elle ne relance pas un import verrouillé. Une sortie sans reçu après 90 secondes et sans verrou est un échec. Un second essai repart de zéro dans une autre base. Un import est limité à 45 minutes. Les coupures MySQL de lecture autorisent deux reconnexions. La relecture ne doit jamais être lancée avec les identifiants de production d’une école.

En cas d’échec du nettoyage, conserver le lot chiffré et rétablir l’accès à UAPI avant de reprendre. Ne pas supprimer les verrous, déplacer les fichiers ou changer la clé applicative pendant le traitement. Les bilans agrégés figurent dans `storage/app/private/restaurations/<id>.json`. Ils ne contiennent ni dossier individuel ni identifiant de connexion. Les lignes historiques du registre contiennent les effectifs par table.

Prérequis du serveur mutualisé — UAPI MySQL, MariaDB locale, Bash, flock, nohup, timeout, OpenSSL, gunzip et client mysql. La relecture vérifie les bases et ne remplace pas un exercice de reprise du stockage des fichiers et de remise en service de l’application.
