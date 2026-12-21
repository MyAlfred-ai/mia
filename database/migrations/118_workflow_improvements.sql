-- « Améliorer avec MIA » : une demande d'amélioration d'un workflow (critères
-- choisis, texte libre), les propositions que MIA en a tirées, et ce qui a été
-- appliqué au brouillon (état d'avant gardé pour annuler).
-- Du contenu temporaire : les demandes non appliquées sont purgées après 30 jours.
CREATE TABLE IF NOT EXISTS workflow_improvements (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    workflow_id    INT UNSIGNED NOT NULL,
    user_id        INT UNSIGNED NOT NULL,
    criteria_json  TEXT         NOT NULL,
    request_text   TEXT         NOT NULL,
    options_json   TEXT         NOT NULL,
    draft_hash     CHAR(40)     NOT NULL DEFAULT '',
    status         VARCHAR(12)  NOT NULL DEFAULT 'pending',
    proposals_json MEDIUMTEXT   NULL DEFAULT NULL,
    discarded      SMALLINT     NOT NULL DEFAULT 0,
    error_json     TEXT         NULL DEFAULT NULL,
    job_id         BIGINT       NULL DEFAULT NULL,
    before_json    MEDIUMTEXT   NULL DEFAULT NULL,
    applied_json   MEDIUMTEXT   NULL DEFAULT NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    applied_at     DATETIME     NULL DEFAULT NULL,
    KEY idx_wfi_workflow (workflow_id, status),
    CONSTRAINT fk_wfi_workflow FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
