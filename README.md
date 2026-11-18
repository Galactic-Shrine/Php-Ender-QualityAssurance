# Ender — assurance qualité transversale

Ce projet contient les scénarios communs aux composants Ender, leurs fixtures, les tests de services externes et les outils de vérification. Les sources de production restent exclusivement dans les projets voisins.

```powershell
composer install
composer run lint
composer run test
composer run test:integration
```

Les tests propres à Odyssey TE et Odyssey TE Admin restent dans leurs dossiers respectifs et sont inclus dans la suite commune. Les dépôts Composer path explicites relient les packages voisins. Le chargement passe par Composer, sans autoloader de secours masquant une dépendance manquante.

Les intégrations MySQL, Redis et RabbitMQ nécessitent leurs services et variables d'environnement ; voir [la documentation](../Php-Ender-Documentation/VALIDATION.md). Le Dockerfile de stockage utilise le contexte produit par [l'outil d'export](../Php-Ender-Workspace/README.md).

Alpha.14 : les tests propres à DoctrineGsId et DoctrineConsole restent dans ces projets. La suite commune les inclut ; les scénarios MySQL sont dans integration/DoctrineExtensionsMysqlIntegrationTest.php. Résultats et limites : [VALIDATION-ALPHA14.md](../Php-Ender-Documentation/VALIDATION-ALPHA14.md).

Alpha.15 : la suite inclut les tests du projet Application. Les quinze applications conservent leurs scénarios dans leurs propres tests/smoke.php ; le lanceur Workspace/tools/applications.php les exécute séparément. Les deux profils SQL disposent aussi de tests/database.php. Résultats : [VALIDATION-ALPHA15.md](../Php-Ender-Documentation/VALIDATION-ALPHA15.md).

Alpha.16 : la configuration applicative complète est testée sur JSON, SQLite, YAML et MySQL. Les scénarios des applications utilisent des configurations isolées ; les cycles SQL utilisent réellement le stockage SQL sélectionné. Voir [VALIDATION-ALPHA16.md](../Php-Ender-Documentation/VALIDATION-ALPHA16.md).

Alpha.17 : DevTool, son rendu OdysseyTE, le collecteur Doctrine et les recettes ont leurs tests dans leurs projets propres. La suite commune les exécute. Voir [VALIDATION-ALPHA17.md](../Php-Ender-Documentation/VALIDATION-ALPHA17.md).
