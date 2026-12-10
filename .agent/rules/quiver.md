# QUIVER Project Memory & Rules

You are assisting on the **QUIVER** project (Classroom Quiz Management System).
The project's documentation, daily plan, and design screenshots are permanently stored in the repository:
- `docs/QUIVER_BUILD_SCHEDULE.md`: The 20-day step-by-step build roadmap.
- `docs/QUIVER_DEVELOPMENT_GUIDE.md`: Architecture, database schema, security rules, and design tokens.
- `docs/figma/`: All 16 Figma UI design screenshots exported as PNG images:
  - `QUIVER Account access.png` (Day 4)
  - `QUIVER Administrator accounts and classes - v2 (default).png` (Day 5)
  - `QUIVER Administrator accounts and classes.png`
  - `QUIVER Teacher classes.png` (Day 6)
  - `QUIVER Question bank.png` (Day 7)
  - `QUIVER Question editor.png` (Day 7-8)
  - `QUIVER Teacher quizzes.png` (Day 9)
  - `QUIVER Quiz builder.png` (Day 9-10)
  - `QUIVER Student quiz start.png` (Day 11)
  - `QUIVER Student attempt.png` (Day 12-13)
  - `QUIVER Student review and submit.png` (Day 14)
  - `QUIVER Student receipt and released result.png` (Day 14, 16)
  - `QUIVER Databases grading.png` (Day 15)
  - `QUIVER Review release and reports.png` (Day 16)
  - `QUIVER Teacher overview.png` (Day 17)
  - `QUIVER Networking live view.png` (Day 18)

### Key Rules & Invariants:
1. **Never Cut Core Requirements**:
   - Server-owned timer (`$deadline = min($startedAt + duration, $quizClosesAt)`).
   - Idempotent submit & auto-finalization.
   - Questions copied on add into `quiz_questions` and frozen upon publish.
   - Strict authorization on every single PHP/API endpoint.
   - Separate objective vs written grading; blank written answers auto-zeroed.
   - Never leak answer keys (`is_correct`, `rubric`) to student JSON/HTML.
2. **Architecture**:
   - `public/`: Only web-accessible directory.
   - `app/rules/`: Pure functions (no DB) for `quiz_phase`, `score_multi`, `rank_today`.
   - `app/services/`: All database logic and business actions.
   - Store all timestamps in UTC (`SET time_zone = '+00:00'`). Only display in `Asia/Manila`.
3. **Workflow When User Prompts**:
   - When the user asks to work on Day N (e.g. "Day 2", "Day 4"), look up the matching day in `docs/QUIVER_BUILD_SCHEDULE.md` and read the corresponding screenshot in `docs/figma/` directly.
   - The user does NOT need to provide screenshots or paste schedule text.
   - Guide them step by step with complete, robust code.
