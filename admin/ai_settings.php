<?php
require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/ai_api.php';

$current_user = require_role(['super_admin']);
$companyId    = (int)$current_user['company_id'];
$db           = aiserve_db();

$msg = '';
$err = '';

if (is_post()) {
    csrf_check();
    $enabled      = !empty($_POST['ai_enabled']) ? 1 : 0;
    $autoSuggest  = !empty($_POST['ai_auto_suggest']) ? 1 : 0;
    $firstTouch   = !empty($_POST['ai_first_touch'])  ? 1 : 0;
    $alwaysOn     = !empty($_POST['ai_always_on'])    ? 1 : 0;
    // One plain choice replaces the two checkboxes. "every" wins over
    // "first" in inbound_automation_handle(), so they never both need to be on.
    $replyMode    = (string)($_POST['ai_reply_mode'] ?? '');
    if (in_array($replyMode, ['off', 'first', 'every'], true)) {
        $firstTouch = $replyMode === 'first' ? 1 : 0;
        $alwaysOn   = $replyMode === 'every' ? 1 : 0;
    }
    $escalation   = mb_substr(trim((string)($_POST['ai_escalation_phrases'] ?? '')), 0, 2000);
    $dailyCap     = max(0, (int)($_POST['ai_daily_cap'] ?? 200));
    $systemPrompt = trim((string)($_POST['ai_system_prompt'] ?? ''));
    $apiKey       = trim((string)($_POST['ai_api_key'] ?? ''));
    $openaiKey    = trim((string)($_POST['ai_openai_key'] ?? ''));

    // Which AI and how fast. A tier picks the model for that provider;
    // "keep" leaves a model a platform admin set by hand.
    $provider = ($_POST['ai_provider'] ?? '') === 'openai' ? 'openai' : 'claude';
    $tier     = (string)($_POST['ai_tier'] ?? 'fast');
    $prev     = $db->prepare('SELECT * FROM companies WHERE id = ?');
    $prev->execute([$companyId]);
    $prevRow  = $prev->fetch() ?: [];
    if (isset(AI_TIER_MODELS[$provider][$tier])) {
        $model = AI_TIER_MODELS[$provider][$tier];
    } else {
        $model = ai_provider_model($provider, (string)($prevRow['ai_model'] ?? ''));
    }
    // Translation target language (used by the 🌐 Translate button on
    // incoming messages). Validated against the whitelist below.
    $translateTo  = strtolower(trim((string)($_POST['translate_target_lang'] ?? 'en')));
    if (!in_array($translateTo, ['en','ms','zh','ta','id','th','vi','ja','ko','ar','hi','fr','es','de','pt'], true)) {
        $translateTo = 'en';
    }

    // Business hours fields
    $bhEnabled    = !empty($_POST['business_hours_enabled']) ? 1 : 0;
    $bhTimezone   = trim((string)($_POST['business_hours_timezone'] ?? '')) ?: APP_TIMEZONE;
    $offHoursMsg  = trim((string)($_POST['off_hours_message'] ?? ''));

    // Build schedule JSON from per-day inputs
    $schedule = [];
    foreach (['mon','tue','wed','thu','fri','sat','sun'] as $d) {
        $on = !empty($_POST['bh_' . $d . '_open']);
        if ($on) {
            $start = (string)($_POST['bh_' . $d . '_start'] ?? '09:00');
            $end   = (string)($_POST['bh_' . $d . '_end']   ?? '18:00');
            // Validate HH:MM format; reset to defaults if malformed
            $start = preg_match('/^\d{2}:\d{2}$/', $start) ? $start : '09:00';
            $end   = preg_match('/^\d{2}:\d{2}$/', $end)   ? $end   : '18:00';
            $schedule[$d] = [$start, $end];
        } else {
            $schedule[$d] = null;
        }
    }
    $scheduleJson = json_encode($schedule, JSON_UNESCAPED_UNICODE);

    // Keep existing keys if the fields are left blank
    if ($apiKey === '')    $apiKey    = (string)($prevRow['ai_api_key'] ?? '');
    if ($openaiKey === '') $openaiKey = (string)($prevRow['ai_openai_key'] ?? '');
    $hasOpenaiCol = array_key_exists('ai_openai_key', $prevRow);

    $db->prepare(
        'UPDATE companies
         SET ai_enabled = ?, ai_provider = ?, ai_model = ?,
             ai_api_key = ?, ai_system_prompt = ?, ai_auto_suggest = ?,
             ai_first_touch = ?, ai_always_on = ?,
             ai_escalation_phrases = ?, ai_daily_cap = ?,
             business_hours_enabled = ?, business_hours_timezone = ?,
             business_hours_schedule = ?, off_hours_message = ?,
             translate_target_lang = ?
         WHERE id = ?'
    )->execute([
        $enabled, $provider, $model, $apiKey ?: null, $systemPrompt ?: null, $autoSuggest,
        $firstTouch, $alwaysOn,
        $escalation ?: null, $dailyCap,
        $bhEnabled, $bhTimezone, $scheduleJson, $offHoursMsg ?: null,
        $translateTo,
        $companyId,
    ]);

    // The OpenAI key column arrives with sql/migration_phase68.sql.
    if ($hasOpenaiCol) {
        $db->prepare('UPDATE companies SET ai_openai_key = ? WHERE id = ?')
           ->execute([$openaiKey ?: null, $companyId]);
    } elseif (trim((string)($_POST['ai_openai_key'] ?? '')) !== '') {
        $err = 'The OpenAI key wasn\'t saved: the server needs one database update first (sql/migration_phase68.sql).';
    }

    // These arrive with sql/migration_phase69.sql.
    if (array_key_exists('ai_handover_reply', $prevRow)) {
        $db->prepare('UPDATE companies SET ai_handover_reply_on = ?, ai_handover_reply = ? WHERE id = ?')->execute([
            !empty($_POST['ai_handover_reply_on']) ? 1 : 0,
            mb_substr(trim((string)($_POST['ai_handover_reply'] ?? '')), 0, 500) ?: null,
            $companyId,
        ]);
    }

    log_activity($companyId, (int)$current_user['id'], 'ai_settings_updated', 'company', $companyId,
        'provider=' . $provider . ' model=' . $model);
    $msg = 'Saved.';
}

$stmt = $db->prepare('SELECT * FROM companies WHERE id = ?');
$stmt->execute([$companyId]);
$company = $stmt->fetch() ?: [];

$defaultPrompt = ai_default_system_prompt($company);

$provider        = ai_provider($company);
$isPlatformAdmin = is_platform_admin();
$hasOpenaiCol    = array_key_exists('ai_openai_key', $company);
$hasFlag         = !empty($company['ai_enabled']);
$hasKey          = ai_api_key($company) !== '';
$readyToGo       = $hasFlag && $hasKey;
// A workspace owner sees a key box only when the server has no shared key
// for that AI. Platform admins always see both.
$showKey = [
    'claude' => $isPlatformAdmin || ai_platform_key('claude') === '',
    'openai' => $isPlatformAdmin || ai_platform_key('openai') === '',
];
$curModel  = ai_provider_model($provider, (string)($company['ai_model'] ?? ''));
$curTier   = array_search($curModel, AI_TIER_MODELS[$provider], true);
$curTier   = $curTier === false ? 'keep' : $curTier;
$replyModeNow = !empty($company['ai_always_on']) ? 'every' : (!empty($company['ai_first_touch']) ? 'first' : 'off');

$todayCount = (int)$db->query(
    'SELECT COUNT(*) FROM messages WHERE company_id = ' . $companyId
    . ' AND sender_type = "ai" AND created_at >= CURDATE()'
)->fetchColumn();
$cap = (int)($company['ai_daily_cap'] ?? 200);

// Speed and quality choices, per AI, with list prices per 1M tokens.
$tierInfo = [
    'fast'     => ['Fast',     'Quick answers to common questions. Cheapest.'],
    'balanced' => ['Balanced', 'Better at longer or trickier chats.'],
    'best'     => ['Best',     'Most careful answers. Slowest and costs the most.'],
];
$priceOf = function (string $model): string {
    $p = ai_price_per_million_usd($model);
    // Whole dollars stay short (US$2); anything with cents shows both digits (US$0.10).
    $fmt = fn(float $v): string => floor($v) == $v ? number_format($v, 0) : number_format($v, 2);
    return 'US$' . $fmt($p['input']) . ' in / US$' . $fmt($p['output']) . ' out per 1M tokens';
};

layout_start($current_user, 'AI assistant', 'ai_settings');
?>
<?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endif; ?>

<!-- Status, with a one-click test of the chosen AI -->
<div class="ai-status <?= $readyToGo ? 'is-on' : ($hasFlag ? 'is-warn' : 'is-off') ?>">
  <span class="ai-status-dot" aria-hidden="true"></span>
  <div class="ai-status-text">
    <?php if ($readyToGo): ?>
      <strong>The AI is on, using <?= e(AI_MODEL_LABELS[$curModel] ?? $curModel) ?>.</strong>
      <small>Press "Check the AI works" to send it a quick test.</small>
    <?php elseif (!$hasFlag): ?>
      <strong>The AI is off.</strong>
      <small>Turn it on below and save.</small>
    <?php else: ?>
      <strong><?= e(ai_provider_label($provider)) ?> isn't connected yet.</strong>
      <small><?= $showKey[$provider] ? 'Paste its key under "Which AI" and save.' : 'The server has no key for it yet. Please contact support.' ?></small>
    <?php endif; ?>
    <small id="ai-test-status" class="ai-test-status" role="status"></small>
  </div>
  <button type="button" class="btn" id="ai-test-btn" <?= $readyToGo ? '' : 'disabled' ?>>Check the AI works</button>
</div>

<form method="post" class="ai-settings-form" id="ai-settings-form">
  <?= csrf_field() ?>

  <section class="card ai-card">
    <h2>The AI</h2>
    <label class="ai-switch">
      <input type="checkbox" name="ai_enabled" value="1" <?= $hasFlag ? 'checked' : '' ?>>
      <span><strong>Turn on the AI</strong><small>Lets the AI write drafts and replies for this workspace.</small></span>
    </label>
    <label class="ai-switch">
      <input type="checkbox" name="ai_auto_suggest" value="1" <?= !empty($company['ai_auto_suggest']) ? 'checked' : '' ?>>
      <span><strong>Write a draft reply as soon as a customer writes</strong><small>Your team can edit it and press Send.</small></span>
    </label>
  </section>

  <section class="card ai-card">
    <h2>Which AI</h2>
    <fieldset class="ai-options ai-options-2">
      <legend class="sr-only">Which AI</legend>
      <?php foreach (['claude' => 'Made by Anthropic.', 'openai' => 'Made by OpenAI, the company behind ChatGPT.'] as $pv => $sub): ?>
        <label class="ai-option">
          <input type="radio" name="ai_provider" value="<?= $pv ?>" <?= $provider === $pv ? 'checked' : '' ?>>
          <span><strong><?= e($pv === 'openai' ? 'ChatGPT' : 'Claude') ?></strong><small><?= e($sub) ?></small></span>
        </label>
      <?php endforeach; ?>
    </fieldset>

    <h3>Speed and quality</h3>
    <fieldset class="ai-options ai-options-3">
      <legend class="sr-only">Speed and quality</legend>
      <?php foreach ($tierInfo as $t => [$name, $use]): ?>
        <label class="ai-option">
          <input type="radio" name="ai_tier" value="<?= $t ?>" <?= $curTier === $t ? 'checked' : '' ?>>
          <span>
            <strong><?= e($name) ?></strong>
            <small><?= e($use) ?></small>
            <?php foreach (['claude', 'openai'] as $pv): $m = AI_TIER_MODELS[$pv][$t]; ?>
              <small class="ai-model-line" data-provider="<?= $pv ?>"><?= e(AI_MODEL_LABELS[$m] ?? $m) ?> · <?= e($priceOf($m)) ?></small>
            <?php endforeach; ?>
          </span>
        </label>
      <?php endforeach; ?>
      <?php if ($curTier === 'keep'): ?>
        <label class="ai-option">
          <input type="radio" name="ai_tier" value="keep" checked>
          <span><strong>Keep current</strong><small><?= e(AI_MODEL_LABELS[$curModel] ?? $curModel) ?>, set by your platform admin.</small></span>
        </label>
      <?php endif; ?>
    </fieldset>
    <p class="muted small">Prices are what the AI company charges. See <a href="/admin/ai_usage.php">Usage and cost</a> for what this workspace has used.</p>

    <?php if ($showKey['claude']): ?>
      <label class="ai-key" data-provider="claude">Anthropic API key <small class="muted">(leave blank to keep the saved one)</small>
        <input type="password" name="ai_api_key" value="" autocomplete="new-password" placeholder="sk-ant-…">
        <?php if (!empty($company['ai_api_key'])): ?>
          <small class="muted">Saved key ends in <code><?= e(substr((string)$company['ai_api_key'], -4)) ?></code>.</small>
        <?php endif; ?>
        <small class="muted">Get one at <a href="https://console.anthropic.com/" target="_blank" rel="noopener">console.anthropic.com</a>.<?= ai_platform_key('claude') !== '' ? ' Blank uses the server\'s own key.' : '' ?></small>
      </label>
    <?php endif; ?>
    <?php if ($showKey['openai']): ?>
      <label class="ai-key" data-provider="openai">OpenAI API key <small class="muted">(leave blank to keep the saved one)</small>
        <input type="password" name="ai_openai_key" value="" autocomplete="new-password" placeholder="sk-…" <?= $hasOpenaiCol ? '' : 'disabled' ?>>
        <?php if (!$hasOpenaiCol): ?>
          <small class="muted">Saving an OpenAI key here needs one database update first (sql/migration_phase68.sql). A key in the server's OPENAI_API_KEY setting works without it.</small>
        <?php elseif (!empty($company['ai_openai_key'])): ?>
          <small class="muted">Saved key ends in <code><?= e(substr((string)$company['ai_openai_key'], -4)) ?></code>.</small>
        <?php endif; ?>
        <small class="muted">Get one at <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener">platform.openai.com</a>.<?= ai_platform_key('openai') !== '' ? ' Blank uses the server\'s own key.' : '' ?></small>
      </label>
    <?php endif; ?>
  </section>

  <section class="card ai-card">
    <h2>When should the AI reply by itself?</h2>
    <p class="muted small">
      The AI answers from what you put in <a href="/admin/knowledge.php">What AI knows</a>. If your WhatsApp
      provider has its own auto-reply, turn that off so customers don't get two replies.
    </p>
    <fieldset class="ai-options">
      <legend class="sr-only">When should the AI reply by itself?</legend>
      <label class="ai-option">
        <input type="radio" name="ai_reply_mode" value="off" <?= $replyModeNow === 'off' ? 'checked' : '' ?>>
        <span><strong>Never</strong><small>Your team sends every reply. The AI only writes drafts.</small></span>
      </label>
      <label class="ai-option">
        <input type="radio" name="ai_reply_mode" value="first" <?= $replyModeNow === 'first' ? 'checked' : '' ?>>
        <span><strong>First message of a new chat</strong><small>New customers get an instant answer, then your team takes over.</small></span>
      </label>
      <label class="ai-option">
        <input type="radio" name="ai_reply_mode" value="every" <?= $replyModeNow === 'every' ? 'checked' : '' ?>>
        <span><strong>Every message, until a person takes over</strong><small>Good for nights and busy hours. The AI stops in a chat once your team replies, the chat is assigned, or the customer asks for a person.</small></span>
      </label>
    </fieldset>

    <div class="ai-two-col">
      <label>Words that hand the chat to a person <small class="muted">(separate with commas)</small>
        <textarea name="ai_escalation_phrases" id="ai-handover-words" rows="6" maxlength="2000"
                  placeholder="<?= e(str_replace(',', ', ', AI_DEFAULT_ESCALATION_PHRASES)) ?>"><?= e((string)($company['ai_escalation_phrases'] ?? '')) ?></textarea>
        <small class="muted">If a customer writes any of these, the AI goes quiet in that chat and your team is alerted. It stays quiet until someone presses "Turn AI back on" in the chat, or closes it. Leave blank to use the list shown in grey.</small>
        <?php if (trim((string)($company['ai_escalation_phrases'] ?? '')) !== ''): ?>
          <small class="muted">You're using your own list. Ours has English, Malay and Chinese words.
            <button type="button" class="btn btn-sm" id="ai-handover-add" data-words="<?= e(AI_DEFAULT_ESCALATION_PHRASES) ?>">Add the ones I don't have</button></small>
        <?php endif; ?>
      </label>
      <label>Most AI replies per day
        <input type="number" name="ai_daily_cap" min="0" max="9999" required value="<?= $cap ?>">
        <small class="muted">The AI stops replying by itself at this number, and the count restarts every night at midnight. Enter 0 for no limit.</small>
        <span class="ai-meter" title="Today so far">
          <span class="ai-meter-bar"><span style="width: <?= $cap > 0 ? min(100, (int)round($todayCount / $cap * 100)) : 0 ?>%"></span></span>
          <small>Today: <?= $todayCount ?><?= $cap > 0 ? ' of ' . $cap : '' ?> sent by the AI</small>
        </span>
      </label>
    </div>

    <?php if (array_key_exists('ai_handover_reply', $company)): ?>
      <label class="ai-switch">
        <input type="checkbox" name="ai_handover_reply_on" value="1" <?= !empty($company['ai_handover_reply_on']) ? 'checked' : '' ?>>
        <span><strong>Tell the customer that your team will reply</strong><small>Sent once when one of those words stops the AI, so the customer isn't left waiting in silence. Not sent if they already got another automatic reply, or if your team has the chat.</small></span>
      </label>
      <label>What it says <small class="muted">(leave blank for the text shown in grey, in the customer's language)</small>
        <textarea name="ai_handover_reply" rows="4" maxlength="500"
                  placeholder="<?= e(implode("\n", AI_HANDOVER_REPLIES)) ?>"><?= e((string)($company['ai_handover_reply'] ?? '')) ?></textarea>
      </label>
    <?php endif; ?>
  </section>

  <section class="card ai-card">
    <h2>Opening hours</h2>
    <p class="muted small">
      Outside these hours, customers get your closed message instead of an AI reply,
      and the chat is marked Pending for the next day.
    </p>
    <label class="ai-switch">
      <input type="checkbox" name="business_hours_enabled" value="1" <?= !empty($company['business_hours_enabled']) ? 'checked' : '' ?>>
      <span><strong>Use opening hours</strong><small><?php
        echo e(!empty($company['business_hours_enabled'])
          ? (is_inside_business_hours($company) ? 'You are open right now.' : 'You are closed right now.')
          : 'Off, so you count as always open.');
      ?></small></span>
    </label>

    <label>Time zone
      <input type="text" name="business_hours_timezone"
             value="<?= e((string)($company['business_hours_timezone'] ?? APP_TIMEZONE)) ?>"
             placeholder="Asia/Kuala_Lumpur">
    </label>

    <?php
      $schedule = business_hours_schedule($company);
      $days = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday',
               'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];
    ?>
    <fieldset class="hours-grid">
      <legend>Hours</legend>
      <?php foreach ($days as $key => $label):
        $row   = $schedule[$key] ?? null;
        $open  = is_array($row);
        $start = $open ? $row[0] : '09:00';
        $end   = $open ? $row[1] : '18:00';
      ?>
        <div class="hours-row">
          <label>
            <input type="checkbox" name="bh_<?= e($key) ?>_open" value="1" <?= $open ? 'checked' : '' ?>>
            <strong><?= e($label) ?></strong>
          </label>
          <input type="time" name="bh_<?= e($key) ?>_start" value="<?= e($start) ?>" aria-label="<?= e($label) ?> opens">
          <span class="muted">to</span>
          <input type="time" name="bh_<?= e($key) ?>_end"   value="<?= e($end) ?>" aria-label="<?= e($label) ?> closes">
        </div>
      <?php endforeach; ?>
    </fieldset>

    <label>Closed message <small class="muted">(leave blank to use the one shown in grey)</small>
      <textarea name="off_hours_message" rows="3"
                placeholder="<?= e(OFF_HOURS_DEFAULT_MESSAGE) ?>"><?= e((string)($company['off_hours_message'] ?? '')) ?></textarea>
    </label>
  </section>

  <section class="card ai-card">
    <h2>How the AI should answer</h2>
    <label>Instructions <small class="muted">(leave blank to use the default)</small>
      <textarea name="ai_system_prompt" rows="6" placeholder="<?= e($defaultPrompt) ?>"><?= e((string)($company['ai_system_prompt'] ?? '')) ?></textarea>
    </label>
    <details class="muted small">
      <summary>Show the default instructions</summary>
      <pre style="white-space:pre-wrap"><?= e($defaultPrompt) ?></pre>
    </details>

    <label>Translate customer messages into
      <select name="translate_target_lang">
        <?php
          $curLang = (string)($company['translate_target_lang'] ?? 'en') ?: 'en';
          $langs = [
            'en' => 'English', 'ms' => 'Bahasa Malaysia', 'zh' => 'Chinese (简体)', 'ta' => 'Tamil (தமிழ்)',
            'id' => 'Bahasa Indonesia', 'th' => 'Thai (ไทย)', 'vi' => 'Vietnamese', 'ja' => 'Japanese (日本語)',
            'ko' => 'Korean (한국어)', 'ar' => 'Arabic (العربية)', 'hi' => 'Hindi (हिन्दी)', 'fr' => 'French',
            'es' => 'Spanish', 'de' => 'German', 'pt' => 'Portuguese',
          ];
          foreach ($langs as $code => $label) {
              echo '<option value="' . e($code) . '"' . ($curLang === $code ? ' selected' : '') . '>' . e($label) . '</option>';
          }
        ?>
      </select>
      <small class="muted">Used by the Translate button under customer messages.</small>
    </label>
  </section>

  <div class="ai-save-bar">
    <span class="muted small" id="ai-dirty-note" hidden>You have changes that aren't saved yet.</span>
    <button class="btn btn-primary" type="submit">Save</button>
  </div>
</form>

<script>
(function () {
  const csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
  const btn  = document.getElementById('ai-test-btn');
  const out  = document.getElementById('ai-test-status');
  if (!btn) return;
  btn.addEventListener('click', async () => {
    btn.disabled = true;
    out.textContent = 'Checking…';
    out.style.color = '';
    try {
      const fd = new FormData();
      fd.append('_csrf', csrf);
      const res = await fetch('/api/ai_test.php', { method: 'POST', body: fd });
      const data = await res.json().catch(() => ({}));
      if (data.ok) {
        out.textContent = '✓ It works. ' + (data.model || 'The AI') + ' replied "' + (data.reply || '') + '".';
        out.style.color = '#1f7a3f';
      } else {
        out.textContent = '✗ ' + (data.error || ('HTTP ' + res.status));
        out.style.color = '#b3261e';
      }
    } catch (e) {
      out.textContent = '✗ Network error: ' + e.message;
      out.style.color = '#b3261e';
    } finally {
      btn.disabled = false;
    }
  });
})();
</script>
<script>
// Add our handover words to the workspace's own list, skipping any it has.
(function () {
  const btn = document.getElementById('ai-handover-add');
  const box = document.getElementById('ai-handover-words');
  if (!btn || !box) return;
  btn.addEventListener('click', function () {
    const split = function (s) { return s.split(/[,，、;；\n]+/).map(function (w) { return w.trim(); }).filter(Boolean); };
    const mine  = split(box.value);
    const have  = new Set(mine.map(function (w) { return w.toLowerCase(); }));
    box.value   = mine.concat(split(btn.dataset.words).filter(function (w) { return !have.has(w.toLowerCase()); })).join(', ');
    btn.disabled = true;
    btn.textContent = 'Added. Press Save to keep them';
    box.dispatchEvent(new Event('change', { bubbles: true }));
  });
})();
</script>
<script>
// Show the model names and key box of the AI that's picked, and a note
// when there are unsaved changes.
(function () {
  const form = document.getElementById('ai-settings-form');
  if (!form) return;
  function sync() {
    const pv = (form.querySelector('input[name="ai_provider"]:checked') || {}).value || 'claude';
    form.querySelectorAll('[data-provider]').forEach(function (el) { el.hidden = el.dataset.provider !== pv; });
  }
  form.addEventListener('change', function (e) {
    if (e.target.name === 'ai_provider') sync();
    const note = document.getElementById('ai-dirty-note');
    if (note) note.hidden = false;
  });
  sync();
})();
</script>
<?php layout_end(); ?>
