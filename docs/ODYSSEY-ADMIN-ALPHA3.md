# Ender alpha.10 — Odyssey Admin alpha.3

Cette version prolonge l'administration des plugins introduite dans l'alpha.9. Odyssey TE reste en alpha.3 ; aucune dépendance Symfony ou Twig n'est ajoutée.

## Persistance SQLite optionnelle

`GalacticShrine\Odyssey\Admin\Storage\SqlitePluginStateStore` implémente le même contrat que le stockage JSON. Il nécessite `ext-pdo_sqlite` uniquement lorsqu'il est utilisé.

```php
use GalacticShrine\Odyssey\Admin\PluginAdministration;
use GalacticShrine\Odyssey\Admin\Storage\SqlitePluginStateStore;

// Le dossier var existe, est privé et dispose des permissions adaptées.
$Database = new PDO('sqlite:' . $ProjectRoot . '/var/odyssey.sqlite');
$Store = new SqlitePluginStateStore($Database, 'main-webapp');
$Administration = new PluginAdministration($Environment->Plugins(), $Store);
$Snapshot = $Administration->Refresh();
```

Le constructeur crée la table `odyssey_plugin_states` si nécessaire, active les exceptions PDO et configure un délai d'attente de verrou de 5 secondes. Utiliser une connexion dédiée. Les clés d'état sont composées de 1 à 100 lettres ASCII, chiffres, points, tirets ou tirets bas. Chaque clé possède ses propres données et sa propre révision.

Une clé absente se lit comme `['revision' => 0, 'plugins' => []]`. `Save(0, ...)` effectue une insertion conditionnelle ; les sauvegardes suivantes utilisent un `UPDATE` conditionné à la révision attendue. Une écriture concurrente provoque `StateConflictException` et ne remplace pas l'état gagnant. Les payloads sont du JSON de 512 Kio maximum ; les paramètres sont des chaînes, entiers ou booléens conformes au format des manifestes. La validation des paramètres propres à chaque plugin reste assurée par `PluginAdministration` et `PluginManager`.

Le stockage refuse les transactions déjà ouvertes sur sa connexion : l'administration ne doit pas modifier son état en mémoire avant une éventuelle annulation par l'appelant. Les erreurs d'accès et de verrouillage SQLite remontent comme exceptions PDO. `PluginAdministration` conserve son état en mémoire si la sauvegarde échoue. L'application doit traiter ces erreurs et proposer une nouvelle tentative après rechargement.

SQLite reste une solution **mono-hôte**, sur disque local avec permissions adaptées. Les clés séparent les états logiquement, mais ne constituent pas une isolation de sécurité entre applications non fiables. Ne pas placer la base dans la racine publique ni sur un partage réseau. Aucun journal d'audit ni stockage de secrets n'est fourni.

## Rapport des mises à jour

Les deux tableaux de bord et `OdysseyAdminRoutes` acceptent un dernier argument facultatif `Releases`, contenant une liste de `PluginManifest` de confiance.

```php
use GalacticShrine\Odyssey\Plugin\PluginManifest;
use GalacticShrine\Ender\OdysseyAdminBridge\OdysseyAdminRoutes;

$Releases = [
    new PluginManifest('seo', '1.1.0'),
    new PluginManifest('seo', '2.0.0', PhpConstraint: '>=8.6'),
];
(new OdysseyAdminRoutes(
    $Router, $Administration, $Environment->Plugins(),
    $Authorization, $Csrf,
    Locale: 'fr', Translator: $Translator, Releases: $Releases,
))->Register();
```

Comme dans l'alpha.9, l'application doit d'abord configurer les sessions, l'authentification et la permission `odyssey.plugins.manage`. Le paramètre `Locale` définit la langue du document ; les libellés français doivent être fournis par la fonction de traduction.

Le rapport utilise `PluginUpdateInspector` pour indiquer : compatibilité, version PHP/Odyssey incompatible, dépendance manquante, version de dépendance incompatible ou contrainte d'un autre plugin installé. Seules les versions plus récentes de plugins enregistrés sont affichées. Plusieurs versions peuvent apparaître pour un même plugin ; il s'agit d'une évaluation par version face à l'installation courante, pas d'un plan de mise à jour coordonné.

- `Releases: null` (par défaut) : section masquée, comportement existant conservé.
- `Releases: []` : aucun candidat connu dans le catalogue fourni. Cela ne certifie pas que tous les plugins sont à jour.
- Aucun téléchargement, appel réseau, exécution Composer ni bouton d'installation n'est ajouté.
- Les traductions et valeurs dynamiques sont échappées en HTML. Les clés de traduction sont `admin.updates.heading`, `notice`, `empty`, `installed`, `available`, `compatibility`, `compatible`, `platform_incompatible`, `missing_dependency`, `dependency_version_incompatible` et `dependent_version_incompatible` (toutes sous le préfixe `admin.updates.`).

Le catalogue est fourni par la configuration de l'application. Sa provenance et sa fraîcheur sont à la charge de l'hôte ; ne pas le construire à partir des paramètres d'une requête publique.

## Vérification

Les tests couvrent les écritures périmées entre deux connexions SQLite réelles, la persistance après fermeture/réouverture sur disque, les clés indépendantes, les données invalides, les limites de taille, les verrous, les transactions de l'appelant et les conflits entre lecture et sauvegarde. Les vues sont vérifiées pour leurs rapports de compatibilité, leur activation facultative, leur échappement HTML et leur absence d'effets sur les plugins. Le bridge est testé avec SQLite, permissions, CSRF et réponses 409 sur modification périmée.

Voir `VALIDATION.md` pour les résultats réellement exécutés. Cette version reste une pré-alpha.
