-- Audit recommendations, 31 December 2026.
-- The application creates the same tables on first use (includes/audit-log.php and
-- includes/ecosystem-data.php). Run this file by hand only when the database user
-- of the website may not create or alter tables. It adds tables and columns; it
-- does not remove or change existing records.

CREATE TABLE IF NOT EXISTS audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    user_id INT UNSIGNED NULL,
    user_name VARCHAR(190) NOT NULL DEFAULT '',
    user_role VARCHAR(60) NOT NULL DEFAULT '',
    action VARCHAR(120) NOT NULL,
    area VARCHAR(120) NOT NULL DEFAULT '',
    record_id BIGINT UNSIGNED NULL,
    details VARCHAR(1000) NOT NULL DEFAULT '',
    result ENUM('submitted','ok','error') NOT NULL DEFAULT 'ok',
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    KEY idx_audit_created (created_at),
    KEY idx_audit_user (user_id, created_at),
    KEY idx_audit_area (area, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    account_key CHAR(64) NOT NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_login_account (account_key, created_at),
    KEY idx_login_ip (ip_address, created_at),
    KEY idx_login_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eco_organisations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    type VARCHAR(20) NOT NULL,
    description TEXT NULL,
    focus VARCHAR(255) NOT NULL DEFAULT '',
    website VARCHAR(500) NOT NULL DEFAULT '',
    email VARCHAR(190) NOT NULL DEFAULT '',
    phone VARCHAR(60) NOT NULL DEFAULT '',
    location VARCHAR(190) NOT NULL DEFAULT '',
    logo VARCHAR(500) NOT NULL DEFAULT '',
    visibility ENUM('private','public') NOT NULL DEFAULT 'private',
    status ENUM('active','archived') NOT NULL DEFAULT 'active',
    source_table VARCHAR(20) NULL,
    source_id INT UNSIGNED NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_eco_org_source (source_table, source_id),
    KEY idx_eco_org_list (status, visibility, type, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eco_opportunities (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    type VARCHAR(20) NOT NULL,
    organisation_id INT UNSIGNED NULL,
    organisation_name VARCHAR(190) NOT NULL DEFAULT '',
    summary TEXT NULL,
    eligibility TEXT NULL,
    amount VARCHAR(120) NOT NULL DEFAULT '',
    location VARCHAR(190) NOT NULL DEFAULT '',
    link VARCHAR(500) NOT NULL DEFAULT '',
    deadline DATE NOT NULL,
    status ENUM('draft','published','closed') NOT NULL DEFAULT 'draft',
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_eco_opp_list (status, deadline, type),
    KEY idx_eco_opp_org (organisation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eco_district_years (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    district_id INT UNSIGNED NOT NULL,
    data_year SMALLINT UNSIGNED NOT NULL,
    population INT UNSIGNED NULL,
    primary_schools INT UNSIGNED NULL,
    secondary_schools INT UNSIGNED NULL,
    learners_enrolled INT UNSIGNED NULL,
    teachers INT UNSIGNED NULL,
    literacy_rate DECIMAL(5,2) NULL,
    internet_access DECIMAL(5,2) NULL,
    electricity_access DECIMAL(5,2) NULL,
    mobile_phone_access DECIMAL(5,2) NULL,
    data_source VARCHAR(255) NOT NULL,
    status ENUM('unverified','verified') NOT NULL DEFAULT 'unverified',
    entered_by INT UNSIGNED NULL,
    verified_by INT UNSIGNED NULL,
    verified_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_eco_district_year (district_id, data_year),
    KEY idx_eco_dy_status (status, data_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eco_schools (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    dedupe_key CHAR(40) NOT NULL,
    name VARCHAR(190) NOT NULL,
    code VARCHAR(60) NOT NULL DEFAULT '',
    level VARCHAR(20) NOT NULL,
    ownership VARCHAR(20) NOT NULL DEFAULT '',
    district_id INT UNSIGNED NOT NULL,
    sub_county VARCHAR(120) NOT NULL DEFAULT '',
    latitude DECIMAL(9,6) NULL,
    longitude DECIMAL(9,6) NULL,
    data_source VARCHAR(255) NOT NULL,
    data_year SMALLINT UNSIGNED NOT NULL,
    status ENUM('unverified','verified') NOT NULL DEFAULT 'unverified',
    entered_by INT UNSIGNED NULL,
    verified_by INT UNSIGNED NULL,
    verified_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_eco_school (dedupe_key),
    KEY idx_eco_school_list (district_id, status, level),
    KEY idx_eco_school_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing district figures become the first year of each district's history.
INSERT IGNORE INTO eco_district_years (district_id, data_year, population, primary_schools, secondary_schools, learners_enrolled, teachers, literacy_rate, internet_access, electricity_access, mobile_phone_access, data_source)
SELECT id, data_year, population, primary_schools, secondary_schools, learners_enrolled, teachers, literacy_rate, internet_access, electricity_access, mobile_phone_access, data_source FROM eco_districts
WHERE data_year IS NOT NULL AND data_source <> '';

-- Venture stage and publication details of resources (skip any column that already exists).
ALTER TABLE resources
    ADD COLUMN lifecycle_stages VARCHAR(120) NOT NULL DEFAULT '',
    ADD COLUMN author VARCHAR(190) NOT NULL DEFAULT '',
    ADD COLUMN publisher VARCHAR(190) NOT NULL DEFAULT '',
    ADD COLUMN published_on DATE NULL;
