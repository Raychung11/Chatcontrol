<?php
/**
 * Public trust copy shared by the landing, pricing, sign-up and legal pages.
 *
 * Three things a first-time visitor checks before signing up:
 *   1. What it costs to start (no "free tier" claim for seat plans).
 *   2. How AI usage is billed (one answer everywhere).
 *   3. Who is behind the product and how to reach a person.
 *
 * Every value comes from platform_settings, edited in Platform admin:
 *   - Business info: operator_legal_name, operator_business_name,
 *     operator_registration_no, operator_email, operator_whatsapp
 *   - Pricing: pricing_ai_cost_model ('byok' or 'managed')
 * Nothing is hard-coded, so an empty setting simply hides that piece.
 */

/**
 * How AI usage is billed. 'byok' = each workspace brings its own Anthropic
 * or OpenAI key and pays them directly (no markup). 'managed' = AiServe runs the
 * AI on its own key and bills usage on the invoice at cost plus a margin
 * (see inc/ai_billing.php). Defaults to 'managed': the owner confirmed AI
 * usage is billed at cost + margin.
 */
function public_ai_cost_model(): string
{
    $m = platform_setting('pricing_ai_cost_model', 'managed');
    return in_array($m, ['byok', 'managed'], true) ? $m : 'managed';
}

/**
 * One AI-cost sentence, so the landing page and the pricing FAQ always agree.
 * $form = 'short' for a one-line mention, 'long' for the FAQ answer.
 */
function public_ai_cost_text(string $form = 'short'): string
{
    if (public_ai_cost_model() === 'managed') {
        return $form === 'long'
            ? 'We run the AI for you. AI usage is added to your monthly invoice at our cost plus a margin.'
            : 'AI usage is added to your invoice at cost plus a margin.';
    }
    return $form === 'long'
        ? 'Every workspace brings its own AI key, from Anthropic (Claude) or OpenAI (ChatGPT). You pay them directly at cost, typically a few sen per AI-drafted reply. We don\'t mark it up.'
        : 'AI usage is paid directly to Anthropic or OpenAI with your own AI key, at cost with no markup from us.';
}

/**
 * The public contact details, empty strings where not configured.
 *
 * @return array{name:string, legal_name:string, registration_no:string, email:string, whatsapp:string, whatsapp_display:string, whatsapp_url:string}
 */
function public_contact(): array
{
    static $c = null;
    if ($c !== null) return $c;

    $legal = trim(platform_setting('operator_legal_name', ''));
    $brand = trim(platform_setting('operator_business_name', ''));
    $digits = preg_replace('/\D+/', '', platform_setting('operator_whatsapp', '')) ?? '';
    // Accept local Malaysian format (01x...) and turn it into 60 1x...
    if ($digits !== '' && $digits[0] === '0') $digits = '6' . $digits;
    if (strlen($digits) < 8 || strlen($digits) > 15) $digits = '';

    $email = trim(platform_setting('operator_email', ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';

    $c = [
        'name'             => $brand !== '' ? $brand : $legal,
        'legal_name'       => $legal,
        'registration_no'  => trim(platform_setting('operator_registration_no', '')),
        'email'            => $email,
        'whatsapp'         => $digits,
        'whatsapp_display' => $digits !== '' ? '+' . $digits : '',
        'whatsapp_url'     => $digits !== ''
            ? 'https://wa.me/' . $digits . '?text=' . rawurlencode('Hi, I have a question about ' . APP_NAME)
            : '',
    ];
    return $c;
}

/**
 * Footer line: "Operated by SLV Group Sdn Bhd (1234567-X) · email · WhatsApp".
 * Echoes nothing when no detail is configured.
 */
function public_contact_footer(): void
{
    $c = public_contact();
    $parts = [];
    if ($c['legal_name'] !== '') {
        $who = 'Operated by ' . e($c['legal_name']);
        if ($c['registration_no'] !== '') $who .= ' (' . e($c['registration_no']) . ')';
        $parts[] = $who;
    }
    if ($c['email'] !== '') {
        $parts[] = '<a href="mailto:' . e($c['email']) . '">' . e($c['email']) . '</a>';
    }
    if ($c['whatsapp_url'] !== '') {
        $parts[] = '<a href="' . e($c['whatsapp_url']) . '" target="_blank" rel="noopener">WhatsApp '
                 . e($c['whatsapp_display']) . '</a>';
    }
    if (!$parts) return;
    echo '<div class="landing-contact">' . implode(' <span class="dot">·</span> ', $parts) . '</div>';
}

/**
 * Floating "WhatsApp us" button for the public pages. Only rendered when a
 * WhatsApp number is set in Business info.
 */
function public_whatsapp_button(): void
{
    $c = public_contact();
    if ($c['whatsapp_url'] === '') return;
    ?>
<a class="wa-float" href="<?= e($c['whatsapp_url']) ?>" target="_blank" rel="noopener"
   aria-label="WhatsApp us at <?= e($c['whatsapp_display']) ?>">
  <span class="wa-float-dot" aria-hidden="true"></span>
  <span class="wa-float-text">WhatsApp us</span>
</a>
    <?php
}
