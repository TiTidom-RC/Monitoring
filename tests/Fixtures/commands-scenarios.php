<?php

/*
 * Configurations d'équipement pour lesquelles la référence tests/Fixtures/commands.json fige les commandes créées à la
 * sauvegarde (CommandsTest) : chaque section de commandes (Synology et ses volumes, AsusWRT, cartes réseau
 * supplémentaires), une deuxième sauvegarde (rien de créé en plus) et des commandes supprimées puis recréées.
 */

return [
    'linux-local' => [
        'configuration' => ['localoudistant' => 'local'],
    ],
    'linux-distant' => [
        'configuration' => ['localoudistant' => 'distant'],
    ],
    'synology-tous-volumes' => [
        'configuration' => ['localoudistant' => 'distant', 'synology' => '1', 'synologyv2' => '1', 'synologyv3' => '1', 'synologyv4' => '1', 'synologyusb' => '1', 'synologyesata' => '1'],
    ],
    'synology-sans-volume' => [
        'configuration' => ['localoudistant' => 'distant', 'synology' => '1'],
    ],
    'asuswrt' => [
        'configuration' => ['localoudistant' => 'distant', 'asuswrt' => '1'],
    ],
    'cartes-reseau' => [
        'configuration' => ['localoudistant' => 'distant', 'multi_if' => '1', 'multi_if_list' => 'eth1, eth0.100'],
    ],
    'synology-et-cartes-reseau' => [
        'configuration' => ['localoudistant' => 'distant', 'synology' => '1', 'synologyv3' => '1', 'synologyusb' => '1', 'multi_if' => '1', 'multi_if_list' => 'eth1'],
    ],
    'deuxieme-sauvegarde' => [
        'configuration' => ['localoudistant' => 'distant', 'synology' => '1', 'synologyv2' => '1'],
        'saveTwice' => true,
    ],
    'commandes-supprimees-puis-recreees' => [
        'configuration' => ['localoudistant' => 'distant', 'synology' => '1', 'synologyv2' => '1'],
        'removeThenSaveAgain' => ['memory_shared', 'syno_hddv2_total', 'cron_on'],
    ],
];
