<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/helpers/layout.php';

$user = require_role('admin');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $action = post_str('action');
    $class  = ClassService::findOwned((int) post_str('class_id'), $user);
    if ($class === null) {
        abort_404();
    }
    $cid = (int) $class['id'];

    if ($action === 'archive') {
        try {
            ClassService::archive($cid);
            flash_set('Class archived. Its records are kept.');
        } catch (DomainException $e) {
            flash_set($e->getMessage(), 'error');
        }
    } elseif ($action === 'unarchive') {
        ClassService::unarchive($cid);
        flash_set('Class restored to active status.');
    } elseif ($action === 'delete') {
        try {
            ClassService::delete($cid);
            flash_set('Class permanently deleted.');
        } catch (DomainException $e) {
            flash_set($e->getMessage(), 'error');
        }
    }
    redirect('/admin/classes.php');
}

$q     = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$state = isset($_GET['state']) && is_string($_GET['state']) ? $_GET['state'] : '';

$allMatching = ClassService::adminList($q, null);
$classes = array_values(array_filter($allMatching, static function (array $c) use ($state): bool {
    if ($state === 'active') {
        return ($c['archived_at'] ?? null) === null;
    }
    if ($state === 'archived') {
        return ($c['archived_at'] ?? null) !== null;
    }
    return true;
}));

teacher_start(
    'Class directory',
    'classes',
    'admin',
    ['/assets/css/classes.css'],
    'Review, archive, restore, or delete classes across the school. Open any class to manage its roster, join code, or quizzes.',
    '<div class="btn-row"><a class="btn" href="/teacher/classes.php">Class workspace</a><a class="btn btn--primary" href="/teacher/classes.php#create-title">+ Create class</a></div>'
);
?>

<section class="panel" aria-labelledby="all-classes-heading">
  <div class="panel__head-row">
    <h2 id="all-classes-heading">School classes</h2>
    <span class="muted-sm"><?= count($classes) ?> shown</span>
  </div>

  <form class="filters filters--labeled" method="get" action="/admin/classes.php" role="search">
    <div class="filters__field filters__field--grow">
      <label class="filters__label" for="q">Search classes</label>
      <input class="input" id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Code, section, class name, or teacher" maxlength="60">
    </div>
    <div class="filters__field">
      <label class="filters__label" for="state">Record state</label>
      <select class="select" id="state" name="state" data-autosubmit>
        <option value="">All records</option>
        <option value="active"<?= $state === 'active' ? ' selected' : '' ?>>Active only</option>
        <option value="archived"<?= $state === 'archived' ? ' selected' : '' ?>>Archived only</option>
      </select>
    </div>
    <button class="btn" type="submit">Filter</button>
    <?php if ($q !== '' || $state !== ''): ?>
      <a class="btn btn--quiet" href="/admin/classes.php">Reset</a>
    <?php endif; ?>
  </form>

  <?php if (!$classes): ?>
    <?= state_empty(
        $q !== '' || $state !== '' ? 'No matching classes' : 'No classes yet',
        $q !== '' || $state !== '' ? 'Try clearing the search query or record state filter.' : 'Create a class in the workspace or wait for teachers to create one.',
        $q !== '' || $state !== '' ? 'Show all classes' : '+ Create class',
        $q !== '' || $state !== '' ? '/admin/classes.php' : '/teacher/classes.php#create-title'
    ) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="dir-table">
        <thead>
          <tr>
            <th scope="col">Class</th>
            <th scope="col">Term</th>
            <th scope="col">Owner</th>
            <th scope="col">Enrolled</th>
            <th scope="col">Join code</th>
            <th scope="col">Status</th>
            <th scope="col" class="col-right">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($classes as $c):
              $cid  = (int) $c['id'];
              $open = $c['archived_at'] === null;
              $codeLabel = implode(' · ', array_filter([
                  (string) ($c['course_code'] ?? ''),
                  ($c['section'] ?? '') !== '' ? 'Section ' . $c['section'] : '',
              ]));
              $stuCount = (int) ($c['student_count'] ?? 0);
          ?>
            <tr>
              <td>
                <a class="cell-primary" href="/teacher/classes.php?id=<?= $cid ?>"><?= e($c['name']) ?></a>
                <?php if ($codeLabel !== ''): ?>
                  <span class="cell-mono"><?= e($codeLabel) ?></span>
                <?php endif; ?>
              </td>
              <td><span class="muted-sm"><?= e((string) ($c['school_year'] ?? '—')) ?></span></td>
              <td><?= e((string) $c['owner_name']) ?></td>
              <td><?= $stuCount ?></td>
              <td>
                <?php if (!$open): ?>
                  <span class="muted-sm">Closed</span>
                <?php elseif ((int) ($c['code_enabled'] ?? 0) === 1): ?>
                  <span class="cell-mono"><?= e(ClassService::formatCode((string) ($c['join_code'] ?? ''))) ?></span>
                <?php else: ?>
                  <span class="muted-sm">Disabled</span>
                <?php endif; ?>
              </td>
              <td>
                <?= $open ? status_mark('complete', 'Active') : status_mark('neutral', 'Archived') ?>
              </td>
              <td class="col-right">
                <div class="row-actions-inline">
                  <a class="row-action-link" href="/teacher/classes.php?id=<?= $cid ?>">Manage</a>
                  <?php if ($open): ?>
                    <form class="inline-form" method="post" action="/admin/classes.php" data-confirm="Archive <?= e($c['name']) ?>? Enrollment closes immediately while all student quiz records are retained.">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="archive">
                      <input type="hidden" name="class_id" value="<?= $cid ?>">
                      <button class="row-action-link row-action-link--muted" type="submit">Archive</button>
                    </form>
                  <?php else: ?>
                    <form class="inline-form" method="post" action="/admin/classes.php">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="unarchive">
                      <input type="hidden" name="class_id" value="<?= $cid ?>">
                      <button class="row-action-link row-action-link--muted" type="submit">Restore</button>
                    </form>
                  <?php endif; ?>
                  <form class="inline-form" method="post" action="/admin/classes.php" data-confirm="Permanently delete <?= e($c['name']) ?> and all of its quizzes, attempts, and enrollments? This cannot be undone.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="class_id" value="<?= $cid ?>">
                    <button class="row-action-link row-action-link--muted row-action-link--danger" type="submit">Delete</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php teacher_end();
