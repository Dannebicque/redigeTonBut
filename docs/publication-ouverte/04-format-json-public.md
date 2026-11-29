# 4. Proposition de format JSON public

Le format JSON public est la **représentation pivot normalisée** du référentiel ouvert. Il est généré exclusivement par liste blanche à partir des entités d'ORéBUT et validé par JSON Schema (Draft 2020-12).

---

## 4.1. Principes de conception du format JSON

1. **Adaptation stricte au modèle réel d'ORéBUT** :
   - Aucune donnée inventée. Les champs absents du modèle (ex. débouchés RNCP s'ils ne sont pas saisis dans ORéBUT) ne sont pas fabriqués ; seuls les champs réels (`presentation`, `situations_professionnelles`, `objectifs` des SAÉ, etc.) sont exportés.
2. **Exclusion systématique des données privées et locales** :
   - Sont **exclus** : `User`, `commentaire` sur `AbstractMatiere`, `Argumentaire`, `QapesSae` (non publiées ou auteurs/témoignages), `ficheAdaptationLocale = true` (ressources et SAÉ d'adaptation locale), verrous d'édition internes, IDs auto-incrémentés SQL bruts comme identifiant public principal.
3. **Identifiants stables pour les références croisées** :
   - Les IDs auto-incrémentés MySQL (`BaseEntity::$id`) peuvent changer lors d'un réimport ou d'une copie de version (`Copy2027To2021Command`).
   - Le format public utilise des **identifiants canoniques déterministes** (URN / slugs stables) construits à partir des clés métier d'ORéBUT :
     - Programme : `urn:orebut:programme:{specialiteSlug}:{versionAnnee}` (ex. `urn:orebut:programme:mmi:2027`)
     - Parcours : `urn:orebut:parcours:{specialiteSlug}:{versionAnnee}:{codeOuNumeroIdentifiant}`
     - Compétence : `urn:orebut:competence:{specialiteSlug}:{versionAnnee}:C{numero}` (ou `numeroIdentifiant` si présent, avec `cle_metier` conservée pour rapprochement inter-versions)
     - Composante essentielle : `...:ce:{code}` (ex. `CE1.01`)
     - Niveau : `...:niveau:C{numero}-BUT{anneeOrdre}`
     - Apprentissage critique : `...:ac:{code}` (ex. `AC11.01`)
     - Semestre : `...:semestre:{ordreLmd}` (en `type1`/`type2`) ou `...:semestre:{parcoursCode}-S{ordreLmd}` (en `type3`, où plusieurs semestres portent le même `ordreLmd`)
     - Ressource : `...:ressource:{parcoursScope}-S{ordreLmd}-{codeMatiereSlug}` (désambiguïsé par parcours si `type3` ou code identique sur parcours distincts)
     - SAÉ : `...:sae:{parcoursScope}-S{ordreLmd}-{codeMatiereSlug}`
4. **Versionnement SemVer du schéma** :
   - Champ obligatoire `schema_version` (ex. `"1.0.0"`) et `$schema` pointant vers l'URL canonique du JSON Schema (`https://<domaine>/schemas/programme.schema.json`).
   - Évolution mineure (`1.1.0`) : ajout de propriétés optionnelles rétrocompatibles. Évolution majeure (`2.0.0`) : rupture de structure avec maintien des anciens schémas sous `/schemas/v1/`.

---

## 4.2. Catalogue global (`catalogue.json`)

Point d'entrée unique pour les applications tierces (`iut.fr`, sites IUT, scripts d'analyse, serveurs MCP).

```json
{
  "$schema": "https://programmes.iut.fr/schemas/catalogue.schema.json",
  "schema_version": "1.0.0",
  "generated_at": "2027-03-15T10:30:00+01:00",
  "publisher": {
    "name": "ORéBUT — Assemblée des Directeurs d'IUT / Ministère chargé de l'Enseignement supérieur",
    "source_application": "ORéBUT",
    "public_base_url": "https://programmes.iut.fr"
  },
  "transition_policy": {
    "description": "Déploiement progressif du programme national 2027 par cohorte",
    "matrix": [
      { "academic_year": 2026, "but1": 2021, "but2": 2021, "but3": 2021 },
      { "academic_year": 2027, "but1": 2027, "but2": 2021, "but3": 2021 },
      { "academic_year": 2028, "but1": 2027, "but2": 2027, "but3": 2021 },
      { "academic_year": 2029, "but1": 2027, "but2": 2027, "but3": 2027 }
    ]
  },
  "specialites": [
    {
      "id": "urn:orebut:specialite:mmi",
      "slug": "mmi",
      "aliases": [],
      "sigle": "MMI",
      "libelle": "Métiers du Multimédia et de l'Internet",
      "numero_annexe": 19,
      "type_departement": "secondaire",
      "type_structure": "type2",
      "url_html": "/mmi/",
      "versions": [
        {
          "id": "urn:orebut:programme:mmi:2021",
          "version_annee": 2021,
          "libelle": "PN 2021",
          "revision": 1,
          "statut_cycle_vie": "archived_in_transition",
          "premiere_rentree": 2021,
          "derniere_rentree": 2028,
          "published_at": "2026-12-01T09:00:00+01:00",
          "formats": ["json", "html", "markdown", "pdf"],
          "urls": {
            "html": "/mmi/2021/",
            "manifest": "/mmi/2021/manifest.json",
            "programme_json": "/mmi/2021/programme.json",
            "programme_markdown": "/mmi/2021/programme.md",
            "programme_pdf": "/mmi/2021/programme.pdf"
          }
        },
        {
          "id": "urn:orebut:programme:mmi:2027",
          "version_annee": 2027,
          "libelle": "PN 2027",
          "revision": 1,
          "statut_cycle_vie": "active",
          "premiere_rentree": 2027,
          "derniere_rentree": null,
          "published_at": "2027-03-15T10:30:00+01:00",
          "formats": ["json", "html", "markdown", "pdf"],
          "urls": {
            "html": "/mmi/2027/",
            "manifest": "/mmi/2027/manifest.json",
            "programme_json": "/mmi/2027/programme.json",
            "programme_markdown": "/mmi/2027/programme.md",
            "programme_pdf": "/mmi/2027/programme.pdf"
          }
        }
      ]
    }
  ]
}
```

---

## 4.3. Manifeste de publication (`{specialite}/{version}/manifest.json`)

Permet la traçabilité, la vérification d'intégrité (SHA-256) et la découverte des révisions et sources réglementaires.

```json
{
  "$schema": "https://programmes.iut.fr/schemas/manifest.schema.json",
  "schema_version": "1.0.0",
  "publication_id": "0195a8f2-7c1b-7d22-9f40-...",
  "programme_id": "urn:orebut:programme:mmi:2027",
  "specialite": { "slug": "mmi", "sigle": "MMI", "libelle": "Métiers du Multimédia et de l'Internet" },
  "version_annee": 2027,
  "revision": 1,
  "statut": "published",
  "is_current_for_version": true,
  "dates": {
    "generated_at": "2027-03-15T10:12:00+01:00",
    "validated_at": "2027-03-15T10:20:00+01:00",
    "published_at": "2027-03-15T10:30:00+01:00"
  },
  "application": {
    "premiere_rentree": 2027,
    "derniere_rentree": null,
    "regles_transitoires": [
      { "rentree": 2027, "but1": 2027, "but2": 2021, "but3": 2021 }
    ]
  },
  "reglementaire": {
    "reference": "Arrêté du XX/XX/2026 relatif au programme national du BUT MMI",
    "source_officielle_url": "https://www.legifrance.gouv.fr/...",
    "pdf_statut": "generated_informative",
    "pdf_avertissement": "Document généré depuis ORéBUT à titre informatif ; seul le texte publié au BOESR/Journal officiel fait foi."
  },
  "snapshot_sha256": "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
  "formats_disponibles": ["json", "html", "markdown", "pdf"],
  "artefacts": [
    { "path": "programme.json", "media_type": "application/json", "sha256": "...", "bytes": 412890 },
    { "path": "programme.md", "media_type": "text/markdown; charset=utf-8", "sha256": "...", "bytes": 148200 },
    { "path": "programme.pdf", "media_type": "application/pdf", "sha256": "...", "bytes": 2345948 }
  ],
  "revisions_precedentes": []
}
```

---

## 4.4. Programme complet normalisé (`{specialite}/{version}/programme.json`)

Structure adaptée au modèle réel d'ORéBUT (`Departement` + `Version` + `Apc*` + `Annee`/`Semestre` + tableaux calculés) :

```json
{
  "$schema": "https://programmes.iut.fr/schemas/programme.schema.json",
  "schema_version": "1.0.0",
  "id": "urn:orebut:programme:mmi:2027",
  "publication": {
    "revision": 1,
    "published_at": "2027-03-15T10:30:00+01:00",
    "premiere_rentree": 2027,
    "derniere_rentree": null,
    "regles_transitoires": [
      { "rentree": 2027, "but1": 2027, "but2": 2021, "but3": 2021 }
    ],
    "reference_reglementaire": "...",
    "source_officielle_url": "https://..."
  },
  "specialite": {
    "slug": "mmi",
    "sigle": "MMI",
    "libelle": "Métiers du Multimédia et de l'Internet",
    "numero_annexe": 19,
    "type_departement": "secondaire",
    "type_structure": "type2",
    "version_annee": 2027,
    "version_libelle": "PN 2027",
    "presentation": "Texte de présentation issu de Version::textePresentation...",
    "caracteristiques_diplome": {
      "heures_enseignement_total": 2000,
      "heures_projet_tutore": 600,
      "heures_tp_min": 700,
      "pourcentage_adaptation_locale_max": 33,
      "heures_adaptation_locale_max": 660,
      "alternance_heures_entreprise": { "but1": 0, "but2": 0, "but3": 0 }
    }
  },
  "parcours": [
    {
      "id": "urn:orebut:parcours:mmi:2027:DEV",
      "code": "DEV",
      "libelle": "Développement web et dispositifs interactifs",
      "ordre": 1,
      "numero_identifiant": 1,
      "couleur": "#1f4e78",
      "dispense": true,
      "presentation": "...",
      "modalites_particulieres": null,
      "niveaux_competences_par_annee": [
        {
          "annee_ordre": 1,
          "niveaux_ids": ["urn:orebut:niveau:mmi:2027:C1-BUT1"]
        }
      ]
    }
  ],
  "competences": [
    {
      "id": "urn:orebut:competence:mmi:2027:C1",
      "numero": 1,
      "numero_identifiant": 1,
      "nom_court": "Comprendre",
      "libelle": "Comprendre les écosystèmes...",
      "couleur": "#...",
      "composantes_essentielles": [
        {
          "id": "urn:orebut:ce:mmi:2027:CE1.01",
          "code": "CE1.01",
          "ordre": 1,
          "libelle": "..."
        }
      ],
      "situations_professionnelles": [
        {
          "id": "urn:orebut:sp:mmi:2027:C1-1",
          "ordre": 1,
          "libelle": "..."
        }
      ],
      "niveaux": [
        {
          "id": "urn:orebut:niveau:mmi:2027:C1-BUT1",
          "ordre": 1,
          "annee_ordre": 1,
          "annee_libelle": "BUT1",
          "libelle": "Analyser les besoins...",
          "apprentissages_critiques": [
            {
              "id": "urn:orebut:ac:mmi:2027:AC11.01",
              "code": "AC11.01",
              "ordre": 1,
              "libelle": "Présenter une organisation...",
              "parcours_ids": ["urn:orebut:parcours:mmi:2027:DEV"]
            }
          ]
        }
      ]
    }
  ],
  "annees": [
    {
      "id": "urn:orebut:annee:mmi:2027:BUT1",
      "ordre": 1,
      "libelle": "BUT1",
      "libelle_long": "LP-BUT MMI 1",
      "semestres_ids": ["urn:orebut:semestre:mmi:2027:S1", "urn:orebut:semestre:mmi:2027:S2"]
    }
  ],
  "semestres": [
    {
      "id": "urn:orebut:semestre:mmi:2027:S1",
      "ordre_lmd": 1,
      "ordre_annee": 1,
      "libelle": "S1",
      "parcours_id": null,
      "volumes_horaires_structure": {
        "nb_semaines": 20,
        "nb_semaines_conges": 3,
        "nb_semaines_stage_min": 0,
        "nb_semaines_stage_max": 0,
        "nb_demi_journees": 9,
        "nb_heures_ressource_sae": 390,
        "nb_heures_projet": 90,
        "pourcentage_adaptation_locale": 33,
        "nb_heures_enseignement_locale": 129,
        "nb_heures_enseignement_sae_locale": 0,
        "nb_heures_enseignement_ressource_national": 261,
        "nb_heures_enseignement_ressource_locale": 129,
        "nb_heures_tp_national": 150,
        "nb_heures_tp_locale": 0
      },
      "ects_par_competence": [
        {
          "competence_id": "urn:orebut:competence:mmi:2027:C1",
          "ects": 6,
          "ects_par_parcours": {}
        }
      ],
      "ressources_ids": ["urn:orebut:ressource:mmi:2027:S1-R1.01"],
      "saes_ids": ["urn:orebut:sae:mmi:2027:S1-SAE1.01"]
    }
  ],
  "ressources": [
    {
      "id": "urn:orebut:ressource:mmi:2027:S1-R1.01",
      "code": "R1.01",
      "ordre": 1,
      "libelle": "Anglais",
      "libelle_court": "Anglais",
      "semestre_id": "urn:orebut:semestre:mmi:2027:S1",
      "description": "Description pédagogique (texte/Markdown nettoyé)...",
      "mots_cles": ["anglais", "communication"],
      "volumes": {
        "heures_totales": 20,
        "cm_ppn": 0,
        "td_ppn": 10,
        "tp_ppn": 10,
        "cm_preco": 0,
        "td_preco": 10,
        "tp_preco": 10
      },
      "thematiques": {
        "ia": false,
        "teds": false,
        "ppp": false,
        "expression": false,
        "lve": true
      },
      "parcours_ids": [],
      "competences": [
        { "competence_id": "urn:orebut:competence:mmi:2027:C2", "coefficient": 1.0 }
      ],
      "apprentissages_critiques_ids": ["urn:orebut:ac:mmi:2027:AC12.01"],
      "prerequis_ressources_ids": [],
      "saes_associees_ids": ["urn:orebut:sae:mmi:2027:S1-SAE1.01"]
    }
  ],
  "saes": [
    {
      "id": "urn:orebut:sae:mmi:2027:S1-SAE1.01",
      "code": "SAÉ 1.01",
      "ordre": 1,
      "libelle": "Auditer une communication numérique",
      "libelle_court": "Audit comm.",
      "semestre_id": "urn:orebut:semestre:mmi:2027:S1",
      "description": "...",
      "objectifs": "...",
      "exemples": "...",
      "portfolio": false,
      "stage": false,
      "projet_ppn": 20,
      "parcours_ids": [],
      "competences": [
        { "competence_id": "urn:orebut:competence:mmi:2027:C1", "coefficient": 2.5 }
      ],
      "apprentissages_critiques_ids": ["urn:orebut:ac:mmi:2027:AC11.01"],
      "ressources_associees_ids": ["urn:orebut:ressource:mmi:2027:S1-R1.01"]
    }
  ]
}
```

### Fichiers JSON thématiques complémentaires

Pour éviter aux consommateurs légers (widgets IUT, scripts mobiles) de parser un `programme.json` complet (souvent 300 Ko à 1,5 Mo), des sous-ensembles extraits du même snapshot sont pertinents :
- `competences.json` : référentiel de compétences, composantes essentielles, situations professionnelles, niveaux et AC.
- `parcours.json` : parcours et déclinaison par année/compétence.
- `structure.json` : caractéristiques du diplôme, semestres, volumes horaires et ECTS par compétence/parcours.
- `ressources.json` et `saes.json` : listes normalisées avec relations par URN.

### Validation et documentation du schéma

- **JSON Schema Draft 2020-12** livrés dans `/schemas/` :
  - `schemas/catalogue.schema.json`
  - `schemas/manifest.schema.json`
  - `schemas/programme.schema.json`
- Validés automatiquement à chaque `generate` / `validate` côté PHP (ou via validateur JSON Schema léger en dépendance dev/prod à arbitrer, cf. document 07).
- Une page de documentation statique `/schemas/` (ou `/documentation/`) expliquera la sémantique des champs, les URN stables et la politique de versionnement.
