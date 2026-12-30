<?php
/** Track which bank account is being funded by an external deposit. */
return [
    'id' => '2026_11_02_account_funding_target',
    'description' => 'Add destination account to funding requests',
    'up' => function ($db) {
        DatabaseAutoMigrate::ensureColumn($db, 'investment_funding', 'destination_account_id', "`destination_account_id` INT(11) NULL DEFAULT NULL AFTER `account_id`");
        DatabaseAutoMigrate::ensureColumn($db, 'investment_funding', 'transaction_id', "`transaction_id` INT(11) NULL DEFAULT NULL AFTER `destination_account_id`");
    },
];
