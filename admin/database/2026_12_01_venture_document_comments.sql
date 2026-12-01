-- Ventures Documents library: comments on venture files and "new comment" tracking,
-- plus the admin sidebar entry and its permissions.
-- The application also does all of this on first use (includes/doc-comments.php and
-- admin/includes/ventures-documents-lib.php); run this once after backing up the
-- database if you prefer explicit migrations. Safe to run more than once.

CREATE TABLE IF NOT EXISTS venture_document_comments (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    venture_id      INT UNSIGNED NOT NULL,
    doc_key         VARCHAR(191) NOT NULL,
    document_id     INT UNSIGNED NOT NULL,
    version_number  INT UNSIGNED NULL,
    parent_id       INT UNSIGNED NULL,
    author_type     ENUM('mentor','staff','venture') NOT NULL,
    author_id       INT UNSIGNED NOT NULL DEFAULT 0,
    author_name     VARCHAR(190) NOT NULL DEFAULT '',
    body            TEXT NOT NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_doc (venture_id, doc_key),
    KEY idx_parent (parent_id),
    KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS venture_document_comment_seen (
    viewer_type  ENUM('admin','venture') NOT NULL,
    viewer_id    INT UNSIGNED NOT NULL,
    venture_id   INT UNSIGNED NOT NULL,
    seen_at      DATETIME NOT NULL,
    PRIMARY KEY (viewer_type, viewer_id, venture_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sidebar entry, placed in the same group as Ventures.
INSERT INTO admin_pages (page_key, page_title, page_url, group_name, icon, sort_order, section_order, is_active)
SELECT 'ventures_documents', 'Ventures Documents', 'ventures-documents',
       COALESCE((SELECT group_name FROM admin_pages WHERE page_url IN ('ventures','ventures.php') LIMIT 1), 'Ventures'),
       'fa-folder-open',
       COALESCE((SELECT sort_order FROM admin_pages WHERE page_url IN ('ventures','ventures.php') LIMIT 1), 100) + 1,
       COALESCE((SELECT section_order FROM admin_pages WHERE page_url IN ('ventures','ventures.php') LIMIT 1), 990),
       1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM admin_pages WHERE page_key = 'ventures_documents');

-- Visible to every role that can see Ventures or Mentor Sessions, and to mentors.
INSERT IGNORE INTO role_permissions (role_key, page_key, page_title, page_url, can_access)
SELECT DISTINCT rp.role_key, 'ventures_documents', 'Ventures Documents', 'ventures-documents', 1
FROM role_permissions rp
JOIN admin_pages ap ON ap.page_key = rp.page_key
WHERE rp.can_access = 1
  AND ap.page_url IN ('ventures','ventures.php','mentor-sessions','mentor-sessions.php')
  AND NOT EXISTS (SELECT 1 FROM role_permissions x WHERE x.role_key = rp.role_key AND x.page_key = 'ventures_documents');

INSERT INTO role_permissions (role_key, page_key, page_title, page_url, can_access)
SELECT 'mentor', 'ventures_documents', 'Ventures Documents', 'ventures-documents', 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM role_permissions WHERE role_key = 'mentor' AND page_key = 'ventures_documents');
