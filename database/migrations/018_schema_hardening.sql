-- Widen classes.school_year to fit full semester labels (e.g. "2026–27 · Second semester")
-- and allow rate-limiting student self-registration attempts in login_attempts.
ALTER TABLE classes
  MODIFY COLUMN school_year VARCHAR(60) NOT NULL;

ALTER TABLE login_attempts
  MODIFY COLUMN kind ENUM('login','join','register') NOT NULL;
