<?php
/** @var string $error */
/** @var bool   $captcha_enabled */
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>qbcms 管理后台 - 登录</title>
<link rel="stylesheet" href="assets/admin.css">
</head>
<body>
<div class="login-wrap">
    <div class="login-card">
        <h1>qbcms 管理后台</h1>
        <p class="subtitle">请登录后管理您的网站</p>
        <?php if (!empty($error)): ?>
        <div class="error"><?php echo e($error); ?></div>
        <?php endif; ?>
        <form method="post" action="<?php echo admin_url('Login'); ?>">
            <input type="hidden" name="_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
            <div class="form-group">
                <label>用户名</label>
                <input type="text" name="username" value="" placeholder="请输入用户名" required autofocus>
            </div>
            <div class="form-group">
                <label>密码</label>
                <input type="password" name="password" value="" placeholder="请输入密码" required>
            </div>
            <?php if (!empty($captcha_enabled)): ?>
            <div class="form-group captcha-group">
                <label>验证码</label>
                <div class="captcha-row">
                    <input type="text" name="captcha" value="" placeholder="请输入验证码"
                           required autocomplete="off" maxlength="4" class="captcha-input">
                    <img src="<?php echo (SITE_URL ?: ''); ?>/captcha.php?name=admin_login&t=<?php echo time(); ?>"
                         id="captchaImg" alt="验证码" title="点击刷新验证码"
                         class="captcha-img" onclick="refreshCaptcha()">
                </div>
            </div>
            <?php endif; ?>
            <button type="submit" class="btn">登录</button>
        </form>
    </div>
</div>
<?php if (!empty($captcha_enabled)): ?>
<script>
function refreshCaptcha() {
    var img = document.getElementById('captchaImg');
    img.src = '<?php echo (SITE_URL ?: ''); ?>/captcha.php?name=admin_login&t=' + Date.now();
}
</script>
<?php endif; ?>
</body>
</html>
