<?php
/**
 * POST /api/ai_test.php
 *
 * Sends a minimal probe to Anthropic using the workspace's saved key
 * and returns the outcome. Lets the operator verify AI is actually
 * reachable + the key is valid, without having to trigger a real
 * reply-draft flow.
 */

require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/ai_api.php';
require_once __DIR__ . '/../inc/provider.php';

$user = require_role(['super_admin']);
if (!is_post()) {
    json_response(['ok' => false, 'error' => 'POST required.'], 405);
}
csrf_check();

$company = load_company_settings((int)$user['company_id']) ?: [];

// Detailed status so the UI can point at exactly which thing is missing.
$provider   = ai_provider($company);
$ownKey     = $provider === 'openai' ? !empty($company['ai_openai_key']) : !empty($company['ai_api_key']);
$vendor     = $provider === 'openai' ? 'OpenAI' : 'Anthropic';
$status = [
    'provider'        => $provider,
    'ai_enabled_flag' => !empty($company['ai_enabled']),
    'has_api_key'     => ai_api_key($company) !== '',
    'model'           => ai_provider_model($provider, (string)($company['ai_model'] ?? '')),
    'key_source'      => $ownKey ? 'workspace' : (ai_platform_key($provider) !== '' ? 'env_fallback' : 'none'),
];

if (!$status['ai_enabled_flag']) {
    json_response([
        'ok'     => false,
        'error'  => 'The AI is off. Tick "Turn on the AI" and save first.',
        'status' => $status,
    ], 400);
}
if (!$status['has_api_key']) {
    json_response([
        'ok'     => false,
        'error'  => 'No ' . $vendor . ' key is set up yet. Paste one on this page and save.',
        'status' => $status,
    ], 400);
}

$apiKey = ai_api_key($company);
$model  = $status['model'];

// Minimal probe: ask Claude to reply with exactly "OK". max_tokens=20 keeps
// it under 1 sen. Any 200 response is a pass.
$payload = [
    'model'      => $model,
    'max_tokens' => 20,
    'messages'   => [['role' => 'user', 'content' => 'Reply with exactly the two letters OK.']],
];

$__ai = ai_transport_post($company, $apiKey, $payload, 20);
$resp = $__ai['body'];
$code = $__ai['code'];
$curlErr = $__ai['error'];

if ($resp === false) {
    log_activity((int)$user['company_id'], (int)$user['id'], 'ai_test_failed', 'company',
        (int)$user['company_id'], 'network: ' . substr($curlErr, 0, 200));
    json_response([
        'ok'     => false,
        'error'  => 'Network error reaching ' . $vendor . ': ' . $curlErr,
        'status' => $status,
    ], 502);
}

$data = json_decode((string)$resp, true);
if ($code !== 200) {
    $errMsg = (string)($data['error']['message'] ?? ('HTTP ' . $code));
    $errType = (string)($data['error']['type'] ?? '');
    $hint = '';
    if ($code === 401 || str_contains(strtolower($errType), 'authentication')) {
        $hint = ' — The ' . $vendor . ' key is wrong or was turned off.';
    } elseif ($code === 403 || str_contains(strtolower($errMsg), 'permission')) {
        $hint = ' — The key works but can\'t use this model. Try the Fast choice.';
    } elseif ($code === 429) {
        $hint = ' — ' . $vendor . ' says too many requests or no credit left. Wait a minute, or check the account balance.';
    } elseif ($code === 400 && str_contains(strtolower($errMsg), 'model')) {
        $hint = ' — Model "' . $model . '" isn\'t available on this ' . $vendor . ' account. Try the Fast choice.';
    }
    log_activity((int)$user['company_id'], (int)$user['id'], 'ai_test_failed', 'company',
        (int)$user['company_id'], 'http ' . $code . ': ' . substr($errMsg, 0, 200));
    json_response([
        'ok'        => false,
        'error'     => $errMsg . $hint,
        'http_code' => $code,
        'status'    => $status,
    ], 502);
}

$text = '';
foreach (($data['content'] ?? []) as $b) {
    if (($b['type'] ?? '') === 'text') $text .= $b['text'];
}

log_activity((int)$user['company_id'], (int)$user['id'], 'ai_test_ok', 'company',
    (int)$user['company_id'], 'model=' . $model);

json_response([
    'ok'      => true,
    'model'   => $model,
    'reply'   => trim($text),
    'usage'   => $data['usage'] ?? null,
    'status'  => $status,
]);
