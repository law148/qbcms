<?php
/**
 * 验证码图片输出入口
 *
 * 访问方式：captcha.php?name=login&t=xxx
 * name 参数区分不同场景的验证码（login / comment / guestbook 等）
 */

// 标记为框架内合法入口（config.php 双保险验证）
define('IN_QBCMS', true);

require __DIR__ . '/config.php';
require APP_PATH . '/Core/Helper.php';
require APP_PATH . '/Core/Captcha.php';

use qbcms\Core\Captcha;

// 统一安全 session（Secure/HttpOnly/SameSite 参数 + CSRF token 初始化）
ensure_session();

// 获取场景名
$name = isset($_GET['name']) ? preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['name']) : 'captcha';

// 输出验证码图片
Captcha::generate($name);
