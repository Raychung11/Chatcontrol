<?php
require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/inbox_query.php';
require_once __DIR__ . '/../inc/channels.php';   // channels_stale_banner_html()

$current_user = require_login();
$companyId    = (int)$current_user['company_id'];

// One sanitised "place" (view + search + filters) shared with the chat
// page, so opening a chat and coming back keeps the user where they were.
$ctx            = inbox_context_from($_GET);
$ctxQs          = inbox_context_qs($ctx);
$filter         = $ctx['filter'];
$search         = $ctx['q'];
$deptFilter     = $ctx['department_id'];
$tagFilter      = $ctx['tag_id'];
$assigneeFilter = $ctx['assignee_id'];

$db = aiserve_db();

$data          = inbox_fetch($db, $current_user, $filter, $search, $deptFilter, $tagFilter, $assigneeFilter);
$conversations = $data['conversations'];
$tagsByConv    = $data['tags_by_conv'];
$counts        = $data['counts'];

$departments = $db->prepare('SELECT id, name FROM departments WHERE company_id = ? AND status = "active" ORDER BY name');
$departments->execute([$companyId]);
$departments = $departments->fetchAll();

$tagsAll = $db->prepare('SELECT id, name, color FROM conversation_tags WHERE company_id = ? ORDER BY name');
$tagsAll->execute([$companyId]);
$tagsAll = $tagsAll->fetchAll();

// Assignees dropdown — only for roles that can look across the workspace.
// Agents already only see conversations relevant to them, so a per-agent
// filter would just add noise for them.
$assignees = [];
if (in_array($current_user['role'] ?? 'agent', ['super_admin', 'manager'], true)) {
    $aStmt = $db->prepare(
        'SELECT id, name, role FROM users
         WHERE company_id = ? AND status = "active" AND role IN ("super_admin","manager","agent")
         ORDER BY FIELD(role, "super_admin","manager","agent"), name'
    );
    $aStmt->execute([$companyId]);
    $assignees = $aStmt->fetchAll();
}

layout_start($current_user, 'Inbox', 'inbox');
?>
<?php
// Ingestion-health banner: if any active real-provider channel has
// stopped receiving inbound messages for >6h AND normally does, the
// operator sees a red banner before they even start scanning the
// conversation list. The moment "we haven't gotten a lead in half a
// day" turns from a customer complaint into a self-diagnosable event.
echo channels_stale_banner_html($companyId, 24, in_array($current_user['role'] ?? '', ['super_admin', 'manager'], true));
?>
<div class="inbox-shell"
     data-poll-scope="inbox"
     data-filter="<?= e($filter) ?>"
     data-q="<?= e($search) ?>"
     data-department-id="<?= (int)$deptFilter ?>"
     data-tag-id="<?= (int)$tagFilter ?>"
     data-assignee-id="<?= (int)$assigneeFilter ?>">
  <section class="inbox-filters">
    <?php
      // Four tabs cover an agent's day. Every other view, and the
      // department / tag / agent filters, sit behind one Filter button.
      $tabs = [
          'mine'       => ['Mine',       'mine'],
          'unassigned' => ['Unassigned', 'unassigned'],
          'active'     => ['All open',   'open_total'],
          'closed'     => ['Closed',     's_closed'],
      ];
      $moreViews = [
          'handover'  => ['Wants a person', 'handover'],
          'unread'    => ['Awaiting reply', 'awaiting'],
          'replied'   => ['Replied',        'replied'],
          'open'      => ['Status: open',   's_open'],
          'pending'   => ['Pending',        's_pending'],
          'escalated' => ['Escalated',      's_escalated'],
          'all'       => ['All chats, including closed', 'all_total'],
      ];
      $activeTab  = $filter === 'awaiting' ? 'unread' : $filter;
      $inMore     = isset($moreViews[$activeTab]);
      $narrowCnt  = ($deptFilter > 0) + ($tagFilter > 0) + ($assigneeFilter > 0);
      $filterCnt  = $narrowCnt + ($inMore ? 1 : 0);
      $viewHref   = fn(string $key): string => '?' . inbox_context_qs(['filter' => $key] + $ctx);
    ?>
    <form method="get" class="inbox-search" role="search" id="inbox-search-form">
      <div class="inbox-search-row">
        <input type="search" name="q" id="inbox-search-input" value="<?= e($search) ?>"
               placeholder="Search name or phone" aria-label="Search chats by name or phone" autocomplete="off">
        <input type="hidden" name="filter" value="<?= e($filter) ?>">
        <button class="btn btn-sm inbox-search-btn" type="submit">Search</button>
        <details class="inbox-filter-menu"<?= $narrowCnt > 0 ? ' open' : '' ?>>
          <summary class="btn btn-sm">Filter<?= $filterCnt > 0 ? ' <span class="count">' . (int)$filterCnt . '</span>' : '' ?></summary>
          <div class="inbox-filter-panel">
            <div class="inbox-filter-label">Show</div>
            <ul class="inbox-quickfilters inbox-filter-views">
              <?php foreach ($moreViews as $key => [$label, $countKey]): ?>
                <li><a class="<?= $activeTab === $key ? 'active' : '' ?>" href="<?= e($viewHref($key)) ?>"<?= $activeTab === $key ? ' aria-current="page"' : '' ?>>
                  <?= e($label) ?> <span class="count" data-count="<?= e($countKey) ?>"><?= (int)($counts[$countKey] ?? 0) ?></span>
                </a></li>
              <?php endforeach; ?>
            </ul>
            <div class="inbox-filter-label">Narrow down</div>
            <div class="inbox-more-filters-body">
              <select name="department_id" onchange="this.form.submit()" aria-label="Department">
                <option value="0">All departments</option>
                <?php foreach ($departments as $d): ?>
                  <option value="<?= (int)$d['id'] ?>" <?= $deptFilter === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
                <?php endforeach; ?>
              </select>
              <select name="tag_id" onchange="this.form.submit()" aria-label="Tag">
                <option value="0">All tags</option>
                <?php foreach ($tagsAll as $t): ?>
                  <option value="<?= (int)$t['id'] ?>" <?= $tagFilter === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option>
                <?php endforeach; ?>
              </select>
              <?php if ($assignees): ?>
                <?php
                  $byRole = ['super_admin' => [], 'manager' => [], 'agent' => []];
                  foreach ($assignees as $a) { $byRole[$a['role']][] = $a; }
                  $roleLabels = ['super_admin' => 'Owners', 'manager' => 'Managers', 'agent' => 'Agents'];
                ?>
                <select name="assignee_id" onchange="this.form.submit()" aria-label="Assigned to">
                  <option value="0">Anyone assigned</option>
                  <?php foreach ($byRole as $role => $people): if (!$people) continue; ?>
                    <optgroup label="<?= e($roleLabels[$role]) ?>">
                      <?php foreach ($people as $p): ?>
                        <option value="<?= (int)$p['id'] ?>" <?= $assigneeFilter === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option>
                      <?php endforeach; ?>
                    </optgroup>
                  <?php endforeach; ?>
                </select>
              <?php endif; ?>
            </div>
            <?php if ($filterCnt > 0): ?>
              <a class="small" href="/inbox/index.php<?= $search !== '' ? '?q=' . e(urlencode($search)) : '' ?>">Clear filters</a>
            <?php endif; ?>
          </div>
        </details>
        <a class="btn btn-sm" href="/inbox/new_chat.php"><?= ui_icon('plus', 14) ?> New chat</a>
      </div>
    </form>

    <ul class="inbox-quickfilters inbox-tabs" role="list">
      <?php foreach ($tabs as $key => [$label, $countKey]): ?>
        <li><a class="<?= $activeTab === $key ? 'active' : '' ?>" href="<?= e($viewHref($key)) ?>" data-filter-key="<?= e($key) ?>"<?= $activeTab === $key ? ' aria-current="page"' : '' ?>>
          <?= e($label) ?> <span class="count" data-count="<?= e($countKey) ?>"><?= (int)($counts[$countKey] ?? 0) ?></span>
        </a></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($inMore): ?>
      <p class="inbox-view-chip small">Showing <strong><?= e($moreViews[$activeTab][0]) ?></strong>
        · <a href="<?= e($viewHref(INBOX_DEFAULT_FILTER)) ?>">Back to all open</a></p>
    <?php endif; ?>
  </section>

  <section class="inbox-list" id="inbox-list">
    <?php if (!$conversations): ?>
      <?= inbox_empty_state_html($ctx) ?>
    <?php endif; ?>
    <?php foreach ($conversations as $c): ?>
      <?= inbox_row_html($c, $tagsByConv[(int)$c['id']] ?? [], $ctxQs) ?>
    <?php endforeach; ?>
  </section>
</div>
<?php layout_end(); ?>
