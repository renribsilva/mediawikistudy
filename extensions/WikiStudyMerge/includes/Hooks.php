<?php

namespace MediaWiki\Extension\WikiStudyMerge;

use MediaWiki\Installer\DatabaseUpdater;

class Hooks {

    public static function onLoadExtensionSchemaUpdates(
        DatabaseUpdater $updater
    ): void {
        $updater->addExtensionTable(
            'wikistudymerge_operation',
            __DIR__ . '/../sql/mysql/tables-generated.sql'
        );
    }
}
