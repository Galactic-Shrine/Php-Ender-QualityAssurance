# Migration Ender alpha.9 vers alpha.10

L'alpha.10 apporte Odyssey Admin alpha.3. Odyssey TE reste en alpha.3. Les appels existants aux tableaux de bord, aux routes et au stockage JSON restent compatibles.

## Installation et vérification

Sauvegarder les personnalisations, les fichiers Composer et les données persistantes avant d'appliquer les sources. Dans le workspace :

```powershell
composer update galactic-shrine/odyssey-admin --no-interaction
composer run lint
composer run test
```

Le stockage SQLite n'est pas activé automatiquement et son extension reste facultative pour les utilisateurs du stockage JSON. L'administration n'est pas montée automatiquement. Aucun accès réseau n'est ajouté au rendu des pages.

## Activer le rapport des mises à jour

Ajouter `Releases: $TrustedReleaseManifests` au constructeur de `PluginDashboard`, `EditablePluginDashboard` ou `OdysseyAdminRoutes`. La valeur est une liste de `GalacticShrine\Odyssey\Plugin\PluginManifest`. Les nouveaux libellés passent par la fonction de traduction existante ; voir `ODYSSEY-ADMIN-ALPHA3.md`.

## Passer volontairement de JSON à SQLite

Cette opération est facultative. Un simple changement de backend ne copie pas les données. Arrêter les processus qui modifient l'administration, sauvegarder le fichier JSON et enregistrer les mêmes plugins de confiance avant la migration. Le dossier de destination doit être privé, local et accessible en écriture.

```php
use GalacticShrine\Odyssey\Admin\Storage\JsonPluginStateStore;
use GalacticShrine\Odyssey\Admin\Storage\SqlitePluginStateStore;

$Source = new JsonPluginStateStore($ProjectRoot . '/var/odyssey-plugins.json');
$Snapshot = $Source->Load();
$Candidate = clone $Environment->Plugins();
if ($Snapshot['plugins'] !== []) {
    $Candidate->ImportStates($Snapshot['plugins']);
}
$Destination = new SqlitePluginStateStore(
    new PDO('sqlite:' . $ProjectRoot . '/var/odyssey.sqlite'), 'main-webapp'
);
$Destination->Save(0, $Candidate->ExportStates());
```

L'import valide les données face aux plugins enregistrés. `Save(0, ...)` refuse d'écraser une destination déjà initialisée. La destination démarre à la révision 1, indépendamment de la révision JSON : les anciens formulaires doivent être fermés et les pages rechargées après la bascule. Configurer ensuite toutes les instances de l'application avec la même base locale et la même clé, puis reprendre le service. Conserver la sauvegarde JSON ; aucun fichier source n'est supprimé par cette procédure.

Le stockage SQLite exige une connexion PDO dédiée, sans transaction déjà ouverte. En environnement multi-hôte, conserver un contrat de stockage adapté à une base partagée ; ce backend SQLite ne fournit pas cette capacité.
