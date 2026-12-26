-- Independent question-to-operation link. Keep existing questions and plans.
CREATE TABLE IF NOT EXISTS question_occurrences (
  question_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  occurrence_id BIGINT UNSIGNED NOT NULL,
  linked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(question_id) REFERENCES questions(id) ON DELETE CASCADE,
  FOREIGN KEY(occurrence_id) REFERENCES open_session_occurrences(id) ON DELETE RESTRICT,
  INDEX ix_question_occurrence(occurrence_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
