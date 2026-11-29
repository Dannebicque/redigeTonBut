# 5. Arborescence du référentiel statique, HTML, Markdown, PDF et SEO/GEO/AEO

## 5.1. Arborescence du site statique public

### Normalisation des slugs des 24 spécialités et gestion des alias

L'audit montre que certains `Departement::$sigle` contiennent des majuscules (`InfoCom`, `Chimie`) et que 4 spécialités changent de sigle entre le PN 2021 et le PN 2027 (`GLT` → `MLT`, `GTE` → `MT2E`, `PEC` → `PACK`, `STID` → `SD`, ainsi que la variante `Info-Com`/`InfoCom`).

**Règle validée** :
- **Slug par version** : chaque version publiée utilise le slug correspondant au sigle en vigueur pour cette version (ex. `/glt/2021/` et `/mlt/2027/`).
- **Alias bidirectionnels** : pour ces spécialités, des URL alias (ex. `/glt/` et `/mlt/`, `/glt/2027/` → `/mlt/2027/` et `/mlt/2021/` → `/glt/2021/`) sont générées sous forme de redirection statique (règle Nginx `301` + page HTML `<meta http-equiv="refresh">` + `<link rel="canonical">` pointant vers l'URL canonique de la version), afin qu'aucun lien entrant sur l'un ou l'autre sigle ne tombe en erreur.
- **Format des slugs** : minuscules ASCII, tirets simples (`mmi`, `info`, `info-com`, `chimie`, `cj`, `cs`, `gb`, `gccp`, `gccd`, `geii`, `gim`, `gmp`, `gte`/`mt2e`, `gaco`, `gea`, `glt`/`mlt`, `hse`, `mp`, `pec`/`pack`, `qlio`, `rt`, `sgm`, `stid`/`sd`, `tc`).

### Structure complète des répertoires

```text
/
├── index.html                           # Accueil institutionnel + calendrier de transition 2021/2027
├── robots.txt                           # Configurable (indexation vs entraînement IA)
├── sitemap.xml                          # Sitemap XML généré (index ou fichier unique selon volumétrie)
├── llms.txt                             # Index expérimental structuré pour agents/LLM
├── catalogue.json                       # Catalogue global JSON des spécialités & versions publiées
├── assets/
│   └── publication.css                  # Feuille de style statique sobre, responsive, sans JS requis
├── documentation/
│   └── index.html                       # Documentation du format JSON, des URN et du versionnement
├── schemas/
│   ├── index.html                       # Présentation des JSON Schemas
│   ├── catalogue.schema.json
│   ├── manifest.schema.json
│   └── programme.schema.json
├── specialites/
│   └── index.html                       # Annuaire filtrable/navigable (sans JS) des 24 spécialités
├── mmi/
│   ├── index.html                       # Fiche spécialité MMI : synthèse + comparatif versions 2021 / 2027
│   ├── 2021/                            # Alias canonique vers la révision active publiée du PN 2021
│   │   ├── index.html                   # Page d'accueil PN MMI 2021 (bandeau version archivée / transition)
│   │   ├── manifest.json                # Empreintes SHA-256, métadonnées, référence réglementaire
│   │   ├── programme.json               # Snapshot complet PN MMI 2021
│   │   ├── programme.md                 # Document Markdown complet PN MMI 2021
│   │   ├── programme.pdf                # PDF associé (si autorisé)
│   │   ├── programme-mmi-2021.zip       # Archive téléchargeable (JSON + MD + manifest + PDF)
│   │   ├── competences.json             # JSON thématique (et parcours.json, structure.json, ressources.json, saes.json)
│   │   ├── competences/
│   │   │   ├── index.html
│   │   │   └── c1/index.html ...
│   │   ├── parcours/
│   │   │   ├── index.html
│   │   │   └── dev/index.html ...
│   │   ├── semestres/
│   │   │   ├── index.html
│   │   │   └── s1/index.html ... s6/index.html
│   │   ├── ressources/
│   │   │   ├── index.html
│   │   │   └── r1-01/index.html ...     # En TYPE3 ou multi-parcours avec code identique : {parcours}-r1-01/
│   │   ├── sae/
│   │   │   ├── index.html
│   │   │   └── sae1-01/index.html ...
│   │   └── revisions/                   # Historique immuable des révisions de la version 2021
│   │       ├── r1/
│   │       │   ├── index.html
│   │       │   ├── manifest.json
│   │       │   ├── programme.json
│   │       │   ├── programme.md
│   │       │   └── programme.pdf
│   │       └── r2/ ...
│   └── 2027/                            # Alias canonique vers la révision active publiée du PN 2027
│       ├── index.html
│       ├── manifest.json
│       ├── programme.json
│       ├── programme.md
│       ├── programme.pdf
│       ├── programme-mmi-2027.zip
│       ├── competences.json / parcours.json / structure.json / ressources.json / saes.json
│       ├── competences/
│       ├── parcours/
│       ├── semestres/
│       ├── ressources/
│       ├── sae/
│       └── revisions/
│           └── r1/ ...
├── info/
└── ...
```

### Stratégie explicite pour les révisions d'une même version

1. **Toute révision publiée (`r1`, `r2`…)** conserve un snapshot immuable et est matérialisée intégralement sous `/{specialite}/{version}/revisions/r{N}/` (a minima `index.html`, `manifest.json`, `programme.json`, `programme.md`, `programme.pdf`).
2. **La révision courante (`isCurrentForVersion = true`)** est exposée à la racine `/{specialite}/{version}/` (avec toutes les pages détaillées HTML).
3. Lorsqu'une révision corrective `r2` est publiée, `r1` passe au statut `superseded` :
   - Les fichiers de `revisions/r1/` restent accessibles (aucun écrasement).
   - La page `revisions/r1/index.html` affiche un **bandeau explicite d'obsolescence** et une balise `<link rel="canonical" href="https://.../{specialite}/{version}/">` pointant vers la révision courante.
   - `revisions/r1/` est exclu du `sitemap.xml` principal (ou marqué archivé) pour éviter le contenu dupliqué dans les moteurs tout en garantissant la reproductibilité pour les tiers citant `r1`.

---

## 5.2. Référentiel HTML5 statique & Gestion de la transition 2027

### Exigences HTML5 & Accessibilité (RGAA / WCAG 2.1 AA)

- **Sémantique HTML5** : `<header>`, `<nav aria-label="Fil d'Ariane">`, `<main id="contenu">`, `<article>`, `<section>`, `<footer>`, liens d'évitement (*Aller au contenu*, *Aller à la navigation*).
- **Zéro JavaScript obligatoire** : navigation 100 % HTML/CSS (tables structurées avec `<caption>`, `<thead>`, `<th scope="col|row">`, `<details>/<summary>` natifs pour les compléments repliables).
- **Maillage interne pédagogique bidirectionnel** :
  - Page Compétence ↔ Niveaux ↔ Apprentissages Critiques ↔ Parcours ↔ Ressources & SAÉ associées.
  - Page Ressource ↔ Semestre ↔ Compétences/coefficients ↔ AC ↔ Prérequis ↔ SAÉ utilisant cette ressource.
  - Page SAÉ ↔ Semestre ↔ Compétences/coefficients ↔ AC ↔ Ressources mobilisées.
  - Page Semestre ↔ Tableau des coefficients, ECTS (y compris par parcours) et volumes horaires nationaux.
- **Cas particulier `Departement::TYPE3` (CS, InfoCom)** :
  - Les semestres étant propres à chaque parcours dès S1, l'URL des semestres intègre le parcours (`semestres/{parcours}-s1/`), et les slugs ressources/SAÉ incluent le préfixe parcours si nécessaire pour garantir l'unicité des URL.

### Bandeaux d'identification & Transition 2021 / 2027

Chaque page du référentiel affiche de façon visible et non ambiguë :
1. **Un bandeau de contexte institutionnel** : Spécialité, Version (`PN 2021` ou `PN 2027`), Numéro de révision (`r1`), Date de publication, Référence réglementaire + lien vers la source officielle.
2. **Un encart de transition par promotion** (issu de `PublicationTransitionPolicy`, **jamais codé en dur**) indiquant pour les rentrées configurées quelles promotions suivent cette version (ex. *Rentrée 2027 : s'applique aux étudiants entrant en BUT1 ; les promotions BUT2 et BUT3 restent sous PN 2021*).
3. **Un lien contextuel vers les autres versions** : si la page appartient au `PN 2021` et qu'un `PN 2027` est publié, un bandeau signale l'existence de la version 2027 avec un lien direct ; inversement, sur `PN 2027`, un lien permet de consulter la version précédente `PN 2021` toujours en vigueur pour les cohortes BUT2/BUT3.
4. **Liens vers les autres formats** : téléchargement direct de `programme.json`, `programme.md`, `programme.pdf` (avec mention explicite de son statut informatif ou réglementaire) et `manifest.json`.

---

## 5.3. Export Markdown (`programme.md`)

Généré directement depuis `PublishedProgrammeDto` via un `MarkdownGenerator` dédié (templates Twig texte `templates/publication_static/markdown/*.md.twig` avec échappement Markdown maîtrisé — sans passer par HTML ni PDF) :

- **Front-matter YAML** (métadonnées de publication : spécialité, version, révision, dates, SHA-256 du snapshot, référence réglementaire, URL canonique).
- **Hiérarchie stricte de titres** (`#` Spécialité/Version → `##` Présentation & Transition → `##` Parcours → `##` Référentiel de compétences → `##` Structure & Volumes horaires → `##` Semestres, Ressources & SAÉ).
- **Tableaux Markdown** pour les volumes horaires, coefficients, ECTS et matrices AC ↔ Ressources/SAÉ.
- **Ancres internes** et liens vers les ressources officielles.
- **Documents thématiques optionnels** (`competences.md`, `parcours.md`) si utile pour des prompts LLM de taille bornée.

---

## 5.4. Association du PDF existant

- Le module réutilise **exclusivement** le système existant (`PdfManager` / `PdfDocument` pour `PdfSourceType::REFERENTIEL`, `DOCUMENT_KEY_COMPLETE = 'export_latex_complet'`, ou un PDF officiel validé déposé manuellement si disponible).
- Lors de la génération d'une publication :
  - Si un `PdfDocument` est `ready` et correspond à la `Version` (ou si un PDF officiel est fourni), il est copié dans le coffre immuable de la révision et son `sha256` est inscrit dans `manifest.json`.
  - Si le PDF généré provient d'ORéBUT sans validation réglementaire explicite (`pdfOfficialStatus = generated_informative`), les pages HTML, le `manifest.json` et l'archive affichent clairement : *« Document PDF généré à partir des données ORéBUT — seul l'arrêté publié au Bulletin officiel / Journal officiel fait foi »*.
  - La présence d'un PDF n'est pas bloquante si une spécialité autorise la publication HTML/JSON/MD en attendant la compilation PDF (paramètre sélectionnable à la génération).

---

## 5.5. Référencement SEO, GEO et AEO

### `sitemap.xml` & URL canoniques

- Généré automatiquement lors de chaque build à partir des pages HTML publiées (excluant les révisions `superseded` et les publications `withdrawn`).
- Balise `<link rel="canonical" href="https://{public_domain}/...">` et `<meta name="description">` propres à chaque page.
- `<lastmod>` basé sur la date de publication réelle (`publishedAt`), `<priority>` hiérarchisée (accueil/spécialités > versions > compétences/parcours/semestres > ressources/SAÉ).

### Données structurées JSON-LD (Schema.org)

Strictement alignées sur les informations visibles sur chaque page :

| Type de page | Types Schema.org générés |
|---|---|
| **Toutes pages** | `WebPage` (`name`, `description`, `url`, `datePublished`, `dateModified`, `inLanguage: "fr-FR"`, `isPartOf`) + `BreadcrumbList` |
| **Accueil / Catalogue** | `Dataset` (décrivant les exports `catalogue.json`, licence ouverte, distribution JSON/CSV-like/Markdown, éditeur institutionnel) |
| **Spécialité / Version (`/mmi/2027/`)** | `EducationalOccupationalProgram` (`name`, `description`, `identifier` URN, `provider`, `educationalCredentialAwarded: "Bachelor Universitaire de Technologie"`, `timeToComplete: "P3Y"`, `numberOfCredits: 180`, `programType`, `occupationalCategory` / `hasCourse` vers les semestres ou compétences, `isBasedOn` / `legislationApplies` vers l'URL réglementaire) |
| **Compétence / Niveau / AC** | `DefinedTerm` (`termCode`, `name`, `description`, `inDefinedTermSet`) |
| **Semestre / Ressource / SAÉ** | `Course` (`courseCode`, `name`, `description`, `provider`, `timeRequired` ISO-8601 ex. `PT20H`, `educationalLevel`) |

### `robots.txt` configurable

Généré à partir de paramètres configurables (`publication.robots.allow_search_bots`, `publication.robots.allow_ai_training_bots`, `publication.robots.allow_ai_retrieval_bots`, `publication.robots.custom_rules`) permettant de distinguer :
- **Moteurs de recherche classiques** (`Googlebot`, `Bingbot`, `Qwantify`…) : `Allow: /`
- **Bots de récupération temps réel / assistants (AEO)** (`OAI-SearchBot`, `ChatGPT-User`, `PerplexityBot`, `Claude-SearchBot`…) : configurable (`Allow: /` par défaut pour la citation de sources fiables)
- **Bots d'entraînement de modèles (AI Training)** (`GPTBot`, `CCBot`, `Google-Extended`, `ClaudeBot`, `Bytespider`, `meta-externalagent`…) : configurable (`Disallow: /` ou `Allow: /` selon arbitrage institutionnel).
- Référence explicite : `Sitemap: https://{public_domain}/sitemap.xml`.

### `llms.txt` (mécanisme expérimental et complémentaire)

Généré à la racine (`/llms.txt`) uniquement à partir des publications `published` :
- Rôle du référentiel, périmètre (programmes nationaux BUT, distinction 2021/2027, avertissement sur la source officielle).
- Liste des spécialités publiées, versions actives et en transition, périodes d'application.
- Liens directs vers `catalogue.json`, les pages HTML principales, `programme.json` et `programme.md` de chaque version publiée.
- Aucun contenu caché, aucun cloaking selon le User-Agent.
