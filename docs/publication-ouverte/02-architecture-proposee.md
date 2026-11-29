# 2. Proposition d'architecture argumentée

## 2.1. Vue d'ensemble du pipeline

Conformément aux principes directeurs, le module de publication est conçu comme un **sous-système découplé** (`App\Publication\`), entièrement indépendant du cycle de rédaction :

```mermaid
flowchart LR
    subgraph OREBUT["ORéBUT (Application privée)"]
        DB[(MariaDB - Rédaction)]
        PDF["PdfManager / PdfDocument<br/>(var/pdfs)"]
        NORM["1. Normalizer<br/>(Whitelist DTO)"]
        SNAP[("2. Snapshot Immuable<br/>DB + JSON SHA-256")]
        GEN["3. Générateurs de formats<br/>JSON / HTML / MD / PDF / SEO"]
        STAGE["4. Staging local<br/>(var/publications/staging)"]
        VAL["5. Validation & Checksums<br/>(JSON Schema + intégrité)"]
    end

    subgraph PUBLIC["Référentiel public statique (ex: referentiel.iut.fr)"]
        PROD["Serveur statique / Nginx / S3<br/>(Publication atomique + rollback)"]
    end

    DB --> NORM
    PDF --> GEN
    NORM --> SNAP
    SNAP --> GEN
    GEN --> STAGE
    STAGE --> VAL
    VAL -->|"Autorisation manuelle + Déploiement atomique"| PROD
```

### Invariants architecturaux

1. **Aucune dépendance runtime vers ORéBUT** : le référentiel public est un ensemble pur de fichiers statiques (HTML, JSON, Markdown, PDF, CSS léger, `sitemap.xml`, `robots.txt`, `llms.txt`). Même si ORéBUT est arrêté ou en maintenance, le site public reste 100 % disponible.
2. **Séparation stricte des étapes** :
   - *Rédaction* (`Version` en base) : modifiable à tout moment par les CPN/PACD/éditeurs.
   - *Capture / Génération* : crée une `ProgrammePublication` + un `PublicationSnapshot` **immuable** à partir d'une `Version` figée.
   - *Validation* : vérification technique (JSON Schema, liens internes, absence de données privées) + validation métier/éditoriale explicite par un utilisateur habilité.
   - *Publication / Déploiement* : opération manuelle explicite (UI ou CLI `app:publication:publish`) qui rend la révision visible et déploie atomiquement le build statique vers la cible configurée.
3. **Un seul modèle normalisé en amont des générateurs** : aucun générateur (HTML, Markdown, JSON-LD, `llms.txt`) ne lit directement les entités Doctrine. Tous consomment le `PublicationSnapshot` (désérialisé en DTO `PublishedProgrammeDto`). Cela garantit une cohérence mathématique et sémantique stricte entre JSON, HTML, Markdown et métadonnées Schema.org.

---

## 2.2. Justification des choix techniques

### Choix A : Espace de noms isolé `App\Publication\` (Architecture hexagonale légère)

- **Décision** : regrouper la logique métier de publication dans `src/Publication/` (Domain, Snapshot, Generator, Validator, Publisher, Command), en s'appuyant sur Doctrine et Symfony déjà présents, sans modifier les contrôleurs ni le fonctionnement du cœur rédactionnel.
- **Argumentation** : respecte la consigne « ne pas effectuer de refonte globale d'ORéBUT », maintient un couplage faible avec `src/Controller/` et `src/Classes/`, et facilite les tests unitaires purs sur les générateurs (qui ne manipulent que des DTO et pas l'EntityManager).

### Choix B : Liste blanche explicite par DTO (`SnapshotNormalizer`) vs Sérialisation Doctrine/API Platform

- **Décision** : interdiction formelle d'utiliser `symfony/serializer` directement sur les entités Doctrine ou les groupes `read:*` d'API Platform. Création d'un `ProgrammeSnapshotNormalizer` dédié qui mappe explicitement chaque champ autorisé vers des DTO `readonly` (`App\Publication\Dto\*`).
- **Argumentation** :
  - Les groupes API Platform existants (`read:ressource`, `read:departement`) exposent des `id` SQL instables, omettent certains champs nécessaires (volumes horaires, structures, relations croisées complètes) et dépendent de la version active en direct.
  - Une liste blanche explicite garantit qu'un nouveau champ privé ajouté ultérieurement sur `ApcRessource`, `Version` ou `User` ne fuira jamais accidentellement dans le référentiel public.

### Choix C : Régénération statique globale cohérente + Build incrémental par snapshot

- **Décision** :
  - Chaque `ProgrammePublication` possède son snapshot immuable en base (`PublicationSnapshot`) et son jeu d'artefacts unitaires générés (`manifest.json`, `programme.json`, `programme.md`, pages HTML de la spécialité/version, PDF copié).
  - La reconstruction d'une publication (`rebuild`) relit **toujours** son `PublicationSnapshot`, jamais la base rédactionnelle.
  - Les fichiers transverses (`index.html` d'accueil, `catalogue.json`, `sitemap.xml`, `llms.txt`, index des spécialités) sont régénérés de façon déterministe à partir de l'ensemble des publications au statut `published` (en incluant les versions archivées publiées et en excluant les versions retirées `withdrawn` ou en brouillon).
- **Argumentation** : garantit qu'une spécialité publiée puis modifiée dans ORéBUT conserve son contenu exact, et que le catalogue global, le sitemap et les liens « version plus récente disponible » sont toujours synchronisés.

### Choix D : Templates Twig dédiés et CSS statique autonome (zéro dépendance Webpack/JS d'ORéBUT)

- **Décision** : créer un dossier de templates dédié `templates/publication_static/` et une feuille de style CSS dédiée sobre, institutionnelle, sans JavaScript obligatoire (ou build CSS minifié autonome copié dans `/assets/publication.css` du site statique).
- **Argumentation** :
  - Les templates existants (`templates/base.html.twig`, `templates/competences/`, `templates/formation/`) chargent Bootstrap/AlpineJS/Stimulus/FOSJsRouting et supposent une session utilisateur connectée (`user_data`).
  - Les exigences du référentiel public imposent : contenu 100 % accessible sans JavaScript, aucun framework frontend requis, HTML5 sémantique, RGAA, URL relatives/canoniques statiques propres, et poids minimal pour l'indexation SEO/IA.

### Choix E : Gestion de l'asynchronicité sans sur-ingénierie

- **Constat** : `symfony/messenger` n'est pas installé dans ORéBUT. En revanche, la génération JSON/HTML/Markdown d'un programme complet en PHP pur prend typiquement moins de 1 à 2 secondes (contrairement à LaTeX/PDF qui prend 15–60s).
- **Décision** :
  - La génération des formats textuels (Snapshot + JSON + HTML + Markdown + SEO) s'exécute **de façon synchrone** en CLI (`app:publication:generate` / `publish`) et via un service rapide déclenchable depuis l'administration, ou via exécution asynchrone par processus CLI / `symfony/messenger` uniquement si le besoin d'échelle (génération simultanée des 24 spécialités × N versions depuis le web) l'impose au Lot 4.
  - L'association du PDF réutilise le pipeline `PdfManager` déjà asynchrone : une publication ne peut être validée avec format PDF que si le `PdfDocument` référencé est au statut `ready` (ou si la publication est explicitement configurée sans PDF).

### Choix F : Déploiement atomique et agnostique de l'hébergeur

- **Décision** : abstraire le transport derrière une interface `StaticSitePublisherInterface` avec deux implémentations natives sans dépendance fournisseur :
  1. **`LocalAtomicFilesystemPublisher`** (par défaut) : assemble tout le site statique dans un répertoire horodaté `releases/<releaseId>/`, vérifie les checksums et la présence des fichiers critiques (`index.html`, `catalogue.json`, `sitemap.xml`), puis bascule un lien symbolique atomique `current -> releases/<releaseId>` (compatible Nginx / Apache local ou montage NFS) en conservant les `N` dernières releases pour un rollback instantané (`ln -sfn`).
  2. **`RsyncSshPublisher` / `S3CompatiblePublisher` (optionnels via adaptateur)** ou export d'archive ZIP/tar.gz exploitable directement par une pipeline CI/CD (GitHub Actions / GitLab CI) vers Nginx ou stockage objet compatible S3.
- **Argumentation** : zéro coupure pendant la mise à jour, aucune exposition des répertoires de staging/brouillons, et rollback en une opération atomique.

---

## 2.3. Compatibilité avec les perspectives hors périmètre initial (Section 16)

L'architecture retenue prépare naturellement les extensions futures sans les implémenter maintenant :

| Perspective future | Préparation assurée par l'architecture |
|---|---|
| **API REST publique** | Les fichiers `catalogue.json`, `programme.json` et exports thématiques fournissent déjà une API statique JSON ; un futur contrôleur ou proxy pourra les servir sans toucher à la BDD privée. |
| **Serveur MCP** | Un serveur MCP pourra consommer directement `catalogue.json` et `programme.json` (schéma stable + IDs stables + `llms.txt`) en lecture seule hors d'ORéBUT. |
| **Synchronisation `iut.fr` & Widgets IUT** | `catalogue.json` + JSON thématiques (`competences.json`, `parcours.json`) + identifiants stables (`urn:orebut:...`) fournissent un contrat d'interface versionné (SemVer + JSON Schema). |
| **Open Data** | Le format JSON normalisé + métadonnées `Dataset` Schema.org + licence explicite dans `manifest.json` est prêt pour un moissonnage data.gouv.fr. |
| **Comparaison de versions & Changelogs** | Les snapshots immuables utilisent des identifiants stables (`numeroIdentifiant`, `cleUnique`, `code` normalisé) compatibles avec `JsonDiffService` existant pour générer ultérieurement des changelogs pédagogiques entre PN 2021 et PN 2027. |
