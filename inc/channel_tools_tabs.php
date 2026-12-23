<?php
/**
 * Tab strip shared by Channels health (admin/channels_debug.php) and
 * Webhook events (admin/webhook_log.php), so the two read as one page.
 * The all-workspaces tab is hidden while impersonating a workspace.
 */
function channel_tools_tabs_html(string $active): string
{
    $tabs = [];
    if (!function_exists('is_impersonating') || !is_impersonating()) {
        $tabs['channels_debug'] = ['All channels', '/admin/channels_debug.php'];
    }
    $tabs['webhook_log'] = ['Webhook events', '/admin/webhook_log.php'];
    if (count($tabs) < 2) return '';
    $html = '<nav class="section-tabs" aria-label="Channel tools">';
    foreach ($tabs as $key => [$label, $url]) {
        $on = $key === $active;
        $html .= '<a href="' . e($url) . '"' . ($on ? ' class="active" aria-current="page"' : '') . '>' . e($label) . '</a>';
    }
    return $html . '</nav>';
}
