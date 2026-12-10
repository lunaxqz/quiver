<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/helpers/layout.php';

$user      = require_role('teacher', 'admin');
$teacherId = (int) $user['id'];
$isAdmin   = ($user['role'] ?? '') === 'admin';

function quizzes_url(array $p): string
{
    $p = array_filter($p, static fn($v) => $v !== null && $v !== '' && $v !== 0 && $v !== 1 && $v !== 'all');
    return '/teacher/quizzes.php' . ($p ? '?' . http_build_query($p) : '');
}

$tab = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'all');
if (!in_array($tab, ['all', 'drafts', 'published', 'archived'], true)) {
    $tab = 'all';
}
$q       = mb_substr(trim((string) ($_GET['q'] ?? $_POST['q'] ?? '')), 0, 100);
$classId = (string) ($_GET['class_id'] ?? $_POST['class_id'] ?? '');
$state   = (string) ($_GET['state'] ?? $_POST['state'] ?? '');
$page    = max(1, (int) ($_GET['p'] ?? $_POST['p'] ?? 1));

// Actions: create_draft, archive, restore, duplicate, delete
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $action = post_str('action');

    if ($action === 'create_draft') {
        $title = post_str('title');
        $cId   = (int) post_str('class_id');
        try {
            $newId = QuizService::createDraft($teacherId, $cId, $title, $isAdmin);
            flash_set('Draft quiz created. Set the schedule and settings below.');
            redirect('/teacher/quiz.php?id=' . $newId);
        } catch (Throwable $e) {
            flash_set('Could not create quiz: ' . $e->getMessage(), 'error');
            redirect(quizzes_url(['tab' => $tab, 'q' => $q, 'class_id' => $classId, 'state' => $state]));
        }
    }

    $quizId = (int) post_str('quiz_id');
    if ($action === 'archive' || $action === 'restore') {
        try {
            QuizService::setArchived($quizId, $teacherId, $action === 'archive', $isAdmin);
            flash_set($action === 'archive' ? 'Quiz archived.' : 'Quiz restored.');
        } catch (Throwable $e) {
            flash_set($e->getMessage(), 'error');
        }
        redirect(quizzes_url(['tab' => $tab, 'q' => $q, 'class_id' => $classId, 'state' => $state, 'p' => $page]));
    }

    if ($action === 'duplicate') {
        try {
            $newId = QuizService::duplicateAsVersion($quizId, $teacherId, $isAdmin);
            flash_set('Created new draft version.');
            redirect('/teacher/quiz.php?id=' . $newId);
        } catch (Throwable $e) {
            flash_set('Could not duplicate: ' . $e->getMessage(), 'error');
            redirect(quizzes_url(['tab' => $tab, 'q' => $q, 'class_id' => $classId, 'state' => $state, 'p' => $page]));
        }
    }

    if ($action === 'delete') {
        try {
            QuizService::delete($quizId, $teacherId, $isAdmin);
            flash_set('Quiz permanently deleted.');
        } catch (Throwable $e) {
            flash_set($e->getMessage(), 'error');
        }
        redirect(quizzes_url(['tab' => $tab, 'q' => $q, 'class_id' => $classId, 'state' => $state, 'p' => $page]));
    }
}

$classes     = QuizService::activeClassesForTeacher($teacherId, $isAdmin);
$activeCount = QuizService::countForTeacher($teacherId, 'all', $isAdmin);

$data  = QuizService::listForTeacher($teacherId, $q, $classId, $state, $tab, $page, $isAdmin);
$rows  = $data['items'];
$total = $data['total'];
$pages = $data['pages'];

$keepHidden = '<input type="hidden" name="tab" value="' . e($tab) . '">'
    . '<input type="hidden" name="q" value="' . e($q) . '">'
    . '<input type="hidden" name="class_id" value="' . e($classId) . '">'
    . '<input type="hidden" name="state" value="' . e($state) . '">'
    . '<input type="hidden" name="p" value="' . $page . '">';

teacher_start(
    'Quizzes',
    'quizzes',
    'teacher',
    ['/assets/css/classes.css', '/assets/css/bank.css', '/assets/css/quizzes.css'],
    (string) $activeCount . ' active quiz' . ($activeCount === 1 ? '' : 'zes') . ' · Windows shown in Asia/Manila (UTC+8).',
    '<button class="btn btn--primary btn--pill" type="button" data-open-modal="create-modal">+ Create quiz</button>'
);
?>

<section class="card quizzes-card">
  <nav class="tabs" aria-label="Quiz sections">
    <a href="<?= e(quizzes_url([])) ?>"<?= $tab === 'all' ? ' aria-current="page"' : '' ?>>All quizzes</a>
    <a href="<?= e(quizzes_url(['tab' => 'drafts'])) ?>"<?= $tab === 'drafts' ? ' aria-current="page"' : '' ?>>Drafts</a>
    <a href="<?= e(quizzes_url(['tab' => 'published'])) ?>"<?= $tab === 'published' ? ' aria-current="page"' : '' ?>>Published</a>
    <a href="<?= e(quizzes_url(['tab' => 'archived'])) ?>"<?= $tab === 'archived' ? ' aria-current="page"' : '' ?>>Archived</a>
  </nav>

  <form class="quizzes-filters" method="get" action="/teacher/quizzes.php">
    <?php if ($tab !== 'all'): ?><input type="hidden" name="tab" value="<?= e($tab) ?>"><?php endif; ?>
    <?= field('q', 'Search quizzes', 'text', ['value' => $q, 'placeholder' => $isAdmin ? 'Title, class, or teacher' : 'Title or class', 'maxlength' => 100]) ?>
    <div class="field">
      <label class="field__label" for="class_id">Class</label>
      <select class="input" id="class_id" name="class_id" data-autosubmit>
        <option value=""><?= $isAdmin ? 'All school classes' : 'All your classes' ?></option>
        <?php foreach ($classes as $c):
            $cOptLabel = ($c['course_code'] ? $c['course_code'] . ' · ' . $c['name'] : $c['name'])
                . ($c['section'] ? ' (' . $c['section'] . ')' : '')
                . ($isAdmin && !empty($c['owner_name']) ? ' · ' . $c['owner_name'] : '');
        ?>
          <option value="<?= (int) $c['id'] ?>"<?= (string) $c['id'] === $classId ? ' selected' : '' ?>><?= e($cOptLabel) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label class="field__label" for="state">Window state</label>
      <select class="input" id="state" name="state" data-autosubmit>
        <option value="">All states</option>
        <option value="open"<?= $state === 'open' ? ' selected' : '' ?>>Open</option>
        <option value="scheduled"<?= $state === 'scheduled' ? ' selected' : '' ?>>Scheduled</option>
        <option value="closed"<?= $state === 'closed' ? ' selected' : '' ?>>Closed</option>
        <option value="draft"<?= $state === 'draft' ? ' selected' : '' ?>>Draft</option>
      </select>
    </div>
    <noscript><button class="btn btn--pill" type="submit">Filter</button></noscript>
  </form>

  <?php if ($total === 0): ?>
    <?php if ($q !== '' || $classId !== '' || $state !== ''): ?>
      <?= state_empty('No quizzes match', 'Try adjusting your search keywords or clearing the state filter.', 'Clear filters', quizzes_url(['tab' => $tab])) ?>
    <?php elseif ($tab === 'drafts'): ?>
      <?= state_empty('No draft quizzes', 'Create a new quiz draft to prepare questions and schedule.', 'Create quiz', '#', 'data-open-modal="create-modal"') ?>
    <?php elseif ($tab === 'archived'): ?>
      <?= state_empty('No archived quizzes', 'Drafts and finished quizzes (once scores are released) can be archived here with all student records intact.') ?>
    <?php else: ?>
      <?= state_empty('No quizzes yet', 'Create your first quiz to schedule an assessment for a class.', 'Create quiz', '#', 'data-open-modal="create-modal"') ?>
    <?php endif; ?>
  <?php else: ?>
    <table class="tbl tbl--quizzes">
      <thead>
        <tr>
          <th scope="col">Quiz / Version</th>
          <th scope="col">Window state</th>
          <th scope="col">Window</th>
          <th scope="col">Submitted</th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r):
          $rId        = (int) $r['id'];
          $phase      = (string) $r['phase'];
          $isDraft    = $r['status'] === 'draft';
          $isArchived = $r['status'] === 'archived';
          $canArchive = !empty($r['can_archive']);
          $canDelete  = $isAdmin || $r['published_at'] === null;

          $classDesc = trim(($r['course_code'] ? $r['course_code'] . ' · ' : '') . ($r['section'] ?: $r['class_name']), ' ·');
          $metaParts = [$classDesc];
          if ($isAdmin && !empty($r['owner_name'])) {
              $metaParts[] = (string) $r['owner_name'];
          }
          $metaParts[] = ucfirst((string) $r['status']);
          if ($r['published_at'] !== null) {
              $metaParts[] = 'v' . $r['version'];
          }
          if ($phase === 'closed' && !empty($r['scores_released'])) {
              $metaParts[] = 'Scores released';
          }
          $meta = implode(' · ', array_filter($metaParts));

          if ($phase === 'open') {
              $mark = status_mark('active', 'Open');
          } elseif ($phase === 'scheduled') {
              $mark = status_mark('scheduled', 'Scheduled');
          } elseif ($isDraft) {
              $mark = status_mark('neutral', 'Draft');
          } elseif ($isArchived) {
              $mark = status_mark('neutral', 'Archived');
          } else {
              $mark = status_mark('complete', 'Closed');
          }

          if ($isDraft) {
              $submitted = '—';
          } elseif ($phase === 'scheduled') {
              $submitted = '— / ' . $r['roster_count'];
          } else {
              $submitted = $r['submitted_count'] . ' / ' . $r['roster_count'];
          }

          $deleteConfirm = $r['published_at'] !== null
              ? 'Permanently delete "' . $r['title'] . '" and all of its student attempts and grades? This cannot be undone.'
              : 'Permanently delete draft "' . $r['title'] . '"?';
      ?>
        <tr>
          <td class="q-title-cell">
            <a href="/teacher/quiz.php?id=<?= $rId ?>"><?= e($r['title']) ?></a>
            <span class="q-meta"><?= e($meta) ?></span>
          </td>
          <td><?= $mark ?></td>
          <td><?= e($r['window_formatted']) ?></td>
          <td><?= e($submitted) ?></td>
          <td class="q-actions-cell">
            <?php if ($isDraft): ?>
              <a class="action-main" href="/teacher/quiz.php?id=<?= $rId ?>">Edit draft →</a>
              <div class="q-sub-actions">
                <form class="inline-form" method="post" action="/teacher/quizzes.php">
                  <?= csrf_field() ?><?= $keepHidden ?>
                  <input type="hidden" name="action" value="duplicate">
                  <input type="hidden" name="quiz_id" value="<?= $rId ?>">
                  <button class="linklike action-sub" type="submit">Duplicate</button>
                </form>
                <span class="q-sub-sep" aria-hidden="true">·</span>
                <form class="inline-form" method="post" action="/teacher/quizzes.php" data-confirm="Archive this draft?">
                  <?= csrf_field() ?><?= $keepHidden ?>
                  <input type="hidden" name="action" value="archive">
                  <input type="hidden" name="quiz_id" value="<?= $rId ?>">
                  <button class="linklike action-sub" type="submit">Archive</button>
                </form>
                <span class="q-sub-sep" aria-hidden="true">·</span>
                <form class="inline-form" method="post" action="/teacher/quizzes.php" data-confirm="<?= e($deleteConfirm) ?>">
                  <?= csrf_field() ?><?= $keepHidden ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="quiz_id" value="<?= $rId ?>">
                  <button class="linklike action-sub action-sub--danger" type="submit">Delete</button>
                </form>
              </div>
            <?php elseif ($isArchived): ?>
              <?php if ($r['published_at'] !== null): ?>
                <a class="action-main" href="/teacher/reports.php?quiz_id=<?= $rId ?>">Reports &amp; scores →</a>
              <?php else: ?>
                <a class="action-main" href="/teacher/quiz.php?id=<?= $rId ?>">View record →</a>
              <?php endif; ?>
              <div class="q-sub-actions">
                <?php if ($r['published_at'] !== null): ?>
                  <a class="linklike action-sub" href="/teacher/quiz.php?id=<?= $rId ?>">View quiz</a>
                  <span class="q-sub-sep" aria-hidden="true">·</span>
                <?php endif; ?>
                <form class="inline-form" method="post" action="/teacher/quizzes.php">
                  <?= csrf_field() ?><?= $keepHidden ?>
                  <input type="hidden" name="action" value="duplicate">
                  <input type="hidden" name="quiz_id" value="<?= $rId ?>">
                  <button class="linklike action-sub" type="submit">Duplicate</button>
                </form>
                <span class="q-sub-sep" aria-hidden="true">·</span>
                <form class="inline-form" method="post" action="/teacher/quizzes.php">
                  <?= csrf_field() ?><?= $keepHidden ?>
                  <input type="hidden" name="action" value="restore">
                  <input type="hidden" name="quiz_id" value="<?= $rId ?>">
                  <button class="linklike action-sub" type="submit">Restore</button>
                </form>
                <?php if ($canDelete): ?>
                  <span class="q-sub-sep" aria-hidden="true">·</span>
                  <form class="inline-form" method="post" action="/teacher/quizzes.php" data-confirm="<?= e($deleteConfirm) ?>">
                    <?= csrf_field() ?><?= $keepHidden ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="quiz_id" value="<?= $rId ?>">
                    <button class="linklike action-sub action-sub--danger" type="submit">Delete</button>
                  </form>
                <?php endif; ?>
              </div>
            <?php else: ?>
              <?php if ($phase === 'open'): ?>
                <a class="action-main" href="/teacher/live.php?quiz_id=<?= $rId ?>">Live view →</a>
              <?php elseif ($phase === 'scheduled'): ?>
                <a class="action-main" href="/teacher/quiz.php?id=<?= $rId ?>">View quiz →</a>
              <?php elseif (($r['pending_written_count'] ?? 0) > 0): ?>
                <a class="action-main" href="/teacher/grading.php?quiz_id=<?= $rId ?>">Grade · <?= (int) $r['pending_written_count'] ?> pending →</a>
              <?php else: ?>
                <a class="action-main" href="/teacher/reports.php?quiz_id=<?= $rId ?>">Review &amp; release →</a>
              <?php endif; ?>
              <div class="q-sub-actions">
                <form class="inline-form" method="post" action="/teacher/quizzes.php">
                  <?= csrf_field() ?><?= $keepHidden ?>
                  <input type="hidden" name="action" value="duplicate">
                  <input type="hidden" name="quiz_id" value="<?= $rId ?>">
                  <button class="linklike action-sub" type="submit">Duplicate</button>
                </form>
                <?php if ($canArchive): ?>
                  <span class="q-sub-sep" aria-hidden="true">·</span>
                  <form class="inline-form" method="post" action="/teacher/quizzes.php" data-confirm="Archive this finished quiz? Student scores and report records stay accessible.">
                    <?= csrf_field() ?><?= $keepHidden ?>
                    <input type="hidden" name="action" value="archive">
                    <input type="hidden" name="quiz_id" value="<?= $rId ?>">
                    <button class="linklike action-sub" type="submit">Archive</button>
                  </form>
                <?php endif; ?>
                <?php if ($canDelete): ?>
                  <span class="q-sub-sep" aria-hidden="true">·</span>
                  <form class="inline-form" method="post" action="/teacher/quizzes.php" data-confirm="<?= e($deleteConfirm) ?>">
                    <?= csrf_field() ?><?= $keepHidden ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="quiz_id" value="<?= $rId ?>">
                    <button class="linklike action-sub action-sub--danger" type="submit">Delete</button>
                  </form>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <div class="pager">
      <span class="foot-note">Showing <?= count($rows) ?> of <?= $total ?> quiz<?= $total === 1 ? '' : 'zes' ?> · Finished quizzes can be archived once scores are released.</span>
      <span class="pager__btns">
        <?php if ($page > 1): ?>
          <a class="btn btn--pill" href="<?= e(quizzes_url(['tab' => $tab, 'q' => $q, 'class_id' => $classId, 'state' => $state, 'p' => $page - 1])) ?>">‹ Previous</a>
        <?php else: ?><span class="btn btn--pill btn--off" aria-disabled="true">‹ Previous</span><?php endif; ?>
        <?php if ($page < $pages): ?>
          <a class="btn btn--pill" href="<?= e(quizzes_url(['tab' => $tab, 'q' => $q, 'class_id' => $classId, 'state' => $state, 'p' => $page + 1])) ?>">Next ›</a>
        <?php else: ?><span class="btn btn--pill btn--off" aria-disabled="true">Next ›</span><?php endif; ?>
      </span>
    </div>
  <?php endif; ?>
</section>

<div class="info-pair">
  <section class="card">
    <h2>States and archiving</h2>
    <p class="muted-sm">Drafts can be archived anytime. Published quizzes can be archived once closed, fully graded, and at least the scores have been released to students.</p>
  </section>
  <section class="card">
    <h2>Access and records</h2>
    <p class="muted-sm">Only students enrolled in the selected class can access a published quiz. Archiving retains student score receipts and teacher reports.</p>
  </section>
</div>

<!-- Modal: + Create quiz -->
<div class="modal-overlay is-hidden" id="create-modal" hidden>
  <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="modal-title">
    <div class="modal-head-row">
      <div>
        <h2 id="modal-title">Create a new quiz</h2>
        <p>Give your quiz a title and select the class it belongs to. You can adjust settings and add questions next.</p>
      </div>
      <button type="button" class="modal-close-btn" data-close-modal aria-label="Close dialog">×</button>
    </div>
    <form method="post" action="/teacher/quizzes.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_draft">
      <?= field('title', 'Quiz title', 'text', ['placeholder' => 'e.g. Routing Practice', 'required' => true, 'maxlength' => 160]) ?>
      <div class="field">
        <label class="field__label" for="modal_class_id">Class</label>
        <select class="input" id="modal_class_id" name="class_id" required>
          <?php foreach ($classes as $c):
              $cOptLabel = ($c['course_code'] ? $c['course_code'] . ' · ' . $c['name'] : $c['name'])
                  . ($c['section'] ? ' (' . $c['section'] . ')' : '')
                  . ($isAdmin && !empty($c['owner_name']) ? ' · ' . $c['owner_name'] : '');
          ?>
            <option value="<?= (int) $c['id'] ?>"<?= (string) $c['id'] === $classId ? ' selected' : '' ?>><?= e($cOptLabel) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="modal-actions">
        <button class="btn btn--pill" type="button" data-close-modal>Cancel</button>
        <button class="btn btn--primary btn--pill" type="submit"<?= empty($classes) ? ' disabled' : '' ?>>Create draft</button>
      </div>
    </form>
  </div>
</div>

<script src="/assets/js/quizzes.js" defer></script>
<?php teacher_end();
