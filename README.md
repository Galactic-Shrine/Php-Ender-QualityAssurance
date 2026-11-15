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
