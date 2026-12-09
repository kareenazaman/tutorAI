-- "Remember me" tokens: the cookie holds selector:validator; only sha256(validator) is stored
CREATE TABLE remember_tokens (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,
  selector          CHAR(24)     NOT NULL,              -- public half of the cookie, finds the row
  token_hash        CHAR(64)     NOT NULL,              -- hash('sha256', validator); the validator is never stored
  expires_at        DATETIME(3)  NOT NULL,              -- 30 days after sign-in (or the last automatic sign-in)
  last_used_at      DATETIME(3)  NULL,
  created_at        DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- the user who signed in with "Remember me"
  PRIMARY KEY (id),
  UNIQUE KEY uq_remember_tokens_selector (selector),
  KEY idx_remember_tokens_user (user_id, expires_at),
  KEY idx_remember_tokens_created_by (created_by),
  CONSTRAINT fk_remember_tokens_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
  CONSTRAINT fk_remember_tokens_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;
