<?php
/**
 * The eight-job menu.
 *
 * Owners and managers see eight menu items named after the job they do.
 * Each item opens its first page, and the pages that belong to the same
 * job show as tabs along the top of the page, so nothing hides inside a
 * folder. Agents keep their short menu (Home, Inbox, Contacts).
 *
 * Roles per tab: 'all' = everyone, 'manager' = owner + manager,
 * 'owner' = owner only. These match each page's own require_role().
 * Platform and support pages stay in the platform admin's own groups.
 */

function nav_sections(): array
{
    return [
        'home' => [
            'label' => 'Home', 'icon' => 'home',
            'tabs'  => [
                'dashboard'    => ['Overview', '/dashboard.php', 'all'],
                'setup_wizard' => ['Quick setup', '/admin/setup_wizard.php', 'manager'],
            ],
        ],
        'inbox' => [
            'label' => 'Inbox', 'icon' => 'inbox',
            'tabs'  => [
                'inbox' => ['Inbox', '/inbox/index.php', 'all'],
            ],
        ],
        'contacts' => [
            'label' => 'Contacts', 'icon' => 'user',
            'tabs'  => [
                'contacts' => ['Contacts', '/contacts.php', 'all'],
                'tags'     => ['Tags', '/admin/tags.php', 'manager'],
            ],
        ],
        'broadcasts' => [
            'label' => 'Broadcasts', 'icon' => 'send',
            'tabs'  => [
                'broadcasts' => ['Campaigns', '/admin/broadcasts.php', 'manager'],
                'templates'  => ['Templates', '/admin/templates.php', 'manager'],
            ],
            'also'  => ['broadcast_preflight' => 'broadcasts'],
        ],
        'automations' => [
            'label' => 'Automations', 'icon' => 'bolt',
            'tabs'  => [
                'auto_replies'  => ['Auto replies', '/admin/auto_replies.php', 'manager'],
                'flows'         => ['Message flows', '/admin/flows.php', 'manager'],
                'saved_replies' => ['Saved replies', '/admin/saved_replies.php', 'manager'],
                'routing'       => ['Routing rules', '/admin/routing.php', 'owner'],
            ],
        ],
        'ai' => [
            'label' => 'AI assistant', 'icon' => 'sparkles',
            'tabs'  => [
                'ai_settings' => ['When AI replies', '/admin/ai_settings.php', 'owner'],
                'knowledge'   => ['What AI knows', '/admin/knowledge.php', 'manager'],
                'products'    => ['Products', '/admin/products.php', 'manager'],
                'kb_coverage' => ['Gaps to fill', '/admin/kb_coverage.php', 'manager'],
                'ai_usage'    => ['Usage and cost', '/admin/ai_usage.php', 'manager'],
            ],
            'also'  => ['ai_persona_wizard' => 'knowledge', 'ai_persona_ab' => 'knowledge'],
        ],
        'reports' => [
            'label' => 'Reports', 'icon' => 'chart',
            'tabs'  => [
                'reports' => ['Overview', '/admin/reports.php', 'manager'],
                'topics'  => ['Topics', '/admin/topics.php', 'manager'],
            ],
        ],
        'settings' => [
            'label' => 'Settings', 'icon' => 'settings',
            'tabs'  => [
                'connect_whatsapp' => ['WhatsApp numbers', '/admin/connect_whatsapp.php', 'owner'],
                'channels'         => ['Channels', '/admin/channels.php', 'owner'],
                'channels_health'  => ['Number health', '/admin/channels_health.php', 'manager'],
                'webchat'          => ['Website chat', '/admin/webchat.php', 'owner'],
                'nfc_cards'        => ['NFC and QR cards', '/admin/nfc_cards.php', 'manager'],
                'users'            => ['Team', '/admin/users.php', 'owner'],
                'departments'      => ['Departments', '/admin/departments.php', 'owner'],
                'branches'         => ['Branches', '/admin/branches.php', 'owner'],
                'settings'         => ['Workspace', '/admin/settings.php', 'owner'],
                'plan'             => ['Plan and billing', '/admin/plan.php', 'owner'],
                'my_invoices'      => ['Invoices', '/admin/my_invoices.php', 'manager'],
            ],
            'also'  => ['whatsapp_pair' => 'connect_whatsapp'],
        ],
    ];
}

/** Can this role see a tab marked 'all', 'manager' or 'owner'? */
function nav_role_allows(string $need, string $role): bool
{
    if ($need === 'all') return true;
    if ($need === 'manager') return in_array($role, ['super_admin', 'manager'], true);
    return $role === 'super_admin';
}

/** The tabs of one section that this role can open, in order. */
function nav_visible_tabs(array $section, string $role): array
{
    $out = [];
    foreach ($section['tabs'] as $key => [$label, $url, $need]) {
        if (nav_role_allows($need, $role)) $out[$key] = [$label, $url];
    }
    return $out;
}

/**
 * Which section and tab a page's active-nav key belongs to.
 * Returns [sectionKey, tabKey] or [null, null].
 */
function nav_locate(string $active): array
{
    foreach (nav_sections() as $sKey => $s) {
        if (isset($s['tabs'][$active])) return [$sKey, $active];
        if (isset($s['also'][$active]))  return [$sKey, $s['also'][$active]];
    }
    return [null, null];
}

/**
 * The row of tabs shown at the top of a page whose section has two or
 * more pages this user can open. Empty string otherwise.
 */
function nav_section_tabs_html(string $active, string $role): string
{
    [$sKey, $tabKey] = nav_locate($active);
    if ($sKey === null) return '';
    $tabs = nav_visible_tabs(nav_sections()[$sKey], $role);
    if (count($tabs) < 2) return '';
    $html = '<nav class="section-tabs" aria-label="' . e(nav_sections()[$sKey]['label']) . '">';
    foreach ($tabs as $key => [$label, $url]) {
        $on = $key === $tabKey;
        $html .= '<a href="' . e($url) . '"' . ($on ? ' class="active" aria-current="page"' : '') . '>' . e($label) . '</a>';
    }
    return $html . '</nav>';
}
