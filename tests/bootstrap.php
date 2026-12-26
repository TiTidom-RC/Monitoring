<?php

/*
 * Prépare les tests : arborescence temporaire de type Jeedom, puis chargement des vraies classes de Monitoring et de
 * SSH Manager (dépôt voisin ../SSH-Manager, ou SSHMANAGER_DIR ; branche de la version 2.0).
 *
 * Les deux classes chargent le Core par un chemin relatif à leur emplacement (__DIR__ . '/../../../../core/php/core.inc.php') :
 * les plugins sont donc copiés dans <racine>/plugins/, à côté d'un faux <racine>/core/php/core.inc.php qui charge le faux
 * Core de SSH Manager (tests/Support/JeedomCore.php de son dépôt), complété par celui de Monitoring
 * (tests/Support/MonitoringCore.php). Le vendor/ de SSH Manager est un lien vers celui de son dépôt. Rien n'est
 * écrit dans les dépôts.
 */

$repository = dirname(__DIR__);
$sshManager = getenv('SSHMANAGER_DIR') ?: dirname($repository) . '/SSH-Manager';
if (!is_file($sshManager . '/core/class/sshmanager.class.php') || !is_dir($sshManager . '/vendor')) {
    throw new RuntimeException('SSH Manager introuvable (' . $sshManager . ') : cloner le dépôt SSH-Manager à côté de Monitoring, ou indiquer SSHMANAGER_DIR');
}

$root = sys_get_temp_dir() . '/monitoring-tests';
monitoringTestsRemoveTree($root);
mkdir($root . '/core/php', 0777, true);
foreach (['core', 'plugin_info'] as $directory) {
    monitoringTestsCopyTree($repository . '/' . $directory, $root . '/plugins/Monitoring/' . $directory);
}
foreach (['core', 'data', 'plugin_info'] as $directory) {
    monitoringTestsCopyTree($sshManager . '/' . $directory, $root . '/plugins/sshmanager/' . $directory);
}
if (!symlink($sshManager . '/vendor', $root . '/plugins/sshmanager/vendor')) {
    throw new RuntimeException('Lien vers vendor/ de SSH Manager impossible');
}
file_put_contents(
    $root . '/core/php/core.inc.php',
    "<?php\n// Faux Core des tests (tests/bootstrap.php)\n"
    . 'require_once ' . var_export($sshManager . '/tests/Support/JeedomCore.php', true) . ";\n"
    . 'require_once ' . var_export(__DIR__ . '/Support/MonitoringCore.php', true) . ";\n"
);

require_once $root . '/plugins/sshmanager/core/class/sshmanager.class.php';
require_once $root . '/plugins/Monitoring/core/class/Monitoring.class.php';
JeedomCoreFake::$root = $root;
require_once $sshManager . '/tests/Support/SshTestEnv.php';
require_once $sshManager . '/tests/Support/HostFactory.php';
require_once $sshManager . '/tests/Support/SshManagerTestCase.php';
require_once __DIR__ . '/Support/MonitoringTestCase.php';
require_once __DIR__ . '/Support/MonitoringProbe.php';
require_once __DIR__ . '/Support/MonitoringCollectProbe.php';

/**
 * Supprime l'arborescence de test. Un lien symbolique est supprimé sans être suivi : le vendor/ de SSH Manager n'est
 * jamais touché.
 */
function monitoringTestsRemoveTree(string $path): void {
    if (strpos($path, sys_get_temp_dir() . '/') !== 0) {
        throw new RuntimeException('Suppression refusée hors du dossier temporaire : ' . $path);
    }
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            monitoringTestsRemoveTree($path . '/' . $entry);
        }
    }
    rmdir($path);
}

/**
 * Copie récursive d'un dossier.
 */
function monitoringTestsCopyTree(string $source, string $destination): void {
    if (!is_dir($source)) {
        return;
    }
    mkdir($destination, 0777, true);
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($items as $item) {
        $target = $destination . '/' . substr($item->getPathname(), strlen($source) + 1);
        if ($item->isDir()) {
            mkdir($target, 0777, true);
        } else {
            copy($item->getPathname(), $target);
        }
    }
}
