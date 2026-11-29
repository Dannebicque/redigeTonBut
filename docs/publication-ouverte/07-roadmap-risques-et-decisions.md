# 8, 9 & 10. Roadmap détaillée, Risques identifiés et Décisions à valider

## 8. Roadmap détaillée par lot

### Prérequis transversal (démarrage Lot 1)
- Correction du test actuellement en échec (`TableauxSynthesePdfPayloadBuilderTest::testBuildTableauCroise`) afin de partir sur une suite verte.
- Mise en place de fixtures dédiées `PublicationFixtures` (couvrant au minimum MMI 2021 + MMI 2027 et une spécialité `type3` telle que CS ou InfoCom).

---

### Lot 1 — Socle de publication & Format JSON
- **Objectif** : Disposer du modèle de persistance, des snapshots immuables, de la normalisation par liste blanche, des exports JSON (complet + thématiques) validés par JSON Schema et des commandes console socle.
- **Livrables** :
  - Correctifs ciblés préalables : `TableauxSynthesePdfPayloadBuilderTest`, `StructureDepartement::addSemestre()`, `Convert::convertToFloat()`, et ajout d'un bandeau d'avertissement sur la page d'accueil `/api` (qui reste en `PUBLIC_ACCESS` temporairement).
  - Entités `ProgrammePublication`, `PublicationSnapshot`, `PublicationEvent`, `PublicationTransitionPolicy` (règle globale unique pour les 24 spécialités) + Enums + migration Doctrine.
  - `PublicationSnapshotImmutabilityListener` (verrouillage Doctrine contre toute mutation).
  - `ProgrammeSnapshotNormalizer`, `SpecialiteSlugResolver` (slug par version + alias bidirectionnels `glt`/`mlt`, `gte`/`mt2e`, `pec`/`pack`, `stid`/`sd`), `StableIdentifierFactory`, `TransitionPolicyResolver`.
  - `JsonPublicationGenerator` (`programme.json`, `manifest.json` + JSON thématiques `competences.json`, `parcours.json`, `structure.json`, `ressources.json`, `saes.json`), `CatalogueJsonGenerator`, `JsonSchemaValidator` (`opis/json-schema` ou `justinrainbow/json-schema`), schémas `programme.schema.json`, `catalogue.schema.json`, `manifest.schema.json`.
  - Commandes CLI : `orebut:publication:generate`, `orebut:publication:validate`, `orebut:publication:status`, `orebut:publication:rebuild` (avec `--specialite`, `--version`, `--all`, `--format`, `--dry-run`, `--output-dir`, codes retour CI), domaine par défaut configurable `https://programmes.iut.fr`.
  - Suite de tests unitaires & d'intégration : normalisation, non-divulgation des données privées (`commentaire`, `User`, `ficheAdaptationLocale`, `Argumentaire`, `QapesSae`), immuabilité des snapshots, validation JSON Schema, coexistence 2021/2027, résolution des alias de sigles.
  - Code écrit en conformité stricte Symfony 6.4+ / PHP 8.2+ (sans dépréciations) afin de préparer sans friction une migration future vers Symfony 7.4/8.x et API Platform 5.x.
- **Critères d'acceptation** : un snapshot généré sur fixtures MMI 2021 et 2027 produit des fichiers `programme.json`, thématiques `*.json`, `manifest.json` et `catalogue.json` valides vis-à-vis des JSON Schemas, reproductibles bit-à-bit via `rebuild`, sans aucune fuite de données privées.

---

### Lot 2 — Référentiel HTML statique & SEO/GEO/AEO
- **Objectif** : Générer un site statique HTML5 complet, navigable sans JavaScript, conforme RGAA et enrichi pour le référencement.
- **Livrables** :
  - Templates Twig statiques (`templates/publication_static/`) et CSS autonome (`publication.css`).
  - `HtmlStaticGenerator` : accueil, annuaire spécialités, pages spécialité, versions 2021/2027, révisions archivées, compétences, parcours, semestres, ressources, SAÉ, documentation des schémas.
  - Bandeaux explicites de version, règles de transition 2021/2027 par promotion, liens inter-versions et références réglementaires.
  - `SafeContentRenderer` (sanitization stricte Markdown → HTML).
  - `SeoMetadataGenerator` (JSON-LD `EducationalOccupationalProgram`, `Course`, `Dataset`, `DefinedTerm`, `WebPage`, `BreadcrumbList`), `SitemapXmlGenerator`, `RobotsTxtGenerator`.
  - `StaticSiteIntegrityValidator` (vérification automatique de tous les liens internes statiques et balises).
  - Tests : cohérence JSON ↔ HTML, vérification des liens internes (zéro 404 interne), tests d'accessibilité automatisés (structure sémantique, titres, landmarks, tableaux, contrastes CSS) et validation JSON-LD.
- **Critères d'acceptation** : navigation complète fonctionnelle dans un navigateur avec JavaScript désactivé ; zéro lien interne cassé ; validation HTML5 et accessibilité sans erreur critique.

---

### Lot 3 — Formats complémentaires (Markdown, `llms.txt`, PDF, Archives)
- **Objectif** : Compléter l'offre multi-format à partir du même snapshot normalisé.
- **Livrables** :
  - `MarkdownPublicationGenerator` (`programme.md` + éventuels exports thématiques).
  - `LlmsTxtGenerator` (`/llms.txt`).
  - `PdfPublicationAssociator` (intégration non-intrusive avec `PdfManager`/`PdfDocument` + copie immuable + distinction `generated_informative` vs `regulatory_validated`).
  - `PublicationArchiveBuilder` (`programme-{specialite}-{version}.zip` téléchargeable).
  - Documentation complète des formats, du JSON Schema et de la réutilisation (`iut.fr`, sites IUT).
  - Tests de cohérence inter-formats (JSON ↔ HTML ↔ Markdown ↔ Manifest/PDF SHA-256).
- **Critères d'acceptation** : tous les formats sont générés à partir du `PublicationSnapshot` sans appel supplémentaire aux entités de rédaction ; empreintes cohérentes dans `manifest.json`.

---

### Lot 4 — Administration, Workflow de validation & Déploiement atomique
- **Objectif** : Donner aux utilisateurs habilités une interface d'administration complète et sécuriser la mise en ligne atomique.
- **Livrables** :
  - `PublicationVoter` (`PUBLICATION_VALIDATE`, `PUBLICATION_PUBLISH`, `PUBLICATION_WITHDRAW` réservés à `ROLE_GT` / `ROLE_ADMIN`) + intégration EasyAdmin (`PublicationCrudController`, `PublicationTransitionPolicyCrudController`, filtres spécialité/version/statut, historique `PublicationEvent`, consultation erreurs).
  - Interface de prévisualisation privée sécurisée (`PublicationPreviewController` — jamais exposée publiquement).
  - Actions UI : génération de snapshot, sélection des formats, validation, publication manuelle, révision corrective, retrait/restauration avec motif, téléchargement d'archive.
  - `LocalAtomicFilesystemPublisher` (cible prioritaire Nginx via bascule atomique de symlink / rsync) + `ArchiveExportPublisher` + commande `orebut:publication:publish` (bascule atomique + mécanisme de rollback).
  - Configuration d'un workflow CI (GitHub Actions : PHPUnit, PHPStan niveau 6, validation JSON Schema).
  - Tests : permissions (`PublicationVoter`), publication atomique, rollback, retrait/restauration, non-exposition des prévisualisations/brouillons.
- **Critères d'acceptation** : une erreur de génération ou de validation bloque la bascule et laisse le référentiel public intact ; un rollback restaure instantanément la publication précédente.

---

### Lot 5 — Validation, Expérimentation & Généralisation
- **Objectif** : Valider en conditions réelles sur **MMI 2021** (programme déjà public) avant ouverture sur les 24 spécialités et la réforme 2027.
- **Livrables** :
  - Jeu pilote complet sur **MMI 2021** : relecture humaine exhaustive des données exportées vs PN officiel.
  - Audit SEO, accessibilité RGAA (ex. axe-core / Lighthouse / Pa11y sur le site statique généré) et indexabilité (tests JSON-LD, `sitemap.xml`, `robots.txt`, `llms.txt`).
  - Tests de consommation externe (simulation d'intégration sur un gabarit type `iut.fr` / site IUT).
  - Généralisation progressive et recette sur les 24 spécialités (en incluant les structures `type1`, `type2` et `type3` comme CS/InfoCom) et sur les données 2027 prêtes.
  - Documentation d'exploitation finale (procédure de publication, retrait d'urgence, hébergement Nginx/S3).

---

## 9. Risques techniques et de sécurité identifiés

| ID | Catégorie | Description du risque | Sévérité | Mesure d'atténuation proposée |
|---|---|---|---|---|
| **R1** | **Sécurité / Confidentialité** | L'API Platform actuelle (`/api/departements`, `/api/apc_*`, `/api/specialite/*`) est en **`PUBLIC_ACCESS`** dans `config/packages/security.yaml` et permet déjà d'interroger `?annee=2027` sur les brouillons en cours de rédaction | **Critique** | Auditer et restreindre `/api` (ou la protéger par clé/authentification si elle sert uniquement en interne) indépendamment du référentiel statique public |
| **R2** | **Sécurité / Webhook** | `PdfCallbackController` a ses vérifications Bearer token et signature HMAC commentées (lignes 53–61), permettant théoriquement une injection de faux PDF via `/pdf/callback` | **Élevée** | Réactiver et tester la validation Bearer + HMAC dans `PdfCallbackController` avant d'associer automatiquement des PDF à des publications publiques |
| **R3** | **Sécurité / Données privées** | Fuite involontaire de données privées (`AbstractMatiere::$commentaire`, `ficheAdaptationLocale = true`, `Argumentaire`, `QapesSae`, comptes `User`) | **Critique** | Whitelist DTO stricte dans `ProgrammeSnapshotNormalizer` + tests automatisés vérifiant l'absence de champs/valeurs marqueurs privés dans les artefacts générés |
| **R4** | **Sécurité / XSS statique** | Injection HTML/JS dans le site statique via les champs texte/Markdown saisis par les rédacteurs (`description`, `objectifs`, `textePresentation`) | **Élevée** | Passage obligatoire par `SafeContentRenderer` (sanitization HTML à liste blanche de balises, neutralisation des schémas `javascript:` dans les liens) |
| **R5** | **Intégrité / PDF** | `PdfStorage` supprime le fichier PDF précédent lors d'une régénération dans `var/pdfs/` (`deleteIfExists`), ce qui casserait ou altérerait silencieusement une publication déjà figée | **Élevée** | Copie physique et scellement SHA-256 du PDF dans le coffre immuable du snapshot lors de la création de la publication |
| **R6** | **Métier / Calculs existants** | Bugs dans `StructureDepartement::addSemestre()`, `Convert::convertToFloat()`, `VolumesHoraires::getDataJson()` et gestion `type3` | **Élevée** | Ne pas consommer `StructureDepartement` ni `VolumesHoraires::getDataJson()` en l'état ; corriger ou ré-implémenter l'agrégation multi-parcours (`type3`) dans le normalizer avec tests dédiés |
| **R7** | **Métier / Identifiants & Slugs** | Divergence entre sigles BDD (`GLT`, `GTE`, `PEC`, `STID`, `InfoCom`) et appellations/sigles LaTeX historiques (`MLT`, `MT2E`, `PACK`, `SD`, `Info-Com`), plus duplication d'IDs/codes en `type3` | **Moyenne** | Table de correspondance explicite et figée dans `SpecialiteSlugResolver` + URN désambiguïsées par parcours pour les ressources/SAÉ |
| **R8** | **Exploitation / Déploiement** | Publication partielle ou exposition de brouillons / staging en cas d'erreur de génération | **Élevée** | Build complet en répertoire de staging privé → validation d'intégrité → bascule atomique (symlink swap ou déploiement CI validé), avec rollback immédiat |
| **R9** | **Conformité / Qualité** | Contradiction entre un PDF généré par ORéBUT et un arrêté officiel publié au BOESR/JO | **Moyenne** | Statut explicite `PdfOfficialStatus`, mentions visuelles obligatoires, référence réglementaire et lien source officielle sur chaque page et dans `manifest.json` |
| **R10** | **Technique / PHP & CI** | Absence de CI automatisée, 1 test unitaire en échec actuellement, dépréciations PHP 8.4/8.5 sur `api-platform/core` | **Moyenne** | Réparer le test en échec, ajouter des scripts Composer (`test`, `phpstan`) et mettre en place un workflow CI minimal dès le Lot 1/Lot 4 |

---

## 10. Décisions nécessitant une validation humaine avant le Lot 1

Avant de démarrer l'implémentation du Lot 1, les arbitrages suivants doivent être validés :

1. **Domaine public cible et mode d'hébergement initial** :
   - Quel nom de domaine public configuré par défaut dans `manifest.json`, `sitemap.xml`, `robots.txt` et les balises canoniques (ex. `https://referentiel.iut.fr` ou `https://pn.iut.fr`) ? => Non statué encore, mais partons sur programmes.iut.fr pour le Lot 1.
   - Quel mode de déploiement viser en priorité pour le Lot 4 : serveur Nginx dédié sur la même infrastructure (bascule atomique par symlink/rsync), dépôt/artefact Git/CI, ou stockage S3 ? => oui par nginx je pense (sauf si un github est mieux ?)
2. **Slugs URL officiels des 24 spécialités** :
   - Pour les spécialités ayant changé de sigle ou d'intitulé entre 2021 et 2027 (`GLT` vs `MLT`, `GTE` vs `MT2E`, `PEC` vs `PACK`, `STID` vs `SD`), quel slug canonique retenir pour les URL publiques (ex. privilégier le sigle actuel en BDD, ou le sigle en vigueur à partir de 2027 avec alias/redirection) ? => Il faudrait le sigle selon la version, mais avec un alias pour l'autre sigle (ex. /glt et /mlt pointent vers le même contenu)
3. **Statut de l'API Platform existante (`/api`)** :
   - Faut-il restreindre l'accès à `/api/*` (qui est aujourd'hui en `PUBLIC_ACCESS` et expose potentiellement les brouillons 2027 en cours de rédaction), ou des consommateurs internes/externes l'utilisent-ils déjà en production ? => On fera peut être une restriction par la suite, mais pour l'instant on laisse en public pour que les gens puissent tester. On peut mettre un message d'avertissement sur la page d'accueil de l'API.
4. **Règles de transition 2021 / 2027 et granularité** :
   - La matrice de transition (2026: tout 2021 ; 2027: BUT1=2027, BUT2/3=2021 ; 2028: BUT1/2=2027, BUT3=2021 ; 2029: tout 2027) est-elle identique pour les 24 spécialités, ou certaines spécialités peuvent-elles avoir un calendrier spécifique (justifiant la surcharge par département dans `PublicationTransitionPolicy`) ? => Oui même rythme pour toutes les spécialités, pas de calendrier spécifique.
   - Comment qualifier les données manquantes dans ORéBUT mentionnées à la section 5.1 (ex. « objectifs du diplôme », « débouchés ») : s'en tenir strictement aux textes existants (`Version::textePresentation`, `ApcSituationProfessionnelle`), ou prévoir de nouveaux champs optionnels saisis dans ORéBUT ? => Oui
5. **Périmètre des formats et fiches d'adaptation locale** :
   - Confirmation que les ressources et SAÉ marquées `ficheAdaptationLocale = true` doivent être **strictement exclues** du référentiel public national (ou éventuellement mentionnées uniquement sous forme d'enveloppe horaire globale de 33 % prévue par la structure). => Exclues
   - Souhaitez-vous générer les JSON thématiques (`competences.json`, `parcours.json`, `structure.json`, `ressources.json`, `saes.json`) dès le Lot 1 en plus de `programme.json` et `catalogue.json` ? => Je pense préférable
6. **Gouvernance et permissions de publication** :
   - Qui est habilité à **valider** (`PUBLICATION_VALIDATE`) et qui est habilité à **publier / retirer** (`PUBLICATION_PUBLISH`, `PUBLICATION_WITHDRAW`) ? Par exemple : validation pédagogique par `ROLE_CPN` / `ROLE_PACD` de la spécialité, et autorisation de publication nationale réservée à `ROLE_GT` / `ROLE_ADMIN` (ou également ouverte à `ROLE_CPN`) ? => ROLE_ADMIN ou ROLE_GT
   - Souhaitez-vous réparer/réactiver la sécurité Bearer+HMAC de `PdfCallbackController` dès le Lot 1/Lot 3 ? => Non
7. **Politique `robots.txt` par défaut pour les bots IA** :
   - Quelle posture par défaut pour les crawlers d'entraînement IA (`GPTBot`, `Google-Extended`, `ClaudeBot`, `CCBot`) : autorisés (`Allow: /` — favorise la présence dans les bases de connaissances) ou bloqués (`Disallow: /` — tout en autorisant les bots de recherche/citation temps réel `OAI-SearchBot`, `PerplexityBot`, `Googlebot`) ? => Favoriser c'est le but de ces pages
8. **Convention de nommage et dépendance JSON Schema** :
   - Préférez-vous des commandes console nommées `app:publication:*` (cohérent avec les 22 commandes `app:*` existantes) ou `orebut:publication:*` (avec éventuellement un alias) ? => orebut:*
   - Autorisez-vous l'ajout d'une unique dépendance PHP légère et standard pour la validation JSON Schema (`opis/json-schema` ou `justinrainbow/json-schema`) et/ou la sanitization HTML (`symfony/html-sanitizer`), ou préférez-vous une validation interne sans nouvelle dépendance Composer ? => Si justifié pas de soucis pour l'ajout.
9. **Périmètre des correctifs préalables sur le code existant** :
   - Autorisez-vous la correction ciblée des anomalies détectées (`TableauxSynthesePdfPayloadBuilderTest`, `StructureDepartement::addSemestre()`, `Convert::convertToFloat()`, `PdfCallbackController` auth) ou préférez-vous que le Lot 1 contourne ces composants sans y toucher ? => Oui et envisager passage en 7.4/8.x de SF et Apiplatform en 5.x

### 10.1. Synthèse des arbitrages retenus

- **Domaine & hébergement** : `https://programmes.iut.fr` (configurable), cible prioritaire **Nginx** (bascule atomique symlink/rsync ; cf. remarque Nginx vs GitHub Pages ci-dessous — le générateur statique reste de toute façon compatible avec les deux).
- **Slugs & alias** : slug propre au sigle de chaque version (`glt` en 2021, `mlt` en 2027, etc.) avec redirections/alias bidirectionnels.
- **API Platform (`/api`)** : maintenue en `PUBLIC_ACCESS` temporairement avec bandeau/message d'avertissement sur la page d'accueil de l'API.
- **Transition 2021/2027** : calendrier unique national sur les 24 spécialités ; aucune donnée inventée ; `ficheAdaptationLocale = true` strictement exclue.
- **Formats Lot 1** : `catalogue.json`, `manifest.json`, `programme.json` + JSON thématiques (`competences.json`, `parcours.json`, `structure.json`, `ressources.json`, `saes.json`).
- **Gouvernance & PDF** : `ROLE_GT` / `ROLE_ADMIN` pour validation, publication et retrait ; `PdfCallbackController` inchangé pour le moment.
- **SEO & CLI** : `robots.txt` permissif (`Allow: /`) pour moteurs et bots IA ; commandes `orebut:publication:*` ; ajout justifié de `justinrainbow/json-schema` (ou `opis/json-schema`) et `symfony/html-sanitizer` autorisé.
- **Correctifs & montée de version** : correction ciblée des anomalies (`TableauxSynthesePdfPayloadBuilderTest`, `StructureDepartement`, `Convert::convertToFloat`) sans toucher à `PdfCallbackController`. La montée de version **Symfony 7.4 / 8.x et API Platform 5.x** est identifiée comme un chantier technique dédié à planifier (avant ou en parallèle du module, sans bloquer le design du Lot 1 qui respectera déjà les conventions Symfony 6.4/7.x).

