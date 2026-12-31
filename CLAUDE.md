# CLAUDE.md

> Pendant de `.github/copilot-instructions.md` (instructions Copilot) : toute règle commune ajoutée ou modifiée ici est à reporter là-bas, et inversement.
>
> **Où reprendre** (versions, chantier en cours, suites ; fait foi sur toute note locale) : `../Documentation/_docs/Monitoring/resume-notes.md`, à lire en début de session et à mettre à jour à chaque étape.

## Contexte

Plugin Jeedom **Monitoring** : surveillance d'un système (Linux, Synology, QNAP, Proxmox, AsusWRT, LXC) en local ou à distance par SSH. Plugin **PHP uniquement**, sans démon.

- Logique principale : `core/class/Monitoring.class.php` (`Monitoring` étend `eqLogic`, `MonitoringCmd` étend `cmd`).
- Actions AJAX : `core/ajax/Monitoring.ajax.php`. Interface : `desktop/php/Monitoring.php`, `desktop/js/Monitoring.js`, modale santé `desktop/modal/health.monitoring.php`.
- Widgets : `core/template/{dashboard,mobile}/` (un template par type : générique, Synology, AsusWRT).
- Connexions SSH : déléguées au plugin **SSH Manager** (`sshmanager`, repo voisin `../SSH-Manager`), nécessaire aux équipements distants seulement. Monitoring n'a pas de dépendances : SSH Manager n'est jamais installé automatiquement, mais par le bouton de la configuration du plugin (`installSSHManager()`).

## Règles fondamentales

- **Cause racine, jamais de rustine** : un correctif traite la cause, à la source, quel que soit le poids du changement. La stabilité, la propreté et la pérennité du code passent toujours en premier.
- **Historique avant correction** : avant de corriger un comportement qui semble faux, vérifier dans l'historique (commits, changelog, doc) s'il s'agit d'un choix. Un choix ne se change qu'après discussion.
- **Un point à la fois** : chaque correctif est traité, vérifié et commité séparément, sans mélanger plusieurs sujets dans un même lot.
- **Paquet installé** : Jeedom installe le plugin depuis l'archive GitHub (`zipball`), qui applique les `export-ignore` de `.gitattributes`. Tout fichier ou dossier de développement ajouté à la racine (outillage, tests, consignes) y est déclaré `export-ignore`.
- **Pas de régression** : Monitoring gère de nombreuses combinaisons (local ou distant, architecture, distribution, Synology, QNAP, AsusWRT, LXC/KVM, options de l'équipement). Un changement est vérifié pour chaque combinaison qu'il touche.

## Environnement

- Dev : Windows 11, PowerShell 7. Utiliser l'outil **PowerShell** (pas Bash) pour les commandes ; les outils Grep/Glob pour chercher dans le code. Toute commande proposée à l'utilisateur est en PowerShell.
- Cible : Jeedom sur Debian 12/13 (Debian 12 minimum depuis la version 4.0.0 ; les systèmes surveillés ne sont pas concernés). Aucun Jeedom local : valider par `php -l`, la CI et une relecture, et signaler ce qui reste à tester sur une box.

## Workflow Git

- **Commits** : faits exclusivement par l'utilisateur via GitHub Desktop. Ne jamais commiter, pousser ni fusionner soi-même. Une PR se crée (`gh pr create`) seulement à la demande de l'utilisateur, qui la relit et la fusionne : titre `vX.Y.Z` pour un plugin, description courte en français, sans mention d'IA ni donnée privée (nom de machine, adresse). En fin de tâche, lister les fichiers modifiés. Quand c'est utile pour garder des commits propres et séparés (par exemple avant d'enchaîner sur une autre tâche), signaler que c'est le bon moment pour committer, en précisant le périmètre du commit.
- Branches : `dev` → PR vers `beta` → stable. La CI tourne sur les PR vers `beta`. La refonte 4.0.0 se fait sur la branche `v4`, fusionnée dans `dev` à sa sortie.
- `core/i18n/*.json` est généré par le workflow `translations.yml` : ne jamais l'éditer à la main.

## Compatibilité PHP

- PHP **8.2 minimum, sans repli 7.4** (Debian 12 est la cible minimum supportée depuis la version 4.0.0) ; le code doit aussi fonctionner en PHP 8.4 (Debian 13). Les syntaxes 8.0+ (`match`, `str_contains`/`str_starts_with`, named arguments, `enum`, `readonly`, union types) sont utilisables librement, sans commentaire `// TODO: PHP X.Y`. Ne pas utiliser de syntaxe > 8.2 (la CI teste 8.2).
- La CI (`checkPHPCompat.yml`, PR vers `beta`) analyse `core/`, `desktop/` et `plugin_info/` avec PHPStan en PHP 8.2 et 8.4, au niveau fixé dans `phpstan.neon.dist` (6), avec la classe de SSH Manager. Les fonctions appelées par Jeedom (hooks, crons `pull*`, `postConfig_*`, `dependancy_*`, `install.php`) ont un type de retour et des paramètres en `mixed`, précisés au besoin par un commentaire `@param` ou `@return`. Seules les méthodes que le Core déclare lui-même (`toHtml`, `execute`, `dontRemoveCmd`) gardent la signature du Core ; une propriété lue par le Core (`$_widgetPossibility`) n'a qu'un commentaire `@var`, pas de type. Les exceptions de PHPStan (ces méthodes, faux positifs dus aux commentaires de type du Core) sont déclarées dans `phpstan.neon.dist`, chacune avec sa raison.
- Le poste de dev a PHP 8.4 dans WSL (Debian 13), pour faire apparaître les régressions et les `Deprecated` (installation : `../Documentation/_docs/dev-environment-wsl.md`). Contrôle après modification, depuis PowerShell à la racine du repo (WSL reprend le dossier courant) :

  ```powershell
  wsl -d Debian -- bash -c 'find core desktop plugin_info -name "*.php" -exec php -l {} \; 2>&1 | grep -v "^No syntax errors" || echo "Aucune erreur de syntaxe"'
  ```

  PHP 8.4 ne signale pas une syntaxe 8.3+ incompatible avec 8.2 : ce contrôle-là relève de la règle ci-dessus et de la CI.
- **Propriétés des classes du plugin qui étendent `eqLogic` ou `cmd`** : leur nom commence toujours par `_`, statiques comprises. Le Core (`DB::getFields`) prend toute autre propriété pour une colonne de la table `eqLogic` ou `cmd`, et la sauvegarde d'un équipement ou d'une commande échoue (« Unknown column … »). Les variables locales et les constantes ne sont pas concernées.

## Installation et mise à jour (`plugin_info/install.php`)

- Le Core n'appelle pas `Monitoring_update()` si le plugin est désactivé. Ce qui ne dépend pas de la classe du plugin (ménage des fichiers, conversions simples) va dans `Monitoring_post_plugin_install()`, appelée à chaque installation ou mise à jour, même plugin désactivé ; elle n'utilise jamais cette classe, que le Core ne charge pas dans ce cas.
- À la réactivation, le Core sauvegarde les équipements avant d'appeler `Monitoring_install()`, et ignore une sauvegarde refusée : l'équipement reste désactivé. `preSave()` ne refuse donc que les valeurs saisies ; une valeur invalide déjà enregistrée est retirée, avec un message et une ligne de log.

## Tests

- PHP : PHPUnit 13 (installé globalement dans la Debian WSL), depuis la racine du dépôt : `wsl -d Debian -- bash tests/run.sh`. Les tests chargent la **vraie classe de SSH Manager** depuis le dépôt voisin `../SSH-Manager` (ou `SSHMANAGER_DIR`), avec son faux Core (`tests/Support/JeedomCore.php`). Ajouter ou adapter les tests de `tests/` avec chaque nouvelle fonction ou correctif.

## Secrets dans les logs

- Les logs sont partagés pour le support : `Monitoring::maskSecrets()` masque les identifiants d'une URL, les jetons `Bearer` et la valeur des clés sensibles (clé API, token, mot de passe). Tout message d'exception écrit dans le log ou dans un message passe par elle, ainsi que les commandes exécutées et leurs résultats (`execSRV`, `execSSH`). Une nouvelle donnée sensible s'ajoute à ses règles, avec un cas dans `tests/Unit/MaskSecretsTest.php`. Règle commune à plusieurs plugins, avec ses cas (`mask_secrets_common.json`) : une évolution se fait partout (`../Documentation/_docs/secret-masking-plan.md`).
- En mode distant, une commande personnalisée utilise les mots-clés de l'hôte (`#password#`, `#username#`, `#host#`, `#port#`) : la commande journalisée garde le mot-clé, SSH Manager le remplace à l'envoi.

## Langue des messages

Le plugin est international : seule l'interface est traduite ; le journal est en anglais, court et technique, pour se retrouver tel quel dans le code.

| Texte | Langue |
| --- | --- |
| **Interface** : pages et fenêtres (`{{…}}`), noms des commandes créées (`postSave()`), textes affichés par le widget, refus d'une sauvegarde (`preSave()`), erreur d'une commande lancée depuis le dashboard ou un scénario (`MonitoringCmd::execute()`), centre de messages (`message::add`) | traduit : texte source en français, `__('…', __FILE__)` |
| **Journal** (`log::add`), tous niveaux, `install.php` compris, et message d'une exception qui ne va qu'au journal | anglais, jamais traduit |
| **Textes externes** : système, SSH Manager, Core, sortie de la commande | jamais traduits ni reformulés, cités tels quels |

Une même information a donc deux textes, un par lecteur : `invalidTimeout()` donne le motif en anglais pour le journal, `preSave()` affiche sa propre phrase traduite. Chaque phrase traduite est écrite en clair dans un `__('…')` : l'outil de traduction ne relève que les textes littéraux.

## Conventions de code

- Code en anglais et camelCase ; snake_case hérité du Core toléré (`deamon_start`, `dependancy_info`…). Commentaires et labels UI en français ; logs en anglais (voir « Langue des messages »).
- Accolades style K&R. Indentation : garder celle du fichier modifié, sans reformatage massif.
- Ne jamais réimplémenter une fonction du Core Jeedom (`log::add`, `config::byKey`, `eqLogic::byType`, `jeedom::getTmpFolder`…) : chercher d'abord dans `../Jeedom/core`.
- Chaînes traduisibles : `__('...', __FILE__)` en PHP, `{{...}}` dans les templates `desktop/php`. Rédiger en français uniquement.
- JavaScript : vanilla JS, pas de jQuery, sauf pour les ponts imposés par Jeedom.
- Écouteurs posés sur un élément qui survit à la navigation (`document`, `document.body`, `window`, une fenêtre `jeeDialog`) : mécanisme du Core, avec une fonction nommée préfixée par l'identifiant du plugin, `document.body.unRegisterEvent('click', 'monitoringPageClick').registerEvent('click', function monitoringPageClick(event) { … })`. Le Core les retire au changement de page, et le retrait par nom évite les doublons quand le script est réexécuté. Jamais de garde `window._…Attached`, ni de fonction rangée sur `window`. Pont jQuery : espace de noms, `$('body').off('evt.monitoringBridge').on('evt.monitoringBridge', …)`.

## Documentation utilisateur (repo voisin `../Documentation`)

- Changelog stable : `../Documentation/fr_FR/Monitoring/changelog.md` ; beta : `../Documentation/fr_FR/Monitoring/beta/changelog.md` ; doc : `../Documentation/fr_FR/Monitoring/index.md`.
- Format et ton : voir `../Documentation/CLAUDE.md`. Commits séparés de ceux de ce repo.
