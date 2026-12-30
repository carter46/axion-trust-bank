<?php
/** Add an independent, time limited funds freeze to bank accounts. */
return [
    'id' => '2026_11_01_account_funds_freeze',
    'description' => 'Add account-level funds freeze controls',
    'up' => function ($db) {
        DatabaseAutoMigrate::ensureColumn($db, 'accounts', 'funds_frozen', "`funds_frozen` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`");
        DatabaseAutoMigrate::ensureColumn($db, 'accounts', 'funds_frozen_until', "`funds_frozen_until` DATETIME NULL DEFAULT NULL AFTER `funds_frozen`");
        DatabaseAutoMigrate::ensureColumn($db, 'accounts', 'funds_freeze_reason', "`funds_freeze_reason` VARCHAR(255) NULL DEFAULT NULL AFTER `funds_frozen_until`");
    },
];
