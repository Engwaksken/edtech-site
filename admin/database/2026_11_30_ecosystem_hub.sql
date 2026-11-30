-- Ecosystem hub: district data, market intelligence, expert directory,
-- expert support requests and the venture community board.
-- The application also creates these on first use (includes/ecosystem.php);
-- run this once after backing up the database if you prefer explicit migrations.

CREATE TABLE IF NOT EXISTS eco_districts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    region VARCHAR(40) NOT NULL DEFAULT '',
    sub_region VARCHAR(80) NOT NULL DEFAULT '',
    population INT UNSIGNED NULL,
    primary_schools INT UNSIGNED NULL,
    secondary_schools INT UNSIGNED NULL,
    learners_enrolled INT UNSIGNED NULL,
    teachers INT UNSIGNED NULL,
    literacy_rate DECIMAL(5,2) NULL,
    internet_access DECIMAL(5,2) NULL,
    electricity_access DECIMAL(5,2) NULL,
    mobile_phone_access DECIMAL(5,2) NULL,
    notes TEXT NULL,
    data_source VARCHAR(255) NOT NULL DEFAULT '',
    data_year SMALLINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_eco_district_name (name),
    KEY idx_eco_district_region (region)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eco_market_insights (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    category VARCHAR(60) NOT NULL DEFAULT 'Market Report',
    summary TEXT NULL,
    body MEDIUMTEXT NULL,
    district_id INT UNSIGNED NULL,
    region VARCHAR(40) NOT NULL DEFAULT '',
    source_name VARCHAR(255) NOT NULL DEFAULT '',
    source_url VARCHAR(500) NOT NULL DEFAULT '',
    published_on DATE NULL,
    status ENUM('published','draft') NOT NULL DEFAULT 'published',
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_eco_insight_status (status, published_on),
    KEY idx_eco_insight_district (district_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eco_expert_requests (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    venture_id INT UNSIGNED NOT NULL,
    mentor_id INT UNSIGNED NOT NULL,
    topic VARCHAR(60) NOT NULL DEFAULT '',
    message TEXT NOT NULL,
    preferred_mode VARCHAR(30) NOT NULL DEFAULT '',
    status ENUM('pending','approved','declined','completed') NOT NULL DEFAULT 'pending',
    admin_note TEXT NULL,
    handled_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_eco_req_venture (venture_id, created_at),
    KEY idx_eco_req_mentor (mentor_id),
    KEY idx_eco_req_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eco_community_posts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    venture_id INT UNSIGNED NULL,
    admin_id INT UNSIGNED NULL,
    author_name VARCHAR(190) NOT NULL DEFAULT '',
    topic VARCHAR(60) NOT NULL DEFAULT 'General',
    title VARCHAR(200) NOT NULL,
    body TEXT NOT NULL,
    is_pinned TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('visible','hidden') NOT NULL DEFAULT 'visible',
    last_activity_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_eco_post_list (status, is_pinned, last_activity_at),
    KEY idx_eco_post_venture (venture_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eco_community_replies (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    post_id INT UNSIGNED NOT NULL,
    venture_id INT UNSIGNED NULL,
    admin_id INT UNSIGNED NULL,
    author_name VARCHAR(190) NOT NULL DEFAULT '',
    body TEXT NOT NULL,
    status ENUM('visible','hidden') NOT NULL DEFAULT 'visible',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_eco_reply_post (post_id, status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Expert directory fields on mentors (skip any column that already exists).
ALTER TABLE mentors
    ADD COLUMN expert_type VARCHAR(20) NOT NULL DEFAULT 'mentor',
    ADD COLUMN district VARCHAR(120) NOT NULL DEFAULT '',
    ADD COLUMN directory_visible TINYINT(1) NOT NULL DEFAULT 1;

-- Knowledge Hub: ventures get "Request Required" items immediately (set to 0 to require approval).
INSERT INTO site_settings (setting_key, setting_value)
VALUES ('resources_auto_approve_ventures', '1')
ON DUPLICATE KEY UPDATE setting_value = setting_value;
