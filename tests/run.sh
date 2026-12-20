#!/bin/bash
# Lance les tests PHP de Monitoring avec PHPUnit, installé globalement par Composer (vraie classe de SSH Manager : dépôt voisin).
# Depuis la racine du dépôt, dans la Debian WSL : bash tests/run.sh [options de PHPUnit, ex. --filter MaskSecretsTest]
set -euo pipefail

cd "$(dirname "$0")/.."

# Chemin complet : le dossier des outils globaux n'est pas dans le PATH d'une commande non interactive,
# et « composer global exec » change le dossier courant.
phpunit="$(composer global config bin-dir --absolute 2> /dev/null)/phpunit"
if [ ! -x "$phpunit" ]; then
	echo "PHPUnit introuvable ($phpunit) : composer global require \"phpunit/phpunit:^13.5\" (dépôt Documentation, _docs/composer-wsl.md, § 6)." >&2
	exit 1
fi

exec "$phpunit" --configuration tests/phpunit.xml.dist "$@"
