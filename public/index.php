<?php
// Returns a city guide, writing it with Claude the first time and saving it in guides/.
require __DIR__ . '/../lib/claude.php';

allow_cors();

if (request_path() !== '/' || $_SERVER['REQUEST_METHOD'] !== 'GET') {
    not_found();
}

$city = $_GET['city'] ?? '';
$flavor = $_GET['flavor'] ?? '';
if (!is_string($city) || !is_string($flavor) || $city === '' || $flavor === '') {
    send_json([
        'error' => 'Missing required parameters',
        'message' => "Both 'city' and 'flavor' query parameters are required",
    ], 400);
}

// Slashes are dropped so a request can't reach files outside guides/.
$simple = fn($text) => preg_replace('#[\s/\\\\\0]+#u', '', strtolower($text));
$file = __DIR__ . '/../guides/' . $simple($city) . '-' . $simple($flavor) . '.json';
if (is_file($file)) {
    // Older guides were saved with a picture size Wikipedia no longer serves.
    send_json(json_decode(str_replace('/1024px-', '/960px-', file_get_contents($file))));
}

try {
    $text = ['type' => 'string'];
    $guide = ask_claude('', "What are the top 10 attractions in $city, be very $flavor", object_schema([
        'formattedCityName' => $text,
        'emojiForCity' => $text,
        'attractions' => ['type' => 'array', 'items' => object_schema([
            'name' => $text,
            'description' => $text,
            'tags' => ['type' => 'array', 'items' => $text],
        ])],
    ]));

    $pages = find_wikipedia_pages([
        ...array_map(fn($attraction) => "{$attraction['name']} $city", $guide['attractions']),
        $city,
    ]);
    $header = array_pop($pages);

    $result = [
        'metadata' => [
            'city' => $guide['formattedCityName'],
            'emoji' => $guide['emojiForCity'],
            'flavor' => $flavor,
            'createdAt' => (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'model' => CLAUDE_MODEL,
            'headerImage' => $header['image'],
        ],
        'attractions' => array_map(fn($attraction, $page) => $attraction + $page, $guide['attractions'], $pages),
    ];
    if (@file_put_contents($file, to_json($result, true), LOCK_EX) === false) {
        error_log("Could not save $file");
    }
    send_json($result);
} catch (Exception $error) {
    error_log('Error fetching guide: ' . $error->getMessage());
    send_json([
        'error' => 'Failed to generate guide',
        'message' => 'Claude failed to generate the guide.',
    ], 500);
}

// Finds the best Wikipedia match for each search. One at a time, because
// Wikipedia refuses a burst of requests.
function find_wikipedia_pages(array $searches): array
{
    return array_map('find_wikipedia_page', $searches);
}

function find_wikipedia_page(string $search): array
{
    $url = 'https://en.wikipedia.org/w/rest.php/v1/search/page?limit=1&q=' . rawurlencode($search);
    $page = [];
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        try {
            [$status, $body] = http_request('GET', $url, ['User-Agent: travel-guide-server/1.0'], null, 10);
        } catch (Exception $error) {
            break;
        }
        if ($status !== 429) {
            $page = json_decode($body, true)['pages'][0] ?? [];
            break;
        }
        sleep(2);
    }
    $image = $page['thumbnail']['url'] ?? null;
    return [
        // Wikipedia only serves a few set widths; 960 is one of them.
        'image' => $image ? str_replace('/60px-', '/960px-', $image) : null,
        'wikipediaId' => $page['id'] ?? null,
    ];
}
