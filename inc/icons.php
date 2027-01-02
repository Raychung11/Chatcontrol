<?php
/**
 * One small inline-SVG icon set for the signed-in app.
 *
 * Replaces the mix of emoji used as icons (they render differently on
 * every OS, can't be recoloured, and screen readers read them aloud).
 * Every icon is a 24x24 outline drawn with currentColor, so it takes the
 * text colour of whatever it sits in.
 *
 *   <?= ui_icon('inbox') ?>              decorative (aria-hidden)
 *   <?= ui_icon('bell', 18, 'Alerts') ?> labelled (role="img")
 */

function ui_icon_paths(): array
{
    static $p = null;
    if ($p !== null) return $p;
    $p = [
        'home'      => '<path d="M3 11 12 4l9 7"/><path d="M5 10v10h5v-6h4v6h5V10"/>',
        'inbox'     => '<path d="M3 13h5l1.5 3h5L16 13h5"/><path d="M5.5 5h13L21 13v6H3v-6z"/>',
        'user'      => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>',
        'users'     => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c1-3.5 3.5-5.5 6.5-5.5s5.5 2 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7"/><path d="M18 14.5c2 .7 3.2 2.5 3.8 5.5"/>',
        'flag'      => '<path d="M5 21V4"/><path d="M5 4h11l-2 4 2 4H5"/>',
        'message'   => '<path d="M4 5h16v11H9l-5 4z"/>',
        'chart'     => '<path d="M4 20V4"/><path d="M4 20h16"/><path d="M8 16v-5"/><path d="M12 16V8"/><path d="M16 16v-3"/>',
        'building'  => '<path d="M5 21V4h10v17"/><path d="M15 9h4v12"/><path d="M3 21h18"/><path d="M8 8h1M11 8h1M8 12h1M11 12h1M8 16h1M11 16h1"/>',
        'settings'  => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.9 4.9 7 7M17 17l2.1 2.1M2 12h3M19 12h3M4.9 19.1 7 17M17 7l2.1-2.1"/>',
        'utensils'  => '<path d="M7 3v8M4.5 3v5a2.5 2.5 0 0 0 5 0V3"/><path d="M7 11v10"/><path d="M17 21V3c-2 1-3 3.5-3 7h3"/>',
        'wrench'    => '<path d="M14.5 6.5a4 4 0 0 0 5 5l-9 9a2.1 2.1 0 0 1-3-3l9-9a4 4 0 0 1-2-5 4 4 0 0 1 5 0l-2.5 2.5z"/>',
        'search'    => '<circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/>',
        'bell'      => '<path d="M6 17V11a6 6 0 0 1 12 0v6l1.5 2h-15z"/><path d="M10 21h4"/>',
        'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'lock'      => '<rect x="5" y="10.5" width="14" height="10" rx="2"/><path d="M8 10.5V7a4 4 0 0 1 8 0v3.5"/>',
        'logout'    => '<path d="M15 4h4v16h-4"/><path d="M10 8l-4 4 4 4"/><path d="M6 12h10"/>',
        'paperclip' => '<path d="M20 11.5 12 19.5a5 5 0 0 1-7-7l8-8a3.3 3.3 0 0 1 4.7 4.7l-8 8a1.7 1.7 0 0 1-2.4-2.4l7.3-7.3"/>',
        'mic'       => '<rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5.5 11a6.5 6.5 0 0 0 13 0"/><path d="M12 17.5V21"/>',
        'sparkles'  => '<path d="M12 3v4M12 17v4M3 12h4M17 12h4"/><path d="m7 7 2 2M15 15l2 2M7 17l2-2M15 9l2-2"/>',
        'send'      => '<path d="M4 12 20 4l-4 16-4-7z"/><path d="m12 13 8-9"/>',
        'arrow-left'=> '<path d="M19 12H5"/><path d="m11 6-6 6 6 6"/>',
        'info'      => '<circle cx="12" cy="12" r="9"/><path d="M12 11v6"/><path d="M12 7.5v.5"/>',
        'x'         => '<path d="m6 6 12 12M18 6 6 18"/>',
        'check'     => '<path d="m5 12.5 4.5 4.5L19 7"/>',
        'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'alert'     => '<path d="M12 3 2.5 20h19z"/><path d="M12 10v4.5"/><path d="M12 17.5v.5"/>',
        'template'  => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/>',
        'bolt'      => '<path d="M13 3 5 14h6l-1 7 8-11h-6z"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
        'chevron-down' => '<path d="m6 9 6 6 6-6"/>',
        'hand'      => '<path d="M8 13V6a1.5 1.5 0 0 1 3 0v5M11 11V4.5a1.5 1.5 0 0 1 3 0V11M14 11V6a1.5 1.5 0 0 1 3 0v8a7 7 0 0 1-7 7h-.5A6.5 6.5 0 0 1 4 15.5L3.5 12a1.5 1.5 0 0 1 3-.5L8 14"/>',
        'merge'     => '<circle cx="6" cy="5" r="2"/><circle cx="6" cy="19" r="2"/><circle cx="18" cy="12" r="2"/><path d="M6 7v10M6 7c0 3 4 5 10 5"/>',
    ];
    return $p;
}

function ui_icon(string $name, int $size = 18, string $label = ''): string
{
    $paths = ui_icon_paths()[$name] ?? '';
    if ($paths === '') return '';
    $a11y = $label !== ''
        ? ' role="img" aria-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"'
        : ' aria-hidden="true" focusable="false"';
    return '<svg class="ui-icon ui-icon-' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '"'
         . ' width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none"'
         . ' stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"'
         . $a11y . '>' . $paths . '</svg>';
}
