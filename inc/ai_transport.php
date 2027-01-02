<?php
/**
 * One way out to the AI, for both providers.
 *
 * Every AI feature builds a request in Anthropic's Messages format
 * (model, max_tokens, system, messages) and reads an answer in the same
 * format (content[].text, usage.input_tokens / output_tokens). When a
 * workspace picks OpenAI, ai_transport_post() turns that request into an
 * OpenAI Responses API call and turns the answer back, so the features
 * themselves don't need to know which AI is behind them.
 *
 * Keys come from the workspace's own saved key or the server's
 * ANTHROPIC_API_KEY / OPENAI_API_KEY environment variables. No key is
 * ever written in code.
 */

/** Speed and quality choices, in the order the settings page shows them. */
const AI_TIERS = ['fast', 'balanced', 'best'];

/** Model ids per provider and tier. */
const AI_TIER_MODELS = [
    'claude' => [
        'fast'     => 'claude-haiku-4-5',
        'balanced' => 'claude-sonnet-5',
        'best'     => 'claude-opus-5',
    ],
    'openai' => [
        'fast'     => 'gpt-6-luna',
        'balanced' => 'gpt-6.2-sol',
        'best'     => 'gpt-6.3-astra',
    ],
];

/** Plain names for the settings page. */
const AI_MODEL_LABELS = [
    'claude-haiku-4-5' => 'Claude Haiku 4.5',
    'claude-sonnet-5'  => 'Claude Sonnet 5',
    'claude-opus-5'    => 'Claude Opus 5',
    'gpt-6-luna'       => 'GPT-6 Luna',
    'gpt-6.1-terra'    => 'GPT-6.1 Terra',
    'gpt-6.2-sol'      => 'GPT-6.2 Sol',
    'gpt-6.3-astra'    => 'GPT-6.3 Astra',
];

/** 'claude' or 'openai' for this workspace. */
function ai_provider(array $company): string
{
    return ($company['ai_provider'] ?? '') === 'openai' ? 'openai' : 'claude';
}

/** Which provider a model id belongs to. */
function ai_model_provider(string $model): string
{
    $m = strtolower($model);
    return (str_starts_with($m, 'gpt-') || preg_match('/^o\d/', $m)) ? 'openai' : 'claude';
}

/** Fast / balanced / best for any model id of either provider. */
function ai_model_tier(string $model): string
{
    $m = strtolower($model);
    if (str_contains($m, 'opus') || str_contains($m, 'astra')) return 'best';
    if (str_contains($m, 'sonnet') || str_contains($m, 'fable') || str_contains($m, '-sol')) return 'balanced';
    return 'fast';   // haiku, luna, terra, anything unknown
}

/**
 * The model to really call for this workspace. A model saved for the
 * other provider (e.g. a Claude id left in a per-feature override after
 * the owner switched to OpenAI) is swapped for the same tier.
 */
function ai_provider_model(string $provider, string $model): string
{
    $model = trim($model);
    if ($model !== '' && ai_model_provider($model) === $provider) return $model;
    $tier = $model === '' ? 'fast' : ai_model_tier($model);
    return AI_TIER_MODELS[$provider][$tier] ?? AI_TIER_MODELS[$provider]['fast'];
}

/** The server's own key for a provider, or ''. */
function ai_platform_key(string $provider): string
{
    $name = $provider === 'openai' ? 'OPENAI_API_KEY' : 'ANTHROPIC_API_KEY';
    return trim((string)(getenv($name) ?: ''));
}

/** Plain label for a provider. */
function ai_provider_label(string $provider): string
{
    return $provider === 'openai' ? 'ChatGPT (OpenAI)' : 'Claude (Anthropic)';
}

/**
 * Send one AI request. $payload is in Anthropic Messages format.
 *
 * @return array{body:string|false, code:int, error:string}
 *         body is a JSON string in Anthropic Messages format for either
 *         provider, so callers decode it the same way.
 */
function ai_transport_post(array $company, string $apiKey, array $payload, int $timeout = 30): array
{
    $provider = ai_provider($company);
    $payload['model'] = ai_provider_model($provider, (string)($payload['model'] ?? ''));

    if ($provider === 'openai') {
        return ai_transport_openai($apiKey, $payload, $timeout);
    }

    $ch = curl_init(rtrim(getenv('AISERVE_ANTHROPIC_BASE') ?: 'https://api.anthropic.com', '/') . '/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_HTTPHEADER     => [
            'x-api-key: ' . $apiKey,
            'anthropic-version: ' . (defined('AI_API_VERSION') ? AI_API_VERSION : '2023-06-01'),
            'content-type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['body' => $body, 'code' => $code, 'error' => $err];
}

/** Reasoning effort per OpenAI model: the lowest each one takes. */
function ai_openai_effort(string $model): string
{
    $m = strtolower($model);
    return (str_contains($m, 'luna') || str_contains($m, 'terra')) ? 'none' : 'low';
}

/** Anthropic Messages request → OpenAI Responses request. */
function ai_openai_request(array $payload): array
{
    $model = (string)$payload['model'];
    $input = [];

    // System prompt: a string or a list of text blocks (with cache hints,
    // which OpenAI doesn't need; it caches long prefixes by itself).
    $system = $payload['system'] ?? '';
    if (is_array($system)) {
        $parts = [];
        foreach ($system as $b) {
            if (is_array($b) && isset($b['text'])) $parts[] = (string)$b['text'];
            elseif (is_string($b)) $parts[] = $b;
        }
        $system = implode("\n\n", $parts);
    }
    if (trim((string)$system) !== '') {
        $input[] = ['role' => 'developer', 'content' => (string)$system];
    }

    // A trailing assistant turn is Anthropic's "start the answer with" trick.
    // OpenAI has no such thing, so it becomes an instruction and the text is
    // put back in front of the answer (see ai_openai_response()).
    $messages = $payload['messages'] ?? [];
    $prefill  = '';
    $last = end($messages);
    if (is_array($last) && ($last['role'] ?? '') === 'assistant') {
        $prefill = ai_openai_flatten_text($last['content'] ?? '');
        array_pop($messages);
        if ($prefill !== '') {
            $input[] = ['role' => 'developer',
                        'content' => 'Start your answer with exactly this text and continue from it: ' . $prefill];
        }
    }

    foreach ($messages as $m) {
        $role    = ($m['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';
        $content = $m['content'] ?? '';
        if (is_string($content) || $role === 'assistant') {
            $input[] = ['role' => $role, 'content' => ai_openai_flatten_text($content)];
            continue;
        }
        $parts = [];
        foreach ((array)$content as $b) {
            $type = $b['type'] ?? '';
            if ($type === 'text') {
                $parts[] = ['type' => 'input_text', 'text' => (string)$b['text']];
            } elseif ($type === 'image' && ($b['source']['type'] ?? '') === 'base64') {
                $parts[] = ['type' => 'input_image',
                            'image_url' => 'data:' . $b['source']['media_type'] . ';base64,' . $b['source']['data']];
            } elseif ($type === 'document' && ($b['source']['type'] ?? '') === 'base64') {
                $parts[] = ['type' => 'input_file', 'filename' => 'document.pdf',
                            'file_data' => 'data:' . $b['source']['media_type'] . ';base64,' . $b['source']['data']];
            }
        }
        $input[] = ['role' => 'user', 'content' => $parts];
    }

    $effort = ai_openai_effort($model);
    $maxOut = max(16, (int)($payload['max_tokens'] ?? 1024));
    // Thinking tokens count against the limit; leave room for them.
    if ($effort !== 'none') $maxOut += 4000;

    return [
        'request' => [
            'model'             => $model,
            'input'             => $input,
            'max_output_tokens' => $maxOut,
            'reasoning'         => ['effort' => $effort],
            'store'             => false,
        ],
        'prefill' => $prefill,
    ];
}

/** Text of an Anthropic content value (string or blocks). */
function ai_openai_flatten_text($content): string
{
    if (is_string($content)) return $content;
    $out = '';
    foreach ((array)$content as $b) {
        if (is_array($b) && ($b['type'] ?? '') === 'text') $out .= (string)$b['text'];
    }
    return $out;
}

/**
 * OpenAI Responses answer → Anthropic Messages answer (as an array).
 * Returns null when the answer has no visible text.
 */
function ai_openai_response(array $data, string $prefill = ''): ?array
{
    $text = '';
    foreach (($data['output'] ?? []) as $item) {
        if (($item['type'] ?? '') !== 'message') continue;
        foreach (($item['content'] ?? []) as $c) {
            if (($c['type'] ?? '') === 'output_text') $text .= (string)($c['text'] ?? '');
        }
    }
    if ($text === '' && isset($data['output_text']) && is_string($data['output_text'])) {
        $text = $data['output_text'];
    }
    if ($text === '') return null;
    if ($prefill !== '' && !str_starts_with(ltrim($text), trim($prefill))) {
        $text = $prefill . $text;
    }
    // Anthropic's answer leaves the prefill out; callers add it back
    // themselves, so take it off again to match.
    if ($prefill !== '' && str_starts_with($text, $prefill)) {
        $text = substr($text, strlen($prefill));
    }
    return [
        'id'          => (string)($data['id'] ?? ''),
        'type'        => 'message',
        'role'        => 'assistant',
        'model'       => (string)($data['model'] ?? ''),
        'content'     => [['type' => 'text', 'text' => $text]],
        'stop_reason' => ($data['status'] ?? '') === 'incomplete' ? 'max_tokens' : 'end_turn',
        'usage'       => [
            'input_tokens'  => (int)($data['usage']['input_tokens']  ?? 0),
            'output_tokens' => (int)($data['usage']['output_tokens'] ?? 0),
        ],
    ];
}

function ai_transport_openai(string $apiKey, array $payload, int $timeout): array
{
    ['request' => $req, 'prefill' => $prefill] = ai_openai_request($payload);

    $ch = curl_init(rtrim(getenv('AISERVE_OPENAI_BASE') ?: 'https://api.openai.com', '/') . '/v1/responses');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => $timeout + ($req['reasoning']['effort'] === 'none' ? 0 : 30),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($req, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($body === false || $code !== 200) {
        // OpenAI's error body is {"error":{"message":…}}, the same shape
        // callers already read for Anthropic errors.
        return ['body' => $body, 'code' => $code, 'error' => $err];
    }
    $data = json_decode((string)$body, true);
    $out  = is_array($data) ? ai_openai_response($data, $prefill) : null;
    if ($out === null) {
        $why = (($data['incomplete_details']['reason'] ?? '') === 'max_output_tokens')
            ? 'The AI ran out of room before it finished its answer.'
            : 'The AI sent back an empty answer.';
        return ['body' => json_encode(['type' => 'error', 'error' => ['message' => $why]]),
                'code' => 502, 'error' => ''];
    }
    return ['body' => json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'code' => 200, 'error' => ''];
}
