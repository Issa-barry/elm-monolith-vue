## Changement

<!-- Ce qui change, et pourquoi. -->

## Vérifications

<!-- Commandes lancées et résultat (tests, lint:standards, typecheck…). -->

## Interface

- [ ] Tout champ obligatoire ajouté ou modifié affiche l'astérisque rouge partagé (`<Label required>` ou `<IndicateurObligatoire />`), porte `required` / `aria-required`, et un champ conditionnel ne l'affiche que lorsque sa condition est active (standard A13) ; ou aucun formulaire n'est concerné.

## Formulaires

- [ ] Tout formulaire nouveau ou modifié garde son bouton de soumission désactivé tant que la saisie est incomplète, affiche ce qui manque, et a ses tests Vitest et PHPUnit (standards A14), ou aucun formulaire n'est concerné.

## Documentation

- [ ] La documentation concernée est à jour dans cette pull request (règle métier, procédure d'installation, de configuration ou de déploiement, architecture), ou aucune documentation n'est concernée.
- [ ] Une décision structurante a son ADR dans `docs/adr/` (numéro suivant, ligne ajoutée à `docs/adr/README.md`), ou aucune n'est prise.
- [ ] Un nouveau document est ajouté au sommaire `docs/README.md`.
- [ ] Aucun mot de passe, jeton ni clé dans le code ou la documentation.
