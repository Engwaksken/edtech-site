<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/ecosystem.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

$flash = $_SESSION['join_expert_flash'] ?? null;
$old   = (array)($_SESSION['join_expert_old'] ?? []);
unset($_SESSION['join_expert_flash'], $_SESSION['join_expert_old']);
$sent  = isset($_GET['sent']) && ($flash['type'] ?? '') === 'success';

$districts = eco_district_names($conn);
$expert_count = 0;
$res = $conn->query("SELECT COUNT(*) FROM mentors WHERE status = 'active' AND directory_visible = 1");
if ($res) {
    $expert_count = (int)$res->fetch_row()[0];
}

$v = static fn(string $k): string => (string)($old[$k] ?? '');
$checked = static fn(string $k): bool => in_array($k, (array)($old['expertise'] ?? []), true);

$page_extra_css = ['assets/css/knowledge-hub.css'];
include __DIR__ . '/includes/header.php';
?>

<main class="kh-page je-page">
    <section class="kh-hero">
        <div class="container kh-hero__inner">
            <span class="kh-hero__tag">Expert Directory</span>
            <h1 class="kh-hero__title">Share your expertise with Uganda's EdTech ventures</h1>
            <p class="kh-hero__subtitle">Consultants, practitioners and subject experts across the country can join the directory. Fellowship ventures find you by skill and district and request support; you choose which requests to accept.</p>
            <ul class="kh-hero__facts">
                <li><strong><?= number_format($expert_count) ?></strong> experts listed</li>
                <li><strong>You decide</strong> which requests to accept</li>
                <li><strong>Reviewed</strong> by the programme team</li>
            </ul>
        </div>
    </section>

    <section class="kh-section">
        <div class="container">
            <nav class="kh-subnav" aria-label="Knowledge Hub sections">
                <a href="resources"><i class="fas fa-book-open" aria-hidden="true"></i> Resources</a>
                <a href="market-insights"><i class="fas fa-map-marked-alt" aria-hidden="true"></i> Market Insights</a>
                <a href="join-expert" class="is-active" aria-current="page"><i class="fas fa-hands-helping" aria-hidden="true"></i> Experts</a>
            </nav>
        </div>
        <div class="container je-layout">

            <aside class="je-aside">
                <h2>How it works</h2>
                <ol>
                    <li><strong>Apply</strong> with a short profile and the areas you can help with.</li>
                    <li><strong>We review</strong> your profile and list it in the directory.</li>
                    <li><strong>Ventures request support</strong>. You are emailed and can accept or decline from your dashboard.</li>
                </ol>
                <p class="je-note">Ventures do not see your email or phone number. Once you accept a request, you and the venture work together through the platform's sessions and messages.</p>
            </aside>

            <div class="je-card">
                <?php if ($flash): ?>
                    <div class="kh-flash kh-flash--<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="<?= ($flash['type'] ?? '') === 'success' ? 'status' : 'alert' ?>"><?= h($flash['msg'] ?? '') ?></div>
                <?php endif; ?>

                <?php if ($sent): ?>
                    <div class="je-done">
                        <i class="fas fa-check-circle" aria-hidden="true"></i>
                        <h2>Application received</h2>
                        <p>We have emailed you a confirmation. Meanwhile, explore the <a href="resources">Knowledge Hub</a>.</p>
                    </div>
                <?php else: ?>
                <form method="POST" action="includes/process-join-expert.php" class="je-form" novalidate>
                    <h2>Your profile</h2>

                    <div class="je-grid">
                        <div class="je-field">
                            <label for="jeName">Full name <span aria-hidden="true">*</span></label>
                            <input id="jeName" name="full_name" type="text" maxlength="120" required autocomplete="name" value="<?= h($v('full_name')) ?>">
                        </div>
                        <div class="je-field">
                            <label for="jeEmail">Email <span aria-hidden="true">*</span></label>
                            <input id="jeEmail" name="email" type="email" maxlength="190" required autocomplete="email" value="<?= h($v('email')) ?>">
                        </div>
                        <div class="je-field">
                            <label for="jePhone">Phone</label>
                            <input id="jePhone" name="phone" type="tel" maxlength="40" autocomplete="tel" placeholder="+256…" value="<?= h($v('phone')) ?>">
                        </div>
                        <div class="je-field">
                            <label for="jeDistrict">District you are based in <span aria-hidden="true">*</span></label>
                            <input id="jeDistrict" name="district" type="text" maxlength="120" required list="jeDistricts" placeholder="e.g. Gulu" value="<?= h($v('district')) ?>">
                            <datalist id="jeDistricts"><?php foreach ($districts as $d): ?><option value="<?= h($d) ?>"><?php endforeach; ?></datalist>
                        </div>
                        <div class="je-field">
                            <label for="jeTitle">Job title</label>
                            <input id="jeTitle" name="job_title" type="text" maxlength="150" autocomplete="organization-title" value="<?= h($v('job_title')) ?>">
                        </div>
                        <div class="je-field">
                            <label for="jeOrg">Organisation</label>
                            <input id="jeOrg" name="organisation" type="text" maxlength="150" autocomplete="organization" value="<?= h($v('organisation')) ?>">
                        </div>
                    </div>

                    <fieldset class="je-fieldset">
                        <legend>I am joining as <span aria-hidden="true">*</span></legend>
                        <div class="je-options">
                            <?php foreach (['consultant' => 'Consultant', 'expert' => 'Subject expert', 'mentor' => 'Mentor'] as $k => $label): ?>
                                <label class="je-option"><input type="radio" name="expert_type" value="<?= h($k) ?>" <?= ($v('expert_type') ?: 'consultant') === $k ? 'checked' : '' ?>> <?= h($label) ?></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>

                    <fieldset class="je-fieldset">
                        <legend>Areas you can help with <span aria-hidden="true">*</span></legend>
                        <div class="je-options">
                            <?php foreach (ECO_EXPERTISE as $k => $label): ?>
                                <label class="je-option"><input type="checkbox" name="expertise[]" value="<?= h($k) ?>" <?= $checked($k) ? 'checked' : '' ?>> <?= h($label) ?></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>

                    <div class="je-field">
                        <label for="jeBio">Short profile <span aria-hidden="true">*</span></label>
                        <textarea id="jeBio" name="bio" rows="5" maxlength="1500" required placeholder="Your experience, the kind of ventures you have supported, and what you can help with."><?= h($v('bio')) ?></textarea>
                        <small>40 to 1,500 characters. This is shown to ventures.</small>
                    </div>

                    <div class="je-field">
                        <label for="jeLinkedIn">LinkedIn profile</label>
                        <input id="jeLinkedIn" name="linkedin_url" type="url" maxlength="255" placeholder="https://www.linkedin.com/in/…" value="<?= h($v('linkedin_url')) ?>">
                    </div>

                    <div class="je-hp" aria-hidden="true">
                        <label for="jeWebsite">Leave this field empty</label>
                        <input id="jeWebsite" name="company_website" type="text" tabindex="-1" autocomplete="off">
                    </div>

                    <label class="je-consent">
                        <input type="checkbox" name="consent" value="1" required>
                        <span>I agree to be listed in the Expert Directory and contacted by the programme team and fellowship ventures. See the <a href="privacy-policy">privacy policy</a>.</span>
                    </label>

                    <button type="submit" class="kh-btn kh-btn--primary je-submit"><i class="fas fa-paper-plane" aria-hidden="true"></i> Submit application</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </section>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
