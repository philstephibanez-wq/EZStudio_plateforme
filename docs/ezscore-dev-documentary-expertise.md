# Expertise documentaire musicale — EZStudio Dev

## Périmètre

Prototype web isolé dans le noyau `ezscore_dev`, route `/expertise/documentaire`.
Il ne modifie ni le noyau LAB, ni l'Orchestrator, ni la production figée `ezscore`.
Aucune donnée n'est persistée en base : le résultat est affiché et exportable en JSONL.

## Configuration locale

Définir la clé Gemini dans l'environnement du processus FrankenPHP/PHP ou dans
`.env.local` (jamais dans `.env` versionné) :

```dotenv
GEMINI_API_KEY=...
GEMINI_MODEL=gemini-4-hydrogen
```

Le modèle peut être remplacé par un modèle Gemini disponible sur le compte Google
utilisé. La route est accessible sur l'hôte de développement `dev.ezstudio.local`.

## Fonctionnement

- POST CSRF vers `/expertise/documentaire`.
- Google Search Grounding activé sur l'appel Gemini.
- Restitution des items 1a, 1b, 1c et 2 à 9.
- Les sources par item doivent être des URL HTTPS fournies dans la réponse.
- Les sources Grounding globales sont exposées séparément : elles ne sont pas
  automatiquement considérées comme preuve de chaque item.
- Le résultat JSONL inclut le modèle, l'horodatage, les items et les sources de recherche.

## Limites

Ce prototype est un outil d'expertise documentaire, pas une validation scientifique
automatique. Il ne prouve pas qu'une URL a été consultée indépendamment du moteur,
ni que les affirmations du modèle sont exactes. Les items 2 à 9 ne doivent pas être
importés comme faits documentaires sans vérification des sources et de la version.
Aucune intégration au pipeline PROFILE n'est effectuée à ce stade.
