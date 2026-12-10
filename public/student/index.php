<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/helpers/layout.php';

$user = require_role('student');
$joinError = '';
$joinValue = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $joinValue = post_str('join_code');
    if (mb_strlen($joinValue) > 12) {
        $joinError = 'That code is too long. Check it with your teacher.';
    } elseif ($joinValue === '') {
        $joinError = 'Enter the class code from your teacher.';
    } else {
        $result = EnrollmentService::tryJoin((int) $user['id'], $joinValue);
        if ($result === 'joined') {
            flash_set('You have joined your class.');
            redirect('/student/index.php');
        }
        $joinError = $result === 'limited'
            ? 'Too many wrong codes. Wait 15 minutes, then try again, or ask your teacher.'
            : 'That code did not work. Check it with your teacher.';
    }
}

$home = AttemptService::homeForStudent((int) $user['id']);

$priorityItem = null;
foreach ($home as $group) {
    $cls = $group['class'];
    foreach ($group['quizzes'] as $qz) {
        if ($qz['running_id'] !== null) {
            if ($priorityItem === null || $priorityItem['kind'] !== 'running') {
                $priorityItem = ['kind' => 'running', 'class' => $cls, 'quiz' => $qz];
            }
        } elseif ($qz['phase'] !== 'scheduled' && $qz['can_start']) {
            if ($priorityItem === null) {
                $priorityItem = ['kind' => 'open', 'class' => $cls, 'quiz' => $qz];
            }
        }
    }
}

student_start('Classes & quizzes', '', false, ['/assets/css/student.css']);
?>

<?php if (!$home): ?>
  <section class="join-card" id="join-class" aria-labelledby="join-first-title" style="margin-top:0">
    <div class="join-card__grid">
      <div>
        <h2 id="join-first-title">Join your first class</h2>
        <p class="join-card__sub">Enter the 6-character class code from your teacher to view scheduled quizzes.</p>
        <form method="post" action="/student/index.php#join-class">
          <?= csrf_field() ?>
          <?= field('join_code', 'Class code', 'text', [
              'value' => $joinValue,
              'error' => $joinError,
              'placeholder' => 'e.g. NET-482',
              'hint' => 'Letters and numbers (hyphens optional).',
              'maxlength' => 12,
              'required' => true,
              'nocaps' => true,
          ]) ?>
          <button class="btn btn--primary" type="submit">Join class</button>
        </form>
      </div>
      <div class="join-help-well">
        <strong>Don't have a class code yet?</strong>
        Your teacher shares it in class or can enroll your username (<code><?= e((string) ($user['username'] ?? '')) ?></code>) directly from their roster.
      </div>
    </div>
  </section>

<?php else: ?>

  <?php if ($priorityItem !== null):
      $pc = $priorityItem['class'];
      $pq = $priorityItem['quiz'];
      $pCode = trim(($pc['course_code'] ?? '') . (($pc['section'] ?? '') !== '' ? ' · Section ' . $pc['section'] : ''), ' ·');
      $pClassPill = ($pCode !== '' ? $pCode . ' · ' : '') . $pc['name'];
      $isRunning = $priorityItem['kind'] === 'running';
  ?>
    <section class="priority-quiz<?= $isRunning ? ' priority-quiz--running' : '' ?>" aria-labelledby="priority-quiz-title">
      <div>
        <div class="priority-quiz__eyebrow"><?= $isRunning ? 'In progress · Timer running' : 'Open now' ?></div>
        <div class="priority-quiz__class-pill"><?= e($pClassPill) ?></div>
        <div class="priority-quiz__head">
          <h2 id="priority-quiz-title"><?= e($pq['title']) ?></h2>
          <?= $isRunning ? status_mark('attention', 'In progress') : status_mark('active', 'Open') ?>
        </div>
        <p class="priority-quiz__meta">
          <?php if ($isRunning): ?>
            Deadline <?= e(friendly_manila($pq['running_deadline'])) ?> · Saved responses are ready to resume.
          <?php else: ?>
            Closes <?= e(friendly_manila($pq['closes_at'])) ?>
            <?= $pq['duration_min'] !== null ? ' · ' . (int) $pq['duration_min'] . ' min duration' : '' ?>
          <?php endif; ?>
        </p>
      </div>
      <a class="btn btn--primary" href="/student/quiz.php?id=<?= (int) $pq['id'] ?>">
        <?= $isRunning ? 'Resume attempt' : 'Open quiz' ?> &rarr;
      </a>
    </section>
  <?php endif; ?>

  <div class="stu-section-bar">
    <h2>Enrolled classes</h2>
    <p class="tz-note">Times shown in Asia/Manila (UTC+8).</p>
  </div>

  <?php foreach ($home as $group):
      $c = $group['class'];
      $codeBadge = implode(' · ', array_filter([
          (string) ($c['course_code'] ?? ''),
          ($c['section'] ?? '') !== '' ? 'Section ' . $c['section'] : '',
      ]));
      $quizTotalForClass = count($group['quizzes']);
  ?>
    <section class="h-class" aria-label="<?= e($c['name']) ?>">
      <div class="class-banner">
        <div class="class-banner__main">
          <div class="class-banner__badges">
            <?php if ($codeBadge !== ''): ?>
              <span class="class-code-pill"><?= e($codeBadge) ?></span>
            <?php endif; ?>
            <span class="class-teacher-pill"><?= e((string) $c['owner_name']) ?></span>
          </div>
          <h3 class="class-banner__title"><?= e($c['name']) ?></h3>
        </div>
        <span class="class-banner__count">
          <?= $quizTotalForClass === 0 ? '0 quizzes' : ($quizTotalForClass . ' quiz' . ($quizTotalForClass === 1 ? '' : 'zes')) ?>
        </span>
      </div>

      <?php if (!$group['quizzes']): ?>
        <p class="h-none">No published quizzes in <?= e($c['name']) ?> yet.</p>
      <?php else: ?>
        <ul class="well-list">
          <?php foreach ($group['quizzes'] as $q):
              $max = (int) $q['max_attempts'];
              if ($q['running_id'] !== null) {
                  $mark = status_mark('attention', 'In progress');
                  $meta = 'Deadline ' . friendly_manila($q['running_deadline']);
                  $btn  = '<a class="btn btn--primary btn--sm" href="/student/quiz.php?id=' . (int) $q['id'] . '">Resume &rarr;</a>';
              } elseif ($q['phase'] === 'scheduled') {
                  $mark = status_mark('scheduled', 'Scheduled');
                  $meta = 'Opens ' . friendly_manila($q['opens_at']) . ' · Closes ' . friendly_manila($q['closes_at']);
                  $btn  = '<a class="btn btn--sm btn--quiet" href="/student/quiz.php?id=' . (int) $q['id'] . '">Details</a>';
              } elseif ($q['can_start']) {
                  $mark = status_mark('active', 'Open');
                  $triesLeft = max(0, $max - (int) $q['attempts_used']);
                  $triesPhrase = $max === 1 ? '1 attempt' : ($triesLeft . ' of ' . $max . ' attempts left');
                  $meta = 'Closes ' . friendly_manila($q['closes_at'])
                        . ($q['duration_min'] !== null ? ' · ' . (int) $q['duration_min'] . ' min' : '')
                        . ' · ' . $triesPhrase;
                  $btn  = '<a class="btn btn--primary btn--sm" href="/student/quiz.php?id=' . (int) $q['id'] . '">Start quiz &rarr;</a>';
              } else {
                  $mark = status_mark('complete', 'Submitted');
                  $meta = $max === 1 ? 'Completed' : ('All ' . $max . ' attempts used');
                  $btn  = $q['last_completed_id'] !== null
                      ? '<a class="btn btn--sm" href="/student/receipt.php?id=' . (int) $q['last_completed_id'] . '">Receipt &amp; score</a>'
                      : '';
              }
          ?>
            <li class="well-row">
              <div class="well-row__main">
                <div class="well-row__top">
                  <span class="well-row__title"><?= e($q['title']) ?></span>
                  <?= $mark ?>
                </div>
                <div class="well-row__meta"><?= e($meta) ?></div>
              </div>
              <?php if ($btn !== ''): ?>
                <div class="well-row__actions"><?= $btn ?></div>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>

  <section class="join-card" id="join-class" aria-labelledby="join-more-title">
    <div class="join-card__grid">
      <div>
        <h2 id="join-more-title">Join another class</h2>
        <p class="join-card__sub">Enter a join code from another instructor to add their course.</p>
        <form method="post" action="/student/index.php#join-class">
          <?= csrf_field() ?>
          <?= field('join_code', 'Class code', 'text', [
              'value' => $joinValue,
              'error' => $joinError,
              'placeholder' => 'e.g. DB-204',
              'hint' => '6-character code (hyphens optional).',
              'maxlength' => 12,
              'required' => true,
              'nocaps' => true,
          ]) ?>
          <button class="btn" type="submit">Join class</button>
        </form>
      </div>
      <div class="join-help-well">
        <strong>Missing a class?</strong>
        Confirm the code with your instructor, or ask them to enroll <code>@<?= e((string) ($user['username'] ?? '')) ?></code> directly from their class roster.
      </div>
    </div>
  </section>
<?php endif; ?>

<?php student_end();
