<?php
/**
 * Public (no-login) page layout. Includes auth.php for the session + config +
 * shared helpers, but never calls require_login(), so these pages are open to
 * the public. Shows a "Login" link, or "My Dashboard" if already signed in.
 */
require_once __DIR__ . '/auth.php';

$pageTitle  = $pageTitle ?? 'EDU Mandarin';
$cssVersion = @filemtime(__DIR__ . '/../assets/css/style.css') ?: time();

$publicLoggedIn = is_logged_in();
$teachersUrl    = BASE_URL . '/modules/public/teachers.php';
$waUrl          = 'https://wa.me/60166228057';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo e($pageTitle); ?> | <?php echo APP_NAME; ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="EDU Mandarin — Malaysia's trusted Mandarin language school since 2005. Qualified native teachers, HSK preparation, online and in-person classes.">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo $cssVersion; ?>">
</head>
<body class="public-body">
<?php echo function_exists('staging_banner_html') ? staging_banner_html() : ''; ?>

<header class="pub-nav">
    <a class="pub-brand pub-secret-login-trigger" href="<?php echo $teachersUrl; ?>" onclick="return false;">EDU Mandarin (KL) 吉隆坡卓越汉语</a>

    <!-- Hamburger Menu Button (Mobile Only) -->
    <button class="pub-hamburger" id="pubHamburger" aria-label="Toggle menu" aria-expanded="false">
        <span></span>
        <span></span>
        <span></span>
    </button>

    <nav class="pub-links pub-nav-wide" id="pubNavMenu">

        <!-- Hidden Login Button (appears after 3 logo clicks) -->
        <a href="<?php echo BASE_URL; ?>/login.php" class="pub-login-btn pub-secret-login-btn" id="secretLoginBtn" style="display: none;">🔐 Login</a>

        <!-- ═══════════════════════════════════════════════════════════════ -->
        <!-- V2 SITE NAVIGATION - Rearranged by Customer Journey -->
        <!-- ═══════════════════════════════════════════════════════════════ -->

        <!-- 1. COURSES & CLASSES (Main Product - First) -->
        <div class="pub-nav-item pub-has-dropdown">
            <button type="button" class="pub-nav-main">Courses & Classes</button>
            <div class="pub-nav-submenu">
                <a href="https://mandarinclass.my/v2/" target="_blank">🎓 Main Courses Page</a>
                <div class="pub-submenu-section">
                    <div class="pub-submenu-label">Center Based Classes</div>
                    <a href="https://mandarinclass.my/v2/courses-details/" target="_blank">🌟 Beginner (Adults & Children)</a>
                    <a href="https://mandarinclass.my/v2/coursedetailsbm/" target="_blank">🌟 Kelas Mandarin Untuk Semua</a>
                    <a href="https://mandarinclass.my/v2/mandarininfo/" target="_blank">🌟 课程简介 (汉语版)</a>
                    <a href="https://mandarinclass.my/v2/why-study-with-us/" target="_blank">✨ Why Study With Us?</a>
                    <a href="https://mandarinclass.my/v2/i-want-to-join/" target="_blank">✍️ I want to join!</a>
                </div>
                <div class="pub-submenu-section">
                    <div class="pub-submenu-label">Advanced Series</div>
                    <a href="https://mandarinclass.my/v2/npcr-series-.../NPCR-Series/" target="_blank">📘 NPCR-Series</a>
                    <a href="https://mandarinclass.my/v2/great-wall-chinese-series-.../Great-Wall-Chinese-Series/" target="_blank">🏯 Great-Wall Chinese Series</a>
                </div>
                <div class="pub-submenu-section">
                    <div class="pub-submenu-label">Online Learning</div>
                    <a href="https://mandarinclass.my/v2/distance-learning-solutions-2/" target="_blank">🎥 Online Classes</a>
                </div>
            </div>
        </div>

        <!-- 2. HSK EXAM (Popular/Specialized Course) -->
        <div class="pub-nav-item pub-has-dropdown">
            <button type="button" class="pub-nav-main">HSK Exam</button>
            <div class="pub-nav-submenu">
                <a href="https://mandarinclass.my/v2/hsk/" target="_blank">📖 HSK Main Page</a>
                <a href="https://mandarinclass.my/v2/hsk/" target="_blank">🇬🇧 HSK (English Intro.)</a>
                <a href="https://mandarinclass.my/v2/hskbm/" target="_blank">🇲🇾 HSK (Malay Version)</a>
                <a href="https://mandarinclass.my/v2/hskmandarin/" target="_blank">🇨🇳 HSK (中文简介)</a>
            </div>
        </div>

        <!-- 3. E-LEARNING TOOLS (Study Support) -->
        <div class="pub-nav-item pub-has-dropdown">
            <button type="button" class="pub-nav-main">E-Learning Tools</button>
            <div class="pub-nav-submenu">
                <a href="https://mandarinclass.my/v2/e-flashcard/" target="_blank">📚 E-Learning Hub</a>
                <div class="pub-submenu-section">
                    <div class="pub-submenu-label">Flashcard Tools</div>
                    <a href="https://mandarinclass.my/v2/e-flashcard/" target="_blank">🎯 E-Flashcard Portal</a>
                    <a href="https://mandarinclass.my/v2/pinyin-world/" target="_blank">🔤 Pinyin-World</a>
                    <a href="https://mandarinclass.my/v2/e-flashcard/hsk-vocabulary-flashcards/" target="_blank">📚 HSK Vocabulary Flashcards</a>
                    <a href="https://mandarinclass.my/v2/e-flashcard/generic-terms-一般词汇/" target="_blank">📖 Generic-Terms 一般词汇</a>
                    <a href="https://mandarinclass.my/v2/great-wall-chinese-长城汉语-e-flash-card/" target="_blank">🏯 Great Wall Chinese E-Flashcard</a>
                    <a href="https://mandarinclass.my/v2/e-flashcard/odonata-series-红蜻蜓系列-children-class/" target="_blank">🐝 Odonata-Series (Children)</a>
                </div>
            </div>
        </div>

        <!-- 4. E-SHOP (Materials & Books) -->
        <a href="https://mandarinclass.my/v2/bookstorepagev2/" target="_blank" class="pub-nav-main">📚 E-Shop</a>

        <!-- 5. INTERNATIONAL STUDENT (Special Programs) -->
        <a href="https://mandarinclass.my/v2/internationalstudent/" target="_blank" class="pub-nav-main">🌍 International</a>

        <!-- 6. MORE SERVICES (Additional Offerings) -->
        <div class="pub-nav-item pub-has-dropdown">
            <button type="button" class="pub-nav-main">More Services</button>
            <div class="pub-nav-submenu">
                <a href="https://mandarinclass.my/v2/" target="_blank">🌟 Services Hub</a>
                <a href="https://mandarinclass.my/v2/translation/" target="_blank">🗣️ Translation & Interpretation</a>
                <a href="https://mandarinclass.my/v2/english/" target="_blank">🇬🇧 English Courses</a>
            </div>
        </div>

        <!-- 7. ABOUT / CONTACT (Learn About Us) -->
        <div class="pub-nav-item pub-has-dropdown">
            <button type="button" class="pub-nav-main">About / Contact</button>
            <div class="pub-nav-submenu">
                <a href="https://mandarinclass.my/v2/" target="_blank">🏢 Main Site</a>
                <a href="https://mandarinclass.my/v2/about/" target="_blank">👥 Teachers' Profile</a>
                <a href="https://mandarinclass.my/v2/about/our-operational-hours/" target="_blank">⏰ Our Operational Hours</a>
                <a href="https://mandarinclass.my/v2/about/our-location-map/" target="_blank">📍 Our Contact / Location Maps</a>
                <a href="https://mandarinclass.my/v2/gallery/" target="_blank">🖼️ Our Gallery</a>
                <a href="https://mandarinclass.my/v2/about/our-activity-gallery/" target="_blank">📸 Our Activity Gallery</a>
                <a href="https://mandarinclass.my/v2/category/newsletter/" target="_blank">📰 Our Old Posts</a>
            </div>
        </div>

        <!-- 8. WE'RE HIRING (Jobs - Last) -->
        <div class="pub-nav-item pub-has-dropdown">
            <button type="button" class="pub-nav-main">We're Hiring</button>
            <div class="pub-nav-submenu">
                <?php require_once __DIR__ . '/teacher-applications.php'; ?>
                <?php if (teacher_applications_enabled()): ?>
                    <a href="<?php echo BASE_URL; ?>/modules/public/teach-with-us.php">✍️ Apply to Teach (online form)</a>
                <?php endif; ?>
                <a href="https://mandarinclass.my/v2/job/" target="_blank">💼 Job With Us</a>
                <a href="https://mandarinclass.my/v2/partnership/" target="_blank">🤝 Partner / Private Tutor Application</a>
            </div>
        </div>

        <!-- ═══════════════════════════════════════════════════════════════ -->

    </nav>
</header>
