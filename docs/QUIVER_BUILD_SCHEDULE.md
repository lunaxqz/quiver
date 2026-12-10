# QUIVER Build Schedule: Nov 1 to Nov 20

Beginner-friendly daily plan, built from the QUIVER Development Guide v3 and your Figma design. Presentation: Saturday, Nov 21.

## Read this first

### The honest picture
You asked for nothing to be cut, so every item in the guide's Core and Signature tiers is back in: drag-and-drop reordering, the whole-paper grading toggle, PHPUnit, per-student time extension, the full Live view and all six Today items. That is roughly three extra days of work. I paid for it by removing the slack days and the old extra buffer, not by cutting scope. Building now finishes on Wednesday, Nov 18. Nov 19 is for security checks, demo data and polish, and Nov 20 is rehearsal. That is a tight but doable plan if you hold the pace.

### What I assumed
About 5 to 6 focused hours on weekdays and 7 to 8 on weekends (up from 3 to 4), a Windows laptop, and that we work together: I write the code and explain it, you paste it in, run it, and test it. If some days can't hold that, tell me which and I will move work around.

### Scope details
Nothing from Core or Signature is cut. The only items not scheduled are the Stretch ones the guide itself says to build after a pilot with real users: randomized order, question pools, spreadsheet import, item analysis, notifications, images, rubrics, dark mode, backward-navigation control and the "update from bank" prompt. If you finish early with every test green, they are your bonus list, in roughly that order.

**Never cut (the guide says an interviewer will probe these):**
- The server-owned timer
- Safe submit (no double submit / idempotent)
- Frozen quiz copies
- Permission checks on every page

---

## Two notes on your files
1. Your guide file ends at section 9.7. It refers to a section 10 (test matrix) and a 12-week plan, but neither is in the file. I built from sections 1 to 9. The tests appear on Days 8, 14 and 18.
2. For Figma, I could read the names and layers of all 15 screens, but my Figma access hit its free-plan limit before I could view the images. Each day names the screen to match. Screenshot that frame and paste it to me and I will match it. The file has two admin screens; I follow the one marked "v2 (default)".

### Which Figma screen belongs to which day
| Figma screen | Day |
|---|---|
| Account access | 4 |
| Administrator accounts and classes (v2) | 5 |
| Teacher classes | 6 |
| Question bank, Question editor | 7 to 8 |
| Teacher quizzes, Quiz builder | 9 to 10 |
| Student quiz start | 11 |
| Student attempt | 12 to 13 |
| Student review and submit, Student receipt and released result | 14, 16 |
| Databases grading | 15 |
| Review release and reports | 16 |
| Teacher overview, Networking live view | 17 (overview), 18 (live view) |

---

## Words you will hear (plain English)
- **PHP** is the language that runs on the server. It decides what each person is allowed to do.
- **Database (MySQL/MariaDB)** is a set of spreadsheet-like tables stored on your computer. Tables point to each other using ID numbers.
- **HTML, CSS, JavaScript**: HTML is the structure of a page, CSS is how it looks, JavaScript is what it does inside the browser.
- **localhost** means your own computer acting as a website, so nothing is public while you build.
- **Migration** is a saved file of instructions that builds your database tables, so you can rebuild them any time.
- **Commit (Git)** is a save point you can return to if something breaks.

---

## The same routine every day (10 minutes)
1. Open XAMPP and click Start next to MySQL. In a terminal inside your `quiver` folder, run:
   ```bash
   php -S localhost:8000 -t public
   ```
   then open `http://localhost:8000`.
2. Say: *"Day N, guide me step by step."* (Add the Figma screenshot if the day lists one).
3. I give you the files. Create/edit them, refresh the browser, and test the "Done when" line.
4. If something breaks, copy the exact error message and the file and paste both. Do not fix by guessing.
5. **End of day: save and push to Git:**
   ```bash
   git add .
   git commit -m "Day N done"
   git push
   ```
   Check that your GitHub repository page shows the new commit.

**One rule:** do not move to the next day until "Done when" works.

---

## Daily Schedule

### Phase 1: Foundation (Nov 1 to 5)

#### Day 1 · Set up your workshop
- **Goal:** a "Hello QUIVER" page opens in your browser from your own computer.
- **Do:**
  - Install XAMPP (gives PHP & database), VS Code, Git, and Composer (installs PHPUnit on Day 8).
  - Create folder `quiver` with subfolders: `public`, `app`, `database`, `tests`, `storage`.
  - Make `public/index.php` print "Hello QUIVER". Start server and verify.
  - Open phpMyAdmin (`http://localhost/phpmyadmin`) and create empty database `quiver` (utf8mb4).
- **Plain words:** The browser asks, PHP builds the page, database remembers. Only `public/` is visible to visitors; everything else stays hidden.
- **Done when:** "Hello QUIVER" shows at `localhost:8000` and the `quiver` database appears in phpMyAdmin.

#### Day 2 · The look and feel
- **Figma:** Primary navigation (teacher) and Student header.
- **Goal:** The paper-and-ink style exists once, and every later page reuses it.
- **Do:**
  - Create `tokens.css` from guide section 9.1 and download Inter and Source Serif 4 as WOFF2 files into assets.
  - Build the two shared page frames: teacher with the left rail, and student with the top header.
  - Build `status_mark()` helper and one static page showing all six states in color and grayscale (section 9.2). Also build empty, loading skeleton, error with retry, and "not found" page (section 9.6).
- **Done when:** The status page shows six states, and in grayscale you can still tell them apart by ring style and symbol.

#### Day 3 · The database
- **Goal:** Every table exists and PHP can talk to the database.
- **Do:**
  - Save section 5 tables as migration files: `users`, `classes`, `class_memberships`, `questions`, `question_options`, `quizzes`, `quiz_questions`, `quiz_question_options`, `quiz_attempts`, `responses`, `response_options`, `grade_events`, `login_attempts`.
  - Write `bootstrap.php`: UTC time, safe PDO connection, error settings, and `e()` helper.
  - Put DB password in `.env` and add `.env` to `.gitignore`.
  - Write `php database/migrate.php` to build all tables in one command.
- **Done when:** phpMyAdmin lists all tables, and a test page prints "Connected" plus current UTC time.

#### Day 4 · Sign-up and login
- **Figma:** Account access.
- **Goal:** People can register, log in, log out, and each role lands in the right place.
- **Do:**
  - Student sign-up (with privacy note), login, logout.
  - Passwords with `password_hash()`, safe session settings, CSRF token helper.
  - Redirect by role. First admin account script. 30-minute inactivity logout and security headers (section 7).
- **Done when:** Register student, log out, log in, and student typing `/teacher/` sees "not found" page.

#### Day 5 · Admin: teacher accounts
- **Figma:** Administrator accounts and classes, v2 (default).
- **Goal:** Administrator can create and manage teachers.
- **Do:**
  - Create teacher accounts, reset password with temporary password (forced change on next login), deactivate accounts. Nothing is ever deleted.
  - Login rate limit: 5 failures per 15 minutes in `login_attempts`.
- **Done when:** Admin creates teacher, teacher logs in with temporary password and must choose new one, and 6th wrong password is blocked.

---

### Phase 2: Classes and questions (Nov 6 to 8)

#### Day 6 · Classes and enrollment
- **Figma:** Teacher classes.
- **Goal:** Teachers run classes, students join with a code.
- **Do:**
  - Create class dialog, generate unambiguous join code (no 0, O, 1, I), regenerate/disable.
  - Students join by code (rate-limited). Teachers can add by username. Roster view. Archive class. Class teacher or admin can issue temporary student password. Admin can see and archive all classes.
- **Done when:** Two teachers each have a class; Teacher B opening Teacher A's class sees "not found"; student joins with code; disabled code fails.

#### Day 7 · Question bank and editor, part 1
- **Figma:** Question bank and Question editor.
- **Goal:** Teachers can write questions of the first three types.
- **Do:**
  - Bank list with search, filter by type and tag, usage count per question.
  - Editor for single-choice, true/false, multi-select with live preview.
- **Done when:** Create one of each type, find them with search, preview matches Figma.

#### Day 8 · Editor part 2 and Checkpoint 1
- **Goal:** All five question types work, and safety tests pass.
- **Do:**
  - Add short answer and essay types, archive, and "used in N quizzes" warning.
  - Write `score_multi()` in `app/rules/` with PHPUnit test (exact match only for full credit).
  - Write `tests/authz.php` for existing permissions, run with `php tests/run.php`.
- **Checkpoint 1 done when:** Admin to teacher to class to student to five question types all work, tests pass, tag Git as `checkpoint-1`.

---

### Phase 3: Quiz builder (Nov 9 to 10)

#### Day 9 · Quiz list and settings
- **Figma:** Teacher quizzes, left pane of Quiz builder.
- **Goal:** Teacher can create draft quiz with settings.
- **Do:**
  - Quiz list with status marks, create draft, 4 setting groups: Basics, Schedule, Attempts, Results.
  - Write `quiz_phase()` in `app/rules/`: scheduled, open, closed derived from UTC dates.
  - Display times in Asia/Manila only on screen; store in UTC.
- **Done when:** `quiz_phase()` tests pass at exact boundaries (opening, closing).

#### Day 10 · Build, check, publish
- **Figma:** Quiz builder, right pane.
- **Goal:** A quiz can be filled, checked, and frozen.
- **Do:**
  - Add bank questions to draft (copies into `quiz_questions` and options table).
  - Reorder by drag and up/down buttons, inline points, running total.
  - `quiz_blockers()` and "Ready to publish" panel in plain language.
  - Publish freezes quiz (refuses changes if not draft). "Duplicate as new version".
- **Done when:** Publish disabled until blockers empty, editing published quiz refused, editing bank question doesn't alter quiz copy.

---

### Phase 4: What students see (Nov 11 to 14)

#### Day 11 · Student home, start screen, starting an attempt
- **Figma:** Student quiz start.
- **Goal:** Student starts quiz safely.
- **Do:**
  - Student home (classes, open quizzes), start screen with rules and exact end time.
  - `AttemptService::start`: check membership, quiz open, attempt limit; resume or create next attempt.
  - Send quiz with explicit column lists (never leak `is_correct`). Write leakage test.
- **Done when:** Pressing Begin in two tabs creates one attempt; leakage test passes.

#### Day 12 · The quiz screen
- **Figma:** Student attempt.
- **Goal:** Calm one-question-per-screen quiz with trustworthy server timer.
- **Do:**
  - One question per screen, serif prompt, option rows >=48px inside fieldset, progress dots, number keys.
  - Server timer: PHP sends remaining seconds, JS displays and resyncs on every response. Live region announcements at 10, 5, 1 min. Color shift & "Final minute" at end.
- **Done when:** Reload mid-quiz keeps correct time left; changing laptop clock doesn't change timer.

#### Day 13 · Autosave that survives bad Wi-Fi
- **Goal:** No answer lost, even offline.
- **Do:**
  - `api/autosave.php`: transaction, row lock (`SELECT ... FOR UPDATE`), ownership check, revision check, heartbeat updating `last_seen_at`.
  - Client queue: backoff retry (1s, 2s, 4s up to 15s), 20s heartbeat, answers in `sessionStorage`, save indicator.
- **Done when:** Turn Wi-Fi off, answer 2 questions, reload, turn Wi-Fi on, both answers saved in database.

#### Day 14 · Review, submit, timeout and Checkpoint 2
- **Figma:** Student review and submit, Student receipt.
- **Goal:** Student takes whole quiz from start to receipt.
- **Do:**
  - Review screen showing unanswered questions with explicit confirm.
  - Shared `finalize()` for submit, timeout, overdue sweep (`finalizeOverdue`). Score objective, zero blank written, set `submit_reason`.
  - 15-second grace window, receipt with Manila time and reference.
- **Checkpoint 2 done when:** Student goes start to receipt, double clicking Submit changes nothing, running out of time auto-submits. Tag Git `checkpoint-2`.

---

### Phase 5: Grading and results (Nov 15 to 16)

#### Day 15 · The grading stack and whole-paper mode
- **Figma:** Databases grading.
- **Goal:** Teachers grade quickly via keyboard.
- **Do:**
  - One response card at a time, graded by question across students. Blind mode default (stable pseudo-random).
  - Keyboard shortcuts: arrows, j/k, f (full), h (half), 0, p (points), n (note), u (undo), `?`.
  - `api/grade.php`: CSRF, ownership, limits, `grade_events` row, undo as new event.
  - Whole-paper mode toggle + auto-grade override.
- **Done when:** Grade 10 answers with keyboard only, undo one, override auto-graded item, verify Teacher B cannot grade Teacher A.

#### Day 16 · Release, results and reports
- **Figma:** Review release and reports, Student receipt & released result.
- **Goal:** Results reach students only when authorized.
- **Do:**
  - Independent release controls for scores and answer review (manual, on-submission, scheduled).
  - Student result screen showing only released data. Retake score policy (highest vs latest).
  - Class statistics and CSV export (formula injection sanitized, UTF-8 BOM).
- **Done when:** Student sees nothing before release, scores can release without answers, CSV opens cleanly in Excel.

---

### Phase 6: The teacher's cockpit (Nov 17 to 18)

#### Day 17 · The Today rail
- **Figma:** Teacher overview.
- **Goal:** Today rail works and ranks all 6 items correctly.
- **Do:**
  - `rank_today()` in `app/rules/` with test. `TodayService` with 6 queries scoped to teacher's classes. Max 5 items, calm empty state, 45s refresh.
- **Done when:** Rail shows right items in right order for demo data; ranking tests pass.

#### Day 18 · Live view and time extension (Feature Complete)
- **Goal:** Real-time visibility and per-student time extension.
- **Do:**
  - Live view: polled every 15s, attention rows first.
  - Void attempt with confirmation. Time extension (extend student deadline, capped at quiz close, audit log).
  - Final pass on empty, loading, error, not-found states across all screens.
- **Done when:** Full demo path runs start to finish with live time extension. Feature freeze!

---

### Phase 7: Harden and present (Nov 19 to 20)

#### Day 19 · Security matrix, demo data and polish
- Match screens to Figma. Keyboard accessibility check.
- Admin backup button & test restore.
- Full backup screen recording.
- Automated security attack test script (guide section 7). Believable demo seed data.

#### Day 20 · Rehearse, no new features
- 10-minute slide deck.
- Rehearse out loud. Charge laptop. Backup to USB & cloud.
- Saturday Nov 21: Presentation!

---

## The 10-Minute Demo Script
1. Admin creates a teacher account (30s).
2. Teacher creates a class; student joins with code on phone.
3. Teacher builds quiz from bank & publishes (point out frozen copy).
4. Student takes quiz, goes offline, reconnects (answers & timer intact). Let 2nd attempt time out.
5. Today rail shows "Needs grading". Grade with keyboard, undo once.
6. Release scores, then answers. Student views result.
7. Defend: server-owned timer, safe submit, frozen copies, auth checks, test suite.
