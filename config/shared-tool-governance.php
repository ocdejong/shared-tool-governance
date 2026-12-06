<?php

declare(strict_types=1);

return [
    'grant_lifetime_minutes' => 5,
    'approval_lifetime_minutes' => 15,
    'approval_deadline_max_minutes' => 2880,
    'retention_days' => 30,
    'schedule' => [
        'recover_approvals' => '* * * * *',
        'prune' => '0 0 * * *',
    ],
];
