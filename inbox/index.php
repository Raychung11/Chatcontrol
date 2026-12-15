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
echo channels_stale_banner_html($companyId, 6, in_array($current_user['role'] ?? '', ['super_admin', 'manager'], true));
?>
<div class="inbox-shell"
     data-poll-scope="inbox"
     data-filter="<?= e($filter) ?>"
     data-q="<?= e($search) ?>"
     data-department-id="<?= (int)$deptFilter ?>"
     data-tag-id="<?= (int)$tagFilter ?>"
     data-assignee-id="<?= (int)$assigneeFilter ?>">
  <section class="inbox-filters">
    <form method="get" class="inbox-search" role="search">
      <div class="inbox-search-row">
        <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search name or phone…" aria-label="Search chats by name or phone">
        <input type="hidden" name="filter" value="<?= e($filter) ?>">
        <button class="btn btn-primary btn-sm" type="submit">Search</button>
        <a class="btn btn-sm" href="/inbox/new_chat.php"><?= ui_icon('plus', 14) ?> New chat</a>
      </div>
      <?php $moreActive = $deptFilter > 0 || $tagFilter > 0 || $assigneeFilter > 0; ?>
      <!-- Department / tag / assignee sit behind one toggle; they open by
           themselves when one of them is in use. -->
      <details class="inbox-more-filters"<?= $moreActive ? ' open' : '' ?>>
        <summary>More filters<?= $moreActive ? ' <span class="count">' . (int)(($deptFilter > 0) + ($tagFilter > 0) + ($assigneeFilter > 0)) . '</span>' : '' ?></summary>
        <div class="inbox-more-filters-body">
          <select name="department_id" onchange="this.form.submit()" aria-label="Department">
            <option value="0">All departments</option>
            <?php foreach ($departments as $d): ?>
              <option value="<?= (int)$d['id'] ?>" <?= $deptFilter === (int)$d['id'] ? 'selected' : '' ?>>
                <?= e($d['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <select name="tag_id" onchange="this.form.submit()" aria-label="Tag">
            <option value="0">All tags</option>
            <?php foreach ($tagsAll as $t): ?>
              <option value="<?= (int)$t['id'] ?>" <?= $tagFilter === (int)$t['id'] ? 'selected' : '' ?>>
                <?= e($t['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <?php if ($assignees): ?>
            <?php
              // Group assignees by role for a cleaner dropdown UX.
              $byRole = ['super_admin' => [], 'manager' => [], 'agent' => []];
              foreach ($assignees as $a) {
                  $byRole[$a['role']][] = $a;
              }
              $roleLabels = ['super_admin' => 'Super admins', 'manager' => 'Managers', 'agent' => 'Agents'];
            ?>
            <select name="assignee_id" onchange="this.form.submit()" aria-label="Assigned to">
              <option value="0">Anyone assigned</option>
              <?php foreach ($byRole as $role => $people): ?>
                <?php if (!$people) continue; ?>
                <optgroup label="<?= e($roleLabels[$role]) ?>">
                  <?php foreach ($people as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= $assigneeFilter === (int)$p['id'] ? 'selected' : '' ?>>
                      <?= e($p['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </optgroup>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>
        </div>
      </details>
    </form>

    <?php
      // Two kinds of tab, shown as two groups: who/what needs attention
      // ("Show") and the conversation's status. "Unread" used to count
      // chats awaiting a reply, so it's now called that.
      $tabGroups = [
          'Show' => [
              'all'        => ['All',            'all_total'],
              'unread'     => ['Awaiting reply', 'awaiting'],
              'mine'       => ['Mine',           'mine'],
              'unassigned' => ['Unassigned',     'unassigned'],
              'replied'    => ['Replied',        'replied'],
          ],
          'Status' => [
              'open'      => ['Open',      's_open'],
              'pending'   => ['Pending',   's_pending'],
              'escalated' => ['Escalated', 's_escalated'],
              'closed'    => ['Closed',    's_closed'],
          ],
      ];
      $activeTab = $filter === 'awaiting' ? 'unread' : $filter;
    ?>
    <?php foreach ($tabGroups as $groupLabel => $links): ?>
      <div class="inbox-tab-group">
        <span class="inbox-tab-label"><?= e($groupLabel) ?></span>
        <ul class="inbox-quickfilters">
          <?php foreach ($links as $key => [$label, $countKey]):
            $href = '?' . inbox_context_qs(['filter' => $key] + $ctx);
          ?>
            <li><a class="<?= $activeTab === $key ? 'active' : '' ?>" href="<?= e($href === '?' ? '?filter=all' : $href) ?>" data-filter-key="<?= e($key) ?>"<?= $activeTab === $key ? ' aria-current="page"' : '' ?>>
              <?= e($label) ?> <span class="count" data-count="<?= e($countKey) ?>"><?= (int)($counts[$countKey] ?? 0) ?></span>
            </a></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endforeach; ?>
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
