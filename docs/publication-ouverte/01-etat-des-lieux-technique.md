# 1. État des lieux technique de l'existant

Cette analyse repose sur l'inspection complète du dépôt ORéBUT (`HEAD` : `e8b62ab`, version applicative `1.15.6` dans `package.json`).

---

## 1.1. Architecture générale et stack technique

| Composant | Version / Détail observé | Fichiers de référence |
|---|---|---|
| **Langage PHP** | `>= 8.0` requis dans `composer.json` (Rector cible `PHP_82`, runtime local `8.5.10`) | `composer.json`, `rector.php` |
| **Framework** | Symfony `6.4.*` (`v6.4.35`), PHP Attributes pour routing/ORM/sécurité | `composer.json`, `config/packages/framework.yaml` |
| **ORM & Base** | Doctrine ORM `2.20.9`, Doctrine Migrations `^3.1`, MariaDB `10.8` (`docker-compose.yml`). Deux Entity Managers : `default` (`DATABASE_URL`) et `import` (`DATABASE_URL_2027`) | `config/packages/doctrine.yaml`, `docker-compose.yml` |
| **Administration** | `easycorp/easyadmin-bundle` `v5.0.2` (monté sur `/administration`) | `src/Controller/Admin/DashboardController.php`, `config/routes/easyadmin.yaml` |
| **API** | `api-platform/core` `v2.7.18` (monté sur `/api`, annotations API Platform 2) | `config/packages/api_platform.yaml`, `config/routes/api_platform.yaml` |
| **Templating** | Twig `v3.23.0` + `twig/markdown-extra` (`erusev/parsedown` `^1.7`) | `config/packages/twig.yaml`, `templates/` |
| **Frontend (privé)** | Webpack Encore `^4.0`, Bootstrap `5.0.1`, Bootstrap Icons `1.5`, Stimulus `^3.0`, AlpineJS `^3.1`, Tom Select, Chart.js, FOSJsRoutingBundle | `package.json`, `webpack.config.js`, `assets/app.js` |
| **Exports bureautiques** | `phpoffice/phpspreadsheet` (`^1.18`), `phpoffice/phpword` (`^0.18.1`), LaTeX (`pdflatex`) | `src/Classes/Excel/`, `src/Classes/Word/`, `src/Classes/Latex/` |
| **PDF asynchrone** | Service HTTP distant (`PDF_REMOTE_BASE_URL` + callback HMAC) et Gotenberg `8` (`orebut-gotenberg`) | `src/Pdf/`, `docker-compose.yml` |
| **Asynchrone / Queue** | **Absence de `symfony/messenger`** dans `composer.json` et `config/packages/` | `composer.json` |
| **Qualité & Tests** | PHPUnit `9.6.34` (5 fichiers, 16 tests : 15 OK / 1 KO), PHPStan niveau `6` (`phpstan.dist.neon`), Rector (`rector.php`) | `phpunit.xml.dist`, `tests/`, `phpstan.dist.neon` |

---

## 1.2. Modèle de données des programmes nationaux

### Hiérarchie centrale

L'entité pivot d'un programme national n'est plus `Departement` directement, mais **`Version`** (`src/Entity/Version.php`), rattachée en `ManyToOne` à **`Departement`** (`src/Entity/Departement.php`) :

```
Departement (24 spécialités : sigle, libelle, typeDepartement, typeStructure, numeroAnnexe)
 └── Version (annee: 2021|2027, libelle, actif, etatPublication, previousVersion, verrous...)
      ├── Annee (BUT1..BUT3 : ordre 1..3, libelle, libelleLong, codeEtape)
      │    └── Semestre (S1..S6 : ordreLmd 1..6, ordreAnnee 1..3, apcParcours?, volumes horaires...)
      │         ├── ApcRessource (AbstractMatiere + heures, préconisations, flags IA/TEDS/PPP/Exp/LVE, ficheAdaptationLocale)
      │         │    ├── ApcRessourceCompetence (coefficient)
      │         │    ├── ApcRessourceApprentissageCritique
      │         │    ├── ApcRessourceParcours
      │         │    └── ressourcesPreRequises (ManyToMany auto-référencée)
      │         ├── ApcSae (AbstractMatiere + projetPpn, objectifs, exemples, portfolio, stage, ficheAdaptationLocale)
      │         │    ├── ApcSaeCompetence (coefficient)
      │         │    ├── ApcSaeApprentissageCritique
      │         │    ├── ApcSaeParcours
      │         │    └── ApcSaeRessource (lien SAÉ ↔ Ressource)
      │         └── ApcCompetenceSemestre (ECTS global + ectsParcours JSON)
      ├── ApcCompetence (libelle, nom_court, couleur, numero, numeroIdentifiant)
      │    ├── ApcComposanteEssentielle (libelle, ordre, code)
      │    ├── ApcSituationProfessionnelle (libelle)
      │    └── ApcNiveau (libelle, ordre, annee)
      │         ├── ApcApprentissageCritique (code, libelle, ordre)
      │         └── ApcParcoursNiveau (lien Niveau ↔ Parcours)
      ├── ApcParcours (libelle, code, textePresentation, modalitesParticulieres, couleur, ordre, dispense, numeroIdentifiant)
      ├── Argumentaire (OneToOne sur Version — justification interne des évolutions)
      └── QapesSae (fiches qualité SAÉ liées à User/IutSite/Parcours)
```

### Règles métier structurantes observées dans le modèle

1. **Trois structures de spécialités (`Departement::typeStructure`)** :
   - `type1` : tronc commun en S1-S2 ; différenciation par parcours en S3-S6, certaines compétences pouvant être déclinées selon les parcours.
   - `type2` : tronc commun en S1-S2 ; différenciation par parcours en S3-S6 (`ApcRessourceParcours` / `ApcSaeParcours` / `ApcParcoursNiveau`).
   - `type3` (ex. `CS`, `InfoCom`) : parcours différenciés **dès S1** ; chaque `Semestre` est rattaché à un `ApcParcours` (`Semestre::$apcParcours` non nul), générant plusieurs semestres partageant le même `ordreLmd` (1..6).
2. **Deux régimes horaires (`Departement::typeDepartement`)** :
   - `secondaire` (`App\DTO\Secondaire`) : `2000h` d'enseignement + `600h` de projet (`2600h` total), `700h` TP minimum, `33%` adaptation locale (`660h`).
   - `tertiaire` (`App\DTO\Tertiaire`) : `1800h` d'enseignement + `600h` de projet (`2400h` théorique / `2394h` dans la méthode existante), `360h` TP minimum, `33%` adaptation locale (`594h`).
3. **Fiches nationales vs Adaptation Locale (AL)** :
   - `ApcRessource::$ficheAdaptationLocale` (`bool`) et `ApcSae::$ficheAdaptationLocale` (`?bool`) distinguent les fiches nationales des exemples/fiches d'adaptation locale. **Les exports publics officiels doivent filtrer/distinguer strictement ces fiches.**
4. **Absence de certains champs conceptuels dans le modèle actuel** :
   - ORéBUT **ne possède pas** de champs dédiés pour les « débouchés métiers / poursuites d'études » ou « objectifs généraux du diplôme » distincts de `Version::$textePresentation`, `ApcParcours::$textePresentation`, `ApcSituationProfessionnelle::$libelle` et `ApcSae::$objectifs`. Conformément à l'exigence « *Absence de contenus inventés ou générés artificiellement* », le format public doit coller strictement aux données existantes.
5. **Migration inachevée `Departement` → `Version`** :
   - Plusieurs propriétés/relations `@deprecated` subsistent sur `Departement` (`annees`, `apcCompetences`, `apcParcours`, `textePresentation`, verrous, dates), `Annee::$departement`, `ApcCompetence::$departement`, `ApcParcours::$departement`. Certains templates XML (`export-all-*.xml.twig`) ou contrôleurs y font encore référence.

---

## 1.3. Gestion des versions et des années d'application

- `Version::$annee` (`int`) identifie l'année de réforme du PN (actuellement `2021` et `2027`).
- `Version::$libelle` (`string`), `Version::$actif` (`bool` — une seule version active par défaut par département pour l'API et l'UI via `Departement::getVersionActive()`), `Version::$previousVersion` (chaînage vers la version précédente pour la comparaison `COMPARISON_GUIDE.md` et `ArgumentaireDataProvider`).
- `DataUserSession::versionPn()` permet à l'utilisateur connecté de basculer entre `2021` et `2027` en session.
- **Limitation majeure** : `Version` ne porte actuellement **ni** la première rentrée universitaire d'application (`2021`, `2027`…), **ni** la dernière rentrée, **ni** les règles de transition par promotion (`BUT1`/`BUT2`/`BUT3`), **ni** la référence réglementaire (arrêté, BOESR, URL Légifrance/ESR), **ni** de notion de révision corrective ou de snapshot immuable.

---

## 1.4. Workflow de rédaction et de validation

- L'état d'avancement sur `Version` repose uniquement sur :
  - `etatPublication` (`?string`, longueur 50) : champ texte libre sans enum ni workflow formel.
  - 7 booléens de verrouillage technique d'édition : `verouilleStructure`, `verouilleCompetences`, `verouilleCroise`, `pnVerouille`, `coeffVerouille`, `textesVerouilles`, `codificationFigee`.
  - Deux dates informatives : `dateVersionCompetence`, `dateVersionFormation`.
- **Limitation majeure** : le verrouillage d'édition (`pnVerouille = true`) sert à figer la saisie, mais **ne constitue pas** une validation pédagogique formelle ni une autorisation de publication publique. Il n'existe ni journal d'audit des validations, ni séparation validation pédagogique / autorisation de publication.

---

## 1.5. Mécanismes actuels de génération des PDF

Deux générations coexistent dans le codebase :

1. **Pipeline PDF asynchrone récent (`src/Pdf/`, `src/Controller/Pdf/`, `PdfDocument`, `PdfJob`)** :
   - Orchestré par `App\Pdf\PdfManager::getOrRequest(PdfSourceType, string $sourceId, string $documentKey, array $parameters)` avec verrou pessimiste (`LockMode::PESSIMISTIC_WRITE`).
   - 6 builders enregistrés via le tag `app.pdf_payload_builder` (`ReferentielPdfPayloadBuilder` pour `export_latex_complet`, `CompetencesReferentielPdfPayloadBuilder`, `TableauxSynthesePdfPayloadBuilder`, `RessourcePdfPayloadBuilder`, `SaePdfPayloadBuilder`, `ArgumentairePdfPayloadBuilder`).
   - Exécution déportée via `PdfRemoteClient` (`POST {PDF_REMOTE_BASE_URL}/api/jobs`) et retour asynchrone via webhook `POST /pdf/callback` (`PdfCallbackController`).
   - Stockage local dans `var/pdfs/{sourceType}/{sourceId}/{documentKey}/` géré par `PdfStorage`, avec empreinte `currentFileSha256` et `sourceHash`.
   - **Limitation / point d'attention critique** : `PdfDocument` a une contrainte d'unicité `(source_type, source_id, document_key)` : une nouvelle génération **écrase** l'ancien fichier sur disque (`PdfStorage::deleteIfExists($oldPath)`). De plus, dans `PdfCallbackController`, les vérifications `Authorization: Bearer` et `X-Signature` HMAC sont **actuellement commentées** (lignes 53–61).
2. **Mécanismes historiques / scripts CLI** :
   - Appels directs à Gotenberg (`http://gotenberg:3000`) dans `GenerePdfCompetences` et `GenerePdfTableaux` (utilisés par `app:genere-ref-competence` et `app:genere-tableaux` pour produire les inclusions LaTeX dans `public/latex/{numeroAnnexe}/`).
   - Compilation LaTeX locale dans `MyPdfLatex` / `CompileLatexCommand` (chemins parfois codés en dur `/var/www/redigeTonBut/public/pdf/1/`) et scripts shell (`genereToutLatex.sh`, générant `public/latex/PN-BUT-*.pdf` avec des sigles parfois différents des sigles BDD : `MLT` vs `GLT`, `MT2E` vs `GTE`, `PACK` vs `PEC`, `SD` vs `STID`).
   - `CompetencesExport::generePdfVersionCompetences()` (KnpSnappy) : désactivé (`throw new Exception`).

---

## 1.6. Services, DTO, templates et API existants

- **Calculs & agrégations réutilisables** :
  - `App\Classes\Apc\ApcStructure::parcoursNiveaux(Version)`
  - `App\Classes\Apc\TableauCroise` & `TableauPreconisation`
  - `App\Classes\Tableau\Structure`, `VolumesHoraires`, `Preconisation`
  - `App\DTO\Caracteristique`, `Secondaire`, `Tertiaire`, `StructureSemestre`, `VolumesHorairesSemestre`, `PreconisationSemestre`, `StructureDepartement`, `DiffItemDto`
  - `App\Utils\Codification` (codification R/SAÉ/AC/CE/UE + `renumerote()`)
  - `App\Classes\JsonDiffService` (comparaison structurée de JSON)
- **Exports existants** :
  - `DepartementExport::genereJson()` (référentiel compétences) et `genereJsonReferentiel()` (programme complet, mais ne filtre pas `ficheAdaptationLocale` en S1/S2 et utilise des clés internes comme `id` SQL ou `md5(libelle)`).
  - API Platform (`/api/departements`, `/api/apc_competences`, `/api/apc_ressources`, `/api/apc_saes`, `/api/specialite/{specialite}/*`) : **actuellement configuré en `PUBLIC_ACCESS` dans `security.yaml`**, exposant des `id` SQL et des données non filtrées par statut de publication (toute version active ou `?annee=2027` en cours de rédaction est interrogeable !).
- **Templates** :
  - Vues publiques/internes Bootstrap 5 (`templates/competences/`, `templates/formation/`, `templates/tableau/`) fortement couplées à la session (`user_data`), aux contrôleurs d'édition (`Routing.generate`), à Alpine.js et aux Voters de sécurité. Elles ne doivent pas être réutilisées directement pour le site statique public, mais leur structuration pédagogique (affichage compétences, AC, tableaux croisés, préconisations) constitue la référence fonctionnelle.

---

## 1.7. Système de permissions, administration et infrastructure

- **Rôles & hiérarchie (`config/packages/security.yaml`)** :
  - `ROLE_ADMIN` → `ROLE_GT` → `ROLE_CPN` → `ROLE_PACD` → `ROLE_EDITEUR` (avec un cycle `ROLE_EDITEUR -> ROLE_CPN -> ROLE_PACD -> ROLE_EDITEUR` dans la configuration actuelle), plus `ROLE_LABSET` → `ROLE_IUT`, `ROLE_LECTEUR`, `ROLE_CPN_LECTEUR`.
  - Voters spécialisés (`CompetencesVoter`, `FormationVoter`, `GoodDepartementVoter`, `ReferentielVoter`) basés sur `User::$departement` et `User::$CpnDepartements`.
- **Administration (`src/Controller/Admin/`)** :
  - Dashboard EasyAdmin 5 (`/administration`) avec CRUD pour `Departement`, `Version`, `ApcParcours`, `ApcCompetence`, `ApcRessource`, `ApcSae`, `Semestre`, `User`, `Domaine`, `Iut*`, `PdfDocument`, `PdfJob`.
  - Contrôleurs GT dédiés (`/gt`, `/gt/codification`).
- **Commandes console (`src/Command/`)** :
  - 22 commandes utilisant toutes le préfixe **`app:...`** (aucune en `orebut:...`).
- **Déploiement & CI** :
  - Aucun workflow CI (`.github/` absent).
  - Déploiement manuel via `update.sh` (`git pull`, `npm run build`, `cache:clear`, `fos:js-routing:dump`, `composer dump-autoload`).
  - Environnement Docker : `orebut-web` (`mmi3docker/symfony-2024`), `orebut-db` (`mariadb:10.8`), `orebut-gotenberg` (`gotenberg/gotenberg:8`).

---

## 1.8. Limitations et anomalies techniques détectées lors de l'audit

Les anomalies suivantes ont été relevées dans le code existant et devront être isolées ou corrigées avant réutilisation :

| Composant | Anomalie constatée | Impact pour la publication |
|---|---|---|
| `App\DTO\StructureDepartement::addSemestre()` | Ligne 118 : `$this->nbSemainesCoursProjet += $this->nbSemainesCoursProjet;` (double sa propre valeur) ; ligne 121 : `+= 9` en dur ; en `type3`, écrase les semestres d'`ordreLmd` identiques et somme tous les parcours | Calculs de structure département faux si réutilisé sans correctif |
| `App\Utils\Convert::convertToFloat()` | Ligne 12 : `str_replace([',', '.'], '.', $value);` sans réassignation (`$value = ...` manquant) | Troncature des nombres décimaux saisis avec virgule |
| `App\Classes\Tableau\VolumesHoraires` & `Preconisation` | `getDataJson()` réinitialise `$this->donneesSemestres = []` sans le remplir | `semestre(int $i)` retourne toujours `null` |
| `App\Classes\Export\DepartementExport::genereJsonReferentiel()` | En S1/S2 (non-`type3`), ne filtre pas `ficheAdaptationLocale = true` | Risque de mélange entre fiches nationales et adaptation locale |
| `App\Admin\Filter\DepartementFilter` | Jointure `annee_filter.departement` (relation `@deprecated`) au lieu de passer par `version` | Filtre EasyAdmin fragile / obsolète sur les données versionnées |
| `PdfCallbackController` | Vérifications Bearer et HMAC commentées (lignes 53–61) | Endpoint `/pdf/callback` (`PUBLIC_ACCESS`) non authentifié |
| `config/packages/security.yaml` | `^/api` en `PUBLIC_ACCESS` + hiérarchie cyclique `ROLE_EDITEUR`/`ROLE_CPN`/`ROLE_PACD` | Exposition involontaire de données en rédaction via API Platform |
| `tests/` | 1 test existant en échec (`TableauxSynthesePdfPayloadBuilderTest::testBuildTableauCroise` : clé `'images'` manquante) ; aucun test fonctionnel BDD | Socle de tests à consolider dès le Lot 1 |
