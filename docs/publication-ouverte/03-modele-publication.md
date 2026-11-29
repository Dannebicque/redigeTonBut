# 3. Modèle de données de publication

Le modèle de publication est strictement **séparé** des entités de rédaction (`Version`, `Apc*`). Il vit dans un sous-espace Doctrine dédié (`src/Entity/Publication/`) et est persisté dans la base privée d'ORéBUT pour piloter l'historique, la traçabilité, la validation et la génération, **sans jamais être exposé directement au public**.

---

## 3.1. Diagramme entité-relation

```mermaid
erDiagram
    Departement ||--o{ Version : "possede"
    Departement ||--o{ ProgrammePublication : "concerne"
    Version ||--o{ ProgrammePublication : "source"
    PdfDocument ||--o{ ProgrammePublication : "pdf_associe"
    ProgrammePublication ||--|| PublicationSnapshot : "fige"
    ProgrammePublication ||--o{ PublicationEvent : "trace"
    ProgrammePublication ||--o| ProgrammePublication : "supersedes"
    Departement ||--o{ PublicationTransitionPolicy : "regles_specifiques"
    Version ||--o{ PublicationTransitionPolicy : "cible"

    ProgrammePublication {
        uuid id PK
        string specialiteSlug
        int versionAnnee
        int revision
        string status
        boolean isCurrentForVersion
        datetime_immutable generatedAt
        datetime_immutable validatedAt
        datetime_immutable publishedAt
        datetime_immutable withdrawnAt
        int firstAcademicYear
        int lastAcademicYear
        json transitionRules
        string regulatoryReference
        string officialSourceUrl
        json availableFormats
        json filesChecksums
        string snapshotSha256
        string manifestSha256
        string pdfSha256
        string pdfValidationStatus
        text withdrawalReason
    }

    PublicationSnapshot {
        uuid id PK
        string schemaVersion
        longtext payloadJson
        string payloadSha256
        int payloadBytes
        datetime_immutable createdAt
    }

    PublicationEvent {
        uuid id PK
        string action
        string previousStatus
        string newStatus
        int actorUserId
        string actorEmailSnapshot
        datetime_immutable occurredAt
        json context
        text errorMessage
    }

    PublicationTransitionPolicy {
        int id PK
        int academicYear
        int butYear
        int targetVersionAnnee
        string note
        boolean isActive
    }
```

---

## 3.2. Spécification détaillée des entités

### A. `App\Entity\Publication\ProgrammePublication`

Table `publication_programme`. Représente une révision donnée d'une version d'un programme national d'une spécialité.

| Propriété | Type PHP / SQL | Contraintes & Rôle |
|---|---|---|
| `id` | `Uuid` (v7) / `uuid` | Clé primaire UUIDv7 (cohérente avec `PdfDocument`/`PdfJob`) |
| `departement` | `Departement` (`ManyToOne`, `nullable: false`) | Spécialité concernée |
| `version` | `Version` (`ManyToOne`, `nullable: false`) | Version ORéBUT source (2021, 2027…) au moment de la capture |
| `specialiteSlug` | `string(64)` | Slug URL normalisé et figé pour cette publication (ex: `mmi`, `info-com`, `mlt`) |
| `versionAnnee` | `int` | Année de programme national (ex: `2021`, `2027`) |
| `revision` | `int` | Numéro séquentiel par `(departement, versionAnnee)` : `1`, `2`, `3`… (contrainte unique `(departement_id, version_annee, revision)`) |
| `status` | `PublicationStatus` (string Enum, `length: 30`) | Statut dans le workflow (voir § 3.3) |
| `isCurrentForVersion` | `bool` (indexé, default `false`) | `true` pour la révision actuellement servie à l'URL canonique `/{specialite}/{versionAnnee}/` |
| `generatedAt` | `DateTimeImmutable` | Horodatage de création du snapshot et des artefacts |
| `validatedAt` | `?DateTimeImmutable` | Horodatage de validation éditoriale/métier |
| `publishedAt` | `?DateTimeImmutable` | Horodatage de mise en ligne publique effective |
| `withdrawnAt` | `?DateTimeImmutable` | Horodatage de retrait (si retirée) |
| `generatedByUserId` / `validatedByUserId` / `publishedByUserId` / `withdrawnByUserId` | `?int` (ou `ManyToOne` `User` `onDelete: SET NULL`) | Traçabilité interne des habilitations (jamais exportée publiquement) |
| `firstAcademicYear` | `int` | Première rentrée universitaire d'application (ex: `2021` ou `2027`) |
| `lastAcademicYear` | `?int` | Dernière rentrée universitaire d'application si connue (ex: `2028` pour BUT3 PN2021, `null` si en cours) |
| `transitionRules` | `array` (`Types::JSON`) | Copie figée au moment du snapshot des règles transitoires applicables (ex: tableau par rentrée et niveau BUT1/BUT2/BUT3) |
| `regulatoryReference` | `?string(255)` | Référence réglementaire officielle (ex: *Arrêté du 6 décembre 2019 modifié…*, *BOESR n°…*) |
| `officialSourceUrl` | `?string(500)` | URL officielle (Légifrance / ESR / BOESR) |
| `availableFormats` | `array` (`Types::JSON`) | Formats générés et autorisés (`["json", "html", "markdown", "pdf"]`) |
| `snapshotSha256` | `string(64)` | Empreinte SHA-256 du snapshot normalisé canonique |
| `manifestSha256` | `?string(64)` | Empreinte SHA-256 du `manifest.json` généré |
| `filesChecksums` | `array` (`Types::JSON`) | Tableau `[cheminRelatif => sha256]` de tous les fichiers générés pour cette révision |
| `pdfDocument` | `?PdfDocument` (`ManyToOne`, `onDelete: SET NULL`) | Référence au `PdfDocument` source utilisé lors de l'association (si applicable) |
| `pdfSha256` | `?string(64)` | Empreinte SHA-256 du fichier PDF **copié dans le coffre immuable** de la publication (protège contre l'écrasement dans `var/pdfs/`) |
| `pdfOfficialStatus` | `string(30)` | Enum `PdfOfficialStatus` : `none`, `generated_informative`, `regulatory_validated` (distingue explicitement un PDF généré par ORéBUT d'un PDF réglementaire validé) |
| `supersedesPublication` | `?ProgrammePublication` (`ManyToOne`) | Lien vers la révision précédente remplacée |
| `withdrawalReason` | `?string` (`Types::TEXT`) | Motif obligatoire en cas de retrait |
| `snapshot` | `PublicationSnapshot` (`OneToOne`, `cascade: ['persist']`, `nullable: false`) | Snapshot immuable associé |

### B. `App\Entity\Publication\PublicationSnapshot`

Table `publication_snapshot`. Contient les données normalisées figées.

| Propriété | Type PHP / SQL | Rôle |
|---|---|---|
| `id` | `Uuid` (v7) | Clé primaire |
| `schemaVersion` | `string(20)` | Version SemVer du format normalisé (ex: `1.0.0`) |
| `payloadJson` | `string` (`Types::LONGTEXT`) | JSON canonique normalisé (UTF-8, clés triées/déterministes) |
| `payloadSha256` | `string(64)` | Empreinte SHA-256 vérifiée à chaque lecture/reconstruction |
| `payloadBytes` | `int` | Taille en octets |
| `createdAt` | `DateTimeImmutable` | Horodatage de création |

**Garantie d'immuabilité** :
- Aucun setter public sur `payloadJson`, `payloadSha256` ou `schemaVersion` après construction.
- Un EventSubscriber Doctrine (`PublicationSnapshotImmutabilityListener`) lève une `LogicException` si une entité `PublicationSnapshot` existante est marquée *dirty* lors d'un `onFlush` (ou en cas de tentative de suppression tant qu'une `ProgrammePublication` y est liée).
- Toute reconstruction (`app:publication:rebuild`) vérifie `hash('sha256', $payloadJson) === $payloadSha256` avant de lancer les générateurs.

### C. `App\Entity\Publication\PublicationEvent`

Table `publication_event`. Journal d'audit *append-only* des opérations sensibles.

| Propriété | Type | Rôle |
|---|---|---|
| `id` | `Uuid` (v7) | Clé primaire |
| `publication` | `ProgrammePublication` (`ManyToOne`) | Publication concernée |
| `action` | `string(50)` | `generate`, `validate`, `publish`, `withdraw`, `restore`, `rebuild`, `error`, `deploy` |
| `previousStatus` / `newStatus` | `?string(30)` | Transition d'état |
| `actorUserId` / `actorEmailSnapshot` | `?int` / `?string(180)` | Identité de l'opérateur (ou `'cli'` en console) |
| `occurredAt` | `DateTimeImmutable` | Horodatage exact |
| `context` | `array` (`Types::JSON`) | Détails (formats, options, cible déploiement, durée) |
| `errorMessage` | `?string` (`Types::TEXT`) | Trace d'erreur en cas d'échec de génération ou validation |

### D. `App\Entity\Publication\PublicationTransitionPolicy`

Table `publication_transition_policy`. Permet de configurer sans code en dur la matrice de déploiement progressif par rentrée universitaire et niveau de formation (`BUT1`, `BUT2`, `BUT3`), avec surcharge possible par spécialité.

| Propriété | Type | Rôle |
|---|---|---|
| `id` | `int` | Clé primaire |
| `departement` | `?Departement` (`ManyToOne`, `nullable: true`) | `null` = règle nationale par défaut ; non nul = dérogation pour une spécialité donnée |
| `academicYear` | `int` | Année de rentrée universitaire (ex: `2026`, `2027`, `2028`, `2029`) |
| `butYear` | `int` | Année de formation (`1`, `2` ou `3`) |
| `targetVersionAnnee` | `int` | Version de PN applicable (`2021` ou `2027`) |
| `label` | `?string(255)` | Libellé explicatif affiché (ex: *"Cohorte entrée en 2026"* ) |

---

## 3.3. Cycle de vie et transitions d'état (`PublicationStatus`)

```mermaid
stateDiagram-v2
    [*] --> generating : "Génération snapshot + formats"
    generating --> generated : "Génération réussie + JSON Schema OK"
    generating --> error : "Échec technique ou données invalides"
    error --> generating : "Nouvelle tentative (nouvelle révision ou rebuild)"
    generated --> validated : "Validation explicite (CPN/GT habilité)"
    validated --> published : "Publication explicite + déploiement atomique"
    published --> superseded : "Remplacée par une révision corrective publiée (r+1)"
    published --> withdrawn : "Retrait administratif avec motif"
    withdrawn --> published : "Restauration explicite (si aucune r+1 publiée)"
```

### Règles de gestion des révisions, corrections et retraits

1. **Aucune modification silencieuse** : une modification ultérieure dans ORéBUT sur `Version` ne touche jamais un `PublicationSnapshot` existant. L'administration affiche un indicateur « *Données ORéBUT modifiées depuis le dernier snapshot* » (comparaison de signature de version) invitant à créer une **révision r+1** si nécessaire.
2. **Révision corrective** :
   - Crée une nouvelle `ProgrammePublication` (`revision = max + 1`) avec son propre `PublicationSnapshot` et son propre répertoire d'archive statique `revisions/r{N}/`.
   - Lors de sa publication (`published`), la révision précédente passe au statut `superseded` (`isCurrentForVersion = false`), tout en restant consultable à son URL d'archive de révision `revisions/r{N-1}/` (ou marquée comme révision obsolète avec lien vers la révision courante).
3. **Retrait (`withdrawn`) et Restauration** :
   - Un retrait exige un motif (`withdrawalReason`), retire le programme des pages publiques actives (`catalogue.json`, `sitemap.xml`, pages spécialité) lors du redéploiement atomique, et peut soit afficher une page HTTP `410 Gone` / avis de retrait statique (recommandé pour éviter les 404 brutales sur les moteurs), soit être restauré vers `published` via `PublicationEvent` traçable.
4. **Copie immuable du PDF associé** :
   - Comme `PdfManager` / `PdfCallbackController` remplace les fichiers dans `var/pdfs/` lorsqu'un PDF est régénéré, lors de la création d'une `ProgrammePublication`, le fichier PDF validé est **copié** dans le stockage immuable des snapshots de publication (`var/publications/snapshots/{specialite}/{version}/r{revision}/programme.pdf`) et son SHA-256 (`pdfSha256`) est scellé dans le manifeste.
