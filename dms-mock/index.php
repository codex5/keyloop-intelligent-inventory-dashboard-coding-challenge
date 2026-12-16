<?php
// Mock dealer management system (DMS): the system of record for stock in production.
// Run: php -S 0.0.0.0:8090 dms-mock/index.php
//
// GET /dealers/{id}/stock -> that dealership's stock feed. The feed is deterministic but
// moves with the clock: a new vehicle arrives every ARRIVAL_MINUTES, and some vehicles are
// sold a few arrivals later, so the scheduled import has real changes to pick up.
// GET /health -> {"status":"ok"}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');

if ($path === '/health') {
    echo json_encode(['status' => 'ok']);
    return;
}
if (! preg_match('#^/dealers/(\d+)/stock$#', $path, $m)) {
    http_response_code(404);
    echo json_encode(['error' => 'not found']);
    return;
}

$dealer = (int) $m[1];
$every = max(1, (int) (getenv('ARRIVAL_MINUTES') ?: 2)) * 60;
$feedSize = 12;   // arrivals the feed still reports
$now = time();
$current = intdiv($now, $every);
$models = [['Ford', 'Puma'], ['Ford', 'Kuga'], ['Toyota', 'Yaris'], ['Toyota', 'C-HR'], ['Kia', 'Niro'],
    ['Volkswagen', 'Golf'], ['BMW', '1 Series'], ['Hyundai', 'Tucson'], ['Skoda', 'Octavia'], ['Nissan', 'Qashqai']];
$colours = ['Black', 'White', 'Grey', 'Blue', 'Red', 'Silver'];
$trims = ['Base', 'SE', 'Sport', 'Premium'];

$vehicles = [];
for ($bucket = $current - $feedSize + 1; $bucket <= $current; $bucket++) {
    $h = hash('sha256', "dms-{$dealer}-{$bucket}");
    $n = fn (int $i, int $mod) => hexdec(substr($h, $i, 6)) % $mod;
    [$make, $model] = $models[$n(0, count($models))];
    $age = $n(6, 200);                                   // trade-ins and transfers can be old stock
    $arrived = $bucket * $every;
    $sold = $n(12, 3) === 0 && $current - $bucket >= 3; // about a third sell three arrivals later
    $vehicles[] = [
        'vin' => 'DMS'.$dealer.strtoupper(substr($h, 48, 14 - strlen((string) $dealer))),
        'make' => $make,
        'model' => $model,
        'year' => 2018 + $n(18, 9),
        'trim' => $trims[$n(24, count($trims))],
        'colour' => $colours[$n(30, count($colours))],
        'mileage' => $n(36, 90000),
        'list_price' => 8000 + $n(42, 160) * 250,
        'stocked_on' => gmdate('Y-m-d', $arrived - $age * 86400),
        'status' => $sold ? 'SOLD' : 'AVAILABLE',
    ];
}

echo json_encode(['dealer_id' => $dealer, 'generated_at' => gmdate('c', $now), 'vehicles' => $vehicles], JSON_PRETTY_PRINT);
