CREATE TABLE IF NOT EXISTS statistics_publication_start (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    first_month DATE NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO statistics_publication_start (id, first_month)
VALUES (1, DATE_ADD(DATE_SUB(UTC_DATE(), INTERVAL (DAYOFMONTH(UTC_DATE()) - 1) DAY), INTERVAL 1 MONTH));

CREATE TABLE IF NOT EXISTS statistics_publications (
    month_start DATE NOT NULL PRIMARY KEY,
    published_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS statistics_publication_cells (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    month_start DATE NOT NULL,
    cell_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    group_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    member_count INT UNSIGNED NOT NULL,
    payload JSON NULL,
    UNIQUE KEY uniq_statistics_month_cell (month_start, cell_key),
    INDEX idx_statistics_cell_history (cell_key, month_start),
    INDEX idx_statistics_cell_group (month_start, group_key),
    CONSTRAINT fk_statistics_cell_month FOREIGN KEY (month_start) REFERENCES statistics_publications (month_start) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS statistics_subjects (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    subject_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    CONSTRAINT fk_statistics_subject_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS statistics_publication_members (
    cell_id BIGINT UNSIGNED NOT NULL,
    subject_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (cell_id, subject_key),
    INDEX idx_statistics_member_subject (subject_key, cell_id),
    CONSTRAINT fk_statistics_member_cell FOREIGN KEY (cell_id) REFERENCES statistics_publication_cells (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
