<?php
namespace controller;

use qbcms\Core\Controller;
use qbcms\Core\Captcha;

/**
 * 前台会员控制器
 * 处理会员注册、登录、退出、修改资料
 *
 * URL: /member/register|/member/login|/member/logout|/member/profile|/member/dashboard
 */
class MemberController extends Controller
{
    /**
     * 渲染会员中心页面（自动注入侧边栏）
     * @param string $template 模板名
     * @param array $data 模板变量
     * @param string $active 侧边栏激活项
     */
    protected function displayMember($template, $data, $active = 'dashboard') {
        $member = member_current();
        $memberData = null;
        if ($member) {
            $memberModel = $this->model('Member');
            $memberData = $memberModel->findById($member['id']);
        }
        $data['member_sidebar'] = member_sidebar($active, $memberData);

        // 生成面包屑
        $labels = [
            'dashboard'    => '会员中心',
            'profile'      => '修改资料',
            'myComments'    => '我的评论',
            'myGuestbook'  => '我的留言',
            'myFavorites'  => '我的收藏',
            'myLikes'      => '我的点赞',
        ];
        $pageName = $labels[$active] ?? '会员中心';
        $breadcrumb = '<a href="/">首页</a> &raquo; '
                     . '<a href="' . member_url('dashboard') . '">会员中心</a>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '会员中心', 'url' => member_url('dashboard')],
        ];
        if ($active !== 'dashboard') {
            $breadcrumb .= ' &raquo; <span>' . e($pageName) . '</span>';
            $schemaItems[] = ['name' => $pageName, 'url' => member_url($active)];
        }
        $data['breadcrumb'] = $breadcrumb;
        $data['breadcrumb_schema'] = breadcrumb_schema($schemaItems);

        $this->display($template, $data);
    }

    /**
     * 会员注册
     */
    public function register() {
        // 检查注册是否开放
        if (site_config('member_register', '1') !== '1') {
            $breadcrumb = '<a href="/">首页</a> &raquo; <span>注册</span>';
            $schemaItems = [
                ['name' => '首页', 'url' => '/'],
                ['name' => '注册', 'url' => member_url('register')],
            ];
            $this->display('member/message', [
                'title'        => '注册关闭',
                'message'      => '当前已关闭会员注册，如需账号请联系管理员。',
                'back_url'     => '/',
                'back_text'    => '返回首页',
                'confirm_link' => '',
                'member_sidebar' => '',
                'breadcrumb'        => $breadcrumb,
                'breadcrumb_schema' => breadcrumb_schema($schemaItems),
            ]);
            return;
        }

        // 已登录则跳转
        if (member_is_logged_in()) {
            redirect(member_url('dashboard'));
        }

        $error = '';
        $success = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $username = input('username', '', 'post');
            $password = input('password', '', 'post');
            $password2 = input('password2', '', 'post');
            $email = input('email', '', 'post');
            $phone = input('phone', '', 'post');
            $displayName = input('display_name', '', 'post');

            // 验证码校验
            if (Captcha::isEnabled('member_login')) {
                $captchaInput = input('captcha', '', 'post');
                if (!Captcha::verify($captchaInput, 'member_login')) {
                    $error = '验证码错误或已过期';
                }
            }

            if (empty($error) && $password !== $password2) {
                $error = '两次输入的密码不一致';
            }

            if (empty($error)) {
                $strength = validate_password_strength($password);
                if (!$strength['valid']) {
                    $error = $strength['message'];
                } else {
                    $memberModel = $this->model('Member');
                    $result = $memberModel->register([
                        'username'     => $username,
                        'password'     => $password,
                        'email'        => $email,
                        'phone'        => $phone,
                        'display_name' => $displayName,
                    ]);

                    if ($result['success']) {
                        // 自动登录（加载角色权限）
                        $member = $memberModel->getByIdWithRole($result['id']);
                        if ($member) {
                            unset($member['password']);
                            member_set_session($member);
                        }

                        // 注册成功通知邮件（后台开启时发送）
                        if (site_config('notify_register', '0') === '1' && !empty($email)) {
                            $regDisplay = $member ? ($member['display_name'] ?: $member['username']) : ($displayName ?: $username);
                            \qbcms\Core\Mailer::sendTemplate('register_welcome', $email, [
                                '{username}'     => $member ? $member['username'] : $username,
                                '{display_name}' => $regDisplay,
                                '{email}'        => $email,
                            ]);
                        }

                        // Hook：注册成功
                        hook('member.after_register', $result['id'], $member ?? null, $result);

                        $success = '注册成功！正在跳转到会员中心...';
                        header('Refresh: 2; url=' . member_url('dashboard'));
                    } else {
                        $error = $result['message'];
                    }
                }
            }
        }

        // 验证码 HTML
        $captchaHtml = '';
        if (Captcha::isEnabled('member_login')) {
            $captchaHtml = $this->renderCaptchaRow('member_login');
        }

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>注册</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '注册', 'url' => member_url('register')],
        ];

        $this->display('member/register', [
            'error'        => !empty($error) ? '<div class="error-box">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '',
            'success'      => !empty($success) ? '<div class="success-box">' . htmlspecialchars($success, ENT_QUOTES, 'UTF-8') . '</div>' : '',
            'form_action'  => member_url('register'),
            'captcha_html' => $captchaHtml,
            'login_url'    => member_url('login'),
            'username'     => input('username', '', 'post'),
            'email'        => input('email', '', 'post'),
            'phone'        => input('phone', '', 'post'),
            'display_name' => strip_tags(trim(input('display_name', '', 'post'))),
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }

    /**
     * 会员登录
     */
    public function login() {
        // 检查登录是否开放
        if (site_config('member_login', '1') !== '1') {
            $breadcrumb = '<a href="/">首页</a> &raquo; <span>登录</span>';
            $schemaItems = [
                ['name' => '首页', 'url' => '/'],
                ['name' => '登录', 'url' => member_url('login')],
            ];
            $this->display('member/message', [
                'title'        => '登录关闭',
                'message'      => '当前已关闭会员登录功能，请联系管理员。',
                'back_url'     => '/',
                'back_text'    => '返回首页',
                'confirm_link' => '',
                'member_sidebar' => '',
                'breadcrumb'        => $breadcrumb,
                'breadcrumb_schema' => breadcrumb_schema($schemaItems),
            ]);
            return;
        }

        if (member_is_logged_in()) {
            redirect(member_url('dashboard'));
        }

        $error = '';
        $success = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $username = input('username', '', 'post');
            $password = input('password', '', 'post');
            $identity = strtolower(trim($username));
            $clientIp = get_client_ip();

            // 登录防爆破：锁定检查
            $lockRemain = login_attempt_lock_remaining('member', $identity);
            if (empty($error) && $lockRemain > 0) {
                $error = '失败次数过多，账号已临时锁定，请 ' . ceil($lockRemain / 60) . ' 分钟后再试';
            }

            // 验证码校验
            if (empty($error) && Captcha::isEnabled('member_login')) {
                $captchaInput = input('captcha', '', 'post');
                if (!Captcha::verify($captchaInput, 'member_login')) {
                    $error = '验证码错误或已过期';
                }
            }

            if (empty($error)) {
                $memberModel = $this->model('Member');
                $result = $memberModel->login($username, $password);

                if ($result['success']) {
                    // 登录成功：清除失败记录 + 会话固定防护
                    login_attempt_clear('member', $identity);
                    session_regenerate_id(true);
                    // 加载会员完整信息（含角色权限）
                    $member = $memberModel->getByIdWithRole($result['member']['id']);
                    if ($member) {
                        unset($member['password']);
                        member_set_session($member);
                    }
                    $success = '登录成功！正在跳转...';
                    $redirect = input('redirect', '', 'post');
                    // M5 修复：开放重定向拦截，仅允许站内相对路径，拒绝带协议/外域 URL
                    if (empty($redirect) || !preg_match('/^\//', $redirect)) {
                        $target = member_url('dashboard');
                    } else {
                        $target = $redirect;
                    }
                    header('Refresh: 2; url=' . $target);

                    // Hook：登录成功
                    hook('member.after_login', $result['member']['id'], $member ?? null);
                } else {
                    // 记录失败次数
                    login_attempt_fail('member', $identity, $clientIp);
                    $error = $result['message'];
                }
            }
        }

        $captchaHtml = '';
        if (Captcha::isEnabled('member_login')) {
            $captchaHtml = $this->renderCaptchaRow('member_login');
        }

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>登录</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '登录', 'url' => member_url('login')],
        ];

        $this->display('member/login', [
            'error'        => !empty($error) ? '<div class="error-box">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '',
            'success'      => !empty($success) ? '<div class="success-box">' . htmlspecialchars($success, ENT_QUOTES, 'UTF-8') . '</div>' : '',
            'form_action'  => member_url('login'),
            'captcha_html' => $captchaHtml,
            'register_url' => member_url('register'),
            'forgot_url'   => member_url('forgot'),
            'username'     => input('username', '', 'post'),
            'redirect'     => input('redirect', '', 'get'),
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }

    /**
     * 退出登录
     */
    public function logout() {
        member_clear_session();
        redirect('/');
    }

    /**
     * AJAX：查询当前会员登录状态（供静态页补偿登录态）
     * 返回 JSON：{ isLoggedIn: true/false, displayName: '...', dashboardUrl: '...', profileUrl: '...', logoutUrl: '...' }
     */
    public function apiStatus() {
        if (member_is_logged_in()) {
            $member = member_current();
            $this->json([
                'isLoggedIn'   => true,
                'displayName'  => $member['display_name'] ?? $member['username'] ?? '会员',
                'dashboardUrl' => member_url('dashboard'),
                'profileUrl'   => member_url('profile'),
                'logoutUrl'    => member_url('logout'),
            ]);
        } else {
            $registerEnabled = (site_config('member_register', '1') === '1');
            $loginEnabled    = (site_config('member_login', '1') === '1');
            $this->json([
                'isLoggedIn'   => false,
                'loginUrl'     => $loginEnabled    ? member_url('login')    : '',
                'registerUrl'  => $registerEnabled ? member_url('register') : '',
            ]);
        }
    }

    /**
     * 找回密码（第一步：输入邮箱发送验证码）
     * URL: /member/forgot
     */
    public function forgot() {
        if (member_is_logged_in()) {
            redirect(member_url('dashboard'));
        }

        $error = '';
        $success = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $email = trim(input('email', '', 'post'));

            if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = '请输入正确的邮箱地址';
            } else {
                $memberModel = $this->model('Member');
                $member = $memberModel->find('email = ?', [$email]);

                if (!$member || (int)$member['status'] !== 1) {
                    // L1 修复：模糊提示，不区分"未注册/已禁用"，防止邮箱枚举
                    $error = '邮箱信息不正确或账号不可用，无法发送验证码';
                } else {
                    // 每日限 3 次：按 email + 当天日期统计（含已用/未用/过期）
                    $startOfDay = strtotime(date('Y-m-d 00:00:00'));
                    $db = \qbcms\Core\Database::getInstance();
                    $table = $db->table('password_resets');
                    $today = (int)$db->fetchColumn(
                        "SELECT COUNT(*) FROM {$table} WHERE email = ? AND created_at >= ?",
                        [$email, $startOfDay]
                    );
                    if ($today >= 3) {
                        $error = '该邮箱今日发送次数已达上限，请明日再试';
                    } else {
                        // 若存在未过期、未使用的验证码，提示已发送，避免重复发信
                        $active = $db->fetch(
                            "SELECT id FROM {$table} WHERE email = ? AND used = 0 AND expires_at >= ? ORDER BY id DESC LIMIT 1",
                            [$email, time()]
                        );
                        if ($active) {
                            $error = '验证码已发送，请查收邮箱（15 分钟内有效）';
                        } else {
                            // H4 修复：改用 CSPRNG 生成验证码
                            $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

                            // 读取邮件模板并发送（先发送，成功后才落库计数）
                            $mailer = \qbcms\Core\Mailer::fromSettings();
                            $tpl = $db->fetch(
                                "SELECT * FROM " . $db->table('email_templates') . " WHERE code = 'password_reset'"
                            );
                            $subject = $tpl['subject'] ?? '找回密码验证码';
                            $body = $tpl['body'] ?? '';
                            $replaceMap = [
                                '{site_name}'    => site_config('site_name', '本站'),
                                '{code}'         => $code,
                                '{display_name}' => $member['display_name'] ?: $member['username'],
                                '{email}'        => $email,
                            ];
                            $subject = str_replace(array_keys($replaceMap), array_values($replaceMap), $subject);
                            $body = str_replace(array_keys($replaceMap), array_values($replaceMap), $body);

                            if (!$mailer->send($email, $subject, $body)) {
                                $error = '邮件发送失败，请检查后台 SMTP 配置或稍后重试';
                            } else {
                                // 发送成功：作废旧验证码并写入新验证码
                                $db->query(
                                    "UPDATE {$table} SET used = 1 WHERE email = ? AND used = 0",
                                    [$email]
                                );
                                $db->insert('password_resets', [
                                    'email'      => $email,
                                    'token'      => $code,
                                    'expires_at' => time() + 15 * 60,
                                    'created_at' => time(),
                                    'used'       => 0,
                                ]);
                                // 跳转到验证码输入页
                                redirect(member_url('resetPassword', ['email' => $email]));
                            }
                        }
                    }
                }
            }
        }

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>找回密码</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '找回密码', 'url' => member_url('forgot')],
        ];

        $this->display('member/forgot', [
            'error'        => !empty($error) ? '<div class="error-box">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '',
            'success'      => !empty($success) ? '<div class="success-box">' . htmlspecialchars($success, ENT_QUOTES, 'UTF-8') . '</div>' : '',
            'form_action'  => member_url('forgot'),
            'login_url'    => member_url('login'),
            'email'        => input('email', '', 'post'),
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }

    /**
     * 找回密码（第二步：输入验证码并设置新密码）
     * URL: /member/resetPassword
     */
    public function resetPassword() {
        if (member_is_logged_in()) {
            redirect(member_url('dashboard'));
        }

        $error = '';
        $success = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $email = trim(input('email', '', 'post'));
            $code = trim(input('code', '', 'post'));
            $password = input('password', '', 'post');
            $password2 = input('password2', '', 'post');

            if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = '邮箱地址不合法';
            } elseif (empty($code) || !preg_match('/^\d{6}$/', $code)) {
                $error = '请输入 6 位数字验证码';
            } elseif ($password !== $password2) {
                $error = '两次输入的密码不一致';
            } else {
                $strength = validate_password_strength($password);
                if (!$strength['valid']) {
                    $error = $strength['message'];
                } else {
                    $db = \qbcms\Core\Database::getInstance();
                $table = $db->table('password_resets');
                // H4 修复：获取最新未用验证码（含 fail_count 字段）
                $row = $db->fetch(
                    "SELECT * FROM {$table} WHERE email = ? AND used = 0 ORDER BY id DESC LIMIT 1",
                    [$email]
                );
                if (!$row) {
                    $error = '验证码错误，请重新输入';
                } elseif ((int)($row['fail_count'] ?? 0) >= 5) {
                    $error = '尝试次数过多，请重新获取验证码';
                } elseif ((int)$row['expires_at'] < time()) {
                    // L8 修复：过期检查前置，过期验证码不再计入失败次数
                    $error = '验证码已过期，请重新获取';
                } elseif ($row['token'] !== $code) {
                    // 记录失败次数
                    $db->exec("UPDATE {$table} SET fail_count = fail_count + 1 WHERE id = ?", [(int)$row['id']]);
                    $error = '验证码错误，请重新输入';
                } else {
                    $memberModel = $this->model('Member');
                    $member = $memberModel->find('email = ?', [$email]);
                    if (!$member) {
                        $error = '会员不存在';
                    } else {
                        // 更新密码并标记验证码已使用
                        $memberModel->updateById($member['id'], [
                            'password' => password_hash($password, PASSWORD_DEFAULT),
                        ]);
                        $db->query(
                            "UPDATE {$table} SET used = 1 WHERE id = ?",
                            [(int)$row['id']]
                        );
                        // 同时作废该邮箱其它未用验证码
                        $db->query(
                            "UPDATE {$table} SET used = 1 WHERE email = ? AND used = 0",
                            [$email]
                        );
                        $success = '密码重置成功，请使用新密码登录';
                        header('Refresh: 2; url=' . member_url('login'));
                    }
                }
                }
            }
        }

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>重置密码</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '重置密码', 'url' => member_url('resetPassword')],
        ];

        $this->display('member/reset', [
            'error'        => !empty($error) ? '<div class="error-box">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '',
            'success'      => !empty($success) ? '<div class="success-box">' . htmlspecialchars($success, ENT_QUOTES, 'UTF-8') . '</div>' : '',
            'form_action'  => member_url('resetPassword'),
            'forgot_url'   => member_url('forgot'),
            'login_url'    => member_url('login'),
            'email'        => input('email', '', 'post') ?: input('email', '', 'get'),
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }

    /**
     * 修改资料
     */
    public function profile() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode(member_url('profile'))]));
        }

        $member = member_current();
        $memberModel = $this->model('Member');
        $memberData = $memberModel->findById($member['id']);

        $error = '';
        $success = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $displayName = strip_tags(trim(input('display_name', '', 'post')));
            if (mb_strlen($displayName) > 30) {
                $displayName = mb_substr($displayName, 0, 30);
            }
            $email       = input('email', '', 'post');
            $phone       = input('phone', '', 'post');
            $qq          = input('qq', '', 'post');
            $wechat      = input('wechat', '', 'post');
            $gender      = (int)input('gender', 0, 'post');
            $address     = input('address', '', 'post');
            $oldPassword = input('old_password', '', 'post');
            $newPassword = input('new_password', '', 'post');
            $newPassword2 = input('new_password2', '', 'post');

            if (empty($displayName)) {
                $displayName = $memberData['username'];
            }

            // 处理头像上传
            $avatar = $memberData['avatar'] ?? '';
            if (!empty($_FILES['avatar']['tmp_name']) && $_FILES['avatar']['error'] === UPLOAD_ERR_OK) {
                $uploadResult = $this->uploadAvatar($_FILES['avatar'], $avatar);
                if (is_array($uploadResult)) {
                    $error = $uploadResult['error'];
                } else {
                    $avatar = $uploadResult;
                }
            }

            if (empty($error)) {
                // 更新基本资料
                $updateData = [
                    'display_name' => $displayName,
                    'email'        => $email,
                    'phone'        => $phone,
                    'qq'           => $qq,
                    'wechat'       => $wechat,
                    'gender'       => $gender,
                    'address'      => $address,
                ];
                if ($avatar !== ($memberData['avatar'] ?? '')) {
                    $updateData['avatar'] = $avatar;
                }

                $memberModel->updateById($member['id'], $updateData);

                // Hook：会员资料修改成功
                hook('member.after_profile_update', $member['id'], $updateData);

                // 修改密码（可选）
                if (!empty($oldPassword) || !empty($newPassword)) {
                    if ($newPassword !== $newPassword2) {
                        $error = '两次输入的新密码不一致';
                    } else {
                        $strength = validate_password_strength($newPassword);
                        if (!$strength['valid']) {
                            $error = $strength['message'];
                        } else {
                            $result = $memberModel->changePassword($member['id'], $oldPassword, $newPassword);
                            if (!$result['success']) {
                                $error = $result['message'];
                            }
                        }
                    }
                }

                if (empty($error)) {
                    // 更新 session 中的会员资料
                    $_SESSION['member_display_name'] = strip_tags($displayName);
                    $_SESSION['member_email']        = $email;
                    $_SESSION['member_avatar']       = $avatar;
                    $_SESSION['member_gender']       = $gender;
                    $_SESSION['member_address']      = $address;
                    $_SESSION['member_qq']           = $qq;
                    $_SESSION['member_wechat']       = $wechat;
                    $success = '资料修改成功！';
                    $memberData = $memberModel->findById($member['id']);
                }
            }
        }

        // 构建头像预览 HTML
        $avatarHtml = $this->renderAvatar($memberData);

        $this->displayMember('member/profile', [
            'error'        => !empty($error) ? '<div class="error-box">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '',
            'success'      => !empty($success) ? '<div class="success-box">' . htmlspecialchars($success, ENT_QUOTES, 'UTF-8') . '</div>' : '',
            'form_action'   => member_url('profile'),
            'member'        => $memberData,
            'avatar_html'   => $avatarHtml,
            'gender_0'      => ((int)($memberData['gender'] ?? 0) === 0) ? 'selected' : '',
            'gender_1'      => ((int)($memberData['gender'] ?? 0) === 1) ? 'selected' : '',
            'gender_2'      => ((int)($memberData['gender'] ?? 0) === 2) ? 'selected' : '',
            'dashboard_url' => member_url('dashboard'),
            'logout_url'    => member_url('logout'),
        ], 'profile');
    }

    /**
     * 处理头像上传
     * @param array $file $_FILES['avatar']
     * @param string $oldAvatar 旧头像路径（用于删除旧文件）
     * @return string|array 新头像路径或错误数组 ['error' => '...']
     */
    private function uploadAvatar($file, $oldAvatar = '') {
        // 扩展名白名单
        $allowedExt  = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $allowedMime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $maxSize = 2 * 1024 * 1024; // 2MB

        // 检查真实文件头（服务端不可信客户端 Content-Type）
        $imageInfo = @getimagesize($file['tmp_name']);
        if (!$imageInfo || !in_array($imageInfo['mime'], $allowedMime, true)) {
            return ['error' => '头像格式错误，仅支持 jpg/png/gif/webp'];
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) {
            return ['error' => '头像格式错误，仅支持 jpg/png/gif/webp'];
        }
        if ($file['size'] > $maxSize) {
            return ['error' => '头像文件过大，最大 2MB'];
        }

        $uploadDir = dirname(__DIR__) . '/uploads/avatar/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $filename = 'avatar_' . time() . '_' . mt_rand(1000, 9999) . '.jpg';
        $filepath = $uploadDir . $filename;

        // 画布重绘：重建图像消除潜在的恶意元数据与图像马
        $rebuilt = $this->rebuildImage($file['tmp_name'], $imageInfo['mime'], $filepath);
        if (!$rebuilt) {
            return ['error' => '头像处理失败，请重试'];
        }

        // 删除旧头像
        if (!empty($oldAvatar)) {
            $oldPath = dirname(__DIR__) . $oldAvatar;
            if (file_exists($oldPath) && is_file($oldPath)) {
                @unlink($oldPath);
            }
        }
        return '/uploads/avatar/' . $filename;
    }

    /**
     * 画布重绘：重建图像文件，消除可能的图像马与恶意元数据
     */
    private function rebuildImage($srcPath, $mime, $destPath) {
        switch ($mime) {
            case 'image/jpeg':
                $src = @imagecreatefromjpeg($srcPath);
                break;
            case 'image/png':
                $src = @imagecreatefrompng($srcPath);
                break;
            case 'image/gif':
                $src = @imagecreatefromgif($srcPath);
                break;
            case 'image/webp':
                $src = @function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : false;
                break;
            default:
                return false;
        }
        if (!$src) {
            return false;
        }

        $width  = imagesx($src);
        $height = imagesy($src);
        if ($width <= 0 || $height <= 0) {
            imagedestroy($src);
            return false;
        }

        // 保持原尺寸直接复制输出为 JPEG（统一输出格式，丢弃所有元数据）
        $dst = imagecreatetruecolor($width, $height);
        imagecopy($dst, $src, 0, 0, 0, 0, $width, $height);
        imagedestroy($src);

        $ok = imagejpeg($dst, $destPath, 90);
        imagedestroy($dst);
        return $ok;
    }

    /**
     * 渲染左侧用户信息卡（大头像+用户名+昵称）
     * @param array $member 会员数据
     * @return string
     */
    private function renderUserCard($member) {
        $avatarHtml = $this->renderAvatar($member, 72);
        $genderMap = ['保密', '男', '女'];
        $genderText = $genderMap[(int)($member['gender'] ?? 0)] ?? '保密';
        $html = '<div class="muser-card">';
        $html .= '<div class="muser-avatar">' . $avatarHtml . '</div>';
        $html .= '<div class="muser-name">' . e($member['display_name'] ?? $member['username']) . '</div>';
        $html .= '<div class="muser-id">@' . e($member['username']) . '</div>';
        $html .= '<div class="muser-meta">' . e($genderText);
        if (!empty($member['address'])) {
            $html .= ' · ' . e(mb_substr($member['address'], 0, 15)) . (mb_strlen($member['address']) > 15 ? '...' : '');
        }
        $html .= '</div>';
        $html .= '</div>';
        return $html;
    }

    /**
     * 渲染会员头像 HTML（已上传则显示图片，否则用首字母圆圈）
     * @param array $member 会员数据
     * @param int $size 圆圈尺寸（px）
     * @return string
     */
    private function renderAvatar($member, $size = 80) {
        $size = (int)$size;
        if (!empty($member['avatar'])) {
            return '<div class="member-avatar-img" style="width:' . $size . 'px;height:' . $size . 'px;">'
                 . '<img src="' . e($member['avatar']) . '" alt="头像" style="width:100%;height:100%;object-fit:cover;border-radius:50%;">'
                 . '</div>';
        }
        $letter = mb_substr($member['display_name'] ?? $member['username'] ?? '?', 0, 1);
        $colors = ['#1a73e8', '#34a853', '#fbbc04', '#ea4335', '#9334e6', '#e67c00'];
        $colorIndex = (int)($member['id'] ?? 0) % count($colors);
        $bg = $colors[$colorIndex];
        $fontSize = max(20, (int)($size * 0.4));
        return '<div class="member-avatar-text" style="width:' . $size . 'px;height:' . $size . 'px;line-height:' . $size . 'px;font-size:' . $fontSize . 'px;background:' . $bg . ';">'
             . e($letter)
             . '</div>';
    }

    /**
     * 会员中心仪表板（基础版，完整版在后续 Todo）
     */
    public function dashboard() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode(member_url('dashboard'))]));
        }

        $member = member_current();
        $memberModel = $this->model('Member');
        $memberData = $memberModel->findById($member['id']);

        // 获取会员的投稿、评论、留言统计
        $articles = $memberModel->getMemberArticles($member['id'], 1, 5);
        $comments = $memberModel->getMemberComments($member['id'], 1, 5);
        $guestbook = $memberModel->getMemberGuestbook($member['id'], 1, 5);

        // 获取会员的收藏、点赞统计
        $favModel = $this->model('ArticleFavorite');
        $likeModel = $this->model('ArticleLike');
        $favorites = $favModel->getMemberFavorites($member['id'], 1, 5);
        $likes = $likeModel->getMemberLikes($member['id'], 1, 5);
        $favHtml = $this->renderFavoritesList($favorites['list']);
        $likeHtml = $this->renderLikesList($likes['list']);

        // 预渲染投稿列表
        $articlesHtml = $this->renderArticlesList($articles['list']);
        // 预渲染评论列表
        $commentsHtml = $this->renderCommentsList($comments['list']);
        // 预渲染留言列表
        $guestbookHtml = $this->renderGuestbookList($guestbook['list']);

        // 预渲染左侧用户信息卡（大头像 + 用户名 + 昵称）
        $userCardHtml = $this->renderUserCard($memberData);

        $this->displayMember('member/dashboard', [
            'member'          => $member,
            'articles_html'   => $articlesHtml,
            'comments_html'    => $commentsHtml,
            'guestbook_html'  => $guestbookHtml,
            'favorites_html'  => $favHtml,
            'likes_html'      => $likeHtml,
            'article_count'   => $articles['total'],
            'comment_count'   => $comments['total'],
            'guestbook_count' => $guestbook['total'],
            'favorite_count'  => $favorites['total'],
            'like_count'      => $likes['total'],
            'profile_url'     => member_url('profile'),
            'contribute_url'  => (SITE_URL ?: '') . '/contribution/create',
            'contribution_list_url' => (SITE_URL ?: '') . '/contribution/list',
            'mycomments_url'  => member_url('myComments'),
            'myguestbook_url' => member_url('myGuestbook'),
            'myfavorites_url' => member_url('myFavorites'),
            'mylikes_url'     => member_url('myLikes'),
            'logout_url'      => member_url('logout'),
        ], 'dashboard');
    }

    /**
     * 我的评论（独立列表页）
     */
    public function myComments() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($_SERVER['REQUEST_URI'] ?? '/')]));
        }

        $member = member_current();
        $memberModel = $this->model('Member');
        $page = max(1, (int)input('page', 1, 'get'));
        $pageSize = 15;

        $result = $memberModel->getMemberComments($member['id'], $page, $pageSize);
        $listHtml = $this->renderCommentsTable($result['list']);

        $this->displayMember('member/comments', [
            'member'      => $member,
            'list_html'   => $listHtml,
            'total'       => $result['total'],
            'page'        => $result['page'],
            'totalPages'  => $result['totalPages'],
            'pagination'  => $this->renderPagination($result['page'], $result['totalPages'], 'myComments'),
        ], 'myComments');
    }

    /**
     * 我的留言（独立列表页）
     */
    public function myGuestbook() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($_SERVER['REQUEST_URI'] ?? '/')]));
        }

        $member = member_current();
        $memberModel = $this->model('Member');
        $page = max(1, (int)input('page', 1, 'get'));
        $pageSize = 15;

        $result = $memberModel->getMemberGuestbook($member['id'], $page, $pageSize);
        $listHtml = $this->renderGuestbookTable($result['list']);

        $this->displayMember('member/guestbook', [
            'member'      => $member,
            'list_html'   => $listHtml,
            'total'       => $result['total'],
            'page'        => $result['page'],
            'totalPages'  => $result['totalPages'],
            'pagination'  => $this->renderPagination($result['page'], $result['totalPages'], 'myGuestbook'),
        ], 'myGuestbook');
    }

    /**
     * 我的收藏列表
     */
    public function myFavorites() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($_SERVER['REQUEST_URI'] ?? '/')]));
        }

        $member = member_current();
        $memberId = (int)$member['id'];
        $page = max(1, (int)input('page', 1, 'get'));
        $pageSize = 15;

        $favModel = $this->model('ArticleFavorite');
        $result = $favModel->getMemberFavorites($memberId, $page, $pageSize);
        $listHtml = $this->renderFavoritesList($result['list']);

        $this->displayMember('member/favorites', [
            'member'      => $member,
            'list_html'   => $listHtml,
            'total'       => $result['total'],
            'page'        => $result['page'],
            'totalPages'  => $result['totalPages'],
            'pagination'  => $this->renderPagination($result['page'], $result['totalPages'], 'myFavorites'),
        ], 'myFavorites');
    }

    /**
     * 我的点赞列表
     */
    public function myLikes() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($_SERVER['REQUEST_URI'] ?? '/')]));
        }

        $member = member_current();
        $memberId = (int)$member['id'];
        $page = max(1, (int)input('page', 1, 'get'));
        $pageSize = 15;

        $likeModel = $this->model('ArticleLike');
        $result = $likeModel->getMemberLikes($memberId, $page, $pageSize);
        $listHtml = $this->renderLikesList($result['list']);

        $this->displayMember('member/likes', [
            'member'      => $member,
            'list_html'   => $listHtml,
            'total'       => $result['total'],
            'page'        => $result['page'],
            'totalPages'  => $result['totalPages'],
            'pagination'  => $this->renderPagination($result['page'], $result['totalPages'], 'myLikes'),
        ], 'myLikes');
    }

    /**
     * 渲染收藏列表 HTML（带分页的独立列表页）
     */
    private function renderFavoritesList($list) {
        if (empty($list)) {
            return '<p class="no-data">暂无收藏</p>';
        }
        $html = '<div class="member-fav-list">';
        foreach ($list as $row) {
            $title = !empty($row['article_title']) ? $row['article_title'] : '文章已删除';
            $articleUrl = !empty($row['article_id']) ? article_url($row['article_id']) : '#';
            $time = format_time($row['create_time'], 'Y-m-d');
            $thumb = !empty($row['article_thumb']) ? '<img src="' . e($row['article_thumb']) . '" alt="" class="fav-thumb">' : '';
            $unfavUrl = '/index.php?c=Article&a=favorite&id=' . (int)$row['article_id'] . '&action=unfavorite_api';

            $html .= '<div class="member-fav-card">';
            $html .= '<div class="fav-thumb-wrap">' . $thumb . '</div>';
            $html .= '<div class="fav-info">';
            $html .= '<a href="' . $articleUrl . '" class="fav-title" target="_blank">' . e($title) . '</a>';
            $html .= '<span class="fav-time">' . e($time) . '</span>';
            $html .= '</div>';
            $html .= '<div class="fav-actions">';
            $html .= '<a href="' . $articleUrl . '" class="btn-link" target="_blank">查看</a>';
            $html .= '<a href="javascript:void(0)" class="btn-link btn-danger-link" onclick="unfavoriteArticle(' . (int)$row['article_id'] . ', this)">取消收藏</a>';
            $html .= '</div>';
            $html .= '</div>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * 渲染点赞列表 HTML（带分页的独立列表页）
     */
    private function renderLikesList($list) {
        if (empty($list)) {
            return '<p class="no-data">暂无点赞记录</p>';
        }
        $html = '<div class="member-like-list">';
        foreach ($list as $row) {
            $title = !empty($row['article_title']) ? $row['article_title'] : '文章已删除';
            $articleUrl = !empty($row['article_id']) ? article_url($row['article_id']) : '#';
            $time = format_time($row['create_time'], 'Y-m-d');

            $html .= '<div class="member-like-card">';
            $html .= '<span class="like-icon">&#128077;</span>';
            $html .= '<a href="' . $articleUrl . '" class="like-title" target="_blank">' . e($title) . '</a>';
            $html .= '<span class="like-time">' . e($time) . '</span>';
            $html .= '<div class="like-actions">';
            $html .= '<a href="' . $articleUrl . '" class="btn-link" target="_blank">查看</a>';
            $html .= '<a href="javascript:void(0)" class="btn-link btn-danger-link" onclick="unlikeArticle(' . (int)$row['article_id'] . ', this)">取消点赞</a>';
            $html .= '</div>';
            $html .= '</div>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * 渲染评论表格 HTML（带分页的独立列表页）
     */
    private function renderCommentsTable($list) {
        if (empty($list)) {
            return '<p class="no-data">暂无评论</p>';
        }
        $base = SITE_URL ?: '';
        $html = '<table class="contribution-table">';
        $html .= '<thead><tr><th>内容</th><th>文章</th><th>时间</th><th>状态</th><th>操作</th></tr></thead>';
        $html .= '<tbody>';
        foreach ($list as $row) {
            $statusText = $row['status'] == 1 ? '<span class="badge-ok">已审核</span>' : '<span class="badge-pending">待审核</span>';
            $time = format_time($row['create_time'], 'Y-m-d');
            $title = !empty($row['article_title']) ? $row['article_title'] : '文章已删除';
            $content = e(mb_substr($row['content'], 0, 50)) . (mb_strlen($row['content']) > 50 ? '...' : '');
            $editUrl = member_url('editComment', ['id' => (int)$row['id']]);
            $deleteUrl = member_url('deleteComment', ['id' => (int)$row['id']]);
            $articleUrl = !empty($row['article_id']) ? article_url($row['article_id']) : '#';
            $html .= '<tr>';
            $html .= '<td>' . $content . '</td>';
            $html .= '<td><a href="' . $articleUrl . '" target="_blank">' . e($title) . '</a></td>';
            $html .= '<td>' . e($time) . '</td>';
            $html .= '<td>' . $statusText . '</td>';
            $html .= '<td><a href="' . $editUrl . '" class="btn-link">编辑</a> <form method="post" action="' . $deleteUrl . '" style="display:inline" onsubmit="return confirm(\'确定删除这条评论吗？\')"><button type="submit" class="btn-link btn-danger-link">删除</button></form></td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
        return $html;
    }

    /**
     * 渲染留言表格 HTML（带分页的独立列表页）
     */
    private function renderGuestbookTable($list) {
        if (empty($list)) {
            return '<p class="no-data">暂无留言</p>';
        }
        $base = SITE_URL ?: '';
        // 类别缓存
        $gbModel = $this->model('Guestbook');
        $catList = $gbModel->getCategoryList();
        $catMap = [];
        foreach ($catList as $c) {
            $catMap[(int)$c['id']] = $c['name'];
        }
        $html = '<div class="member-gb-list">';
        foreach ($list as $row) {
            $statusText = $row['status'] == 1 ? '<span class="badge-ok">已审核</span>' : '<span class="badge-pending">待审核</span>';
            $time = format_time($row['create_time'], 'Y-m-d H:i');
            $catName = isset($catMap[(int)$row['category_id']]) ? e($catMap[(int)$row['category_id']]) : '<span class="text-muted">-</span>';
            $privateTag = !empty($row['is_private']) ? '<span class="private-badge">私密</span>' : '<span class="public-badge">公开</span>';
            $editUrl = member_url('editGuestbook', ['id' => (int)$row['id']]);
            $deleteUrl = member_url('deleteGuestbook', ['id' => (int)$row['id']]);

            $deleteUrl = member_url('deleteGuestbook', ['id' => (int)$row['id']]);
            $html .= '<div class="member-gb-card">';
            $html .= '<div class="member-gb-header">';
            $html .= '<span class="member-gb-cat">' . $catName . '</span>';
            $html .= '<span class="member-gb-private">' . $privateTag . '</span>';
            $html .= '<span class="member-gb-time">' . e($time) . '</span>';
            $html .= '<span class="member-gb-status">' . $statusText . '</span>';
            $html .= '</div>';
            $html .= '<div class="member-gb-content">' . nl2br(e($row['content'])) . '</div>';
            if (!empty($row['reply'])) {
                $replyTime = !empty($row['reply_time']) ? format_time($row['reply_time'], 'Y-m-d H:i') : '';
                $html .= '<div class="member-gb-reply">';
                $html .= '<div class="member-gb-reply-label">管理员回复</div>';
                $html .= '<div class="member-gb-reply-text">' . nl2br(e($row['reply'])) . '</div>';
                if ($replyTime) {
                    $html .= '<div class="member-gb-reply-time">' . e($replyTime) . '</div>';
                }
                $html .= '</div>';
            }
            $html .= '<div class="member-gb-actions">';
            $html .= '<a href="' . $editUrl . '" class="btn-link">编辑</a>';
            $html .= '<a href="' . $deleteUrl . '" class="btn-link btn-danger-link">删除</a>';
            $html .= '</div>';
            $html .= '</div>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * 渲染分页 HTML
     */
    private function renderPagination($page, $totalPages, $action) {
        if ($totalPages <= 1) return '';
        $base = member_url($action);
        $sep = (strpos($base, '?') !== false) ? '&' : '?';
        $html = '<div class="pagination">';
        if ($page > 1) {
            $html .= '<a href="' . $base . $sep . 'page=' . ($page - 1) . '">上一页</a>';
        } else {
            $html .= '<span class="disabled">上一页</span>';
        }
        $start = max(1, $page - 2);
        $end = min($totalPages, $page + 2);
        for ($i = $start; $i <= $end; $i++) {
            if ($i == $page) {
                $html .= '<span class="current">' . $i . '</span>';
            } else {
                $html .= '<a href="' . $base . $sep . 'page=' . $i . '">' . $i . '</a>';
            }
        }
        if ($page < $totalPages) {
            $html .= '<a href="' . $base . $sep . 'page=' . ($page + 1) . '">下一页</a>';
        } else {
            $html .= '<span class="disabled">下一页</span>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * 渲染验证码行 HTML
     */
    private function renderCaptchaRow($name) {
        $html = '<div class="captcha-row">';
        $html .= '<input type="text" name="captcha" class="captcha-input" placeholder="验证码" required>';
        $html .= '<img src="/captcha.php?name=' . $name . '" class="captcha-img" alt="验证码" onclick="this.src=\'/captcha.php?name=' . $name . '&_=\'+Date.now()">';
        $html .= '</div>';
        return $html;
    }

    /**
     * 渲染投稿列表 HTML（仪表板用，含编辑/删除链接）
     */
    private function renderArticlesList($list) {
        if (empty($list)) {
            return '<p class="no-data">暂无投稿</p>';
        }
        $base = SITE_URL ?: '';
        $html = '<ul class="member-list">';
        foreach ($list as $row) {
            $statusText = $row['status'] == 1 ? '<span class="badge-ok">已发布</span>' : '<span class="badge-pending">待审核</span>';
            $time = format_time($row['create_time'], 'Y-m-d');
            $editUrl = (SITE_URL ?: '') . '/contribution/edit?id=' . (int)$row['id'];
            $deleteUrl = (SITE_URL ?: '') . '/contribution/delete?id=' . (int)$row['id'];
            $html .= '<li>';
            $html .= '<span class="item-status">' . $statusText . '</span>';
            $html .= '<a href="' . article_url($row['id']) . '" class="item-title">' . e($row['title']) . '</a>';
            $html .= '<span class="item-time">' . e($time) . '</span>';
            $html .= '<span class="item-actions">';
            $html .= '<a href="' . $editUrl . '" class="btn-link">编辑</a>';
            $html .= '<form method="post" action="' . $deleteUrl . '" style="display:inline" onsubmit="return confirm(\'确定删除这条评论吗？\')"><button type="submit" class="btn-link btn-danger-link">删除</button></form>';
            $html .= '</span>';
            $html .= '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    /**
     * 渲染评论列表 HTML（仪表板用，含编辑/删除链接）
     */
    private function renderCommentsList($list) {
        if (empty($list)) {
            return '<p class="no-data">暂无评论</p>';
        }
        $base = SITE_URL ?: '';
        $html = '<ul class="member-list">';
        foreach ($list as $row) {
            $statusText = $row['status'] == 1 ? '<span class="badge-ok">已审核</span>' : '<span class="badge-pending">待审核</span>';
            $time = format_time($row['create_time'], 'Y-m-d');
            $title = !empty($row['article_title']) ? $row['article_title'] : '文章已删除';
            $editUrl = member_url('editComment', ['id' => (int)$row['id']]);
            $deleteUrl = member_url('deleteComment', ['id' => (int)$row['id']]);
            $html .= '<li>';
            $html .= '<span class="item-status">' . $statusText . '</span>';
            $html .= '<span class="item-title">' . e(mb_substr($row['content'], 0, 40)) . '</span>';
            $html .= '<span class="item-time">' . e($time) . '</span>';
            $html .= '<span class="item-actions">';
            $html .= '<a href="' . $editUrl . '" class="btn-link">编辑</a>';
            $html .= '<form method="post" action="' . $deleteUrl . '" style="display:inline" onsubmit="return confirm(\'确定删除这条评论吗？\')"><button type="submit" class="btn-link btn-danger-link">删除</button></form>';
            $html .= '</span>';
            $html .= '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    /**
     * 渲染留言列表 HTML（仪表板用，含编辑/删除链接）
     */
    private function renderGuestbookList($list) {
        if (empty($list)) {
            return '<p class="no-data">暂无留言</p>';
        }
        $base = SITE_URL ?: '';
        $html = '<ul class="member-list">';
        foreach ($list as $row) {
            $statusText = $row['status'] == 1 ? '<span class="badge-ok">已审核</span>' : '<span class="badge-pending">待审核</span>';
            $time = format_time($row['create_time'], 'Y-m-d');
            $editUrl = member_url('editGuestbook', ['id' => (int)$row['id']]);
            $deleteUrl = member_url('deleteGuestbook', ['id' => (int)$row['id']]);
            $html .= '<li>';
            $html .= '<span class="item-status">' . $statusText . '</span>';
            $html .= '<span class="item-title">' . e(mb_substr($row['content'], 0, 40)) . '</span>';
            $html .= '<span class="item-time">' . e($time) . '</span>';
            $html .= '<span class="item-actions">';
            $html .= '<a href="' . $editUrl . '" class="btn-link">编辑</a>';
            $html .= '<form method="post" action="' . $deleteUrl . '" style="display:inline" onsubmit="return confirm(\'确定删除这条评论吗？\')"><button type="submit" class="btn-link btn-danger-link">删除</button></form>';
            $html .= '</span>';
            $html .= '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    /**
     * 编辑评论（仅自己的评论）
     */
    public function editComment() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($_SERVER['REQUEST_URI'] ?? '/')]));
        }

        $member = member_current();
        $id = (int)input('id', 0, 'get');
        $commentModel = $this->model('Comment');
        $comment = $commentModel->findById($id);

        if (!$comment || (int)$comment['member_id'] !== (int)$member['id']) {
            $this->displayMember('member/message', [
                'title'        => '评论不存在',
                'message'      => '您要编辑的评论不存在或无权编辑。',
                'back_url'     => member_url('myComments'),
                'back_text'    => '返回我的评论',
                'confirm_link' => '',
            ], 'myComments');
            return;
        }

        $error = '';
        $success = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $content = trim(input('content', '', 'post'));
            if (empty($content)) {
                $error = '评论内容不能为空';
            } elseif (mb_strlen($content) > 1000) {
                $error = '评论内容不能超过1000字';
            } else {
                // Reset status to pending if was published
                $newStatus = ($comment['status'] == 1) ? 0 : $comment['status'];
                $commentModel->updateById($id, [
                    'content' => $content,
                    'status'  => $newStatus,
                ]);
                $success = '评论修改成功！';
                $comment = $commentModel->findById($id);
            }
        }

        $errorHtml = !empty($error) ? '<div class="error-box">' . e($error) . '</div>' : '';
        $successHtml = !empty($success) ? '<div class="success-box">' . e($success) . '</div>' : '';

        $this->displayMember('member/edit_comment', [
            'member'      => $member,
            'comment'     => $comment,
            'error'       => $errorHtml,
            'success'     => $successHtml,
            'form_action' => member_url('editComment', ['id' => $id]),
            'dashboard_url' => member_url('dashboard'),
        ], 'dashboard');
    }

    /**
     * 删除评论（仅自己的评论，含确认）
     */
    public function deleteComment() {
        if (!member_is_logged_in()) {
            redirect(member_url('login'));
        }

        $member = member_current();
        $id = (int)input('id', 0, 'post');

        $commentModel = $this->model('Comment');
        $comment = $commentModel->findById($id);

        if (!$comment || (int)$comment['member_id'] !== (int)$member['id']) {
            $this->displayMember('member/message', [
                'title'        => '评论不存在',
                'message'      => '您要删除的评论不存在或无权删除。',
                'back_url'     => member_url('myComments'),
                'back_text'    => '返回我的评论',
                'confirm_link' => '',
            ], 'myComments');
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && input('confirm', 0, 'post')) {
            $commentModel->deleteById($id);
            redirect(member_url('myComments'));
        }

        $this->displayMember('member/message', [
            'title'        => '确认删除',
            'message'      => '确定要删除这条评论吗？此操作不可恢复。',
            'back_url'     => member_url('myComments'),
            'back_text'    => '取消',
            'confirm_link' => '<span class="sep">|</span><form method="post" action="' . member_url('deleteComment', ['id' => $id]) . '" style="display:inline"><input type="hidden" name="confirm" value="1"><button type="submit" class="btn-danger-link">确认删除</button></form>',
        ], 'myComments');
    }

    /**
     * 编辑留言（仅自己的留言）
     */
    public function editGuestbook() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($_SERVER['REQUEST_URI'] ?? '/')]));
        }

        $member = member_current();
        $id = (int)input('id', 0, 'get');
        $guestbookModel = $this->model('Guestbook');
        $entry = $guestbookModel->findById($id);

        if (!$entry || (int)$entry['member_id'] !== (int)$member['id']) {
            $this->displayMember('member/message', [
                'title'        => '留言不存在',
                'message'      => '您要编辑的留言不存在或无权编辑。',
                'back_url'     => member_url('myGuestbook'),
                'back_text'    => '返回我的留言',
                'confirm_link' => '',
            ], 'myGuestbook');
            return;
        }

        $error = '';
        $success = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $content = trim(input('content', '', 'post'));
            $phone = trim(input('phone', '', 'post'));
            if (empty($content)) {
                $error = '留言内容不能为空';
            } elseif (mb_strlen($content) > 1000) {
                $error = '留言内容不能超过1000字';
            } else {
                $newStatus = ($entry['status'] == 1) ? 0 : $entry['status'];
                $guestbookModel->updateById($id, [
                    'content' => $content,
                    'phone'   => $phone,
                    'status'  => $newStatus,
                ]);
                $success = '留言修改成功！';
                $entry = $guestbookModel->findById($id);
            }
        }

        $errorHtml = !empty($error) ? '<div class="error-box">' . e($error) . '</div>' : '';
        $successHtml = !empty($success) ? '<div class="success-box">' . e($success) . '</div>' : '';

        $this->displayMember('member/edit_guestbook', [
            'member'      => $member,
            'entry'       => $entry,
            'error'       => $errorHtml,
            'success'     => $successHtml,
            'form_action' => member_url('editGuestbook', ['id' => $id]),
            'dashboard_url' => member_url('myGuestbook'),
        ], 'myGuestbook');
    }

    /**
     * 删除留言（仅自己的留言，含确认）
     */
    public function deleteGuestbook() {
        if (!member_is_logged_in()) {
            redirect(member_url('login'));
        }

        $member = member_current();
        $id = (int)input('id', 0, 'post');

        $guestbookModel = $this->model('Guestbook');
        $entry = $guestbookModel->findById($id);

        if (!$entry || (int)$entry['member_id'] !== (int)$member['id']) {
            $this->displayMember('member/message', [
                'title'        => '留言不存在',
                'message'      => '您要删除的留言不存在或无权删除。',
                'back_url'     => member_url('myGuestbook'),
                'back_text'    => '返回我的留言',
                'confirm_link' => '',
            ], 'myGuestbook');
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && input('confirm', 0, 'post')) {
            $guestbookModel->deleteById($id);
            redirect(member_url('myGuestbook'));
        }

        $this->displayMember('member/message', [
            'title'        => '确认删除',
            'message'      => '确定要删除这条留言吗？此操作不可恢复。',
            'back_url'     => member_url('myGuestbook'),
            'back_text'    => '取消',
            'confirm_link' => '<span class="sep">|</span><form method="post" action="' . member_url('deleteGuestbook', ['id' => $id]) . '" style="display:inline"><input type="hidden" name="confirm" value="1"><button type="submit" class="btn-danger-link">确认删除</button></form>',
        ], 'myGuestbook');
    }

}
