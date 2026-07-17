<footer class="pub-footer">
    <div class="inner">
        <div>
            <h4>EDU Mandarin</h4>
            <p>Malaysia's trusted Mandarin language school since 2005. Learn Mandarin as a second language with qualified, caring teachers.</p>
        </div>
        <div>
            <h4>Contact</h4>
            <p>
                WhatsApp: <a href="https://wa.me/60166228057" target="_blank" rel="noopener">+60 16-622 8057</a><br>
                Email: <a href="mailto:info@mandarinclass.my">info@mandarinclass.my</a>
            </p>
        </div>
        <div>
            <h4>Quick Links</h4>
            <p>
                <a href="<?php echo BASE_URL; ?>/modules/public/teachers.php#teachers">Our Teachers</a><br>
                <a href="<?php echo BASE_URL; ?>/modules/public/schedule.php">Class Schedule</a><br>
                <a href="<?php echo BASE_URL; ?>/modules/public/teachers.php#branches">Branches</a><br>
                <a href="<?php echo BASE_URL; ?>/login.php">Student / Parent Login</a>
            </p>
        </div>
    </div>
    <div class="copy">
        &copy; <?php echo date('Y'); ?> EDU Mandarin. All rights reserved.
    </div>
</footer>

<script>
// DESKTOP ONLY: Dropdown handler with hover and focus support (> 992px)
document.addEventListener('DOMContentLoaded', function() {
    const navItems = document.querySelectorAll('.pub-nav-item.pub-has-dropdown');

    navItems.forEach(item => {
        const mainLink = item.querySelector('.pub-nav-main');
        const submenu = item.querySelector('.pub-nav-submenu');

        if (!mainLink || !submenu) return;

        // Show dropdown on hover - DESKTOP ONLY
        item.addEventListener('mouseenter', function() {
            if (window.innerWidth > 992) {
                submenu.style.display = 'block';
                item.classList.add('active');
            }
        });

        // Hide dropdown on mouse leave - DESKTOP ONLY
        item.addEventListener('mouseleave', function() {
            if (window.innerWidth > 992) {
                submenu.style.display = 'none';
                item.classList.remove('active');
            }
        });

        // Show dropdown on focus - DESKTOP ONLY
        mainLink.addEventListener('focus', function() {
            if (window.innerWidth > 992) {
                submenu.style.display = 'block';
                item.classList.add('active');
            }
        });

        // Handle keyboard navigation - DESKTOP ONLY
        mainLink.addEventListener('keydown', function(e) {
            if (window.innerWidth > 992) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    const firstLink = submenu.querySelector('a');
                    if (firstLink) firstLink.focus();
                } else if (e.key === 'Escape') {
                    submenu.style.display = 'none';
                    item.classList.remove('active');
                    mainLink.focus();
                }
            }
        });
    });

    // Close all dropdowns when clicking outside - DESKTOP ONLY
    document.addEventListener('click', function(event) {
        if (window.innerWidth > 992 && !event.target.closest('.pub-nav')) {
            navItems.forEach(item => {
                const submenu = item.querySelector('.pub-nav-submenu');
                if (submenu) {
                    submenu.style.display = 'none';
                    item.classList.remove('active');
                }
            });
        }
    });

    // Close dropdowns on Escape key - DESKTOP ONLY
    document.addEventListener('keydown', function(event) {
        if (window.innerWidth > 992 && event.key === 'Escape') {
            navItems.forEach(item => {
                const submenu = item.querySelector('.pub-nav-submenu');
                if (submenu) {
                    submenu.style.display = 'none';
                    item.classList.remove('active');
                }
            });
        }
    });
});

// Mobile Hamburger Menu - Simple & Reliable
document.addEventListener('DOMContentLoaded', function() {
    const hamburger = document.getElementById('pubHamburger');
    const navMenu = document.getElementById('pubNavMenu');

    if (!hamburger || !navMenu) {
        return;
    }

    // Initialize: Close menu on page load
    function closeMenu() {
        navMenu.classList.remove('active');
        hamburger.classList.remove('active');
        document.body.classList.remove('pub-menu-open');
    }

    function openMenu() {
        navMenu.classList.add('active');
        hamburger.classList.add('active');
        document.body.classList.add('pub-menu-open');
    }

    function toggleMenu() {
        if (navMenu.classList.contains('active')) {
            closeMenu();
        } else {
            openMenu();
        }
    }

    // Close menu on load
    closeMenu();

    // Hamburger click - toggle menu
    hamburger.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        toggleMenu();
    });

    // Close menu when clicking the backdrop (outside the sidebar)
    document.addEventListener('click', function(e) {
        if (window.innerWidth <= 992 && navMenu.classList.contains('active')) {
            // Check if click is outside both nav and menu
            if (!e.target.closest('.pub-nav') && !e.target.closest('.pub-links')) {
                closeMenu();
            }
        }
    });

    // Close menu on Escape key
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && navMenu.classList.contains('active')) {
            closeMenu();
        }
    });

    // Collapsible dropdowns on mobile (non-navigating buttons)
    navMenu.querySelectorAll('button.pub-nav-main').forEach(button => {
        // Prevent ANY default behavior
        button.type = 'button';
        button.style.cursor = 'pointer';

        button.addEventListener('click', function(e) {
            // Always prevent default for buttons
            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();

            if (window.innerWidth <= 992) {
                const item = this.closest('.pub-nav-item');
                if (item) {
                    item.classList.toggle('active');
                }
            }

            return false;
        }, true); // Use capture phase to ensure it fires first

        // Also set onclick to prevent any fallthrough
        button.onclick = function(e) {
            if (e) {
                e.preventDefault();
                e.stopPropagation();
            }
            if (window.innerWidth <= 992) {
                const item = this.closest('.pub-nav-item');
                if (item) {
                    item.classList.toggle('active');
                }
            }
            return false;
        };
    });

    // On mobile: Close menu when clicking any link (not button)
    navMenu.querySelectorAll('a').forEach(link => {
        link.addEventListener('click', function() {
            if (window.innerWidth <= 992) {
                closeMenu();
            }
        });
    });

    // Close menu when resizing back to desktop
    window.addEventListener('resize', function() {
        if (window.innerWidth > 992) {
            closeMenu();
        }
    });
});

// Secret Login: Click logo 3 times to reveal login button
document.addEventListener('DOMContentLoaded', function() {
    const logoBrand = document.querySelector('.pub-secret-login-trigger');
    const loginBtn = document.getElementById('secretLoginBtn');

    if (!logoBrand || !loginBtn) return;

    let clickCount = 0;
    let clickTimer = null;
    const CLICK_TIMEOUT = 1000; // Reset counter after 1 second of inactivity
    const HIDE_TIMEOUT = 30000; // Auto-hide login button after 30 seconds

    // Handle click/tap events (works on both desktop and mobile)
    logoBrand.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        handleLogoClick();
    });

    // Also handle touch events for better mobile support
    logoBrand.addEventListener('touchend', function(e) {
        e.preventDefault();
        e.stopPropagation();
        handleLogoClick();
    });

    function handleLogoClick() {
        clickCount++;

        // Add pulse animation
        logoBrand.classList.remove('clicked');
        void logoBrand.offsetWidth; // Trigger reflow to restart animation
        logoBrand.classList.add('clicked');

        // Reset timer for counting consecutive clicks
        clearTimeout(clickTimer);

        if (clickCount === 3) {
            // Show login button after 3 clicks
            showLoginButton();
            clickCount = 0; // Reset counter
        } else if (clickCount > 3) {
            // Hide login button if clicking after it's visible
            hideLoginButton();
            clickCount = 0;
        } else {
            // Set timer to reset counter if no more clicks within timeout
            clickTimer = setTimeout(() => {
                clickCount = 0;
            }, CLICK_TIMEOUT);
        }
    }

    function showLoginButton() {
        loginBtn.classList.add('visible');

        // Auto-hide login button after 30 seconds if not clicked
        clearTimeout(hideTimer);
        hideTimer = setTimeout(() => {
            hideLoginButton();
        }, HIDE_TIMEOUT);

        // Hide login button when clicking it
        loginBtn.addEventListener('click', function(e) {
            // Don't prevent default - let it navigate to login
            hideLoginButton();
        }, { once: true });
    }

    function hideLoginButton() {
        loginBtn.classList.remove('visible');
        clickCount = 0;
    }

    let hideTimer = null;

    // Hide login button when clicking elsewhere on the page
    document.addEventListener('click', function(event) {
        if (!event.target.closest('.pub-secret-login-trigger') &&
            !event.target.closest('.pub-secret-login-btn') &&
            loginBtn.classList.contains('visible')) {
            hideLoginButton();
        }
    });

    // Hide login button on Escape key
    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape' && loginBtn.classList.contains('visible')) {
            hideLoginButton();
        }
    });
});
</script>

</body>
</html>
