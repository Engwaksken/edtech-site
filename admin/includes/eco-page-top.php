<?php
/**
 * Page shell for newer admin screens. Set $page_heading and $page_subtitle
 * first; $page_buttons may hold extra header markup. Close with eco-page-bottom.php.
 */
$site_name = get_setting($conn, 'site_name', 'EdTech Fellowship');
$ea_css = @filemtime(__DIR__ . '/../assets/css/ecosystem-admin.css') ?: 1;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php require_once __DIR__ . '/../../includes/favicon.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title><?= h($page_heading) ?> - <?= h($site_name) ?> Admin</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<link rel="stylesheet" href="assets/css/admin.css">
<link rel="stylesheet" href="assets/css/ecosystem-admin.css?v=<?= (int)$ea_css ?>">
</head>
<body>
<?php include __DIR__ . '/sidebar.php'; ?>
<div class="admin-main" id="adminMain">
<header class="admin-topbar">
    <div class="topbar-left"><div class="topbar-breadcrumb"><a href="./">Dashboard</a> › <strong><?= h($page_heading) ?></strong></div></div>
    <div class="topbar-right"><div class="admin-avatar"><div class="avatar-circle"><?= h(strtoupper(substr($ADMIN['full_name'] ?? 'A', 0, 1))) ?></div></div></div>
</header>
<div class="admin-content">
<div class="page-header">
    <div>
        <h1 class="page-title"><?= h($page_heading) ?></h1>
        <p class="page-subtitle"><?= h($page_subtitle) ?></p>
    </div>
    <div class="ea-actions"><?= $page_buttons ?? '' ?></div>
</div>
