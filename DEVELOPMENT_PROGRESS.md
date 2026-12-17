# MyVAULT — mémoire d’avancement

Dernière mise à jour : 2026-12-16

Ce fichier est la référence de reprise du projet. Le relire avant toute phase future et le mettre à jour après chaque phase terminée puis validée.

## État général

MyVAULT dispose d’un socle applicatif fonctionnel pour l’inventaire personnel et de projets, les listes et biens, les opérations financières, les documents privés, les permissions par catégorie, l’authentification et l’exploitation Docker. Le projet reste une version partielle du cahier des charges : les limitations ci-dessous sont réelles et ne doivent pas être annoncées comme terminées.

La configuration locale Docker a été construite et démarrée dans le travail précédent. Le dernier état consigné était : application, Nginx et MariaDB sains ; `/setup` accessible sur `http://127.0.0.1:8080/setup` ; base et stockage de fichiers vides, sans compte administrateur. Cet état d’exécution n’a pas été recontrôlé pendant la présente mise à jour.

## Consignes de reprise

- Aucun `AGENTS.md` n’a été trouvé dans le dépôt ni dans ses répertoires parents examinés le 2026-12-16.
- L’utilisateur a demandé de ne pas modifier les fonctionnalités, les migrations ou la base, de ne pas créer de commit et de ne commencer aucune phase avant validation. Ces consignes restent applicables.
- La présente phase ne met à jour que ce document. Aucun test ni accès à la base n’a été effectué pendant cette mise à jour.
- Avant toute phase ultérieure, vérifier à nouveau `AGENTS.md`, `git status` et la branche/le commit courant. Ne pas supposer que le dépôt ou l’environnement local n’a pas changé.

## Fonctionnalités déjà développées

Statuts ci-dessous : **opérationnel** signifie que le parcours existe dans le code ; les parcours marqués « testé » ont fait l’objet des scénarios consignés dans la section Tests. Ces scénarios HTTP manuels ne sont pas une suite E2E reproductible livrée dans `tests/`.

- **Interface et navigation — opérationnelles :** thème sombre, interface responsive, sidebar réductible mémorisée dans le navigateur, tableau de bord, catégories permanentes « Bien personnel » et « Documents », catégories de projets, listes, cartes de biens, fiches de détail, recherche, historique, sécurité, administration et statistiques.
- **Catégories, listes et biens — opérationnels :** création, renommage, réorganisation et archivage/restauration de projets ; création, modification, réorganisation et suppression contrôlée de listes ; création, modification, duplication, déplacement et archivage d’éléments ; pagination des éléments à 30 par liste.
- **Finances et stock — opérationnels :** montants stockés en `DECIMAL(12,2)` et manipulés en centimes ; prix d’achat distinct de la valorisation ; opérations de revenu/dépense liées à un bien ou à une catégorie ; historiques de valorisation et de mouvements de stock ; les dépenses ne diminuent pas automatiquement la valeur d’un bien. Les statuts sont une liste fixe comprenant notamment « En possession », « En stock », « À vendre », « Vendu » et « Archivé ».
- **Statistiques — opérationnelles mais incomplètes :** périodes 7/30/90 jours, année, historique complet et dates personnalisées ; flux mensuels, solde cumulé, comparaison du coût d’achat et de la valeur estimée, gains/pertes potentiels par catégorie, mouvements de stock, quantités actives, ventes et stock inactif depuis 90 jours. Les visualisations utilisent du JavaScript local léger.
- **Documents — opérationnels :** fichiers conservés dans un volume privé, noms de stockage aléatoires, contrôle d’accès côté serveur, upload jusqu’à 20 Mio par fichier, vérification MIME/signature, formats PDF/JPEG/PNG/WebP/TXT/CSV/DOCX/XLSX, dossiers, association à un bien de la même catégorie, renommage, suppression, téléchargement protégé et aperçu raster protégé. Plusieurs images peuvent être importées dans une requête.
- **Authentification et autorisations — opérationnelles :** création unique du premier administrateur, mots de passe Argon2id, limitation des tentatives, CSRF, sessions avec durée d’inactivité et durée absolue, invalidation après changement de mot de passe/désactivation/révocation, TOTP avec secret chiffré, anti-rejeu et codes de secours. Les droits lecture/création/modification/suppression/téléchargement/gestion sont vérifiés côté serveur par catégorie.
- **Administration et audit — partiels :** création et désactivation de comptes secondaires, attribution des permissions et journal d’audit consultable par l’administrateur. Le journal est en lecture seule dans l’application, mais reste modifiable par un administrateur de la base de données.
- **Déploiement et sauvegarde — développés :** Symfony 7.4, PHP-FPM 8.4, Twig, Doctrine DBAL, MariaDB 11.4, Nginx, profil TLS Caddy, Compose, migrations versionnées et scripts de sauvegarde/restauration chiffrées. La restauration isolée a été exercée sur le schéma version 4.

## Fonctionnalités incomplètes ou manquantes

- Pas de courbe historique complète du patrimoine total ni de rapport de rentabilité par projet combinant valorisations et flux d’exploitation.
- Le passage d’un bien au statut « Vendu » trace la sortie du stock, mais ne propose pas de parcours de vente dédié ni de prix de vente ; le revenu correspondant doit être saisi séparément comme opération liée au bien.
- Le stock dormant repose sur une règle fixe de 90 jours. Les statuts ne sont pas personnalisables.
- Les documents PDF et Office sont téléchargés en pièce jointe ; seul l’aperçu des images raster est prévu. Il n’y a pas de génération de miniatures ou d’optimisation d’images côté serveur.
- Aucun antivirus ou service d’analyse des fichiers importés n’est intégré.
- Les listes de documents ne sont pas paginées côté serveur ; les documents d’une catégorie sont chargés ensemble. Les autres vues ont des limites (par exemple recherche 50 résultats, historique 250, historiques de fiche 100).
- L’administration ne propose pas de suppression de compte secondaire. La suppression d’utilisateur, sa politique de conservation et son audit restent à définir/implémenter.
- La limitation de connexion est un seuil fixe (5 tentatives sur 15 minutes) ; le délai progressif demandé n’est pas implémenté.
- L’audit n’est pas inviolable face à un administrateur de la base. Aucun export vers un journal externe à intégrité renforcée n’est configuré.
- La suite PHPUnit présente ne contient que des tests unitaires. Les scénarios HTTP et de restauration ont été exécutés manuellement, sans harnais E2E automatisé commis dans le dépôt.
- Aucun audit de sécurité indépendant/pentest n’a été réalisé. La validation Caddy ne constitue pas un essai d’émission de certificat avec un vrai domaine ou un déploiement sur le NAS.
- La planification des sauvegardes et la copie hors site dépendent encore de la tâche planifiée du NAS ou d’un autre outil d’infrastructure.
- Le code applicatif est fonctionnel mais plusieurs actions sont regroupées dans un contrôleur volumineux et compact ; un travail de maintenabilité est à prévoir après la couverture de tests.

## Décisions techniques importantes

- Monolithe modulaire Symfony 7.4 LTS, PHP 8.4, Twig, JavaScript/CSS natifs ; pas de framework JavaScript lourd.
- Doctrine DBAL et SQL préparé vers MariaDB 11.4 ; quatre migrations existent, dernière connue : `DoctrineMigrations\Version20261216000400` (dossiers de documents et association aux biens).
- Montants SQL en `DECIMAL(12,2)` ; calculs applicatifs en centimes entiers, sans flottants.
- Fichiers hors racine publique, noms aléatoires, consultation uniquement par contrôleur authentifié/autorisant.
- Stockage TOTP chiffré avec Sodium et la clé dérivée de `APP_SECRET` ; garder `APP_SECRET` stable après activation du 2FA.
- Sauvegardes en flux authentifié XChaCha20-Poly1305, clé dérivée par Argon2id ; le script de restauration remplace les données et exige une confirmation explicite.
- La base n’est pas publiée sur l’hôte ; réseau Docker backend interne. Le profil de développement expose HTTP uniquement sur `127.0.0.1:8080`. En NAS/public, utiliser le profil TLS et un vrai domaine/configuration de proxy.
- Les graphes sont implémentés en JavaScript local minimal plutôt qu’avec Chart.js, pour limiter les dépendances et la consommation.
- `.env` contient la configuration locale et est ignoré par Git ; ne jamais recopier de secret réel dans ce document ou `.env.example`.

## Tests et vérifications déjà exécutés

Résultats consignés le 2026-12-16 dans le travail précédent ; ils n’ont pas été relancés pendant la mise à jour de ce fichier :

- `SYMFONY_PHPUNIT_VERSION=11.5 composer test` : **20 tests, 30 assertions, succès**. Les tests sont des tests unitaires ; ils ne couvrent pas toute l’application.
- `php bin/console lint:container` : succès ; `php bin/console lint:twig templates` : 14 templates valides.
- Lint PHP de `src/`, `migrations/`, `tests/` et `scripts/` : aucune erreur de syntaxe.
- `composer validate --strict` : succès ; `composer audit --no-interaction` : aucun avis de vulnérabilité trouvé.
- Configurations Compose locale et TLS : valides ; `sh -n` sur les scripts backup/restore : succès ; `git diff --check` : succès.
- `caddy validate` : configuration valide après correction de la déclaration `tmpfs` de Caddy. Aucun certificat public n’a été émis lors de cette validation.
- Scénarios HTTP manuels : création du premier compte/connexion ; flux catégories-listes-biens, opérations liées et autonomes, tableau de bord, statistiques, audit et permissions ; refus d’édition pour un utilisateur en lecture seule ; révocation de sessions ; accès anonyme à un fichier privé refusé/redirigé.
- Scénarios HTTP manuels : pagination de 31 éléments en deux pages ; import/suppression de 31 images en une requête ; opération de revenu de 42,50 € liée à un bien ; aperçu d’image documentaire avec contrôle d’accès.
- Statistiques testées avec données d’essai sur 30 jours, historique complet et période personnalisée, y compris calcul du solde cumulé, ventes et stock inactif. Données de test nettoyées ensuite.
- Sauvegarde/restauration chiffrée testée dans un Compose isolé sur le schéma v4 : une ligne et un fichier restaurés, modifications postérieures retirées. Une archive altérée avait également été rejetée dans un essai antérieur.
- Ces contrôles ne sont pas un test d’intrusion, une campagne exhaustive de tests fonctionnels, ni une validation TLS sur le NAS.

## Git et dernier commit connu

- Dernier commit : `3cb88f410c3cbe3339c83dbae7c0874f6d7abfa6ade11d6de1fdb4c5a15aa079` — `Initial commit` — 2026-12-16.
- Aucun commit ultérieur n’est connu. Le dernier état Git relevé contient `README.md` modifié et les fichiers applicatifs/configurations non suivis, ainsi que `DEVELOPMENT_PROGRESS.md` non suivi. Il faut recontrôler `git status` avant une phase future ; ne pas créer de commit sans instruction.

## Phases proposées

Les phases sont volontairement petites et cohérentes. Elles restent toutes **en attente de validation de l’utilisateur**.

| ID | Phase | Contenu / critère de fin | Dépendances | Statut |
|---|---|---|---|---|
| P1 | Harnais de tests fonctionnels reproductibles | Ajouter un environnement de test isolé et automatiser les parcours HTTP critiques (setup/login, permissions, opérations, fichiers, sessions), sans utiliser la base locale de développement. Documenter les commandes et résultats. | Aucune ; préalable recommandé aux phases métier suivantes. | Proposée — prochaine phase recommandée |
| P2 | Cycle de vie des comptes secondaires | Ajouter la suppression contrôlée d’un compte secondaire, confirmation/CSRF, révocation immédiate, conservation des références d’audit et tests. Ne jamais permettre la suppression de l’administrateur principal. | P1 recommandé ; décision de conservation/anonymisation à valider avant implémentation. | En attente |
| P3 | Parcours de vente d’un bien | Ajouter une action de vente avec quantité et prix de vente, transaction atomique sur le stock et revenu lié, sans écraser le prix d’achat ni les valorisations historiques. | P1 ; règles de vente partielle/complète à préciser pendant la phase. | En attente |
| P4 | Statistiques patrimoniales historiques | Définir précisément la valeur historique (date, quantité, ventes/archives), puis ajouter courbe temporelle du patrimoine et résultats par projet. Ajouter les tests de calcul ; évaluer explicitement si une migration est nécessaire avant d’en créer une. | P1 ; P3 recommandé pour relier les ventes aux résultats ; définition métier à valider. | En attente |
| P5 | Pagination de la bibliothèque documentaire | Paginer les documents côté serveur, conserver recherche/dossier, association et contrôle de droits ; vérifier les gros volumes. | P1 recommandé ; aucune migration attendue. | En attente |
| P6 | Aperçu et miniatures d’images | Étudier une génération de miniatures/dimensions bornées et chargement différé sans exposer de chemin privé ; mesurer taille CPU/RAM. | P1 recommandé ; choix de bibliothèque et limites NAS à valider. | En attente |
| P7 | Aperçu PDF et formats bureautiques | Décider format par format si un aperçu intégré est sûr et léger ; garder le téléchargement protégé comme solution de repli. | P1 ; revue sécurité des formats et décision dépendant du NAS. | En attente |
| P8 | Analyse antivirus des imports | Définir un mode d’intégration optionnel (service déjà disponible sur le NAS ou outil externe) sans imposer un service lourd à toutes les installations. | Décision utilisateur sur antivirus/consommation NAS ; P1 recommandé. | En attente |
| P9 | Analyse statique et revue sécurité | Intégrer un analyseur PHP maintenu, auditer dépendances/configurations et corriger les constats ; séparer les résultats automatisés d’un éventuel pentest externe. | P1 recommandé. | En attente |
| P10 | Server deployment (NAS) | Déployer avec vrai domaine, secrets NAS, reverse proxy réel, vérifier TLS/cookies/headers, sauvegardes planifiées et restauration documentée sur copie isolée. | Informations et environnement NAS/domaine fournis par l’utilisateur ; P1 recommandé. | En attente |
| P11 | Journal d’audit externe/intègre | Exporter les événements vers un stockage externe contrôlé avec politique de rétention et erreurs gérées. Ne pas prétendre à l’immutabilité avec la seule base MariaDB locale. | Destination externe et politique à fournir par l’utilisateur. | Optionnelle — en attente |

## Prochaine phase autorisée

**Aucune phase de code n’est autorisée pour le moment.** P1 (harnais de tests fonctionnels reproductibles) est la prochaine phase recommandée, mais reste en attente de validation explicite. Ne pas modifier le code, les migrations ou la base, et ne pas créer de commit avant cette validation.
