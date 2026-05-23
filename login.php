<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

csrf_token();
enforce_csrf_protection();

if (is_logged_in()) {
    redirect(dashboard_path_by_role(current_user_role()));
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usernameOrEmail = trim($_POST['username_or_email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($usernameOrEmail === '' || $password === '') {
        $error = 'Invalid username/password, or account temporarily locked. Please try again later.';
    } else {
        $result = login_user($usernameOrEmail, $password);

        if ($result['success']) {
            redirect(dashboard_path_by_role($result['role']));
        }

        $error = $result['message'];
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Login | <?php echo APP_NAME; ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<!-- Google Font -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">

<style>

*{
    margin:0;
    padding:0;
    box-sizing:border-box;
}

body{
    font-family:'Inter',sans-serif;
    background:#f5eee4;
    min-height:100vh;
    overflow:hidden;
}

.login-wrapper{
    display:flex;
    width:100%;
    min-height:100vh;
}

/* LEFT PANEL */

.left-panel{
    width:52%;
    position:relative;
    overflow:hidden;
    background:
        url('assets/images/brown-wallpaper.png');
    background-size:cover;
    background-position:center;
    color:white;
    padding:50px;
    display:flex;
    flex-direction:column;
    justify-content:space-between;
}

.left-overlay{
    position:absolute;
    inset:0;
    background:
        radial-gradient(circle at 30% 20%, rgba(255,255,255,0.08), transparent 30%);
    pointer-events:none;
}

.brand{
    position:relative;
    z-index:2;
}

.brand h1{
    font-size:38px;
    font-weight:700;
    margin-bottom:5px;
    font-family:'Playfair Display', serif;
}

.brand p{
    font-size:13px;
    letter-spacing:2px;
    opacity:0.8;
}

.quote-section{
    position:relative;
    z-index:2;
    max-width:420px;
}

.quote-mark{
    font-size:100px;
    opacity:0.15;
    line-height:1;
    margin-bottom:20px;
}

.quote{
    font-family:'Playfair Display', serif;
    font-size:48px;
    line-height:1.25;
    font-style:italic;
    margin-bottom:25px;
}

.quote-cn{
    font-size:18px;
    opacity:0.85;
}

.stats{
    position:relative;
    z-index:2;
    display:flex;
    gap:50px;
}

.stat-item h2{
    font-size:42px;
    margin-bottom:5px;
    font-family:'Playfair Display', serif;
}

.stat-item span{
    font-size:12px;
    letter-spacing:1px;
    opacity:0.75;
}

/* RIGHT PANEL */

.right-panel{
    width:48%;
    background:
        url('assets/images/beige-wallpaper.png');
    background-size:cover;
    background-position:center;
    position:relative;
    display:flex;
    align-items:center;
    justify-content:center;
    padding:40px;
}

.login-box{
    width:100%;
    max-width:420px;
}

.welcome{
    color:#c47253;
    font-size:14px;
    letter-spacing:2px;
    margin-bottom:12px;
}

.login-title{
    font-family:'Playfair Display', serif;
    font-size:56px;
    line-height:1.1;
    color:#2c160d;
    margin-bottom:40px;
}

.form-group{
    margin-bottom:22px;
}

.form-group label{
    display:block;
    font-size:13px;
    font-weight:700;
    letter-spacing:1px;
    margin-bottom:10px;
    color:#3f2416;
}

.form-group input{
    width:100%;
    height:58px;
    border:1px solid #d8cabb;
    border-radius:10px;
    padding:0 18px;
    background:#f9f3ec;
    font-size:15px;
    transition:0.2s ease;
}

.form-group input:focus{
    outline:none;
    border-color:#8b451e;
    background:white;
}

.row{
    display:flex;
    justify-content:space-between;
    align-items:center;
    margin-top:14px;
    margin-bottom:25px;
}

.remember{
    display:flex;
    align-items:center;
    gap:10px;
    color:#6d584a;
    font-size:14px;
}

.remember input{
    width:16px;
    height:16px;
}

.forgot{
    text-decoration:none;
    color:#8b451e;
    font-size:14px;
    font-weight:600;
}

.login-btn{
    width:100%;
    height:60px;
    border:none;
    border-radius:10px;
    background:#8b451e;
    color:white;
    font-size:18px;
    font-weight:700;
    cursor:pointer;
    transition:0.25s ease;
}

.login-btn:hover{
    background:#6e3415;
}

.error{
    background:#ffe4e4;
    color:#b30024;
    padding:14px;
    border-radius:10px;
    margin-bottom:20px;
    font-size:14px;
}

.divider{
    display:flex;
    align-items:center;
    gap:15px;
    margin:28px 0;
    color:#9a7e68;
    font-size:14px;
}

.divider::before,
.divider::after{
    content:'';
    flex:1;
    height:1px;
    background:#dbcbbc;
}

.sso-btn{
    width:100%;
    height:58px;
    border-radius:10px;
    border:1px solid #d8cabb;
    background:#fffaf5;
    cursor:pointer;
    font-size:15px;
    font-weight:600;
    color:#2f1b11;
    transition:0.2s;
}

.sso-btn:hover{
    background:white;
}

.register{
    text-align:center;
    margin-top:28px;
    font-size:15px;
    color:#6f5b4b;
}

.register a{
    color:#8b451e;
    font-weight:700;
    text-decoration:none;
}

/* MOBILE */

@media(max-width:992px){

    body{
        overflow:auto;
    }

    .login-wrapper{
        display:block;
    }

    .left-panel{
        display:none;
    }

    .right-panel{
        width:100%;
        min-height:100vh;
        padding:24px;
    }

    .login-title{
        font-size:42px;
    }
}

</style>
</head>

<body>

<div class="login-wrapper">

    <!-- LEFT SIDE -->
    <div class="left-panel d-none">

        <div class="left-overlay"></div>

        <div class="brand">
            <h1>EDU Mandarin (KL) 吉隆坡卓越汉语</h1>
            <p>International Mandarin Language</p>
        </div>

        <div class="quote-section">
            <div class="quote-mark">“</div>

            <div class="quote">
                Learning is a treasure that follows its owner everywhere.
            </div>

            <div class="quote-cn">
                学问是随身宝，可带走的财富
            </div>
        </div>
    </div>

    <!-- RIGHT SIDE -->
    <div class="right-panel">

        <div class="login-box">

            <div class="welcome">
                欢迎回来 · WELCOME BACK
            </div>

            <h2 class="login-title">
                Sign in to your account
            </h2>

            <?php if ($error): ?>
                <div class="error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <form method="post" action="">

                <input type="hidden"
                       name="csrf_token"
                       value="<?php echo e(csrf_token()); ?>">

                <div class="form-group">
                    <label>USERNAME / EMAIL ADDRESS</label>
                    <input type="text"
                           name="username_or_email"
                           placeholder="you@example.com"
                           required>
                </div>

                <div class="form-group">
                    <label>PASSWORD</label>
                    <input type="password"
                           name="password"
                           placeholder="••••••••"
                           required>
                </div>

                <button type="submit" class="login-btn">
                    Sign In
                </button>

            </form>

        </div>

    </div>

</div>

</body>
</html>