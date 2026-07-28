<?php

use Mithra62\AssetsToFiles\Commands\CommandMigrate;

return [
    'author' => 'mithra62',
    'author_url' => 'https://mithra62.com',
    'name' => 'Assets to Files',
    'description' => 'Migrates EEHarbor Assets fields to native ExpressionEngine File fields.',
    'version' => '1.0.0',
    'namespace' => 'Mithra62\AssetsToFiles',
    'settings_exist' => false,
    'docs_url' => 'https://github.com/mithra62/assets_to_files',
    'commands' => [
        'assets-to-files:migrate' => CommandMigrate::class,
    ],
];
