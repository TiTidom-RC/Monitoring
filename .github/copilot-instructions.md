# Instructions Copilot — Standards de développement

> **Où reprendre** (versions, chantier en cours, suites) : `../Documentation/_docs/Monitoring/resume-notes.md`, à lire en début de session et à mettre à jour à chaque étape.

## Règles fondamentales
- **Cause racine, jamais de rustine** : un correctif traite la cause, à la source, quel que soit le poids du changement. La stabilité, la propreté et la pérennité du code passent toujours en premier.
- **Historique avant correction** : avant de corriger un comportement qui semble faux, vérifier dans l'historique (commits, changelog, doc) s'il s'agit d'un choix. Un choix ne se change qu'après discussion.
- **Un point à la fois** : chaque correctif est traité, vérifié et commité séparément, sans mélanger plusieurs sujets dans un même lot.
- **Paquet installé** : Jeedom installe le plugin depuis l'archive GitHub (`zipball`), qui applique les `export-ignore` de `.gitattributes`. Tout fichier ou dossier de développement ajouté à la racine (outillage, tests, consignes) y est déclaré `export-ignore`.
- **Pas de régression** : Monitoring gère de nombreuses combinaisons (local ou distant, architecture, distribution, Synology, QNAP, AsusWRT, LXC/KVM, options de l'équipement). Un changement est vérifié pour chaque combinaison qu'il touche.

## Environnement et terminal
- OS : Windows 11 (PowerShell 7).
- Contrainte : ne jamais proposer bash/grep. Utiliser `Select-String`.

## Workflow Git
- **Commits** : faits exclusivement par l'utilisateur via GitHub Desktop. Ne jamais commiter, pousser ni fusionner soi-même. Une PR se crée (`gh pr create`) seulement à la demande de l'utilisateur, qui la relit et la fusionne : titre `vX.Y.Z` pour un plugin, description courte en français, sans mention d'IA ni donnée privée (nom de machine, adresse). En fin de tâche, lister les fichiers modifiés. Quand c'est utile pour garder des commits propres et séparés (par exemple avant d'enchaîner sur une autre tâche), signaler que c'est le bon moment pour committer, en précisant le périmètre du commit.

## Backend et versions
- Python 3.12+ (typage strict).
- Node.js 22+ (ESM).
- PHP 8.2 / 8.4 (priorité au Core Jeedom) — PHP 8.2 minimum, sans repli 7.4 (Debian 12 est la cible minimum supportée depuis la version 4.0.0) ; le code doit aussi fonctionner en PHP 8.4 (Debian 13). La CI (`checkPHPCompat.yml`, PR vers `beta`) analyse `core/`, `desktop/` et `plugin_info/` avec PHPStan en PHP 8.2 et 8.4, au niveau fixé dans `phpstan.neon.dist` (6), avec la classe de SSH Manager. Le poste de dev tourne en PHP 8.4 (dans WSL, Debian 13), la version la plus haute, pour faire apparaître les régressions et les `Deprecated` (installation : `../Documentation/_docs/dev-environment-wsl.md`). Les syntaxes 8.0+ (`match`, `str_contains`/`str_starts_with`, named arguments, `enum`, `readonly`, union types) sont utilisables librement, sans commentaire `// TODO: PHP X.Y`. Ne pas utiliser de syntaxe > 8.2 (la CI teste 8.2).
- Tests PHP (PHPUnit 13, dans WSL) : `wsl -d Debian -- bash tests/run.sh` depuis la racine du dépôt ; ils chargent la vraie classe de SSH Manager (dépôt voisin `../SSH-Manager`). Ajouter ou adapter les tests avec chaque nouvelle fonction ou correctif.
- Secrets : tout message d'exception écrit dans le log ou dans un message, et toute commande ou résultat journalisé, passe par `Monitoring::maskSecrets()` ; une nouvelle donnée sensible s'ajoute à ses règles, avec un cas dans `tests/Unit/MaskSecretsTest.php`.
- Langue des messages : l'interface est traduite (`__('…', __FILE__)`, `{{…}}`, texte source en français) ; le journal (`log::add`, tous niveaux, `install.php` compris) est en anglais, court et technique, jamais traduit. Une information destinée aux deux a deux textes : `invalidTimeout()` donne le motif en anglais pour le journal, `preSave()` affiche sa propre phrase traduite.
- **Propriétés des classes du plugin qui étendent `eqLogic` ou `cmd`** : leur nom commence toujours par `_`, statiques comprises. Le Core (`DB::getFields`) prend toute autre propriété pour une colonne de la table `eqLogic` ou `cmd`, et la sauvegarde d'un équipement ou d'une commande échoue (« Unknown column … »). Les variables locales et les constantes ne sont pas concernées.

## Frontend et style
- Vanilla JS (pas de jQuery, sauf pour les ponts avec Jeedom).
- Écouteurs posés sur un élément qui survit à la navigation (`document`, `document.body`, `window`, une fenêtre `jeeDialog`) : mécanisme du Core, avec une fonction nommée préfixée par l'identifiant du plugin, `document.body.unRegisterEvent('click', 'monitoringPageClick').registerEvent('click', function monitoringPageClick(event) { … })`. Le Core les retire au changement de page, et le retrait par nom évite les doublons quand le script est réexécuté. Jamais de garde `window._…Attached`, ni de fonction rangée sur `window`. Pont jQuery : espace de noms, `$('body').off('evt.monitoringBridge').on('evt.monitoringBridge', …)`.
- Nommage : camelCase.
- Accolades : style K&R.
