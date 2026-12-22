<?php
// Hand tally. No fixture reads, generated IDs, price lookups or production helpers.
// Money is integer cents. The store numbers here are labels, never database IDs.
$weekday = [
    1 => ['barra' => 1, 'concha' => 4], 2 => ['concha' => 5], 3 => ['oreja' => 6],
    4 => ['barra' => 2, 'bolillo' => 3], 5 => ['concha' => 3, 'oreja' => 2],
    6 => ['cookie' => 4], 7 => ['bolillo' => 5], 8 => ['oreja' => 4],
    9 => ['concha' => 6], 10 => ['barra' => 1, 'cookie' => 2], 11 => ['oreja' => 3],
];
$wednesday = $thursday = $weekday;
unset($wednesday[3], $thursday[4]);
$wednesday[6] = ['cookie' => 7];

return [
    'products' => ['barra', 'bolillo', 'concha', 'oreja', 'cookie'],
    'cents' => ['barra' => 300, 'bolillo' => 100, 'concha' => 200, 'oreja' => 150, 'cookie' => 125],
    'store_concha' => [2 => 175],
    'concha_from_christmas' => 250,
    'cod' => [1, 3, 5, 7, 9, 11],
    'days' => [
        '2025-12-22' => [
            'orders' => [1 => ['barra' => 1, 'concha' => 7]] + $weekday,
            'goods' => [4, 8, 21, 15, 6], 'bake' => [4, 8, 21, 15, 6],
            'cookie_bake' => '2025-12-21', 'pool' => ['2025-12-22' => 6],
            'grams' => ['flour' => 3120, 'water' => 1680, 'sugar' => 384],
            'bills' => [1 => 1700, 875, 900, 900, 900, 500, 500, 600, 1200, 550, 450],
            'ordered' => 9075, 'billed' => 9075, 'cash' => 5650, 'kept' => 54,
        ],
        '2025-12-23' => [
            'orders' => [2 => ['concha' => 2]] + $weekday,
            'goods' => [4, 8, 15, 15, 6], 'bake' => [4, 8, 15, 15, 15],
            'cookie_bake' => '2025-12-22', 'pool' => ['2025-12-23' => 6, '2025-12-24' => 9],
            'grams' => ['flour' => 3000, 'water' => 1620, 'sugar' => 360],
            'short' => [5 => ['concha' => 2]],
            'bills' => [1 => 1100, 350, 900, 900, 500, 500, 500, 600, 1200, 550, 450],
            'ordered' => 7950, 'billed' => 7550, 'cash' => 4650, 'kept' => 46,
        ],
        '2025-12-24' => [
            'orders' => $wednesday,
            'goods' => [4, 8, 18, 9, 9], 'bake' => [4, 8, 18, 9, 0],
            'cookie_bake' => '2025-12-22', 'pool' => ['2025-12-23' => 6, '2025-12-24' => 9],
            'grams' => ['flour' => 2550, 'water' => 1395, 'sugar' => 270],
            'returns' => [9 => ['concha' => 2]], 'credits' => [9 => 400],
            'bills' => [1 => 1100, 875, 4 => 900, 900, 875, 500, 600, 800, 550, 450],
            'ordered' => 7950, 'billed' => 7550, 'cash' => 3750, 'kept' => 46,
        ],
        '2025-12-25' => [
            'orders' => $thursday,
            'goods' => [2, 5, 18, 15, 6], 'bake' => [2, 5, 18, 15, 12],
            'cookie_bake' => '2025-12-24', 'pool' => ['2025-12-25' => 6, '2025-12-26' => 6],
            'grams' => ['flour' => 2540, 'water' => 1335, 'sugar' => 378],
            'returns' => [8 => ['oreja' => 1]], 'credits' => [8 => 150],
            'bills' => [1 => 1300, 875, 900, 5 => 1050, 500, 500, 450, 1500, 550, 450],
            'ordered' => 8225, 'billed' => 8075, 'cash' => 5700, 'kept' => 45,
        ],
        '2025-12-26' => [
            'orders' => $weekday + [12 => ['barra' => 2, 'concha' => 1]],
            'goods' => [6, 8, 19, 15, 6], 'bake' => [6, 8, 19, 15, 0],
            'cookie_bake' => '2025-12-24', 'pool' => ['2025-12-25' => 6, '2025-12-26' => 6],
            'grams' => ['flour' => 3300, 'water' => 1810, 'sugar' => 340],
            'short' => [7 => ['bolillo' => 2]],
            'bills' => [1 => 1300, 875, 900, 900, 1050, 500, 300, 600, 1500, 550, 450, 850],
            'ordered' => 9975, 'billed' => 9775, 'cash' => 5500, 'kept' => 52,
        ],
        '2025-12-27' => [
            'orders' => [1 => $weekday[1], 2 => $weekday[2], 8 => $weekday[8], 11 => $weekday[11]],
            'goods' => [1, 0, 9, 7, 0], 'bake' => [1, 0, 9, 7, 4],
            'cookie_bake' => '2025-12-26', 'pool' => ['2025-12-27' => 0, '2025-12-28' => 4],
            'grams' => ['flour' => 1080, 'water' => 560, 'sugar' => 176],
            'bills' => [1 => 1300, 875, 8 => 600, 11 => 450],
            'ordered' => 3225, 'billed' => 3225, 'cash' => 1750, 'kept' => 17,
        ],
        '2025-12-28' => [
            'orders' => [6 => $weekday[6], 7 => $weekday[7], 11 => $weekday[11]],
            'goods' => [0, 5, 0, 3, 4], 'bake' => [0, 5, 0, 3, 0],
            'cookie_bake' => '2025-12-26', 'pool' => ['2025-12-27' => 0, '2025-12-28' => 4],
            'grams' => ['flour' => 400, 'water' => 225, 'sugar' => 30],
            'open' => 11, 'bills' => [6 => 500, 7 => 500],
            'ordered' => 1450, 'billed' => 1000, 'cash' => 500, 'kept' => 9,
        ],
    ],
    'week' => [
        'goods' => [21, 42, 100, 79, 37],
        'orders' => 279, 'stops' => 61, 'invoices' => 60,
        'short' => 4, 'returns' => 3, 'open' => 3, 'kept' => 269,
        'ordered' => 47850, 'short_value' => 600, 'credit_value' => 550, 'open_value' => 450,
        'billed' => 46250, 'cash' => 27500, 'on_account' => 18750,
    ],
];
