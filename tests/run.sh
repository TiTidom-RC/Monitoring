#!/bin/bash
# Lance les tests PHP de Monitoring avec PHPUnit, installé globalement par Composer (vraie classe de SSH Manager : dépôt voisin).
# Depuis la racine du dépôt, dans la Debian WSL : bash tests/run.sh [options de PHPUnit, ex. --filter MaskSecretsTest]
# Les tests d'intégration (équipement distant) visent la distribution WSL ssh-test (dépôt Documentation, _docs/ssh-test/README.md) :
# ils sont sautés, avec un message, si elle n'est pas joignable.
set -euo pipefail

cd "$(dirname "$0")/.."

env_file="$HOME/.ssh-test/env"
if [ ! -f "$env_file" ]; then
	echo "Cible ssh-test non configurée ($env_file absent) : tests d'intégration sautés." >&2
else
	port=$(sed -n 's/^SSH_TEST_PORT=//p' "$env_file")
	if ! (exec 3<> "/dev/tcp/127.0.0.1/${port:-2223}") 2> /dev/null; then
		echo "ssh-test ne répond pas sur 127.0.0.1:${port:-2223} : tests d'intégration sautés (fenêtre ssh-test + htop ouverte ?)." >&2
	fi
fi

# Chemin complet : le dossier des outils globaux n'est pas dans le PATH d'une commande non interactive,
# et « composer global exec » change le dossier courant.
phpunit="$(composer global config bin-dir --absolute 2> /dev/null)/phpunit"
if [ ! -x "$phpunit" ]; then
	echo "PHPUnit introuvable ($phpunit) : composer global require \"phpunit/phpunit:^13.5\" (dépôt Documentation, _docs/composer-wsl.md, § 6)." >&2
	exit 1
fi

exec "$phpunit" --configuration tests/phpunit.xml.dist "$@"
