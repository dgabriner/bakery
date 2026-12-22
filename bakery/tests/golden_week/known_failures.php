<?php
// Observed on bdbf4f5. Delete a fixed entry here only. Its check stays in place.
return [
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
];
