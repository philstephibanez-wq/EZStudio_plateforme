# Contrat permanent de livraison EZStudio

- Symfony FIRST : conventions et composants existants (DI, Routing, Twig, Asset, Translation, Form, Validator, Security/CSRF, Doctrine, Messenger, Monolog), selon responsabilité ; ne pas réinventer ni refondre sans nécessité.
- SHARED FIRST : une implémentation canonique par responsabilité ; publication des assets contrôlée ; conserver la présentation validée.
- Remplacement et nettoyage dans le même lot : inventorier les consommateurs avant suppression, retirer code/CSS/templates/assets/dépendances devenus inutiles, documenter exceptions et reliquats. Aucun empilement de solutions.
- Dialogues jQuery + Bootstrap exclusivement via EZS.ui.dialog ; origine user explicite ; confirmation destructive explicite, annulation sûre ; polling non modal via états, sans vol de focus ni interruption de saisie.
- Tests contractuels, fonctionnels et non-régression, audit avant/après, contrôle anti-réintroduction, sauvegarde/rollback, SHA256, recette MAIN ; maintenir issues GitHub. Pas de commit, push, migration ou déploiement implicite.
- Préserver historique, isolation BDD, FIFO, moteurs scientifiques et presets.

Cycle : AUDITER → RÉUTILISER → FABRIQUER → NETTOYER → TESTER → CORRIGER → LIVRER.
