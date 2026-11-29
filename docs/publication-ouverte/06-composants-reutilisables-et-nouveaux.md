# 6 & 7. Composants existants réutilisables et nouveaux composants nécessaires

## 6. Inventaire des services et composants existants réutilisables

### 6.1. Réutilisables directement (ou avec adaptations mineures isolées)

| Composant existant | Chemin | Usage dans le module de publication | Adaptation / Vigilance requise |
|---|---|---|---|
| **Entités cœur PN** | `src/Entity/{Departement,Version,Annee,Semestre,Apc*}.php` | Lecture en base privée par le `ProgrammeSnapshotNormalizer` uniquement | Ignorer toutes les relations `@deprecated` sur `Departement` ; passer exclusivement par `Version` |
| **DTO Caractéristiques** | `src/DTO/{Caracteristique,Secondaire,Tertiaire}.php` | Récupération des seuils réglementaires (2000h/1800h, 600h projet, TP min, 33% AL) | Aucune (note : vérifier l'affichage `totalHeuresAvecProjet` tertiaire 2394 vs 2400) |
| **DTO & Calculs Structure / Volumes / Préconisations** | `src/DTO/{StructureSemestre,VolumesHorairesSemestre,PreconisationSemestre}.php`, `src/Classes/Apc/{ApcStructure,TableauCroise,TableauPreconisation}.php` | Calcul des matrices compétences/AC, coefficients, ECTS (y compris `ectsParcours`), volumes horaires | **Ne pas** réutiliser `StructureDepartement::addSemestre()` ni `Tableau\VolumesHoraires`/`Preconisation::getDataJson()` en l'état (bugs documentés dans § 1.8) ; soit les corriger en amont, soit agréger proprement dans le Normalizer |
| **Codification** | `src/Utils/Codification.php` | Référence des règles de formatage `codeMatiere`, `codeUe`, `codeApprentissageCritique`, `codeComposanteEssentielle` | Lire `$entity->getCodeMatiere()` déjà figé (`codificationFigee`) et sécuriser le cas `stage` / multi-parcours |
| **Pipeline PDF asynchrone** | `src/Pdf/{PdfManager,PdfStorage,PdfSourceType}.php`, `src/Entity/{PdfDocument,PdfJob}.php`, `src/Pdf/Builder/ReferentielPdfPayloadBuilder.php` | Résolution du PDF complet de référence (`PdfSourceType::REFERENTIEL`, `export_latex_complet`) à associer à la publication | Copier le fichier PDF validé dans le coffre de la publication (car `PdfStorage` supprime l'ancien fichier lors d'une régénération) et réactiver la sécurité sur `PdfCallbackController` |
| **Sanitization & Markdown** | `erusev/parsedown` (`^1.7`), `src/Latex/LatexSanitizer.php` (méthodes de normalisation Unicode) | Conversion contrôlée des descriptions Markdown saisies dans ORéBUT vers HTML statique nettoyé | Passer par un `HtmlSanitizer` (ou `symfony/html-sanitizer` / liste blanche de balises) après `Parsedown` pour bloquer toute XSS |
| **Diff JSON** | `src/Classes/JsonDiffService.php`, `src/DTO/DiffItemDto.php` | Comparaison interne entre deux snapshots (ex. avant validation d'une révision corrective r+1) | Réutilisable tel quel si les `objectKeys` sont alignées avec les URN stables |
| **Sécurité & Administration** | `config/packages/security.yaml`, `src/Security/*Voter.php`, `src/Controller/Admin/DashboardController.php`, `src/Controller/Admin/BaseCrudController.php` | Contrôle d'accès aux interfaces d'administration et intégration dans le menu EasyAdmin existant | Ajouter un `PublicationVoter` dédié (séparant validation pédagogique et autorisation de publication) |
| **Fixtures & Tests** | `src/DataFixtures/SpecialiteFixtures.php`, `phpunit.xml.dist`, `phpstan.dist.neon` | Socle de fixtures et outillage qualité (PHPStan lvl 6, PHPUnit 9.6) | Enrichir les fixtures avec des `Version` 2021 et 2027 complètes |

### 6.2. Composants existants à NE PAS réutiliser pour la publication publique

- **`App\Classes\Export\DepartementExport::genereJson()` / `genereJsonReferentiel()`** : format non versionné, `md5(libelle)` comme ID, ne filtre pas `ficheAdaptationLocale` en S1/S2, pas de JSON Schema.
- **API Platform (`src/Controller/api/*` et groupes `#[Groups(['read:*'])]`)** : exposition couplée aux entités Doctrine et aux IDs SQL ; au contraire, il faudra auditer sa mise en accès restreint (cf. Risques § 9).
- **`App\Classes\MyPdfLatex` & `CompetencesExport`** : mécanismes obsolètes/cassés avec chemins codés en dur.
- **Templates UI (`templates/base.html.twig`, `templates/competences/`, `templates/formation/`, `templates/tableau/`)** : trop couplés à `user_data` (session), Bootstrap 5/AlpineJS et aux formulaires d'édition.

---

## 7. Liste des nouveaux composants nécessaires (`App\Publication\`)

### 7.1. Couche Domaine & Persistance
- `src/Entity/Publication/ProgrammePublication.php` (+ `ProgrammePublicationRepository`)
- `src/Entity/Publication/PublicationSnapshot.php` (+ `PublicationSnapshotRepository`)
- `src/Entity/Publication/PublicationEvent.php` (+ `PublicationEventRepository`)
- `src/Entity/Publication/PublicationTransitionPolicy.php` (+ `PublicationTransitionPolicyRepository`)
- `src/Publication/Enum/PublicationStatus.php` (`generating`, `generated`, `error`, `validated`, `published`, `superseded`, `withdrawn`)
- `src/Publication/Enum/PdfOfficialStatus.php` (`none`, `generated_informative`, `regulatory_validated`)
- `src/Publication/Enum/PublicationFormat.php` (`json`, `html`, `markdown`, `pdf`)
- `src/EventSubscriber/PublicationSnapshotImmutabilityListener.php` (garde-fou Doctrine interdisant la modification d'un `PublicationSnapshot`)
- `migrations/Version*Publication.php` (migration SQL dédiée)

### 7.2. Couche Normalisation & DTO (Liste blanche stricte)
- `src/Publication/Dto/` :
  - `PublishedCatalogueDto`, `PublishedManifestDto`, `PublishedProgrammeDto`
  - `PublishedSpecialiteDto`, `PublishedParcoursDto`, `PublishedCompetenceDto`, `PublishedComposanteEssentielleDto`, `PublishedSituationProfessionnelleDto`, `PublishedNiveauDto`, `PublishedApprentissageCritiqueDto`
  - `PublishedAnneeDto`, `PublishedSemestreDto`, `PublishedRessourceDto`, `PublishedSaeDto`, `PublishedTransitionRuleDto`
- `src/Publication/Normalizer/SpecialiteSlugResolver.php` (mapping déterministe `Departement` → slug URL stable)
- `src/Publication/Normalizer/StableIdentifierFactory.php` (génération des URN canoniques stables)
- `src/Publication/Normalizer/ProgrammeSnapshotNormalizer.php` (extrait et valide la liste blanche depuis `Version` en excluant `ficheAdaptationLocale`, `commentaire`, `User`, `Argumentaire`, `QapesSae`)
- `src/Publication/Normalizer/SnapshotHydrator.php` (désérialise `PublicationSnapshot::$payloadJson` → `PublishedProgrammeDto` après vérification SHA-256)
- `src/Publication/Service/TransitionPolicyResolver.php` (résout les règles de transition 2021/2027 configurables en BDD / YAML)
- `src/Publication/Service/SafeContentRenderer.php` (nettoyage/sanitization HTML et conversion Markdown → HTML sûr sans XSS)

### 7.3. Couche Génération de formats & SEO
- `src/Publication/Generator/FormatGeneratorInterface.php`
- `src/Publication/Generator/JsonPublicationGenerator.php` (`programme.json`, `manifest.json`, exports thématiques)
- `src/Publication/Generator/CatalogueJsonGenerator.php` (`catalogue.json`)
- `src/Publication/Generator/HtmlStaticGenerator.php` (toutes pages HTML5 + templates `templates/publication_static/` + CSS `assets/publication_static/publication.css`)
- `src/Publication/Generator/MarkdownPublicationGenerator.php` (`programme.md` + documents thématiques éventuels)
- `src/Publication/Generator/PdfPublicationAssociator.php` (copie immuable du PDF issu de `PdfDocument` ou PDF officiel + checksum)
- `src/Publication/Generator/SeoMetadataGenerator.php` (génération JSON-LD Schema.org par type de page)
- `src/Publication/Generator/SitemapXmlGenerator.php` (`sitemap.xml`)
- `src/Publication/Generator/RobotsTxtGenerator.php` (`robots.txt` configurable)
- `src/Publication/Generator/LlmsTxtGenerator.php` (`llms.txt`)
- `src/Publication/Generator/PublicationArchiveBuilder.php` (archive ZIP téléchargeable par programme et dans l'admin)
- `config/publication/schemas/*.schema.json` (JSON Schemas embarqués, copiés vers `/schemas/` du site public)

### 7.4. Couche Orchestration, Validation & Déploiement
- `src/Publication/Service/PublicationWorkflowManager.php` (orchestre `generate`, `validate`, `publish`, `withdraw`, `restore`, `rebuild` + écriture `PublicationEvent`)
- `src/Publication/Validator/JsonSchemaValidator.php` (validation du JSON généré contre `programme.schema.json`, `catalogue.schema.json`, `manifest.schema.json`)
- `src/Publication/Validator/StaticSiteIntegrityValidator.php` (vérifie checksums SHA-256, absence de liens internes cassés, absence de données privées interdites via motif/garde-fou)
- `src/Publication/Publisher/StaticSitePublisherInterface.php`
- `src/Publication/Publisher/LocalAtomicFilesystemPublisher.php` (staging → vérification → bascule symlink atomique + rétention N releases + rollback)
- `src/Publication/Publisher/ArchiveExportPublisher.php` (produit un artefact déployable par CI/rsync/S3)
- `src/Publication/Service/StaticBuildCoordinator.php` (assemble les révisions `published` en un arbre statique complet dans `var/publications/builds/<buildId>/` avant bascule atomique)

### 7.5. Couche Sécurité, Administration & Commandes Console
- `src/Security/PublicationVoter.php` (droits granulaires : `PUBLICATION_VIEW`, `PUBLICATION_GENERATE`, `PUBLICATION_VALIDATE`, `PUBLICATION_PUBLISH`, `PUBLICATION_WITHDRAW`)
- `src/Controller/Admin/PublicationCrudController.php` & `PublicationTransitionPolicyCrudController.php` (intégrés à EasyAdmin dans `DashboardController`)
- `src/Controller/Admin/PublicationPreviewController.php` (prévisualisation privée sécurisée des publications non encore publiées depuis le staging privé, sous contrôle `ROLE_CPN`/`ROLE_GT`)
- `src/Command/PublicationGenerateCommand.php` (`orebut:publication:generate`)
- `src/Command/PublicationValidateCommand.php` (`orebut:publication:validate`)
- `src/Command/PublicationPublishCommand.php` (`orebut:publication:publish`)
- `src/Command/PublicationStatusCommand.php` (`orebut:publication:status`)
- `src/Command/PublicationRebuildCommand.php` (`orebut:publication:rebuild`)

> **Convention retenue** : le préfixe `orebut:publication:*` demandé dans la section 10 du cahier des charges est retenu pour le module de publication ouverte (les 22 commandes historiques restent sous `app:*` sans modification).
