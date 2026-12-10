<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/helpers/layout.php';

$user      = require_role('teacher', 'admin');
$teacherId = (int) $user['id'];
$isAdmin   = ($user['role'] ?? '') === 'admin';
AttemptService::finalizeOverdue(null, $isAdmin ? null : $teacherId);
$self      = '/teacher/classes.php';

/** Build a link back to this page keeping the current class, search and page. */
function cls_url(array $params): string
{
    $params = array_filter($params, static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return '/teacher/classes.php' . ($params ? '?' . http_build_query($params) : '');
}

$ownerOptions = $isAdmin ? AccountService::activeTeachersAndAdmins() : [];
$ownerIds     = array_map(static fn(array $u): int => (int) $u['id'], $ownerOptions);
$defaultOwner = $ownerIds !== [] ? $ownerIds[0] : $teacherId;

// ------------------------------------------------------------------ actions (POST)
$create = [
    'name'     => '',
    'code'     => '',
    'section'  => '',
    'term'     => ClassService::termOptions()[2] ?? '',
    'owner_id' => $defaultOwner,
    'errors'   => [],
];
$editErrors = [];
$terms      = ClassService::termOptions();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $action  = post_str('action');
    $classId = (int) post_str('class_id');

    if ($action === 'create') {
        $create['name']    = post_str('name');
        $create['code']    = post_str('course_code');
        $create['section'] = post_str('section');
        $create['term']    = post_str('term');
        $ownerForNew       = $teacherId;

        $err = [];
        if ($isAdmin) {
            $postedOwner = (int) post_str('owner_id');
            $create['owner_id'] = $postedOwner;
            if ($postedOwner <= 0 || ($ownerIds !== [] && !in_array($postedOwner, $ownerIds, true))) {
                $err['owner_id'] = 'Choose an active teacher or administrator to own this class.';
            } else {
                $ownerForNew = $postedOwner;
            }
        }

        if ($create['name'] === '' || mb_strlen($create['name']) > 120) {
            $err['name'] = 'Enter a class name (up to 120 characters).';
        }
        if (mb_strlen($create['code']) > 30) {
            $err['course_code'] = 'Use 30 characters or fewer.';
        }
        if (mb_strlen($create['section']) > 60) {
            $err['section'] = 'Use 60 characters or fewer.';
        }
        if (!in_array($create['term'], $terms, true)) {
            $err['term'] = 'Choose a school term from the list.';
        }

        if (!$err) {
            $newId = ClassService::create($ownerForNew, $create['name'], $create['code'], $create['section'], $create['term']);
            flash_set('Class created. Share the join code with students.');
            redirect(cls_url(['id' => $newId]));
        }
        $create['errors'] = $err;
    } else {
        $class = $classId > 0 ? ClassService::findOwned($classId, $user) : null;
        if ($class === null) {
            abort_404();
        }
        $back   = ['id' => $classId, 'q' => post_str('q'), 'rp' => (int) post_str('rp')];
        $isOpen = $class['archived_at'] === null;

        if ($action === 'update_class') {
            $uName    = post_str('edit_name');
            $uCode    = post_str('edit_course_code');
            $uSection = post_str('edit_section');
            $uTerm    = post_str('edit_term');
            $allowedTerms = in_array((string) $class['school_year'], $terms, true)
                ? $terms
                : array_merge([(string) $class['school_year']], $terms);
            $newOwnerId = null;

            if (!$isOpen && !$isAdmin) {
                flash_set('Restore this archived class before editing its details.', 'error');
                redirect(cls_url($back));
            }
            if ($uName === '' || mb_strlen($uName) > 120) {
                $editErrors['edit_name'] = 'Enter a class name (up to 120 characters).';
            }
            if (mb_strlen($uCode) > 30) {
                $editErrors['edit_course_code'] = 'Use 30 characters or fewer.';
            }
            if (mb_strlen($uSection) > 60) {
                $editErrors['edit_section'] = 'Use 60 characters or fewer.';
            }
            if (!in_array($uTerm, $allowedTerms, true)) {
                $editErrors['edit_term'] = 'Choose a valid school term.';
            }
            if ($isAdmin) {
                $postedOwner = (int) post_str('edit_owner_id');
                $currentOwner = (int) $class['teacher_id'];
                if ($postedOwner > 0 && ($postedOwner === $currentOwner || in_array($postedOwner, $ownerIds, true))) {
                    $newOwnerId = $postedOwner;
                } else {
                    $editErrors['edit_owner_id'] = 'Choose a valid class owner.';
                }
            }

            if (!$editErrors) {
                ClassService::update($classId, $uName, $uCode, $uSection, $uTerm, $newOwnerId);
                flash_set('Class details updated.');
                redirect(cls_url($back));
            }
        } elseif ($action === 'unarchive') {
            ClassService::unarchive($classId);
            flash_set('Class restored to active status.');
            redirect(cls_url($back));
        } elseif ($action === 'delete_class') {
            if (!$isAdmin) {
                abort_404();
            }
            try {
                ClassService::delete($classId);
                flash_set('Class permanently deleted.');
                redirect(cls_url([]));
            } catch (DomainException $e) {
                flash_set($e->getMessage(), 'error');
                redirect(cls_url($back));
            }
        } elseif ($isOpen) {
            switch ($action) {
                case 'regen':
                    ClassService::regenerateCode($classId);
                    flash_set('New join code created. The old code no longer works.');
                    break;
                case 'toggle_code':
                    $enable = post_str('enable') === '1';
                    ClassService::setCodeEnabled($classId, $enable);
                    flash_set($enable ? 'Join code enabled.' : 'Join code disabled. Nobody new can join with it.');
                    break;
                case 'add':
                    $u = trim(post_str('username'));
                    $res = $u === '' ? 'empty' : ClassService::addByUsername($classId, $u);
                    flash_set(match ($res) {
                        'added'   => $u . ' was added to the class.',
                        'already' => $u . ' is already in this class.',
                        'empty'   => 'Enter a username to add.',
                        default   => 'No student account has that username.',
                    }, $res === 'added' ? 'notice' : 'error');
                    break;
                case 'remove':
                    ClassService::removeStudent($classId, (int) post_str('student_id'));
                    flash_set('Student removed. Their earlier work is kept.');
                    break;
                case 'reset_pw':
                    $temp = ClassService::issueTemporaryPassword($classId, (int) post_str('student_id'));
                    if ($temp === null) {
                        flash_set('That student is not in this class.', 'error');
                    } else {
                        $_SESSION['temp_pw'] = ['student_id' => (int) post_str('student_id'), 'password' => $temp];
                        flash_set('Temporary password created. It is shown once below.');
                    }
                    break;
                case 'archive':
                    try {
                        ClassService::archive($classId);
                        flash_set('Class archived. Records, attempts and grades are kept.');
                        redirect(cls_url([]));
                    } catch (DomainException $e) {
                        flash_set($e->getMessage(), 'error');
                    }
                    break;
            }
            redirect(cls_url($back));
        } else {
            redirect(cls_url($back));
        }
    }
}

// ------------------------------------------------------------------ page data (GET)
$tempPw = $_SESSION['temp_pw'] ?? null;
unset($_SESSION['temp_pw']);

$totals      = ClassService::totalsForTeacher($teacherId, $isAdmin);
$search      = trim((string) ($_GET['cs'] ?? ''));
$showAll     = isset($_GET['all']);
$incArchived = $isAdmin || isset($_GET['archived']);
$allMatch    = ClassService::listForTeacher($teacherId, $search, null, $isAdmin, $incArchived);
$classes     = $showAll ? $allMatch : array_slice($allMatch, 0, 6);

$selectedId = isset($_GET['id']) ? (int) $_GET['id'] : ($editErrors && isset($classId) ? $classId : 0);
$class = null;
if ($selectedId > 0) {
    $class = ClassService::findOwned($selectedId, $user);
    if ($class === null) {
        abort_404();
    }
} elseif ($allMatch) {
    $class = ClassService::findOwned((int) $allMatch[0]['id'], $user);
}

$subtitle = $totals['classes'] . ($totals['classes'] === 1 ? ' active class' : ' active classes') . ' · '
    . $totals['students'] . ($totals['students'] === 1 ? ' student' : ' students')
    . ($isAdmin ? ' · Managing all school classes.' : ' · Only classes you own appear here.');
$headAction = $isAdmin ? '<a class="btn" href="/admin/classes.php">All classes table &rarr;</a>' : '';

teacher_start('Classes', 'classes', 'teacher', ['/assets/css/classes.css'], $subtitle, $headAction);
?>
<div class="cls-grid">
  <!-- ============ left: classes list + create ============ -->
  <div class="cls-col">
    <section class="card" aria-labelledby="yours">
      <p class="card__eyebrow" id="yours"><?= $isAdmin ? 'School classes' : 'Your classes' ?></p>
      <form method="get" action="<?= e($self) ?>">
        <?php if ($class): ?><input type="hidden" name="id" value="<?= (int) $class['id'] ?>"><?php endif; ?>
        <?php if (isset($_GET['archived'])): ?><input type="hidden" name="archived" value="1"><?php endif; ?>
        <?= field('cs', 'Find a class', 'text', ['value' => $search, 'placeholder' => $isAdmin ? 'Search class, code, or teacher' : 'Search classes', 'maxlength' => 60]) ?>
      </form>
      <?php if (!$classes): ?>
        <?= $search !== '' ? state_empty('No matching classes', 'Try a different name, course code or section.') : state_empty('No classes yet', 'Create a class with the form below.') ?>
      <?php else: ?>
        <ul class="cls-list">
          <?php foreach ($classes as $c):
              $cArch = ($c['archived_at'] ?? null) !== null;
              $subMeta = $c['name'] . ' · ' . (int) $c['student_count'] . ' student' . ((int) $c['student_count'] === 1 ? '' : 's');
              if ($isAdmin && !empty($c['owner_name'])) {
                  $subMeta .= ' · ' . $c['owner_name'];
              }
              if ($cArch) {
                  $subMeta .= ' · Archived';
              }
          ?>
            <li>
              <a class="cls-item" href="<?= e(cls_url(['id' => $c['id'], 'cs' => $search, 'all' => $showAll ? 1 : null, 'archived' => isset($_GET['archived']) ? 1 : null])) ?>"<?= $class && (int) $class['id'] === (int) $c['id'] ? ' aria-current="page"' : '' ?>>
                <strong><?= e(trim(($c['course_code'] ?? '') . ($c['section'] ? ' · Section ' . $c['section'] : ''), ' ·') ?: $c['name']) ?></strong>
                <span><?= e($subMeta) ?></span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <p class="foot-note">
        Showing <?= count($classes) ?> of <?= count($allMatch) ?>
        <?php if ($showAll): ?> · <a href="<?= e(cls_url(['id' => $class['id'] ?? null, 'cs' => $search, 'archived' => isset($_GET['archived']) ? 1 : null])) ?>">Show fewer</a>
        <?php elseif (count($allMatch) > 6): ?> · <a href="<?= e(cls_url(['id' => $class['id'] ?? null, 'cs' => $search, 'all' => 1, 'archived' => isset($_GET['archived']) ? 1 : null])) ?>">View all ↓</a>
        <?php endif; ?>
        <?php if (!$isAdmin): ?>
          · <?php if ($incArchived): ?>
            <a href="<?= e(cls_url(['id' => $class['id'] ?? null, 'cs' => $search])) ?>">Hide archived</a>
          <?php else: ?>
            <a href="<?= e(cls_url(['id' => $class['id'] ?? null, 'cs' => $search, 'archived' => 1])) ?>">Include archived</a>
          <?php endif; ?>
        <?php endif; ?>
      </p>
    </section>

    <section class="card" aria-labelledby="create-title">
      <h2 id="create-title">Create a class</h2>
      <?= error_summary($create['errors']) ?>
      <form method="post" action="<?= e($self) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <?php if ($isAdmin): ?>
          <div class="field">
            <label class="field__label" for="owner_id">Class owner (Teacher)</label>
            <select class="input" id="owner_id" name="owner_id"<?= isset($create['errors']['owner_id']) ? ' aria-invalid="true"' : '' ?>>
              <?php foreach ($ownerOptions as $ou): ?>
                <option value="<?= (int) $ou['id'] ?>"<?= (int) $ou['id'] === (int) $create['owner_id'] ? ' selected' : '' ?>>
                  <?= e($ou['full_name']) ?> (@<?= e($ou['username']) ?><?= $ou['role'] === 'admin' ? ' · Admin' : '' ?>)
                </option>
              <?php endforeach; ?>
            </select>
            <?php if (isset($create['errors']['owner_id'])): ?><p class="field__error"><?= e($create['errors']['owner_id']) ?></p><?php endif; ?>
          </div>
        <?php endif; ?>
        <?= field('name', 'Class name', 'text', ['value' => $create['name'], 'error' => $create['errors']['name'] ?? '', 'required' => true, 'maxlength' => 120, 'placeholder' => 'e.g. Computer Networks']) ?>
        <div class="row2">
          <?= field('course_code', 'Course code', 'text', ['value' => $create['code'], 'error' => $create['errors']['course_code'] ?? '', 'maxlength' => 30, 'placeholder' => 'e.g. IT301']) ?>
          <?= field('section', 'Section', 'text', ['value' => $create['section'], 'error' => $create['errors']['section'] ?? '', 'maxlength' => 60, 'placeholder' => 'e.g. B']) ?>
        </div>
        <div class="field">
          <label class="field__label" for="term">School term</label>
          <select class="input" id="term" name="term"<?= isset($create['errors']['term']) ? ' aria-invalid="true"' : '' ?>>
            <?php foreach ($terms as $t): ?>
              <option value="<?= e($t) ?>"<?= $t === $create['term'] ? ' selected' : '' ?>><?= e($t) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if (isset($create['errors']['term'])): ?><p class="field__error"><?= e($create['errors']['term']) ?></p><?php endif; ?>
        </div>
        <button class="btn btn--primary btn--pill" type="submit">Create class</button>
      </form>
    </section>
  </div>

  <!-- ============ right: the chosen class ============ -->
  <div class="cls-col">
  <?php if ($class === null): ?>
    <section class="card"><?= state_empty('Pick or create a class', 'Class details, join code, roster, and quizzes appear here once a class is selected.') ?></section>
  <?php else:
    $cid          = (int) $class['id'];
    $open         = $class['archived_at'] === null;
    $codeOn       = (int) $class['code_enabled'] === 1;
    $rq           = trim((string) ($_GET['q'] ?? ''));
    $rp           = max(1, (int) ($_GET['rp'] ?? 1));
    $perPage      = 10;
    $rosterTot    = ClassService::rosterCount($cid, $rq);
    $pages        = max(1, (int) ceil($rosterTot / $perPage));
    $rp           = min($rp, $pages);
    $roster       = ClassService::roster($cid, $rq, $rp, $perPage);
    $shown        = count($roster);
    $keep         = '<input type="hidden" name="class_id" value="' . $cid . '"><input type="hidden" name="q" value="' . e($rq) . '"><input type="hidden" name="rp" value="' . $rp . '">';
    $title        = trim(($class['course_code'] ?? '') . ($class['section'] ? ' · Section ' . $class['section'] : ''), ' ·');
    $classQuizzes = ClassService::quizzesForClass($cid);
    $editTerms    = in_array((string) $class['school_year'], $terms, true)
        ? $terms
        : array_merge([(string) $class['school_year']], $terms);
  ?>
    <section class="card" aria-labelledby="class-title">
      <div class="card__row">
        <div>
          <h2 id="class-title"><?= e($class['name']) ?></h2>
          <p class="muted-sm"><?= e(trim($title . ($title !== '' ? ' · ' : '') . $class['school_year'])) ?></p>
        </div>
        <span class="mark" data-state="<?= $open ? 'active' : 'complete' ?>"><span class="mark__ring" aria-hidden="true"></span><span class="mark__label"><?= $open ? 'Active class' : 'Archived' ?></span></span>
      </div>
      <p class="muted-sm">Owner: <?= e($class['owner_name']) ?> · <?= (int) $class['student_count'] ?> enrolled · Created <?= e(to_manila($class['created_at'], 'd M Y')) ?></p>

      <?php if ($open || $isAdmin): ?>
        <details class="cls-edit-details"<?= $editErrors ? ' open' : '' ?>>
          <summary class="cls-edit-summary">Edit class details</summary>
          <div class="cls-edit-body">
            <?= error_summary($editErrors) ?>
            <form method="post" action="<?= e($self) ?>">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="update_class">
              <?= $keep ?>
              <?php if ($isAdmin):
                  $curOwnerId = (int) $class['teacher_id'];
                  $hasCurOwner = in_array($curOwnerId, $ownerIds, true);
              ?>
                <div class="field">
                  <label class="field__label" for="edit_owner_id">Class owner (Teacher)</label>
                  <select class="input" id="edit_owner_id" name="edit_owner_id">
                    <?php if (!$hasCurOwner): ?>
                      <option value="<?= $curOwnerId ?>" selected><?= e($class['owner_name']) ?> (Current)</option>
                    <?php endif; ?>
                    <?php foreach ($ownerOptions as $ou): ?>
                      <option value="<?= (int) $ou['id'] ?>"<?= (int) $ou['id'] === $curOwnerId ? ' selected' : '' ?>>
                        <?= e($ou['full_name']) ?> (@<?= e($ou['username']) ?><?= $ou['role'] === 'admin' ? ' · Admin' : '' ?>)
                      </option>
                    <?php endforeach; ?>
                  </select>
                  <?php if (isset($editErrors['edit_owner_id'])): ?><p class="field__error"><?= e($editErrors['edit_owner_id']) ?></p><?php endif; ?>
                </div>
              <?php endif; ?>
              <?= field('edit_name', 'Class name', 'text', ['value' => (string) $class['name'], 'error' => $editErrors['edit_name'] ?? '', 'required' => true, 'maxlength' => 120]) ?>
              <div class="row2">
                <?= field('edit_course_code', 'Course code', 'text', ['value' => (string) ($class['course_code'] ?? ''), 'error' => $editErrors['edit_course_code'] ?? '', 'maxlength' => 30]) ?>
                <?= field('edit_section', 'Section', 'text', ['value' => (string) ($class['section'] ?? ''), 'error' => $editErrors['edit_section'] ?? '', 'maxlength' => 60]) ?>
              </div>
              <div class="field">
                <label class="field__label" for="edit_term">School term</label>
                <select class="input" id="edit_term" name="edit_term">
                  <?php foreach ($editTerms as $et): ?>
                    <option value="<?= e($et) ?>"<?= $et === (string) $class['school_year'] ? ' selected' : '' ?>><?= e($et) ?></option>
                  <?php endforeach; ?>
                </select>
                <?php if (isset($editErrors['edit_term'])): ?><p class="field__error"><?= e($editErrors['edit_term']) ?></p><?php endif; ?>
              </div>
              <button class="btn btn--primary btn--sm" type="submit">Save class details</button>
            </form>
          </div>
        </details>
      <?php endif; ?>

      <hr class="rule">
      <div class="card__row">
        <div>
          <p class="card__eyebrow">Join code · <?= !$open ? 'closed' : ($codeOn ? 'enabled' : 'disabled') ?></p>
          <div class="join-code<?= $codeOn && $open ? '' : ' join-code--off' ?>"><?= e(ClassService::formatCode($class['join_code'])) ?></div>
        </div>
        <?php if ($open): ?>
        <div class="btn-row">
          <button class="btn btn--sm btn--pill btn--quiet" type="button" data-copy="<?= e(ClassService::formatCode($class['join_code'])) ?>"<?= $codeOn ? '' : ' disabled' ?>>Copy code</button>
          <form method="post" action="<?= e($self) ?>" data-confirm="Make a new code? The old code stops working. Enrolled students keep access.">
            <?= csrf_field() ?><input type="hidden" name="action" value="regen"><?= $keep ?>
            <button class="btn btn--sm btn--pill btn--quiet" type="submit">Regenerate</button>
          </form>
          <form method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="toggle_code"><input type="hidden" name="enable" value="<?= $codeOn ? '0' : '1' ?>"><?= $keep ?>
            <button class="btn btn--sm btn--pill btn--quiet" type="submit"><?= $codeOn ? 'Disable code' : 'Enable code' ?></button>
          </form>
        </div>
        <?php endif; ?>
      </div>
      <p class="foot-note">Regenerating invalidates the old code. Enrolled students keep access.</p>
    </section>

    <section class="card" aria-labelledby="roster-title">
      <h2 id="roster-title">Class roster</h2>
      <?php if ($tempPw !== null): ?>
        <div class="alert alert--notice" role="status">Temporary password: <span class="temp-pw"><?= e($tempPw['password']) ?></span>
          <br>Give it to the student in person. They must choose a new password when they sign in. It will not be shown again.</div>
      <?php endif; ?>
      <div class="roster-tools">
        <form method="get" action="<?= e($self) ?>">
          <input type="hidden" name="id" value="<?= $cid ?>">
          <?= field('q', 'Search roster', 'text', ['value' => $rq, 'placeholder' => 'Name or username', 'maxlength' => 60]) ?>
        </form>
        <?php if ($open): ?>
        <form method="post" action="<?= e($self) ?>">
          <?= csrf_field() ?><input type="hidden" name="action" value="add"><?= $keep ?>
          <?= field('username', 'Add by username', 'text', ['placeholder' => 'e.g. juan.delacruz', 'maxlength' => 30, 'nocaps' => true]) ?>
          <button class="btn btn--primary btn--pill" type="submit">Add</button>
        </form>
        <?php endif; ?>
      </div>

      <?php if ($rosterTot === 0): ?>
        <?= $rq !== ''
            ? state_empty('No students match', 'Check the spelling, or clear the search.', 'Clear search', cls_url(['id' => $cid]))
            : state_empty('No students yet', 'Share the join code, or add a student by username.') ?>
      <?php else: ?>
        <table class="tbl">
          <thead><tr><th scope="col">Student</th><th scope="col">Username</th><th scope="col">Enrolled</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($roster as $s): ?>
            <tr>
              <td><?= e($s['full_name']) ?></td>
              <td><?= e($s['username']) ?></td>
              <td><?= e(to_manila($s['joined_at'], 'd M Y')) ?></td>
              <td class="actions">
                <?php if ($open): ?>
                <form class="inline-form" method="post" action="<?= e($self) ?>" data-confirm="Create a temporary password for <?= e($s['full_name']) ?>? Their current password stops working.">
                  <?= csrf_field() ?><input type="hidden" name="action" value="reset_pw"><input type="hidden" name="student_id" value="<?= (int) $s['id'] ?>"><?= $keep ?>
                  <button class="linklike" type="submit">Reset password</button>
                </form> ·
                <form class="inline-form" method="post" action="<?= e($self) ?>" data-confirm="Remove <?= e($s['full_name']) ?> from this class? Their earlier work is kept.">
                  <?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="student_id" value="<?= (int) $s['id'] ?>"><?= $keep ?>
                  <button class="linklike" type="submit">Remove</button>
                </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <div class="tbl-foot">
          <span><?= $shown ?> of <?= $rosterTot ?> student<?= $rosterTot === 1 ? '' : 's' ?></span>
          <?php if ($rp > 1): ?><a href="<?= e(cls_url(['id' => $cid, 'q' => $rq, 'rp' => $rp - 1])) ?>">‹ Previous</a><?php endif; ?>
          <?php if ($rp < $pages): ?><a href="<?= e(cls_url(['id' => $cid, 'q' => $rq, 'rp' => $rp + 1])) ?>">Next ›</a><?php endif; ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="card" aria-labelledby="quizzes-title">
      <div class="panel__head-row">
        <h2 id="quizzes-title">Class quizzes</h2>
        <a class="btn btn--sm" href="/teacher/quizzes.php?class_id=<?= $cid ?>">Quizzes workspace &rarr;</a>
      </div>
      <?php if (!$classQuizzes): ?>
        <?= state_empty('No quizzes yet', 'Quizzes assigned to this class will appear here.', $open ? 'Go to quizzes' : '', '/teacher/quizzes.php?class_id=' . $cid) ?>
      <?php else: ?>
        <ul class="well-list">
          <?php foreach ($classQuizzes as $cqRow):
              $cqId    = (int) $cqRow['id'];
              $cqPhase = (string) $cqRow['phase'];
              [$mState, $mLabel] = match ($cqPhase) {
                  'open'      => ['active',    'Open now'],
                  'scheduled' => ['attention', 'Scheduled'],
                  'closed'    => ['complete',  'Closed'],
                  'archived'  => ['neutral',   'Archived'],
                  default     => ['neutral',   'Draft'],
              };
          ?>
            <li class="well-row">
              <div class="well-row__main">
                <div class="well-row__top">
                  <a class="well-row__title" href="/teacher/quiz.php?id=<?= $cqId ?>"><?= e($cqRow['title']) ?></a>
                  <?= status_mark($mState, $mLabel) ?>
                </div>
                <div class="well-row__meta">
                  <?= (int) $cqRow['questions_count'] ?> question<?= (int) $cqRow['questions_count'] === 1 ? '' : 's' ?>
                  · <?= e($cqRow['window_formatted']) ?>
                  <?php if ($cqRow['published_at'] !== null): ?>
                    · <?= (int) $cqRow['submitted_count'] ?> submitted
                  <?php endif; ?>
                </div>
              </div>
              <div class="well-row__actions">
                <?php if ($cqPhase === 'open'): ?>
                  <a class="btn btn--sm" href="/teacher/live.php?quiz_id=<?= $cqId ?>">Live view</a>
                <?php endif; ?>
                <?php if ($cqRow['published_at'] !== null): ?>
                  <a class="btn btn--sm" href="/teacher/reports.php?quiz_id=<?= $cqId ?>">Reports</a>
                <?php else: ?>
                  <a class="btn btn--sm" href="/teacher/quiz.php?id=<?= $cqId ?>">Open builder</a>
                <?php endif; ?>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <div class="cls-foot-actions">
      <p class="foot-note">
        <?= $open
            ? 'Archive when the term ends. Enrollment closes; class records, attempts and grades are retained.'
            : 'This class is archived. Restore it to reopen management.' ?>
      </p>
      <div class="cls-foot-actions__btns">
        <?php if ($open): ?>
          <form class="inline-form" method="post" action="<?= e($self) ?>" data-confirm="Archive this class? Joining closes. Records, attempts and grades are kept.">
            <?= csrf_field() ?><input type="hidden" name="action" value="archive"><input type="hidden" name="class_id" value="<?= $cid ?>">
            <button class="btn btn--pill" type="submit">Archive class</button>
          </form>
        <?php else: ?>
          <form class="inline-form" method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="unarchive"><input type="hidden" name="class_id" value="<?= $cid ?>">
            <button class="btn btn--pill" type="submit">Restore class</button>
          </form>
        <?php endif; ?>
        <?php if ($isAdmin): ?>
          <form class="inline-form" method="post" action="<?= e($self) ?>" data-confirm="Permanently delete <?= e($class['name']) ?> and all of its quizzes, attempts, and enrollments? This cannot be undone.">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete_class"><input type="hidden" name="class_id" value="<?= $cid ?>">
            <button class="btn btn--danger btn--pill" type="submit">Delete class</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
  </div>
</div>
<?php teacher_end();
