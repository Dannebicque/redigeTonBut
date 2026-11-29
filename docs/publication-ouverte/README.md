# ORéBUT — Module de publication ouverte des programmes nationaux (Lot 0)

> **Statut** : Proposition d'architecture et de conception (Lot 0) — **En attente de validation humaine avant engagement du Lot 1.**  
> **Objet** : Constitution d'un référentiel public, ouvert, statique, versionné et facilement exploitable des programmes nationaux (PN) du BUT à partir des données structurées d'ORéBUT, en intégrant la coexistence et la transition 2021 → 2027.

---

## Principes directeurs

1. **ORéBUT reste strictement privé** : aucune exposition directe de sa base de données, aucun accès public aux programmes en cours de rédaction.
2. **Découplage complet rédaction / validation pédagogique / publication** : aucune publication automatique à la suite d'une modification ; génération à partir d'un **snapshot normalisé immuable**.
3. **Un seul snapshot source de vérité** : JSON, HTML5 statique, Markdown, PDF associé et métadonnées SEO/GEO/AEO (`sitemap.xml`, `robots.txt`, `llms.txt`, JSON-LD) sont dérivés du même snapshot normalisé.
4. **Liste blanche explicite (Whitelist)** : aucune sérialisation générique des entités Doctrine ; exclusion stricte des comptes utilisateurs, commentaires internes (`commentaire`), argumentaires internes (`Argumentaire`), fiches d'adaptation locale (`ficheAdaptationLocale`), données QAPES non publiques et métadonnées techniques internes.
5. **Réutilisation maximale de l'existant** : réutilisation des entités `Version` / `Departement` / `Apc*`, des services de calcul (`TableauCroise`, `TableauPreconisation`, `ApcStructure`, `Codification`), du pipeline PDF asynchrone (`src/Pdf/`) et de l'administration EasyAdmin.

---

## Sommaire de la documentation (Lot 0)

| Document | Contenu couvert (Section 18 du cahier des charges) |
|---|---|
| [01-etat-des-lieux-technique.md](01-etat-des-lieux-technique.md) | **1. État des lieux technique** : stack, modèle de données PN, versions 2021/2027, workflow, PDF, services/DTO/templates, permissions/admin, infrastructure/CI, bugs et limitations identifiés |
| [02-architecture-proposee.md](02-architecture-proposee.md) | **2. Proposition d'architecture argumentée** : pipeline Snapshot → Générateurs → Référentiel statique, séparation privée/publique, stratégie asynchrone, déploiement atomique et ouverture vers les perspectives futures |
| [03-modele-publication.md](03-modele-publication.md) | **3. Modèle de données de publication** : entités `ProgrammePublication`, `PublicationSnapshot`, `PublicationEvent`, `PublicationTransitionPolicy`, cycle de vie, immuabilité, révisions et retraits |
| [04-format-json-public.md](04-format-json-public.md) | **4. Proposition de format JSON public** : identifiants stables, `catalogue.json`, `manifest.json`, `programme.json`, exports thématiques, JSON Schema et versionnement |
| [05-arborescence-et-seo.md](05-arborescence-et-seo.md) | **5. Arborescence du référentiel statique** + **HTML / Markdown / PDF / Transition 2027 / SEO-GEO-AEO** (`sitemap.xml`, `robots.txt`, `llms.txt`, JSON-LD Schema.org) |
| [06-composants-reutilisables-et-nouveaux.md](06-composants-reutilisables-et-nouveaux.md) | **6 & 7. Inventaire des composants** : services/DTO/templates existants réutilisables (et correctifs préalables) vs nouveaux composants `App\Publication\` à développer |
| [07-roadmap-risques-et-decisions.md](07-roadmap-risques-et-decisions.md) | **8, 9 & 10. Roadmap, Risques & Décisions** : découpage détaillé Lots 1 à 5, matrice des risques techniques/sécurité, liste des arbitrages humains requis |
| [08-guide-exploitation.md](08-guide-exploitation.md) | **Exploitation & recette locale** : commandes CLI, administration EasyAdmin, preview Docker, déploiement atomique Nginx et rollback |
| [09-integration-consommateurs.md](09-integration-consommateurs.md) | **Intégration consommateurs (`iut.fr`, IUT, orientation, IA)** : consommation de `catalogue.json`, alias historiques, matrice 2027, URN et exemples JS/PHP |

---

## Correspondance rapide avec le cahier des charges

- **Sections 1–2 (Contexte & Analyse préalable)** → `01-etat-des-lieux-technique.md`
- **Sections 3 & 11 (Principes d'architecture & Déploiement)** → `02-architecture-proposee.md`
- **Section 4 (Modèle de publication)** → `03-modele-publication.md`
- **Section 5.1 (Format JSON & JSON Schema)** → `04-format-json-public.md`
- **Sections 5.2–5.4, 6, 7, 8 (HTML, MD, PDF, Arborescence, SEO/GEO/AEO, Transition 2027)** → `05-arborescence-et-seo.md`
- **Sections 9, 10, 17 (Admin, Commandes, Réutilisation)** → `06-composants-reutilisables-et-nouveaux.md`
- **Sections 12–16, 18 (Sécurité, Qualité, Roadmap, Perspectives, Décisions)** → `07-roadmap-risques-et-decisions.md`
