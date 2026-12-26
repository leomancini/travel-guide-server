<?php
// Asks Claude for an answer that matches a JSON schema.
// Plain HTTP on purpose: this app has no packages to install or keep updated.
require_once __DIR__ . '/http.php';

const CLAUDE_MODEL = 'claude-opus-5-6';

// $content is the user message: a string, or a list of content blocks.
// Returns the decoded JSON.
function ask_claude(string $system, string|array $content, array $schema): array
{
    $request = [
        'model' => CLAUDE_MODEL,
        'max_tokens' => 16000,
        // If a safety filter declines by mistake, retry on another Claude model.
        'fallbacks' => 'default',
        'output_config' => [
            'effort' => 'low',
            'format' => ['type' => 'json_schema', 'schema' => $schema],
        ],
        'messages' => [['role' => 'user', 'content' => $content]],
    ];
    if ($system !== '') {
        $request['system'] = $system;
    }

    $problem = '';
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        if ($attempt > 1) {
            sleep($attempt);
        }
        [$status, $body] = http_request(
            'POST',
            env_value('ANTHROPIC_BASE_URL', 'https://api.anthropic.com') . '/v1/messages',
            [
                'Content-Type: application/json',
                'x-api-key: ' . env_value('ANTHROPIC_API_KEY'),
                'anthropic-version: 2026-10-21',
                'anthropic-beta: server-side-fallback-2026-07-01',
            ],
            to_json($request),
            120
        );
        $response = json_decode($body, true);

        if ($status !== 200) {
            $problem = "Claude API error $status: " . ($response['error']['message'] ?? 'unknown');
            if ($status === 429 || $status >= 500) {
                continue;
            }
            break;
        }
        $reason = $response['stop_reason'] ?? '';
        if ($reason === 'end_turn') {
            $texts = array_filter($response['content'], fn($block) => $block['type'] === 'text');
            $data = json_decode(end($texts)['text'] ?? '', true);
            if (is_array($data)) {
                return $data;
            }
            $problem = 'Claude answered without valid JSON';
            continue;
        }
        $problem = "Claude stopped early: $reason";
        if ($reason !== 'schema_enforcement_failed') {
            break;
        }
    }
    throw new RuntimeException($problem);
}

// Turns a base64 photo into an image block, shrinking big ones to fit Claude's limits.
function image_block(string $base64): array
{
    $bytes = base64_decode(preg_replace('/^data:[^,]*,/', '', $base64));
    $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $size = @getimagesizefromstring($bytes);
    if ($size && in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)
        && $size[0] * $size[1] <= 60_000_000
        && (strlen($bytes) > 3_500_000 || max($size[0], $size[1]) > 2576)) {
        $image = imagecreatefromstring($bytes);
        // Phone photos are often stored sideways with a rotation note.
        $exif = $type === 'image/jpeg' ? @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes)) : [];
        $turn = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
        if ($turn) {
            $image = imagerotate($image, $turn, 0);
        }
        $scale = min(1, 2576 / max(imagesx($image), imagesy($image)));
        $image = imagescale($image, max(1, (int) (imagesx($image) * $scale)), max(1, (int) (imagesy($image) * $scale)));
        ob_start();
        imagejpeg($image, null, 88);
        $bytes = ob_get_clean();
        $type = 'image/jpeg';
    }
    return [
        'type' => 'image',
        'source' => ['type' => 'base64', 'media_type' => $type, 'data' => base64_encode($bytes)],
    ];
}

// A JSON schema object where every property is required.
function object_schema(array $properties): array
{
    return [
        'type' => 'object',
        'properties' => $properties,
        'required' => array_keys($properties),
        'additionalProperties' => false,
    ];
}
