<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/helpers/layout.php';

$user      = require_role('teacher', 'admin');
$teacherId = (int) $user['id'];
$isAdmin   = ($user['role'] ?? '') === 'admin';

$overview   = TodayService::overviewForTeacher($teacherId, null, 5, $isAdmin);
$todayItems = $overview['today_items'];
$heroItem   = $overview['hero_item'];
$alsoToday  = $overview['also_today'];
$summary    = $overview['summary'];
$thisWeek   = $overview['this_week'];

$todayCount   = count($todayItems);
$classesCount = (int) ($summary['classes_count'] ?? 0);
$studentsCnt  = (int) ($summary['students_count'] ?? 0);
$quizzesCnt   = (int) ($summary['active_quizzes_count'] ?? 0);

if ($classesCount === 0) {
    $subtitle = 'Set up your first class to begin building question banks and scheduling quizzes.';
} elseif ($todayCount === 0) {
    $subtitle = 'Nothing needs you today. Everything else is on track.';
} elseif ($todayCount === 1) {
    $subtitle = 'One thing needs you today. Everything else is on track.';
} else {
    $subtitle = TodayService::numberWord($todayCount, true) . ' things need you today. Everything else is on track.';
}

$formatMmSs = static function (int $seconds): string {
    $sec = max(0, $seconds);
    $m   = intdiv($sec, 60);
    $s   = $sec % 60;
    return sprintf('%02d:%02d', $m, $s);
};

$headerBtn = $classesCount === 0
    ? '<a class="btn btn--primary" href="/teacher/classes.php">+ Create class</a>'
    : '<a class="btn btn--primary" href="/teacher/quizzes.php">+ Create quiz</a>';
if ($isAdmin) {
    $headerBtn = '<div class="btn-row"><a class="btn" href="/admin/index.php">Accounts</a>' . $headerBtn . '</div>';
}

teacher_start(
    $isAdmin ? 'School overview' : 'Teacher overview',
    'overview',
    'teacher',
    ['/assets/css/overview.css'],
    e($subtitle),
    $headerBtn
);
?>

<?php if ($classesCount === 0): ?>
  <section class="onboard-card" aria-labelledby="onboard-heading">
    <div class="onboard-card__head">
      <div>
        <div class="onboard-card__eyebrow">Getting started</div>
        <h2 class="onboard-card__title" id="onboard-heading">Set up your workspace</h2>
        <p class="onboard-card__sub">Create a class first so students can join with a short code and access scheduled quizzes.</p>
      </div>
      <a class="btn btn--primary" href="/teacher/classes.php">Create first class &rarr;</a>
    </div>
    <div class="onboard-steps">
      <a class="onboard-step" href="/teacher/classes.php">
        <span class="onboard-step__num">01</span>
        <span class="onboard-step__title">Create a class</span>
        <span class="onboard-step__desc">Generate a 6-character join code or enroll students by username.</span>
      </a>
      <a class="onboard-step" href="/teacher/bank.php">
        <span class="onboard-step__num">02</span>
        <span class="onboard-step__title">Build question bank</span>
        <span class="onboard-step__desc">Draft reusable multiple-choice, true/false, and written prompts.</span>
      </a>
      <a class="onboard-step" href="/teacher/quizzes.php">
        <span class="onboard-step__num">03</span>
        <span class="onboard-step__title">Publish a quiz</span>
        <span class="onboard-step__desc">Set an open window, server-enforced duration, and release policy.</span>
      </a>
    </div>
  </section>
<?php endif; ?>

<div id="overview-root" data-hero-remaining="<?= $heroItem !== null ? (int) $heroItem['remaining_seconds'] : 0 ?>">

  <!-- 1. Urgent Live Quiz Hero (Inverted Obsidian Surface + Live Student Matrix) -->
  <div id="today-hero-mount"<?= $heroItem === null ? ' hidden' : '' ?>>
    <?php if ($heroItem !== null):
        $cells   = is_array($heroItem['cells'] ?? null) ? $heroItem['cells'] : [];
        $maxShow = 54;
        $shown   = array_slice($cells, 0, $maxShow);
        $extra   = max(0, count($cells) - $maxShow);
    ?>
      <section class="today-hero" aria-label="Quiz closing soon">
        <div class="today-hero__left">
          <div class="today-hero__eyebrow">
            <span class="today-hero__pulse" aria-hidden="true"></span>
            <span>Closing soon</span>
          </div>
          <h2 class="today-hero__headline"><?= e((string) $heroItem['headline']) ?></h2>
          <p class="today-hero__meta"><?= e((string) $heroItem['submeta']) ?></p>
          <a class="today-hero__cta" href="<?= e((string) $heroItem['action_href']) ?>">
            <?= e((string) $heroItem['action_label']) ?>
          </a>
        </div>
        <div class="today-hero__right">
          <div class="today-hero__timer-label">Time remaining</div>
          <div class="today-hero__timer" id="today-hero-timer"><?= e($formatMmSs((int) $heroItem['remaining_seconds'])) ?></div>
          <?php if ($shown !== []): ?>
            <div class="hero-matrix" aria-label="Student submission status">
              <?php foreach ($shown as $cellState):
                  $cellCls = match ((string) $cellState) {
                      'submitted'    => 'hero-cell--submitted',
                      'disconnected' => 'hero-cell--disconnected',
                      default        => 'hero-cell--working',
                  };
              ?>
                <span class="hero-cell <?= $cellCls ?>" aria-hidden="true"></span>
              <?php endforeach; ?>
              <?php if ($extra > 0): ?>
                <span class="hero-cell-more">+<?= $extra ?></span>
              <?php endif; ?>
            </div>
            <p class="today-hero__legend">Solid: submitted · Outlined: working · Dashed: disconnected</p>
          <?php endif; ?>
        </div>
      </section>
    <?php endif; ?>
  </div>

  <!-- 2. Actionable Triage Feed (or Calm Up-to-Date Bar) -->
  <div id="today-list-mount">
    <?php if ($todayCount === 0 && $classesCount > 0): ?>
      <section class="today-calm-card" aria-label="Today status">
        <div class="today-calm-card__left">
          <?= status_mark('complete', 'All clear') ?>
          <span class="today-calm-card__sep" aria-hidden="true">·</span>
          <p class="today-calm-card__sub">All open quizzes, written grading, and score releases are up to date.</p>
        </div>
        <a class="btn btn--sm" href="/teacher/quizzes.php">View quizzes</a>
      </section>
    <?php elseif (!empty($alsoToday)): ?>
      <section class="today-card" aria-label="<?= $heroItem !== null ? 'Also today' : 'Needs attention today' ?>">
        <div class="today-card__head"><?= $heroItem !== null ? 'Also today' : 'Needs attention today' ?></div>
        <ul class="today-list">
          <?php foreach ($alsoToday as $item): ?>
            <li class="today-row" data-today-type="<?= e((string) $item['type']) ?>">
              <div class="today-row__mark">
                <?= status_mark((string) $item['state'], (string) $item['badge_label']) ?>
              </div>
              <div class="today-row__detail"><?= e((string) $item['detail']) ?></div>
              <div class="today-row__action">
                <a class="btn btn--sm" href="<?= e((string) $item['action_href']) ?>"><?= e((string) $item['action_label']) ?></a>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
  </div>

  <!-- 3. Quiet Operational Summary Strip -->
  <?php if ($classesCount > 0): ?>
    <p class="overview-summary-line" id="overview-summary-line">
      <?= $classesCount ?> class<?= $classesCount === 1 ? '' : 'es' ?>
      · <?= $studentsCnt ?> student<?= $studentsCnt === 1 ? '' : 's' ?>
      · <?= $quizzesCnt ?> active quiz<?= $quizzesCnt === 1 ? '' : 'zes' ?>
    </p>
  <?php endif; ?>

  <!-- 4. This Week's Quizzes Table -->
  <?php if (!empty($thisWeek)): ?>
    <section class="week-card" id="this-week-mount" aria-labelledby="this-week-heading">
      <div class="week-card__head">
        <div>
          <h2 id="this-week-heading">This week</h2>
          <p class="week-card__tz">Schedule windows shown in Asia/Manila (UTC+8).</p>
        </div>
        <a class="btn btn--sm" href="/teacher/quizzes.php">All quizzes</a>
      </div>

      <div class="table-wrap">
        <table class="dir-table tbl--week">
          <thead>
            <tr>
              <th scope="col">Quiz</th>
              <th scope="col">Status</th>
              <th scope="col">Window</th>
              <th scope="col">Submitted</th>
              <th scope="col" class="col-right">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($thisWeek as $w):
                $rawLbl = (string) $w['status_label'];
                $actLabel = match ($rawLbl) {
                    'Open'          => 'Live view',
                    'Needs grading' => 'Grade',
                    'Graded'        => 'Release',
                    default         => 'View',
                };
            ?>
              <tr>
                <td>
                  <a class="cell-primary" href="<?= e((string) $w['href']) ?>"><?= e((string) $w['title']) ?></a>
                  <span class="table__sub"><?= e((string) $w['class_meta']) ?></span>
                </td>
                <td><?= status_mark((string) $w['status_state'], $rawLbl) ?></td>
                <td><span class="muted-sm"><?= e((string) $w['window_label']) ?></span></td>
                <td>
                  <div class="week-sub-wrap">
                    <span class="week-sub-count" data-quiz-sub-id="<?= (int) $w['id'] ?>"><?= (int) $w['submitted_count'] ?> / <?= (int) $w['roster_count'] ?></span>
                    <span class="week-bar" aria-hidden="true">
                      <span class="week-bar__fill progress-fill" data-fill-pct="<?= (int) $w['progress_pct'] ?>"></span>
                    </span>
                  </div>
                </td>
                <td class="col-right">
                  <a class="row-action-link" href="<?= e((string) $w['href']) ?>"><?= e($actLabel) ?> &rarr;</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  <?php endif; ?>

</div>

<script src="/assets/js/overview.js" defer></script>
<?php teacher_end();
