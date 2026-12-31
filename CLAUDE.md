# CLAUDE.md

## Workflow Git

- **Commits** : faits exclusivement par l'utilisateur via GitHub Desktop. Ne jamais commiter, pousser ni fusionner soi-même. Une PR se crée (`gh pr create`) seulement à la demande de l'utilisateur, qui la relit et la fusionne : titre `vX.Y.Z` pour un plugin, description courte en français, sans mention d'IA ni donnée privée (nom de machine, adresse). En fin de tâche, lister les fichiers modifiés. Quand c'est utile pour garder des commits propres et séparés (par exemple avant d'enchaîner sur une autre tâche), signaler que c'est le bon moment pour committer, en précisant le périmètre du commit.

## Compatibilité PHP

- PHP **8.2 minimum, sans repli 7.4** (Debian 12 est la cible minimum supportée depuis la version 3.0.0) ; le code doit aussi fonctionner en PHP 8.4 (Debian 13). Les syntaxes 8.0+ (`match`, `str_contains`/`str_starts_with`, named arguments, `enum`, `readonly`, union types) sont utilisables librement, sans commentaire `// TODO: PHP X.Y`. Ne pas utiliser de syntaxe > 8.2 (la CI teste 8.2).
- La CI (`checkPHPCompat.yml`, PR vers `beta`) analyse `core/`, `desktop/` et `plugin_info/` avec PHPStan en PHP 8.2 et 8.4, au niveau fixé dans `phpstan.neon.dist` (6), avec la classe de SSH Manager. Les fonctions appelées par Jeedom (hooks, crons, `deamon_*`, `dependancy_*`, `install.php`) ont un type de retour et des paramètres en `mixed`, précisés au besoin par un commentaire `@param` ou `@return`. Seules les méthodes que le Core déclare lui-même (`toHtml`, `execute`) gardent la signature du Core ; une propriété lue par le Core (`$_widgetPossibility`) n'a qu'un commentaire `@var`, pas de type. Les exceptions de PHPStan (ces méthodes, faux positifs dus aux commentaires de type du Core) sont déclarées dans `phpstan.neon.dist`, chacune avec sa raison.
- Le poste de dev tourne en PHP 8.4 (dans WSL, Debian 13), la version la plus haute, pour faire apparaître les régressions et les `Deprecated` (installation : `../Documentation/_docs/dev-environment-wsl.md`).
- **Propriétés des classes du plugin qui étendent `eqLogic` ou `cmd`** : leur nom commence toujours par `_`, statiques comprises. Le Core (`DB::getFields`) prend toute autre propriété pour une colonne de la table `eqLogic` ou `cmd`, et la sauvegarde d'un équipement ou d'une commande échoue (« Unknown column … »). Les variables locales et les constantes ne sont pas concernées.

## Installation et mise à jour (`plugin_info/install.php`)

- Le Core n'appelle pas `Nut_free_update()` si le plugin est désactivé. Ce qui ne dépend pas de la classe du plugin (ménage des fichiers, conversions simples) va dans `Nut_free_post_plugin_install()`, appelée à chaque installation ou mise à jour, même plugin désactivé ; elle n'utilise jamais cette classe, que le Core ne charge pas dans ce cas.
- À la réactivation, le Core sauvegarde les équipements avant d'appeler `Nut_free_install()`, et ignore une sauvegarde refusée : l'équipement reste désactivé. Un refus de `preSave()` passe donc par `refuseSave()`, qui l'écrit aussi dans le log.

## Démon

- Démarrage, arrêt et fichier PID suivent le modèle commun à tous les plugins : dépôt Documentation, `_docs/daemon-reference.md`.

## Tests

- PHP : PHPUnit 13 (installé globalement dans la Debian WSL), depuis la racine du dépôt : `wsl -d Debian -- bash tests/run.sh`. Les tests chargent la **vraie classe de SSH Manager** depuis le dépôt voisin `../SSH-Manager` (ou `SSHMANAGER_DIR`), avec son faux Core (`tests/Support/JeedomCore.php`), complété par `tests/Support/NutFreeCore.php`. Les tests d'intégration du mode SSH visent la cible WSL `ssh-test` et sont sautés si elle ne répond pas ; ceux du démon (`DaemonLifecycleTest`) lancent le vrai démon avec un faux Jeedom, par le venv `~/venvs/nut_free` (ou `NUTFREE_PYTHON`).
- Widget : `wsl -d Debian -- node tests/js/check_widget_status.js` (icône de statut de l'onduleur, vrai code des templates dashboard et mobile).
- Masquage des secrets : cas communs au PHP et au démon dans `resources/nutfreed/tests/mask_secrets_cases.json` (un nouveau cas s'ajoute là, pour les deux). Règle commune à plusieurs plugins, avec ses cas (`mask_secrets_common.json`) : une évolution se fait partout (`../Documentation/_docs/secret-masking-plan.md`).
- Démon Python, dans WSL, depuis `resources/nutfreed` : `wsl -d Debian -- '$HOME/venvs/nut_free/bin/python' -m unittest discover -s tests -t .` (guillemets simples : `$HOME` est remplacé par bash, pas par PowerShell). Ajouter ou adapter les tests de `resources/nutfreed/tests/` avec chaque correctif du démon.

## Secrets dans les logs

- Les logs sont partagés pour le support : la clé API de Jeedom et les identifiants NUT (`nutUsername`, `nutPassword`) n'y sont jamais écrits. `Nut_free::maskSecrets()` (PHP) et `maskSecrets()` / `SecretMaskFilter` (`resources/nutfreed/jeedom/jeedom.py`, posé sur tout le log du démon) appliquent les mêmes règles : une nouvelle donnée sensible s'ajoute des deux côtés.
- En mode SSH, les identifiants NUT passent à SSH Manager comme secrets (`Nut_free::nutAuthSSH()`, paramètre `secrets` de `sshmanager::executeCmds`) : la commande journalisée par SSH Manager garde les mots-clés `#nutuser#` et `#nutpassword#`. Une valeur saisie (réglage de l'onduleur) n'est jamais écrite directement dans une commande qui contient ces mots-clés : elle passe aussi par un mot-clé (`#nutsetting#`), sinon un `#nutpassword#` saisi serait remplacé par le mot de passe.

## Langue des messages

Le plugin est international : seule l'interface est traduite ; le journal est en anglais, court et technique, pour se retrouver tel quel dans le code.

| Texte | Langue |
| --- | --- |
| **Interface** : pages et fenêtres (`{{…}}`), noms des commandes créées, refus d'une sauvegarde (`preSave()`), erreurs renvoyées aux pages (`core/ajax`), erreur d'une commande lancée depuis le dashboard ou un scénario (`Nut_freeCmd::execute()`), centre de messages (`message::add`) | traduit : texte source en français, `__('…', __FILE__)` |
| **Journal** : `log::add` à tous les niveaux (`install.php` et `jeeNut_free.php` compris), log du démon, motifs renvoyés par les fonctions de diagnostic (`sshFailure()`, `sshManagerMissing()`) et message d'une exception levée par la classe | anglais, jamais traduit |
| **Textes externes** : serveur NUT, système, SSH Manager, Core, sortie de la commande | jamais traduits ni reformulés, cités tels quels |

Une même erreur a donc deux textes, un par lecteur : la classe écrit le motif en anglais ; le point d'entrée de l'interface l'affiche dans sa propre phrase traduite, en détail (`Nut_freeCmd::runActionSSH()`, action `discoverAll` de `core/ajax`). Chaque phrase traduite est écrite en clair dans un `__('…')` : l'outil de traduction ne relève que les textes littéraux.

## JavaScript

- Écouteurs posés sur un élément qui survit à la navigation (`document`, `document.body`, `window`, une fenêtre `jeeDialog`) : mécanisme du Core, avec une fonction nommée préfixée par l'identifiant du plugin, `document.body.unRegisterEvent('click', 'nutFreePageClick').registerEvent('click', function nutFreePageClick(event) { … })`. Le Core les retire au changement de page, et le retrait par nom évite les doublons quand le script est réexécuté. Jamais de garde `window._…Attached`, ni de fonction rangée sur `window`. Pont jQuery : espace de noms, `$('body').off('evt.nutFreeBridge').on('evt.nutFreeBridge', …)`.
