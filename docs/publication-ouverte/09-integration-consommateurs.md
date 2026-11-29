# 9. Guide d'intégration pour les consommateurs externes (`iut.fr`, IUT, outils d'orientation et IA)

> **Statut** : Documentation d'intégration — Référentiel public statique ORéBUT  
> **Domaine de référence** : `https://programmes.iut.fr` (configurable via `PUBLICATION_PUBLIC_BASE_URL`)

---

## 1. Principe de consommation : statique, sans authentification, sans dépendance à ORéBUT

Le référentiel public est un **site statique pur** (fichiers JSON, HTML5, Markdown, PDF et ZIP).  
Les systèmes consommateurs (**portail national `iut.fr`**, sites web des IUT, services d'orientation, applications tierces) interrogent uniquement les fichiers statiques exposés par Nginx :

- **Aucune clé API / aucun jeton requis** sur les exports publics.
- **CORS activé** (`Access-Control-Allow-Origin: *`, `GET, HEAD, OPTIONS`) sur les fichiers `.json`, `.md` et `.txt` (voir [`nginx-programmes.iut.fr.conf.example`](nginx-programmes.iut.fr.conf.example)).
- **Aucune exposition de la base ORéBUT** ni des adaptations locales (`ficheAdaptationLocale` exclues).

---

## 2. Point d'entrée unique : `/catalogue.json`

Toute intégration doit démarrer par la lecture de :

```text
GET https://programmes.iut.fr/catalogue.json
```

Le catalogue fournit :

1. **`transition_policy.matrix`** : la matrice nationale par rentrée universitaire (`academic_year`, `but1`, `but2`, `but3`).
2. **`specialites[]`** : les 24 spécialités avec `id` (URN stable), `slug` principal, `aliases`, `sigle`, `libelle`, `type_departement` (`secondaire` / `tertiaire`), `type_structure` (`type1` / `type2` / `type3`), et la liste `versions[]`.
3. Pour chaque élément de **`versions[]`** :
   - `version_annee` (`2021`, `2027`, …)
   - `slug` et `sigle` propres à cette version (ex. `glt` / `GLT` en 2021, `mlt` / `MLT` en 2027)
   - `statut_cycle_vie` : `active`, `archived_in_transition` ou `archived`
   - `premiere_rentree` et `derniere_rentree`
   - `urls` : chemins relatifs vers `html`, `manifest`, `programme_json`, `programme_markdown`, `programme_pdf`, `archive_zip`

### Exemple de structure (`catalogue.json`)

```json
{
  "schema_version": "1.0.0",
  "transition_policy": {
    "description": "...",
    "matrix": [
      { "academic_year": 2026, "but1": 2021, "but2": 2021, "but3": 2021 },
      { "academic_year": 2027, "but1": 2027, "but2": 2021, "but3": 2021 },
      { "academic_year": 2028, "but1": 2027, "but2": 2027, "but3": 2021 },
      { "academic_year": 2029, "but1": 2027, "but2": 2027, "but3": 2027 }
    ]
  },
  "specialites": [
    {
      "id": "urn:orebut:specialite:mlt",
      "slug": "mlt",
      "aliases": ["glt"],
      "sigle": "MLT",
      "versions": [
        {
          "version_annee": 2027,
          "slug": "mlt",
          "sigle": "MLT",
          "statut_cycle_vie": "active",
          "urls": {
            "manifest": "/mlt/2027/manifest.json",
            "programme_json": "/mlt/2027/programme.json",
            "programme_markdown": "/mlt/2027/programme.md"
          }
        },
        {
          "version_annee": 2021,
          "slug": "glt",
          "sigle": "GLT",
          "statut_cycle_vie": "archived_in_transition",
          "urls": {
            "manifest": "/glt/2021/manifest.json",
            "programme_json": "/glt/2021/programme.json",
            "programme_markdown": "/glt/2021/programme.md"
          }
        }
      ]
    }
  ]
}
```

---

## 3. Résolution des alias et des changements de sigle (2021 → 2027)

Six spécialités présentent des alias historiques ou orthographiques :

| Spécialité | Slug hub | Slug PN 2021 | Slug PN 2027 | Alias redirigés (301) |
|---|---|---|---|---|
| Management de la Logistique et des Transports | `mlt` | `glt` | `mlt` | `/glt/` → `/mlt/`, `/mlt/2021/` → `/glt/2021/`, `/glt/2027/` → `/mlt/2027/` |
| Métiers de la Transition et de l'Efficacité Énergétiques | `mt2e` | `gte` | `mt2e` | `/gte/` → `/mt2e/`, `/mt2e/2021/` → `/gte/2021/`, `/gte/2027/` → `/mt2e/2027/` |
| Packaging, Emballage et Conditionnement | `pack` | `pec` | `pack` | `/pec/` → `/pack/`, `/pack/2021/` → `/pec/2021/`, `/pec/2027/` → `/pack/2027/` |
| Science des Données | `sd` | `stid` | `sd` | `/stid/` → `/sd/`, `/sd/2021/` → `/stid/2021/`, `/stid/2027/` → `/sd/2027/` |
| Génie Chimique - Génie des Procédés | `gcgp` | `gccp` | `gcgp` | `/gccp/` → `/gcgp/`, `/gcgp/2021/` → `/gccp/2021/`, `/gccp/2027/` → `/gcgp/2027/` |
| Information-Communication | `info-com` | `info-com` | `info-com` | `/infocom/` → `/info-com/` |

**Recommandation** : résolvez toujours le `slug` ou `urls.programme_json` depuis `/catalogue.json` plutôt que de construire les URL manuellement. Si vous stockez un ancien sigle (`glt`, `stid`, `gte`, `pec`, `gccp`, `infocom`), recherchez-le dans `specialites[].aliases` ou suivez les redirections HTTP.

---

## 4. Choix du format adapté à chaque usage

Pour une version publiée `/{slug}/{annee}/`, les fichiers suivants sont disponibles :

| Fichier | Usage recommandé |
|---|---|
| `manifest.json` | Vérification de fraîcheur (`published_at`, `revision`), statut réglementaire PDF (`reglementaire.pdf_statut`) et empreintes `sha256` de tous les artefacts |
| `programme.json` | Export complet validé par `schemas/programme.schema.json` (idéal pour synchronisation complète `iut.fr` ou base d'orientation) |
| `competences.json` | Référentiel compétences / niveaux / apprentissages critiques seul (léger pour affichage de fiches diplôme) |
| `parcours.json` | Liste et présentation des parcours de spécialisation |
| `structure.json` | Caractéristiques du diplôme, années et semestres (volumes horaires et ECTS) |
| `ressources.json` | Ressources nationales (`code`, `libelle`, `volumes`, `mots_cles`, liens vers `competences`, `ac` et `saes_associees_ids`) |
| `saes.json` | SAÉ nationales (`code`, `libelle`, `projet_ppn`, `portfolio`, `stage`, `ressources_associees_ids`) |
| `programme.md` | Document Markdown complet autonome, directement exploitable par les pipelines RAG / LLM |
| `programme.pdf` | Document PDF associé (uniquement si disponible ; vérifier `reglementaire.pdf_statut`) |
| `programme-complet.zip` | Archive autonome contenant JSON + Markdown (+ PDF éventuel) + `manifest.json` |

### Validation de schéma JSON

Les schémas officiels sont publiés sous `/schemas/` :
- `/schemas/catalogue.schema.json`
- `/schemas/programme.schema.json`
- `/schemas/manifest.schema.json`

---

## 5. Exemple d'intégration JavaScript (site d'IUT ou portail `iut.fr`)

Récupérer la version applicable pour un étudiant entrant en **BUT 1 à la rentrée 2027** pour une spécialité donnée :

```javascript
const BASE_URL = 'https://programmes.iut.fr';

async function fetchProgrammePourCohorte(slugOrAlias, academicYear = 2027, butYear = 1) {
  const catalogueRes = await fetch(`${BASE_URL}/catalogue.json`, {
    headers: { Accept: 'application/json' },
  });
  if (!catalogueRes.ok) {
    throw new Error(`Catalogue inaccessible (${catalogueRes.status})`);
  }
  const catalogue = await catalogueRes.json();

  // 1. Déterminer la version du PN applicable selon la matrice nationale
  const policyRow = catalogue.transition_policy.matrix.find(
    (row) => row.academic_year === academicYear
  );
  const targetVersionAnnee = policyRow ? policyRow[`but${butYear}`] : 2027;

  // 2. Retrouver la spécialité par slug principal ou alias historique
  const normalized = slugOrAlias.toLowerCase();
  const specialite = catalogue.specialites.find(
    (s) => s.slug === normalized || s.aliases.includes(normalized)
  );
  if (!specialite) {
    throw new Error(`Spécialité inconnue : ${slugOrAlias}`);
  }

  // 3. Sélectionner la version cible (ou la version la plus récente en repli)
  const versionEntry =
    specialite.versions.find((v) => v.version_annee === targetVersionAnnee) ??
    specialite.versions[0];

  const programmeRes = await fetch(`${BASE_URL}${versionEntry.urls.programme_json}`);
  if (!programmeRes.ok) {
    throw new Error(`Programme inaccessible (${programmeRes.status})`);
  }

  return programmeRes.json();
}
```

---

## 6. Exemple d'intégration PHP / Symfony (cache HTTP + indexation par URN)

```php
<?php

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OrebutOpenCatalogueClient
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $baseUrl = 'https://programmes.iut.fr',
    ) {
    }

    /**
     * Indexe les compétences et ressources par leur URN stable `urn:orebut:...`.
     *
     * @return array{programme: array<string, mixed>, competencesById: array<string, array<string, mixed>>}
     */
    public function loadProgrammeWithIndex(string $programmeJsonRelativeUrl): array
    {
        $programme = $this->httpClient
            ->request('GET', rtrim($this->baseUrl, '/') . $programmeJsonRelativeUrl)
            ->toArray();

        $competencesById = [];
        foreach ($programme['competences'] ?? [] as $competence) {
            $competencesById[$competence['id']] = $competence;
        }

        return [
            'programme' => $programme,
            'competencesById' => $competencesById,
        ];
    }
}
```

### Résolution des références croisées par URN

Dans `programme.json` et les JSON thématiques, toutes les relations utilisent des **URN stables** :
- Compétence : `urn:orebut:competence:mmi:2027:C1`
- Apprentissage critique : `urn:orebut:ac:mmi:2027:AC11.01`
- Parcours : `urn:orebut:parcours:mmi:2027:CN`
- Semestre : `urn:orebut:semestre:mmi:2027:S1`
- Ressource : `urn:orebut:ressource:mmi:2027:S1-R1.01`
- SAÉ : `urn:orebut:sae:mmi:2027:S1-SAE1.01`

Chaque ressource expose `competences[].competence_id`, `apprentissages_critiques_ids[]`, `prerequis_ids[]` et `saes_associees_ids[]`. Ces identifiants ne changent pas d'une révision corrective à l'autre pour une même version du programme.

---

## 7. Mention du statut réglementaire et synchronisation incrémentale

1. **Synchronisation incrémentale** : ne re-téléchargez `programme.json` que lorsque `manifest.json` indique un changement de `revision`, de `snapshot_sha256` ou de `dates.published_at`. Utilisez l'en-tête HTTP `If-None-Match` (`ETag`) fourni par Nginx.
2. **Statut du PDF (`reglementaire.pdf_statut`)** :
   - `none` : aucun PDF associé.
   - `generated_informative` : PDF technique généré depuis ORéBUT ; **ne pas** le présenter comme un arrêté ministériel officiel publié au Bulletin officiel.
   - `regulatory_validated` : document réglementaire validé ; afficher `reglementaire.reference` et un lien vers `reglementaire.source_officielle_url`.
3. **Traçabilité des versions archivées** : lorsqu'un étudiant ou un service consulte le PN 2021 pendant la période transitoire 2027–2029, conservez l'indication de la version (`PN 2021 — version en extinction`) et le lien vers le PN 2027.
