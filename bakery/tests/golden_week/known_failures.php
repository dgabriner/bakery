<?php
// Observed on bdbf4f5. Delete a fixed entry here only. Its check stays in place.
return [
    'GW-1' => [
        'description' => 'Generation restores an intentionally zeroed order and assigns a stop',
        'loop' => '17 (generation and route assignment)',
        'where' => '2025-12-24 store 3 orejas and stops after first generation',
        'expected' => [0, 0], 'actual' => [6, 1],
    ],
    'GW-2' => [
        'description' => 'Archiving a driver hides existing stops from dispatch',
        'loop' => '17 (unassigned orders)',
        'where' => '2025-12-24 driver 3 stores missing from both active routes and unassigned',
        'expected' => [], 'actual' => [9, 10, 11],
    ],
    'GW-3' => [
        'description' => 'Generating after archive hides the new stops from dispatch',
        'loop' => '17 (generation and unassigned orders)',
        'where' => '2025-12-25 driver 3 stores missing from both active routes and unassigned',
        'expected' => [], 'actual' => [9, 10, 11],
    ],
    'GW-4' => [
        'description' => 'Billing counts two COD door credits as ordered goods',
        'loop' => 'Unassigned (Billing classification)',
        'where' => '2025-12-24 store 9 Billing ordered goods',
        'expected' => 6, 'actual' => 8,
    ],
    'GW-5' => [
        'description' => 'Billing counts an invoice account credit as ordered goods',
        'loop' => 'Unassigned (Billing classification)',
        'where' => '2025-12-25 store 8 Billing ordered goods',
        'expected' => 4, 'actual' => 5,
    ],
    'GW-6' => [
        'description' => 'Marking an invoice twice reports a missing or unconfirmed order',
        'loop' => 'Unassigned (Billing mark)',
        'where' => '2025-12-22 store 1 repeat mark accepted',
        'expected' => true, 'actual' => 'Order not found or delivery not confirmed',
    ],
    'GW-7' => [
        'description' => 'Regeneration reprices the invoiced conchas while the header stays frozen',
        'loop' => '23 (order lock), coordinate with 17 on generation',
        'where' => '2025-12-24 store 9 concha unit and net invoice lines in cents after regeneration',
        'expected' => [200, 800], 'actual' => [250, 1100],
    ],
];
