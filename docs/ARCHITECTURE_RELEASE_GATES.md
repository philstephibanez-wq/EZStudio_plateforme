# R5 — Contrats architecturaux et qualification par tags

## Deux profils explicites

- `validate.py --development` : validation du snapshot Git complet, toutes les violations exécutables bloquantes, y compris les violations de lecture et d'encodage (GATE-008). Un registre de couverture falsifié est refusé (GATE-010). Les contrôles ARCH incomplets produisent `EZS_ARCHITECTURE_NOT_QUALIFIED` et ne sont **pas** des violations du profil de développement.
- `validate.py --strict-coverage` (également le comportement par défaut) : toutes les exigences précédentes, plus preuve exécutable complète des dix contrats. Aucun niveau n'a été promu artificiellement. GATE-008 reste bloquant pour cette qualification.

Les hooks locaux et la CI de branche/PR utilisent le profil développement. Ne jamais interpréter `EZS_COMMIT_GATE_PASS profile=development` comme une qualification globale.

## Tags Git annotés

Le nom de version est précédé de `v`, conformément à `docs/VERSIONING.md`. Les tags initiaux (`...L0`), Alpha (`...L0a20`) et RC (`...O0rc14`, `...Orc14`) exigent :

1. Un objet tag annoté ciblant directement un commit (pas un tag léger ni imbriqué).
2. Le nom interne de l'objet tag identique à la référence distante.
3. Le contenu de `VERSION` du module dans le commit égal au nom du tag sans `v`.
4. La validation du snapshot du commit et la réussite des tests architecturaux **du commit tagué**. Les modifications non commitées ne peuvent pas satisfaire cette recette.

Les tags stables (`v1.7.0.L`, `v4.3.0.O`) exigent en plus la qualification stricte. Tant que les dix contrats ne sont pas prouvés, ils sont refusés. Les tags sont immuables par le hook ; réécriture/suppression refusées.

Seuls L et O possèdent actuellement un fichier VERSION gouverné dans ce dépôt. Les tags A/E et les noms non conformes sont refusés jusqu'à définition explicite de leur source de version. Les tags de XREF dans son dépôt de publication indépendant ne sont pas concernés.

## Limites de qualification

Alpha et RC sont des jalons de développement, non des certifications. Le gate R5 ne distingue pas encore leur recette fonctionnelle : le niveau RC requiert une recette d'exploitation externe à documenter, non vérifiée automatiquement par R5. Il n'atteste ni la conformité ISO/IEC 25010:2023, ni la recette musicale, ni une conformité de sécurité générale. L'état détaillé par caractéristique 25010:2023 (preuves, niveaux atteints, écarts) est décrit dans [QUALIFICATION_ISO_25010.md](QUALIFICATION_ISO_25010.md).

Les hooks Git locaux restent contournables. Le workflow GitHub vérifie les pushes et les tags après réception ; il n'interdit pas à lui seul la création d'une référence distante. La protection serveur (règles de branches, règles de tags stables, contrôle requis, interdiction de contournement) reste un chantier distinct. Ne publier aucun tag stable tant que cette gouvernance n'est pas effective. Les règles de tag doivent aussi empêcher une ancienne révision dépourvue de R5 de se déclarer stable.

Aucune modification de la FIFO, des bases de données, des moteurs scientifiques ou des presets. Aucun commit/push/tag automatique par l'installateur.
