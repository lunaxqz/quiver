# QUIVER: Classroom Quiz Management System
Development guide v3 · portfolio edition · PHP · MySQL/MariaDB · HTML · CSS · vanilla JavaScript

---

## 0. What this revision changes
v2 is strong on security and on the attempt engine. Four things held it back: the scope was larger than one student can finish well, a few rules contradicted each other, the visual identity was a list of tokens rather than a point of view, and nothing said how to turn the finished system into a portfolio piece. This version keeps what worked and changes the rest.

| # | Change | Why |
|---|---|---|
| 1 | Scope split into Core, Signature and Stretch, with a cut order and a 12-week plan | A finished, deep system impresses more than a wide, half-working one. |
| 2 | `expired` removed as an attempt status; `submit_reason` added | A timeout is normal, not a failure. v2 finalized timeouts to `submitted` anyway, so `expired` was unreachable, yet it was drawn in red. |
| 3 | A sweep finalizes overdue attempts whenever a teacher-side page loads, stamping `submitted_at = deadline_at` | Pure lazy finalization leaves abandoned attempts ungraded and invisible until the student returns. |
| 4 | 15-second grace window on the final save; revision counter on responses | Latency at the deadline shouldn't cost answers, and a retried old save must never overwrite a newer one. |
| 5 | Heartbeat on every autosave call; "Stuck" renamed "Disconnected" | A student reading a long passage hasn't autosaved but isn't in trouble. Silence from the connection is the real signal. |
| 6 | Questions are copied when added to a draft and frozen when published | One code path instead of a bulk copy at publish time; drafts are self-contained. |
| 7 | Quiz phase (scheduled / open / closed) is derived, not stored | A stored phase needs a cron job to flip it. v2 wanted no cron. |
| 8 | Two release timestamps: `score_released_at`, `review_released_at` | v2 released scores and answers separately but had one `released_at` column. |
| 9 | `grade_events` table | v2 required undo and traceability but stored only the latest grade. |
| 10 | Status ring gains a glyph and a visible label | Four of v2's six states were solid rings differing only by color, and hover labels don't exist on touch screens. |
| 11 | Backward-navigation setting postponed | The browser alone can't enforce it honestly, and it conflicts with loading the quiz up front for offline resilience. |
| 12 | A defined visual identity: "color means state" | See §9. |
| 13 | Gaps filled: student sign-up, password reset, Live view, safe CSV export, demo seed, portfolio packaging | v2 assumed these without specifying them. |

**Naming:** The master brief calls the product "Classroom". We use **QUIVER**. It is distinctive, and "Classroom" collides with Google Classroom in any portfolio search.

---

## 1. Overview
QUIVER runs classroom quizzes end to end: classes and enrollment, a reusable question bank, scheduled quizzes, timed attempts, grading, and controlled release of results.

### Three principles shape every decision:
1. **The server decides; the browser assists.** JavaScript can show a countdown or hide a button. PHP enforces deadlines, ownership, scoring and visibility. A student must never be able to award themselves points by editing JavaScript.
2. **Honest feedback.** The interface never says saved, submitted or graded until the server has confirmed it.
3. **Boring where it must be correct, crafted where attention goes.** Authentication, SQL, CSRF and snapshots stay conventional. Design effort goes to three places: the Today rail, the grading flow, and the student quiz screen.

### Roles & Permissions:
| Role | Can | Cannot |
|---|---|---|
| **Administrator** | Create teacher accounts, reset passwords, manage class records, settings, backups | See student answers or grades by default |
| **Teacher** | Run their own classes, build banks and quizzes, grade, release results, view reports | See another teacher's classes or quizzes |
| **Student** | Join classes, take open quizzes, see released results | See anyone else's attempts |

---

## 2. Scope

| Tier | Contents | Rule |
|---|---|---|
| **Core** | Authentication and roles · Classes, join codes, enrollment · Question bank (single, true/false, multi-select, short answer, essay) · Quiz builder with publish and freeze · Attempt engine · Auto and manual grading, result release · Reports with CSV export | Built and tested first. This is the system. |
| **Signature** | Student quiz screen (§9.5) · Grading triage stack (§9.4) · Today rail and Live view (§9.3) | These make it portfolio-worthy. Start only after Core passes the security and snapshot items of the checklist. |
| **Stretch** | Randomized order, question pools, spreadsheet import, item analysis, notifications, images, rubrics, dark mode, backward-navigation control, an "update this question from the bank" prompt | Only after a pilot. |

**Cut order if time runs short:** Live view → the two lowest Today items (Opens soon, Incomplete drafts) → the whole-paper grading toggle.  
**Never cut:** the server-owned timer, idempotent submit, snapshots, and the authorization checks.

**Deliberately excluded:** webcam/device surveillance, gamification (XP/streaks), decorative non-actionable charts.

---

## 3. Decisions

- **Teacher accounts:** Created by an administrator. No self-registration.
- **Student accounts:** Students self-register (username, password, email optional), then join a class with its code. Teachers can also add an existing student by username.
- **Password reset:** An administrator or class teacher issues a temporary password; student forced to change at next login.
- **Join codes:** 6–8 characters from an unambiguous alphabet (no 0/O/1/I). Regenerable/disableable. Failed joins rate-limited.
- **Attempts:** Per quiz, default one. Retakes: highest score counts unless teacher selects latest (`score_policy`).
- **Deadline:** The earlier of `started_at + duration` and `closes_at`. The start screen states the exact end time before student begins.
- **Timeout:** At deadline, attempt is auto-submitted with saved answers (`submit_reason = 'timeout'`). 15-second grace window on final save.
- **Objective grading:** Single-select and true/false are automatic. Multi-select gives full credit only for an exact match.
- **Written answers:** Short answer and essay are teacher-graded. Blank written answers are auto-zeroed.
- **Partial credit:** None automatic. Teachers can override any points; every change is recorded.
- **Result release:** Per quiz: manual (default), on submission (if auto-graded), or scheduled. Scores and review released independently.
- **Visibility:** Students see only their own attempts.
- **Published content:** Frozen. To edit a published quiz, duplicate as new version.
- **Deletion:** Academic records are archived (`archived_at`), never cascade-deleted.
- **Stack:** PHP, vanilla JS, MySQL/MariaDB (InnoDB), HTTPS.

### Lifecycles
- **Quiz:** `draft` → `published` → `archived`. Phase (derived via `quiz_phase()`): `scheduled`, `open`, `closed`.
- **Attempt:** `in_progress` → `submitted` → `graded`, plus `voided`. `submit_reason`: `student`, `timeout`, `teacher`.
- **Release:** Two timestamps (`score_released_at`, `review_released_at`).

---

## 4. Architecture

```
quiver/
├── public/                 # the only web-accessible folder
│   ├── index.php, login.php, logout.php
│   ├── teacher/  student/  admin/
│   ├── api/                # JSON: autosave, submit, grade, today, live
│   └── assets/{css,js,img}/
├── app/
│   ├── bootstrap.php       # UTC, error policy, session, PDO, helpers
│   ├── core/               # auth, csrf, validation, http (json_out, e())
│   ├── services/           # AttemptService, GradingService, QuizService, TodayService
│   ├── rules/              # pure functions, no DB: quiz_phase, score_multi, rank_today
│   └── views/
├── database/{migrations,seed}/
├── tests/                  # PHPUnit for rules/, plus authz and concurrency scripts
├── storage/logs/
└── .env                    # never committed, never public
```

**Layering rule:** Pages call services. Services own SQL and business logic. Views never run queries. Pure functions live in `rules/` with no database access.

---

## 5. Database Schema & Key SQL

### Tables
- `users`: Username, password hash, role (`admin`, `teacher`, `student`), status, `must_change_password`.
- `classes`: Name, subject, section, teacher, join code, `code_enabled`, `archived_at`.
- `class_memberships`: (class_id, student_id) unique link.
- `questions`, `question_options`: Question bank.
- `quizzes`: Title, class_id, instructions, status, `opens_at`, `closes_at`, `duration_min`, `max_attempts`, etc.
- `quiz_questions`, `quiz_question_options`: Frozen quiz copy.
- `quiz_attempts`: Attempt record with deadlines, status, timestamps, scores.
- `responses`, `response_options`: Saved student answers, revisions, points.
- `grade_events`: Append-only history of every grade adjustment.
- `login_attempts`: Rate limiting.

```sql
CREATE TABLE quiz_questions (
  id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id            INT UNSIGNED NOT NULL,
  source_question_id INT UNSIGNED NULL,   -- provenance only; never read for grading
  position           SMALLINT UNSIGNED NOT NULL,
  type               ENUM('single','true_false','multi','short','essay') NOT NULL,
  prompt             TEXT NOT NULL,
  points             DECIMAL(5,2) NOT NULL,
  rubric             TEXT NULL,           -- teacher-only; shown while grading
  UNIQUE KEY uq_position (quiz_id, position),
  FOREIGN KEY (quiz_id) REFERENCES quizzes(id)
) ENGINE=InnoDB;

CREATE TABLE quiz_attempts (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id            INT UNSIGNED NOT NULL,
  student_id         INT UNSIGNED NOT NULL,
  attempt_no         TINYINT UNSIGNED NOT NULL,
  status             ENUM('in_progress','submitted','graded','voided') NOT NULL DEFAULT 'in_progress',
  submit_reason      ENUM('student','timeout','teacher') NULL,
  started_at         DATETIME NOT NULL,
  deadline_at        DATETIME NOT NULL,
  last_seen_at       DATETIME NULL,       -- heartbeat: every autosave call updates it
  submitted_at       DATETIME NULL,
  score              DECIMAL(6,2) NULL,   -- derived
  score_released_at  DATETIME NULL,
  review_released_at DATETIME NULL,       -- answers, keys, feedback
  UNIQUE KEY uq_attempt (quiz_id, student_id, attempt_no),
  KEY idx_status_deadline (status, deadline_at),
  KEY idx_student (student_id),
  FOREIGN KEY (quiz_id)    REFERENCES quizzes(id),
  FOREIGN KEY (student_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE responses (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  attempt_id       BIGINT UNSIGNED NOT NULL,
  quiz_question_id INT UNSIGNED NOT NULL,
  answer_text      TEXT NULL,
  revision         INT UNSIGNED NOT NULL DEFAULT 0,  -- client counter; stale saves are ignored
  auto_points      DECIMAL(5,2) NULL,                -- what the machine computed
  points_awarded   DECIMAL(5,2) NULL,                -- final; differs from auto_points after an override
  feedback         TEXT NULL,
  graded_by        INT UNSIGNED NULL,
  graded_at        DATETIME NULL,
  UNIQUE KEY uq_response (attempt_id, quiz_question_id),
  FOREIGN KEY (attempt_id)       REFERENCES quiz_attempts(id),
  FOREIGN KEY (quiz_question_id) REFERENCES quiz_questions(id)
) ENGINE=InnoDB;

CREATE TABLE grade_events (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  response_id BIGINT UNSIGNED NOT NULL,
  points      DECIMAL(5,2) NOT NULL,
  feedback    TEXT NULL,
  graded_by   INT UNSIGNED NOT NULL,
  created_at  DATETIME NOT NULL,
  KEY idx_response (response_id),
  FOREIGN KEY (response_id) REFERENCES responses(id)
) ENGINE=InnoDB;
```

---

## 6. The Attempt Engine

### 6.1 Starting an Attempt
Idempotent within a transaction. Checks class membership, quiz open status, attempt limits. Resumes if `in_progress` exists, else inserts `attempt_no = max + 1`. Client receives all questions and options (never correct keys).

### 6.2 Server-Owned Timer
```php
$deadline = min(
    $startedAt->modify('+' . $durationSeconds . ' seconds'),
    $quizClosesAt
);
```
Server recomputes remaining time on every request. Client displays via `performance.now()` monotonic delta and resyncs on every response.
Store UTC everywhere. Run `SET time_zone = '+00:00'` and `date_default_timezone_set('UTC')`. Convert to Asia/Manila only in views.

### 6.3 Autosave
- Client tracks `revision` per answer; retries with exponential backoff (1s, 2s, 4s... max 15s) and 20s heartbeat. Answers mirrored in `sessionStorage`.
- Server locks the attempt row with `SELECT ... FOR UPDATE`, checks status & 15-second grace window, verifies questions belong to quiz, ignores stale `revision <= stored`, saves updates, and touches `last_seen_at`.

### 6.4 Submit and Finalize
Idempotent submit:
```php
public function finalize(array $a, string $reason, ?DateTimeImmutable $at = null): void {
    $this->grading->scoreObjective($a['id']);
    $this->grading->zeroBlankWritten($a['id']);
    $status = $this->grading->hasUngradedWritten($a['id']) ? 'submitted' : 'graded';
    $this->pdo->prepare(
        "UPDATE quiz_attempts SET status = ?, submit_reason = ?, submitted_at = ? 
         WHERE id = ? AND status = 'in_progress'"
    )->execute([$status, $reason, ($at ?? utc_now())->format('Y-m-d H:i:s'), $a['id']]);
    $this->grading->recomputeScore($a['id']);
    $this->release->applyOnSubmit($a['id']);
}
```

### 6.5 Overdue Sweep
`AttemptService::finalizeOverdue($quizId)`: sweeps attempts with `status = 'in_progress' AND deadline_at < UTC_TIMESTAMP() - INTERVAL 15 SECOND`. Sets `submitted_at = deadline_at`.

### 6.6 No Answer Leakage
Student queries use explicit column lists, never `SELECT *`, never emitting `is_correct` or `rubric`.

---

## 7. Security

- **Passwords:** `password_hash()` and `password_verify()`. Force change on temporary password.
- **SQL Injection:** Strict PDO prepared statements with `ATTR_EMULATE_PREPARES => false`.
- **Authorization:** Checked on every endpoint. Lookups include ownership clause. Return 404 (not 403) for resources users shouldn't know exist.
- **XSS:** Helper `e()` around `htmlspecialchars()`. Vanilla JS uses `textContent`.
- **CSRF:** Per-session token on every mutating request (`POST` only, header or hidden input).
- **Sessions:** Strict mode, HTTPS, HttpOnly, SameSite=Lax, 30m idle timeout.
- **Rate limiting:** 5 failed logins / joins per 15 min per username/IP.
- **CSV export security:** Neutralize formula injection (`=`, `+`, `-`, `@` prefixed with `'`). UTF-8 BOM.
- **Headers:** Content Security Policy, X-Content-Type-Options: nosniff, frame-ancestors: 'none'.

---

## 8. Privacy and Student Data (DPA 2012)
- Purpose limitation & transparency notice on sign-up page.
- No public individual rankings.
- Retention & archival policies.

---

## 9. Interface Specification

### 9.1 Visual Identity
- **Color means state.** Warm paper (`#FAF9F6`) and ink (`#1B1A17`).
- **Typography:** Source Serif 4 for prompts/reading, Inter for UI. Tabular numerals.
- **Rules, not cards.** Hairline borders (`#E4E1DA`), no nested cards, 6px controls, 10px surfaces.

```css
:root {
  --paper:#FAF9F6; --surface:#FFFFFF; --ink:#1B1A17; --ink-2:#5B5851; --ink-3:#77736A; --line:#E4E1DA;
  --neutral:#77736A; --active:#2A5BD7; --attention:#B45309; --complete:#1F7A4D; --problem:#B3261E;
  --font-ui:'Inter', system-ui, sans-serif;
  --font-read:'Source Serif 4', Georgia, serif;
  --s1:4px; --s2:8px; --s3:12px; --s4:16px; --s5:24px; --s6:40px;
  --r-control:6px; --r-surface:10px;
  --t-sm:13px; --t-base:15px; --t-lg:18px; --t-xl:24px;
}
```

### 9.2 Status Language
- Ring styles: Solid, dashed, double.
- Glyphs: dot (`●`), exclamation (`!`), check (`✓`), cross (`×`).
- Helper: `status_mark($state, $label)`.

### 9.3 Today Rail & Live View
- Ranked strip: Closing soon, Disconnected, Needs grading, Ready to release, Opens soon, Incomplete drafts.
- Polls 45s for rail, 15s for live view.

### 9.4 Keyboard-Driven Grading Stack
- Single response card view across students. Blind mode default.
- Shortcuts: arrows, j/k, f (full), h (half), 0, p (points), n (feedback), u (undo).
