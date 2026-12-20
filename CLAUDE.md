# CLAUDE.md

## Workflow Git

- **Commits** : faits exclusivement par l'utilisateur via GitHub Desktop. Ne jamais commiter, pousser ni ouvrir de PR soi-même. En fin de tâche, lister les fichiers modifiés. Quand c'est utile pour garder des commits propres et séparés (par exemple avant d'enchaîner sur une autre tâche), signaler que c'est le bon moment pour committer, en précisant le périmètre du commit.

## Compatibilité PHP

- PHP **8.2 minimum, sans repli 7.4** (Debian 12 est la cible minimum supportée depuis la version 3.0.0) ; le code doit aussi fonctionner en PHP 8.4 (Debian 13). Les syntaxes 8.0+ (`match`, `str_contains`/`str_starts_with`, named arguments, `enum`, `readonly`, union types) sont utilisables librement, sans commentaire `// TODO: PHP X.Y`. Ne pas utiliser de syntaxe > 8.2 (la CI teste 8.2).
- La CI (`checkPHPCompat.yml`, PR vers `beta`) analyse `core/`, `desktop/` et `plugin_info/` avec PHPStan niveau 0 en PHP 8.2 et 8.4.
- Le poste de dev tourne en PHP 8.4 (dans WSL, Debian 13), la version la plus haute, pour faire apparaître les régressions et les `Deprecated` (installation : `../Documentation/_docs/dev-environment-wsl.md`).
