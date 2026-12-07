<?php
namespace controller;

use qbcms\Core\Controller;
use qbcms\Core\Captcha;
use qbcms\Core\InteractionTarget;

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
        // 会员中心统一权限守卫：权限键与侧边栏菜单同源（\qbcms\Core\MemberMenu），
        // 保证「菜单里看得见的入口」与「直接访问可达的页面」完全一致。
        // 提示类页面（member/message）不受守卫影响，否则「未找到 / 已删除」等提示
        // 会被无权限提示覆盖，反而看不清真实原因。
        if ($template !== 'member/message' && !$this->memberEntryAllowed($active)) {
            $this->renderMemberNoPermission($active);
            return;
        }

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
            'myBusiness'     => '我的业务',
            'myMessages'     => '我的消息',
            'myApplications' => '我的应聘',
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
     * 会员中心入口是否对当前会员开放（与侧边栏菜单注册表同口径）
     *
     * 未在注册表的项、以及权限键为空的项（如「我的点赞」）只要求登录，
     * 登录检查仍由各页面自身负责；其余按会员角色权限键判定。
     *
     * @param string $active 菜单键名
     * @return bool
     */
protected function memberEntryAllowed($active) {
        $items = \qbcms\Core\MemberMenu::all();
        $key   = (string)$active;
        $def   = (isset($items[$key]) && is_array($items[$key])) ? $items[$key] : null;

        // 权限层：权限键为空表示仅需登录（登录检查仍由各页面自身负责）
        $perm = $def ? (string)(isset($def['permission']) ? $def['permission'] : '') : '';
        if ($perm !== '' && !member_has_permission($perm)) {
            return false;
        }

        // 业务层（B2）：biz 型入口除权限外还须通过 BizGate 三层判定
        // （启用开关 → 栏目已发布可见 → 角色有权限），与侧边栏入口渲染共用同一判定，
        // 保证「菜单里看不见的入口」直接访问同样被拒。
        if ($def && !empty($def['biz']) && class_exists('\qbcms\Core\BizGate')) {
            try {
                if (!\qbcms\Core\BizGate::canEnter(\qbcms\Core\BizGate::currentPerms(), (string)$def['biz'])) {
                    return false;
                }
            } catch (\Throwable $e) {
                return false;
            }
        }
        return true;
    }

    /**
     * 无权限时的提示页（不重定向，避免在受限页面之间来回跳）
     *
     * @param string $active 菜单键名（用于取显示名与侧边栏高亮）
     */
    protected function renderMemberNoPermission($active) {
        $member     = member_current();
        $memberData = null;
        if ($member) {
            $memberData = $this->model('Member')->findById($member['id']);
        }
        $items = \qbcms\Core\MemberMenu::all();
        $label = (isset($items[$active]['label']) && is_array($items[$active]))
            ? (string)$items[$active]['label'] : '该功能';

        $this->display('member/message', [
            'title'          => '暂无权限',
            'message'        => '您的会员账号暂无「' . e($label) . '」的使用权限，请联系管理员开通。',
            'back_url'       => member_url('dashboard'),
            'back_text'      => '返回会员中心',
            'confirm_link'   => '',
            'member_sidebar' => member_sidebar((string)$active, $memberData),
        ]);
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
            // 手机号统一归一化为 11 位，保证与「短信找回密码」按手机号匹配时口径一致
            $phoneRaw = trim((string)input('phone', '', 'post'));
            $phone = $phoneRaw === '' ? '' : \qbcms\Core\Sms::normalizePhone($phoneRaw);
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

            // 填了手机号但不是合法 11 位手机号时明确报错，避免静默丢弃后无法用短信找回
            if (empty($error) && $phoneRaw !== '' && $phone === '') {
                $error = '手机号格式不正确，请填写 11 位手机号';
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

                        // 注册成功欢迎短信（后台开启且填写了手机号时发送）
                        if (site_config('sms_notify_register', '0') === '1' && !empty($phone)) {
                            $regDisplay = $member ? ($member['display_name'] ?: $member['username']) : ($displayName ?: $username);
                            \qbcms\Core\Sms::notify(
                                $phone,
                                $regDisplay . '，欢迎加入 {site_name}，账号已注册成功。'
                            );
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
     * SEC-10：解析登录后的站内跳转目标
     *
     * 只接受单斜杠开头的站内绝对路径；拒绝 //host（协议相对跳转）、反斜杠、
     * CR/LF（Refresh 响应头注入）等非法输入，异常值回退到会员中心。
     *
     * @param  string $redirect
     * @return string
     */
    private function resolveLoginRedirect($redirect) {
        $redirect = trim((string)$redirect);
        if ($redirect === '' || !preg_match('#^/(?!/)[^\r\n\\\\]*$#', $redirect)) {
            return member_url('dashboard');
        }
        return $redirect;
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
                    $target = $this->resolveLoginRedirect(input('redirect', '', 'post'));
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
     * 找回密码（第一步：邮箱 / 手机 双通道发送验证码）
     * URL: /member/forgot
     */
    public function forgot() {
        if (member_is_logged_in()) {
            redirect(member_url('dashboard'));
        }

        $error = '';
        $success = '';

        // 手机通道仅在短信已开启、接入参数齐全且配置了验证码模板时出现
        $phoneAvailable = \qbcms\Core\Sms::isCodeReady();
        $phoneRequested = ((input('channel', '', 'post') ?: input('channel', '', 'get')) === 'phone');
        $channel = ($phoneRequested && $phoneAvailable) ? 'phone' : 'email';
        $emailInput = trim(input('email', '', 'post'));
        $phoneInput = trim(input('phone', '', 'post'));

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if ($phoneRequested && !$phoneAvailable) {
                $error = '当前站点未开启手机找回密码，请使用邮箱找回';
            } elseif ($channel === 'phone') {
                $phone = \qbcms\Core\Sms::normalizePhone($phoneInput);
                if ($phone === '') {
                    $error = '请输入正确的手机号';
                } else {
                    // SEC-14：未注册 / 已禁用 / 今日超限 / 发送失败一律不区分，统一进入验证码页
                    $this->issuePasswordResetCode('phone', $phone);
                    redirect(member_url('resetPassword', ['channel' => 'phone', 'phone' => $phone]));
                }
            } elseif (empty($emailInput) || !filter_var($emailInput, FILTER_VALIDATE_EMAIL)) {
                $error = '请输入正确的邮箱地址';
            } else {
                // SEC-14：不区分“未注册 / 已禁用 / 已有验证码 / 今日超限 / 发信失败”，
                // 所有合法邮箱统一进入验证码页；上述差异只写后台日志，不进入页面响应。
                $this->issuePasswordResetCode('email', $emailInput);
                redirect(member_url('resetPassword', ['channel' => 'email', 'email' => $emailInput]));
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
            'email'        => $emailInput,
            'channel'      => $channel,
            'channel_tabs' => $phoneAvailable ? $this->buildChannelTabs($channel) : '',
            'identity_fields' => $this->buildIdentityFields($channel, $emailInput, $phoneInput),
            'identity_hint'   => $phoneAvailable
                ? '验证码 15 分钟内有效，同一邮箱或手机号每日最多发送 3 次。'
                : '验证码 15 分钟内有效，每邮箱每日最多发送 3 次。',
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }

    /**
     * 通道选择（邮箱 / 手机）HTML
     *
     * @param string $channel 当前通道 email|phone
     * @return string
     */
    private function buildChannelTabs($channel) {
        $items = ['email' => '邮箱找回', 'phone' => '手机找回'];
        $html = '<div class="auth-channels" style="display:flex;gap:20px;margin:0 0 18px;font-size:14px;color:#555;">';
        foreach ($items as $key => $label) {
            $checked = $channel === $key ? ' checked' : '';
            $html .= '<label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;font-weight:400;">'
                . '<input type="radio" name="channel" value="' . $key . '"' . $checked
                . ' onchange="qbcmsSwitchChannel(this.value)">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
                . '</label>';
        }
        return $html . '</div>';
    }

    /**
     * 身份输入区（邮箱 / 手机两组，按通道切换显示）HTML
     *
     * @param string $channel 当前通道
     * @param string $email   回填邮箱
     * @param string $phone   回填手机号
     * @return string
     */
    private function buildIdentityFields($channel, $email, $phone) {
        $emailStyle = $channel === 'email' ? '' : 'display:none;';
        $phoneStyle = $channel === 'phone' ? '' : 'display:none;';
        return '<div class="form-group" data-channel="email" style="' . $emailStyle . '">'
            . '<label>注册邮箱 <span class="required">*</span></label>'
            . '<input type="email" name="email" value="' . htmlspecialchars((string)$email, ENT_QUOTES, 'UTF-8') . '" placeholder="请输入注册时填写的邮箱">'
            . '</div>'
            . '<div class="form-group" data-channel="phone" style="' . $phoneStyle . '">'
            . '<label>注册手机号 <span class="required">*</span></label>'
            . '<input type="text" name="phone" inputmode="numeric" maxlength="11" value="' . htmlspecialchars((string)$phone, ENT_QUOTES, 'UTF-8') . '" placeholder="请输入注册时填写的手机号">'
            . '</div>';
    }

    /**
     * 给 password_resets 补 channel / target / fail_count 三列（幂等，兼容历史数据）
     *
     * 历史行没有通道信息，统一按 email 通道迁移：channel='email'、target=email。
     * fail_count 在早期安装的库里缺失（安装 DDL 后来才补上该列），而本版校验码逻辑
     * 以「fail_count >= 5 视为作废」为准，缺列会让查询直接报错，故一并补齐。
     */
    private function ensurePasswordResetChannel() {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $ddl = new \qbcms\Core\Db\DDL();
            $ddl->addColumn('password_resets', 'channel', [
                'type' => 'text', 'length' => 16, 'nullable' => false, 'default' => 'email',
            ]);
            $ddl->addColumn('password_resets', 'target', [
                'type' => 'text', 'length' => 128, 'nullable' => false, 'default' => '',
            ]);
            $ddl->addColumn('password_resets', 'fail_count', [
                'type' => 'int', 'nullable' => false, 'default' => 0,
            ]);
            $db = \qbcms\Core\Database::getInstance();
            $table = $db->table('password_resets');
            $db->exec("UPDATE {$table} SET channel = 'email' WHERE channel IS NULL OR channel = ''");
            $db->exec("UPDATE {$table} SET target = email WHERE target IS NULL OR target = ''");
        } catch (\Throwable $e) {
            \qbcms\Core\Log::record('member', 'password_reset', 0, '找回密码表结构升级失败：' . $e->getMessage());
        }
    }

    /**
     * 下发找回密码验证码（邮箱 / 手机）
     *
     * 统一策略：同一身份每日最多 3 次；已有未过期验证码不重复下发；
     * 发送成功后才落库，避免发送失败占用额度。
     *
     * @param string $channel  email|phone
     * @param string $identity 已规范化的邮箱或手机号
     * @return bool 是否已下发
     */
    private function issuePasswordResetCode($channel, $identity) {
        if ($identity === '') {
            return false;
        }
        $memberModel = $this->model('Member');
        $member = $memberModel->find($channel === 'phone' ? 'phone = ?' : 'email = ?', [$identity]);
        // SEC-14：会员不存在或已禁用时静默返回，调用方仍按成功跳转
        if (!$member || (int)$member['status'] !== 1) {
            return false;
        }
        // 同一手机号对应多个会员账号时拒绝自助重置，避免重置到非本人账号（静默 + 后台日志）
        if ($channel === 'phone' && (int)$memberModel->count('phone = ?', [$identity]) > 1) {
            \qbcms\Core\Log::record('member', 'password_reset', 0, '手机号关联多个会员账号，已拒绝短信找回：' . \qbcms\Core\Sms::maskPhone($identity));
            return false;
        }

        try {
            $this->ensurePasswordResetChannel();
            $db = \qbcms\Core\Database::getInstance();
            $table = $db->table('password_resets');

            // 每日限 3 次：按 channel + target + 当天日期统计（含已用/未用/过期）
            $startOfDay = strtotime(date('Y-m-d 00:00:00'));
            $today = (int)$db->fetchColumn(
                "SELECT COUNT(*) FROM {$table} WHERE channel = ? AND target = ? AND created_at >= ?",
                [$channel, $identity, $startOfDay]
            );
            // 已有未过期验证码时不重复下发（用户可直接使用上一条）
            // 失败次数已达上限（5 次）的验证码视为作废：否则会因「已有未过期验证码」拦住重新获取，
            // 让用户被锁死到验证码自然过期（最长 15 分钟）
            $active = $db->fetch(
                "SELECT id FROM {$table} WHERE channel = ? AND target = ? AND used = 0
                 AND COALESCE(fail_count, 0) < 5 AND expires_at >= ? ORDER BY id DESC LIMIT 1",
                [$channel, $identity, time()]
            );
            if ($today >= 3 || $active) {
                return false;
            }

            // H4 修复：CSPRNG 生成验证码
            $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            if ($channel === 'phone') {
                $result = \qbcms\Core\Sms::sendCode($identity, $code);
                if (empty($result['ok'])) {
                    \qbcms\Core\Log::record('member', 'password_reset', (int)$member['id'], '找回密码短信发送失败：' . ($result['message'] ?? '未知原因'));
                    return false;
                }
            } else {
                if (!$this->sendPasswordResetMail($identity, $member, $code)) {
                    return false;
                }
            }

            // 发送成功：作废旧验证码并写入新验证码
            $db->query("UPDATE {$table} SET used = 1 WHERE channel = ? AND target = ? AND used = 0", [$channel, $identity]);
            $db->insert('password_resets', [
                'email'      => $channel === 'email' ? $identity : '',
                'channel'    => $channel,
                'target'     => $identity,
                'token'      => $code,
                'expires_at' => time() + 15 * 60,
                'created_at' => time(),
                'used'       => 0,
            ]);
            return true;
        } catch (\Throwable $e) {
            \qbcms\Core\Log::record('member', 'password_reset', (int)($member['id'] ?? 0), '找回密码流程异常：' . $e->getMessage());
            return false;
        }
    }

    /**
     * 发送找回密码验证码邮件（模板 code = password_reset）
     *
     * @param string $email
     * @param array  $member
     * @param string $code
     * @return bool
     */
    private function sendPasswordResetMail($email, array $member, $code) {
        try {
            $db = \qbcms\Core\Database::getInstance();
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
                \qbcms\Core\Log::record('member', 'password_reset', (int)$member['id'], '验证码邮件发送失败');
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            \qbcms\Core\Log::record('member', 'password_reset', (int)($member['id'] ?? 0), '验证码邮件异常：' . $e->getMessage());
            return false;
        }
    }

    /**
     * 找回密码（第二步：输入验证码并设置新密码，邮箱 / 手机双通道）
     * URL: /member/resetPassword
     */
    public function resetPassword() {
        if (member_is_logged_in()) {
            redirect(member_url('dashboard'));
        }

        $error = '';
        $success = '';

        $channel = (input('channel', '', 'post') ?: input('channel', '', 'get')) === 'phone' ? 'phone' : 'email';
        if ($channel === 'phone' && !\qbcms\Core\Sms::isCodeReady()) {
            $channel = 'email';
        }
        $email = trim((string)(input('email', '', 'post') ?: input('email', '', 'get')));
        $phone = \qbcms\Core\Sms::normalizePhone((string)(input('phone', '', 'post') ?: input('phone', '', 'get')));
        $identity = $channel === 'phone' ? $phone : $email;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $code = trim(input('code', '', 'post'));
            $password = input('password', '', 'post');
            $password2 = input('password2', '', 'post');

            if ($identity === '' || ($channel === 'email' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                $error = $channel === 'phone' ? '手机号不合法' : '邮箱地址不合法';
            } elseif (empty($code) || !preg_match('/^\d{6}$/', $code)) {
                $error = '请输入 6 位数字验证码';
            } elseif ($password !== $password2) {
                $error = '两次输入的密码不一致';
            } else {
                $strength = validate_password_strength($password);
                if (!$strength['valid']) {
                    $error = $strength['message'];
                } else {
                    $this->ensurePasswordResetChannel();
                    $db = \qbcms\Core\Database::getInstance();
                    $table = $db->table('password_resets');
                    // H4 修复：获取该通道该身份最新未用验证码（含 fail_count 字段）
                    $row = $db->fetch(
                        "SELECT * FROM {$table} WHERE channel = ? AND target = ? AND used = 0 ORDER BY id DESC LIMIT 1",
                        [$channel, $identity]
                    );
                    // 兼容升级前的历史行（只有 email、没有 channel/target）
                    if (!$row && $channel === 'email') {
                        $row = $db->fetch(
                            "SELECT * FROM {$table} WHERE email = ? AND used = 0 ORDER BY id DESC LIMIT 1",
                            [$email]
                        );
                    }
                    if (!$row) {
                        $error = '验证码错误，请重新输入';
                    } elseif ((int)($row['fail_count'] ?? 0) >= 5) {
                        $error = '尝试次数过多，请重新获取验证码';
                    } elseif ((int)$row['expires_at'] < time()) {
                        // L8 修复：过期检查前置，过期验证码不再计入失败次数
                        $error = '验证码已过期，请重新获取';
                    } elseif (!hash_equals((string)$row['token'], $code)) {
                        // 记录失败次数
                        $db->exec("UPDATE {$table} SET fail_count = fail_count + 1 WHERE id = ?", [(int)$row['id']]);
                        $error = '验证码错误，请重新输入';
                    } else {
                        $memberModel = $this->model('Member');
                        $member = $memberModel->find(
                            $channel === 'phone' ? 'phone = ?' : 'email = ?',
                            [$identity]
                        );
                        if (!$member) {
                            $error = '会员不存在';
                        } elseif ($channel === 'phone' && (int)$memberModel->count('phone = ?', [$identity]) > 1) {
                            // 深度防御：同手机号多账号时不允许通过短信重置
                            $error = '该手机号关联多个会员账号，请联系管理员处理';
                        } else {
                            // 更新密码并标记验证码已使用
                            $memberModel->updateById($member['id'], [
                                'password' => password_hash($password, PASSWORD_DEFAULT),
                            ]);
                            $db->query("UPDATE {$table} SET used = 1 WHERE id = ?", [(int)$row['id']]);
                            // 同时作废该身份其它未用验证码（邮箱通道连同历史行一起作废）
                            $db->query(
                                "UPDATE {$table} SET used = 1 WHERE channel = ? AND target = ? AND used = 0",
                                [$channel, $identity]
                            );
                            if ($channel === 'email') {
                                $db->query("UPDATE {$table} SET used = 1 WHERE email = ? AND used = 0", [$email]);
                            }
                            // 审计：记录成功重置（目标做脱敏，便于管理员追溯异常重置）
                            \qbcms\Core\Log::record(
                                'member',
                                'password_reset_success',
                                (int)$member['id'],
                                '通过' . ($channel === 'phone' ? '短信' : '邮箱') . '找回密码成功，目标：'
                                    . ($channel === 'phone' ? \qbcms\Core\Sms::maskPhone($identity) : $this->maskEmail($identity))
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
            'forgot_url'   => member_url('forgot', $channel === 'phone' ? ['channel' => 'phone'] : []),
            'login_url'    => member_url('login'),
            'email'        => $email,
            'phone'        => $phone,
            'channel'      => $channel,
            'identity_field' => $this->buildResetIdentityField($channel, $identity),
            'code_label'     => $channel === 'phone' ? '短信验证码' : '邮箱验证码',
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }

    /**
     * 重置页的身份字段（只读回显 + 隐藏通道，避免用户改到别的账号）
     *
     * @param string $channel  email|phone
     * @param string $identity
     * @return string
     */
    private function buildResetIdentityField($channel, $identity) {
        $isPhone = $channel === 'phone';
        $label = $isPhone ? '注册手机号' : '注册邮箱';
        $type = $isPhone ? 'text' : 'email';
        return '<div class="form-group">'
            . '<label>' . $label . '</label>'
            . '<input type="' . $type . '" name="' . ($isPhone ? 'phone' : 'email') . '" value="'
            . htmlspecialchars((string)$identity, ENT_QUOTES, 'UTF-8') . '" readonly'
            . ' style="background:#f7f8fa;color:#666;cursor:default;">'
            . '<input type="hidden" name="channel" value="' . ($isPhone ? 'phone' : 'email') . '">'
            . '</div>';
    }

    /**
     * 邮箱脱敏：ab***@example.com（仅用于审计日志）
     *
     * @param string $email
     * @return string
     */
    private function maskEmail($email) {
        $email = (string)$email;
        $at = strpos($email, '@');
        if ($at === false || $at < 1) {
            return $email === '' ? '' : '***';
        }
        return mb_substr(substr($email, 0, $at), 0, 2) . '***' . substr($email, $at);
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

// 头像按会员归属落盘：uploads/avatar/{会员ID}/（无有效会员时回退 uploads/avatar/）
        $memberId = (int)($_SESSION['member_id'] ?? 0);
        $avatarRelDir = $memberId > 0 ? ('avatar/' . $memberId . '/') : 'avatar/';
        $uploadDir = dirname(__DIR__) . '/uploads/' . $avatarRelDir;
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
        return '/uploads/' . $avatarRelDir . $filename;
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

        // B2 待办入口：在办业务数与未读消息数（首页顶部呈现「我现在还有什么要办」）
        $bizModel    = new \model\BusinessModel();
        $msgModel    = $this->model('Message');
        $todoCount   = $bizModel->countOpenForMember((int)$member['id']);
        $unreadCount = $msgModel->unreadCount((int)$member['id']);

        $this->displayMember('member/dashboard', [
            'member'          => $member,
            'todo_count'      => $todoCount,
            'unread_count'    => $unreadCount,
            'mybusiness_url'  => member_url('myBusiness'),
            'mymessages_url'  => member_url('myMessages'),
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
            // 投稿相关区块按权限显隐（模板引擎只支持顶层标量）
            'contribute_enabled' => member_has_permission('contribution') ? 1 : 0,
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

    // ==================== B2 · 会员办事中心 ====================

    /**
     * 我的业务：按 biz_type 分组展示当前会员的通用业务记录
     * （含状态标签、时间、处理意见、撤回；业务差异由数据呈现，不写死业务分支）
     */
    public function myBusiness() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode(member_url('myBusiness'))]));
        }

        $member     = member_current();
        $memberId   = (int)$member['id'];
        $bizModel   = new \model\BusinessModel();
        $rows       = $bizModel->listForMember($memberId, '', 200, 0);
        $groups     = $this->groupBusinessRows($rows);

        // 分类：可办理的业务类型 + 历史记录里出现过的类型（停用后历史仍可见）
        $categories = [];
        try {
            foreach (\qbcms\Core\BizGate::visible(\qbcms\Core\BizGate::currentPerms()) as $k => $def) {
                $categories[$k] = ['label' => $this->bizLabel($k), 'total' => 0, 'open' => 0];
            }
        } catch (\Throwable $e) {
            $categories = [];
        }
        foreach ($groups as $k => $g) {
            if (!isset($categories[$k])) {
                $categories[$k] = ['label' => $g['label'], 'total' => 0, 'open' => 0];
            }
            $open = 0;
            foreach ($g['rows'] as $r) {
                if (in_array((int)$r['status'], [0, 1], true)) {
                    $open++;
                }
            }
            $categories[$k]['total'] = count($g['rows']);
            $categories[$k]['open']  = $open;
        }
        // 投稿保持独立入口（我的投稿 / 我要投稿），不并入业务分类；
        // 其业务记录仍在「全部」分组中按类型展示。
        unset($categories['contribute']);

        $biz = trim((string)input('biz', '', 'get'));
        if ($biz !== '' && !isset($categories[$biz])) {
            $biz = '';
        }
        $currentLabel = $biz === '' ? '全部业务' : $categories[$biz]['label'];

        if ($biz === 'apply') {
            $applyRows = isset($groups['apply']) ? $groups['apply']['rows'] : [];
            $listHtml  = $this->renderApplicationList($applyRows);
        } elseif ($biz !== '') {
            $listHtml = $this->renderBusinessGroups(isset($groups[$biz]) ? [$biz => $groups[$biz]] : []);
        } else {
            $listHtml = $this->renderBusinessGroups($groups);
        }

        $this->displayMember('member/business', [
            'member'        => $member,
            'current_label' => $currentLabel,
            'list_html'     => $listHtml,
            'total'         => count($rows),
            'open_count'    => $bizModel->countOpenForMember($memberId),
            'dashboard_url' => member_url('dashboard'),
        ], 'myBusiness');
    }

    /**
     * 我的应聘：biz_type=apply 的筛选视图（岗位、投递时间、进度、补充资料、撤回）
     * 入口与页面准入共用 BizGate 三层判定：招聘类栏目下线后入口消失且直接访问被拒。
     */
    public function myApplications() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode(member_url('myApplications'))]));
        }
        if (!\qbcms\Core\BizGate::canEnter(\qbcms\Core\BizGate::currentPerms(), 'apply')) {
            $this->renderMemberNoPermission('myApplications');
            return;
        }

        $member   = member_current();
        $memberId = (int)$member['id'];
        $bizModel = new \model\BusinessModel();
        $rows     = $bizModel->listForMember($memberId, 'apply', 200, 0);
        $listHtml = $this->renderApplicationList($rows);
        if ((int)input('resubmitted', 0, 'get') === 1) {
            $listHtml = '<div class="success-box">已重新提交，投递已回到「待处理」，请等待招聘方处理。</div>' . $listHtml;
        }

        $this->displayMember('member/applications', [
            'member'     => $member,
            'list_html'  => $listHtml,
            'total'      => count($rows),
            'open_count' => $bizModel->countOpenForMember($memberId, 'apply'),
        ], 'myBusiness');
    }

    /**
     * 我的消息：站内信列表、已读未读、跳转到对应业务
     */
    public function myMessages() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode(member_url('myMessages'))]));
        }

        $member   = member_current();
        $memberId = (int)$member['id'];
        $msgModel = $this->model('Message');

        // 标记已读（POST；单条或全部）
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $id = (int)input('id', 0, 'post');
            if ($id > 0) {
                $msgModel->markRead($id, $memberId);
            } elseif ((int)input('all', 0, 'post') === 1) {
                $msgModel->markAllRead($memberId);
            }
            redirect(member_url('myMessages'));
        }

        $rows      = $msgModel->listForMember($memberId, false, 100, 0);
        $listHtml  = $this->renderMessageList($rows);
        $unread    = $msgModel->unreadCount($memberId);

        $markAllHtml = '';
        if ($unread > 0) {
            $markAllHtml = '<form method="post" action="' . e(member_url('myMessages')) . '" style="display:inline">'
                . '<input type="hidden" name="all" value="1">'
                . csrf_field()
                . '<button type="submit" class="btn-outline">全部标记已读</button></form>';
        }

        $this->displayMember('member/messages', [
            'member'        => $member,
            'list_html'     => $listHtml,
            'total'         => count($rows),
            'unread_count'  => $unread,
            'mark_all_html' => $markAllHtml,
        ], 'myMessages');
    }

    /**
     * 业务详情：会员查看自己的业务记录（列表与消息跳转共用）
     */
    public function businessDetail() {
        if (!member_is_logged_in()) {
            redirect(member_url('login'));
        }

        $member   = member_current();
        $id       = (int)input('id', 0, 'get');
        $bizModel = new \model\BusinessModel();
        $row      = $bizModel->findForMember($id, (int)$member['id']);

        if (!$row) {
            $this->display('member/message', [
                'title'          => '记录不存在',
                'message'        => '要查看的业务记录不存在或无权访问。',
                'back_url'       => member_url('myBusiness'),
                'back_text'      => '返回我的业务',
                'confirm_link'   => '',
                'member_sidebar' => member_sidebar('myBusiness', null),
            ]);
            return;
        }

        // 历史记录始终可查看；栏目已下线/无权限时在详情里给出提示（记录不随栏目下线消失）
        $canEnter = \qbcms\Core\BizGate::canEnter(\qbcms\Core\BizGate::currentPerms(), (string)$row['biz_type']);

$items      = \model\BusinessModel::decodePayload(isset($row['payload']) ? (string)$row['payload'] : '');
        $logs       = $this->businessFlowLogs((int)$row['id']);
        $detailHtml = $this->renderBusinessDetail($row, $items, $canEnter, $logs);

        $this->displayMember('member/business_detail', [
            'member'      => $member,
            'record_id'   => (int)$row['id'],
            'detail_html' => $detailHtml,
            'back_url'    => member_url('myBusiness'),
        ], 'myBusiness');
    }

    /**
     * 补充资料：在办业务（待处理/处理中）追加补充说明，写入业务快照
     */
    public function businessSupplement() {
        if (!member_is_logged_in()) {
            redirect(member_url('login'));
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(member_url('myBusiness'));
        }

        $member   = member_current();
        $id       = (int)input('id', 0, 'post');
        $text     = trim(strip_tags(strip_template_tags((string)input('supplement', '', 'post'))));
        // 非法 UTF-8（如被错误转码的输入）不入库，避免把既有快照写成空值
        if ($text !== '' && !mb_check_encoding($text, 'UTF-8')) {
            $text = '';
        }
        $bizModel = new \model\BusinessModel();
        $row      = $bizModel->findForMember($id, (int)$member['id']);

        if ($row && in_array((int)$row['status'], [0, 1], true) && $text !== '') {
            $payload = \model\BusinessModel::decodePayload(isset($row['payload']) ? (string)$row['payload'] : '');
            $found   = false;
            foreach ($payload as &$it) {
                if (isset($it['name']) && $it['name'] === '补充资料') {
                    $it['value'] = $text;
                    $found = true;
                    break;
                }
            }
            unset($it);
            if (!$found) {
                $payload[] = ['name' => '补充资料', 'label' => '补充资料', 'value' => $text];
            }
$encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if (is_string($encoded) && $encoded !== '') {
                $bizModel->updateById($id, [
                    'payload'     => $encoded,
                    'update_time' => time(),
                ]);

                // 状态不变，但要提醒处理人「会员补充了资料」：站点邮箱 + 操作日志
                $handlerName = '';
                $hid = isset($row['handler_id']) ? (int)$row['handler_id'] : 0;
                if ($hid > 0) {
                    try {
                        $admin = $this->model('Admin')->findById($hid);
                        if (is_array($admin)) {
                            $handlerName = admin_display_name($admin, '');
                        }
                    } catch (\Throwable $e) {
                        $handlerName = '';
                    }
                }
                try {
                    $fresh = $bizModel->getById($id) ?: $row;
                    (new \qbcms\Core\BusinessNotifier())->notifyAdminSupplement($fresh, $handlerName);
                } catch (\Throwable $e) {
                    // 通知失败不影响补充保存
                }
                // 流转日志留一条 supplement 事件（状态不变，但历史可查）
                try {
                    $bizModel->logSupplement($id, mb_substr($text, 0, 2000));
                } catch (\Throwable $e) {
                    // 日志失败不影响补充保存
                }
            }
        }
        redirect(member_url('businessDetail', ['id' => $id]));
    }

    /**
     * 撤回业务：会员撤回仍在待处理/处理中的业务记录（状态变更只接受 POST）
     */
    public function businessCancel() {
        if (!member_is_logged_in()) {
            redirect(member_url('login'));
        }

        $member = member_current();
        $id     = (int)input('id', 0, 'post');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'get');
        }

        $bizModel = new \model\BusinessModel();
        $row      = $id > 0 ? $bizModel->findForMember($id, (int)$member['id']) : null;

        if (!$row) {
            $this->display('member/message', [
                'title'          => '记录不存在',
                'message'        => '要撤回的业务记录不存在或无权操作。',
                'back_url'       => member_url('myBusiness'),
                'back_text'      => '返回我的业务',
                'confirm_link'   => '',
                'member_sidebar' => member_sidebar('myBusiness', null),
            ]);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $bizModel->cancelByMember($id, (int)$member['id']);
            redirect(member_url('myBusiness'));
        }

        $confirmForm = '<span class="sep">|</span>'
            . '<form method="post" action="' . e(member_url('businessCancel')) . '" style="display:inline">'
            . '<input type="hidden" name="id" value="' . (int)$id . '">'
            . csrf_field()
            . '<button type="submit" class="btn-danger-link">确认撤回</button></form>';

        $this->display('member/message', [
            'title'          => '确认撤回',
            'message'        => '确定要撤回「' . e((string)$row['title']) . '」吗？撤回后可在列表中点击「修改重提」继续编辑并重新提交。',
            'back_url'       => member_url('myBusiness'),
            'back_text'      => '取消',
            'confirm_link'   => $confirmForm,
            'member_sidebar' => member_sidebar('myBusiness', null),
        ]);
    }

    /**
     * 业务类型显示名（注册表驱动，未知类型回退为原始键）
     */
    private function bizLabel($bizType) {
        $def = \qbcms\Core\BizRegistry::get((string)$bizType);
        return ($def && (string)$def['name'] !== '') ? (string)$def['name'] : (string)$bizType;
    }

    /**
     * 业务状态徽标
     */
    private function bizStatusBadge($status) {
        $status = (int)$status;
        $text   = \model\BusinessModel::statusLabel($status);
        $cls    = ($status === 2) ? 'badge-ok' : 'badge-pending';
        return '<span class="' . $cls . '">' . e($text) . '</span>';
    }

    /**
     * 按 biz_type 分组
     */
    private function groupBusinessRows(array $rows) {
        $groups = [];
        foreach ($rows as $r) {
            $t = (string)$r['biz_type'];
            if (!isset($groups[$t])) {
                $groups[$t] = ['label' => $this->bizLabel($t), 'rows' => []];
            }
            $groups[$t]['rows'][] = $r;
        }
        return $groups;
    }

    /**
     * 渲染「我的业务」分组列表
     */
    private function renderBusinessGroups(array $groups) {
        if (empty($groups)) {
            return '<p class="no-data">暂无业务记录。可在对应业务入口提交，提交后在这里跟踪进度。</p>';
        }

        $html = '';
        foreach ($groups as $g) {
            $html .= '<h3 class="biz-group-title">' . e($g['label'])
                   . ' <span class="biz-group-count">（' . count($g['rows']) . '）</span></h3>';
            $html .= '<table class="contribution-table">'
                   . '<thead><tr><th>标题</th><th>状态</th><th>提交时间</th><th>处理意见</th><th>操作</th></tr></thead>'
                   . '<tbody>';
            foreach ($g['rows'] as $r) {
                $html .= $this->renderBusinessRow($r);
            }
            $html .= '</tbody></table>';
        }
        return $html;
    }

    /**
     * 渲染「我的业务」单行
     */
    private function renderBusinessRow($r) {
        $id   = (int)$r['id'];
        $note = trim((string)(isset($r['admin_note']) ? $r['admin_note'] : ''));

        $html  = '<tr>';
        $html .= '<td class="td-title"><a href="' . e(member_url('businessDetail', ['id' => $id])) . '">'
               . e((string)$r['title']) . '</a></td>';
        $html .= '<td>' . $this->bizStatusBadge($r['status']) . '</td>';
        $html .= '<td class="td-time">' . e(format_time((int)$r['create_time'], 'Y-m-d H:i')) . '</td>';
        $html .= '<td>' . ($note !== '' ? e($note) : '--') . '</td>';
        $html .= '<td class="td-actions">' . $this->renderRowActions($id, $r['status'], (string)$r['biz_type']) . '</td>';
        $html .= '</tr>';
        return $html;
    }

    /**
     * 业务行动作列：待处理/处理中给出「撤回」，「已取消」给出「修改重提」
     */
    private function renderRowActions($id, $status, $bizType = '') {
        $status = (int)$status;
        if (in_array($status, [0, 1], true)) {
            return '<form method="post" action="' . e(member_url('businessCancel')) . '" style="display:inline" '
                 . 'onsubmit="return confirm(\'确定撤回这条业务吗？\');">'
                 . '<input type="hidden" name="id" value="' . (int)$id . '">'
                 . csrf_field()
                 . '<button type="submit" class="btn-link btn-danger-link">撤回</button></form>';
        }
        if ($status === 4 && (string)$bizType !== '') {
            return '<a href="' . e($this->resubmitUrl((string)$bizType, (int)$id)) . '" class="btn-link">修改重提</a>';
        }
        return '<span class="td-muted">--</span>';
    }

    /**
     * 「修改重提」入口地址（通用业务重提页）
     */
    private function resubmitUrl($bizType, $id) {
        return (SITE_URL ?: '') . '/business/resubmit?biz_type=' . rawurlencode((string)$bizType) . '&id=' . (int)$id;
    }

    /**
     * 渲染「我的应聘」列表（进度条）
     */
    private function renderApplicationList(array $rows) {
        if (empty($rows)) {
            return '<p class="no-data">暂无投递记录。</p>';
        }

        $html = '<table class="contribution-table">'
              . '<thead><tr><th>岗位</th><th>投递时间</th><th>进度</th><th>操作</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $status = (int)$r['status'];
            $pct    = $this->applicationPercent($status);
            $barCls = ($status === 3) ? 'app-bar-reject' : (($status === 2) ? 'app-bar-done' : 'app-bar-doing');
            $detail = member_url('businessDetail', ['id' => (int)$r['id']]);

            $html .= '<tr>';
            $html .= '<td class="td-title"><a href="' . e($detail) . '">' . e((string)$r['title']) . '</a></td>';
            $html .= '<td class="td-time">' . e(format_time((int)$r['create_time'], 'Y-m-d H:i')) . '</td>';
            $html .= '<td><div class="app-progress"><div class="app-bar ' . $barCls . '" style="width:' . $pct . '%"></div></div>'
                   . '<span class="app-status">' . e(\model\BusinessModel::statusLabel($status)) . '</span></td>';
            $html .= '<td class="td-actions">'
                   . '<a href="' . e($detail) . '" class="btn-link">详情 / 补充资料</a>'
                   . $this->renderRowActions((int)$r['id'], $status, (string)$r['biz_type'])
                   . '</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
        return $html;
    }

    /**
     * 应聘进度百分比（待处理/处理中/已完成/已拒绝/已取消）
     */
    private function applicationPercent($status) {
        switch ((int)$status) {
            case 0: return 25;
            case 1: return 60;
            case 2: return 100;
            case 3: return 100;
            case 4: return 100;
            default: return 0;
        }
    }

    /**
     * 渲染「我的消息」列表
     */
    private function renderMessageList(array $rows) {
        if (empty($rows)) {
            return '<p class="no-data">暂无消息。</p>';
        }

        $html = '<table class="contribution-table">'
              . '<thead><tr><th>标题</th><th>时间</th><th>状态</th><th>操作</th></tr></thead><tbody>';
        foreach ($rows as $m) {
            $id     = (int)$m['id'];
            $unread = ((int)$m['is_read'] === 0);
            $bizId  = (int)(isset($m['business_id']) ? $m['business_id'] : 0);
            $link   = ($bizId > 0) ? member_url('businessDetail', ['id' => $bizId]) : '';

            $titleHtml = ($link !== '')
                ? '<a href="' . e($link) . '">' . e((string)$m['title']) . '</a>'
                : e((string)$m['title']);
            $content = trim((string)(isset($m['content']) ? $m['content'] : ''));

            $html .= '<tr' . ($unread ? ' class="msg-unread"' : '') . '>';
            $html .= '<td class="td-title">' . $titleHtml;
            if ($content !== '') {
                $html .= '<div class="msg-content">' . e($content) . '</div>';
            }
            $html .= '</td>';
            $html .= '<td class="td-time">' . e(format_time((int)$m['create_time'], 'Y-m-d H:i')) . '</td>';
            $html .= '<td>' . ($unread ? '<span class="badge-pending">未读</span>' : '<span class="badge-ok">已读</span>') . '</td>';
            $html .= '<td class="td-actions">';
            if ($unread) {
                $html .= '<form method="post" action="' . e(member_url('myMessages')) . '" style="display:inline">'
                       . '<input type="hidden" name="id" value="' . $id . '">'
                       . csrf_field()
                       . '<button type="submit" class="btn-link">标记已读</button></form>';
            }
            $html .= '</td></tr>';
        }
        $html .= '</tbody></table>';
        return $html;
    }

    /**
     * 渲染业务详情（状态、处理意见、字段快照、补充资料）
     */
    /**
     * 详情里的字段值渲染：本站上传路径直出可点链接，并附地址文本
     *
     * 前台会员回看自己的投递资料时，附件应能直接打开（或复制地址），
     * 不再只显示一行纯文本路径；图片附缩略图，其它附件给「下载附件」。
     *
     * @param mixed $value
     * @return string
     */
    private function renderPayloadValueCell($value) {
        $s = is_scalar($value) ? (string)$value : json_encode($value, JSON_UNESCAPED_UNICODE);
        if ($s !== '' && preg_match('#^/uploads/[A-Za-z0-9_\-./]+$#', $s)) {
            $ext   = strtolower(pathinfo($s, PATHINFO_EXTENSION));
            $isImg = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
            $html  = '';
            if ($isImg) {
                $html .= '<img src="' . e($s) . '" alt="投稿图片" style="max-height:120px;border-radius:6px;display:block;margin-bottom:6px;">';
            }
            $html .= '<a href="' . e($s) . '" target="_blank" rel="noopener" style="color:#1a5fd0;text-decoration:underline;">'
                   . ($isImg ? '查看图片' : '下载附件') . '</a>';
            $html .= '<div style="color:#94a3b8;font-size:12px;word-break:break-all;margin-top:2px;">' . e($s) . '</div>';
            return $html;
        }
        return nl2br(e($s));
    }

/**
     * 业务流转历史（会员侧只读）：状态变更、撤回、重提、补充资料
     *
     * @param int $businessId
     * @return array
     */
    private function businessFlowLogs($businessId) {
        $logs = [];
        try {
            $db = \qbcms\Core\Database::getInstance();
            $labels = \qbcms\Core\Db\BusinessSchema::statusLabels();
            $rows = $db->fetchAll(
                'SELECT * FROM ' . $db->table(\qbcms\Core\Db\BusinessSchema::TABLE_BUSINESS_LOG)
                . ' WHERE business_id = ? ORDER BY id ASC',
                [(int)$businessId]
            );
            foreach ($rows as $lg) {
                // approve_failed 是后台内部失败留痕（对会员没有意义，状态也未变），会员侧不展示
                if ((string)$lg['event'] === 'approve_failed') {
                    continue;
                }
                $logs[] = [
                    'event'      => (string)$lg['event'],
                    'from_label' => isset($labels[(int)$lg['from_status']]) ? $labels[(int)$lg['from_status']] : '',
                    'to_label'   => isset($labels[(int)$lg['to_status']]) ? $labels[(int)$lg['to_status']] : '',
                    'note'       => (string)$lg['note'],
                    'time_text'  => !empty($lg['create_time']) ? format_time((int)$lg['create_time'], 'Y-m-d H:i') : '',
                ];
            }
        } catch (\Throwable $e) {
            $logs = [];
        }
        return $logs;
    }

    private function renderBusinessDetail($row, array $items, $canEnter, array $logs = []) {
        $status = (int)$row['status'];
        $note   = trim((string)(isset($row['admin_note']) ? $row['admin_note'] : ''));

        $html  = '<div class="biz-detail">';
        $html .= '<div class="biz-detail-row"><span class="biz-detail-label">业务类型</span>'
               . '<span class="biz-detail-value">' . e($this->bizLabel($row['biz_type'])) . '</span></div>';
        // 申请产品：业务指向的产品（未关联时显示「未指定」）
        $targetInfo = \model\BusinessModel::targetInfo($row);
        $html .= '<div class="biz-detail-row"><span class="biz-detail-label">申请产品</span>'
               . '<span class="biz-detail-value">' . ($targetInfo['title'] !== ''
                    ? ($targetInfo['url'] !== ''
                        ? '<a href="' . e($targetInfo['url']) . '" target="_blank" rel="noopener" style="color:#1a5fd0;text-decoration:underline;">' . e($targetInfo['title']) . '</a>'
                        : e($targetInfo['title']))
                    : '<span style="color:#999;">未指定</span>') . '</span></div>';
// 受理编号：与列表/回执/导出一致，会员可据此查询进度
        $receipt = \model\BusinessModel::receiptNo($row);
        if ($receipt !== '') {
            $html .= '<div class="biz-detail-row"><span class="biz-detail-label">受理编号</span>'
                   . '<span class="biz-detail-value"><code class="biz-receipt-no">' . e($receipt) . '</code>'
                   . ' <a href="/business/receipt?id=' . (int)$row['id'] . '" target="_blank">查看回执</a></span></div>';
        }
        $html .= '<div class="biz-detail-row"><span class="biz-detail-label">标题</span>'
               . '<span class="biz-detail-value">' . e((string)$row['title']) . '</span></div>';
        $html .= '<div class="biz-detail-row"><span class="biz-detail-label">状态</span>'
               . '<span class="biz-detail-value">' . $this->bizStatusBadge($status) . '</span></div>';
        $html .= '<div class="biz-detail-row"><span class="biz-detail-label">提交时间</span>'
               . '<span class="biz-detail-value">' . e(format_time((int)$row['create_time'], 'Y-m-d H:i')) . '</span></div>';
$html .= '<div class="biz-detail-row"><span class="biz-detail-label">处理意见</span>'
               . '<span class="biz-detail-value">' . ($note !== '' ? e($note) : '--') . '</span></div>';

// 费用：需先付费才受理的业务，显示金额、支付状态与退款入口
        try {
            $payOrder = (new \model\PaymentModel())->findByBusiness((int)$row['id']);
        } catch (\Throwable $e) {
            $payOrder = null;
        }
        if ($payOrder && (int)$payOrder['amount'] > 0) {
            $payStatus = (int)$payOrder['status'];
            $payLabel  = \model\PaymentModel::statusLabel($payStatus);
            $payClass  = $payStatus === 0 ? 'is-0' : ($payStatus === 1 ? 'is-1' : 'is-2');
            $payHtml   = '¥' . e(\model\PaymentModel::yuan((int)$payOrder['amount']))
                . ' <span class="biz-pay-badge ' . $payClass . '">' . e($payLabel) . '</span>';
            if ($payStatus === 0) {
                $payHtml .= ' <a href="/business/pay?order_no=' . e((string)$payOrder['order_no']) . '">去支付</a>'
                    . '<div style="color:#b45309;font-size:12px;margin-top:2px;">付款成功后才进入受理队列，未支付不占用名额。</div>';
            } elseif ($payStatus === 1 || $payStatus === 2) {
                $refundStatus = (int)$payOrder['refund_status'];
                $rejectReason = trim((string)(isset($payOrder['refund_reject_reason']) ? $payOrder['refund_reject_reason'] : ''));
                $requestTime  = (int)(isset($payOrder['refund_request_time']) ? $payOrder['refund_request_time'] : 0);
                if ($refundStatus > 0) {
                    $payHtml .= ' <span class="biz-pay-badge is-2">' . e(\model\PaymentModel::refundStatusLabel($refundStatus)) . '</span>';
                }
                if ($requestTime > 0) {
                    $payHtml .= '<div style="color:#94a3b8;font-size:12px;margin-top:2px;">申请时间：'
                        . e(format_time($requestTime, 'Y-m-d H:i')) . '</div>';
                }
                if ($refundStatus === \qbcms\Core\Db\BusinessSchema::REFUND_REQUESTED) {
                    $payHtml .= '<div style="color:#b45309;font-size:12px;margin-top:2px;">申请已提交，等待工作人员核对后退款。</div>'
                        . '<form method="post" action="/business/payRefundCancel" style="margin-top:4px;">'
                        . (function_exists('csrf_field') ? csrf_field() : '')
                        . '<input type="hidden" name="order_no" value="' . e((string)$payOrder['order_no']) . '">'
                        . '<button type="submit" style="border:1px solid #dfe3e8;border-radius:6px;background:#fff;color:#64748b;padding:5px 12px;font-size:12px;cursor:pointer;"'
                        . ' onclick="return confirm(\'撤回退款申请？撤回后可以重新提交。\');">撤回申请</button>'
                        . '</form>';
                }
                if ($rejectReason !== '' && $refundStatus === \qbcms\Core\Db\BusinessSchema::REFUND_NONE) {
                    $payHtml .= '<div style="color:#b91c1c;font-size:12px;margin-top:2px;">上次申请未通过：'
                        . e($rejectReason) . '</div>';
                }
                if ($refundStatus === \qbcms\Core\Db\BusinessSchema::REFUND_FAILED) {
                    $payHtml .= '<div style="color:#b91c1c;font-size:12px;margin-top:2px;">上次退款未成功，可重新申请或联系工作人员。</div>';
                }
                if ($refundStatus === \qbcms\Core\Db\BusinessSchema::REFUND_PROCESSING
                    || $refundStatus === \qbcms\Core\Db\BusinessSchema::REFUND_REQUESTED) {
                    $payHtml .= '<button type="button" style="margin-top:6px;border:1px solid #dfe3e8;border-radius:6px;background:#fff;color:#1a73e8;padding:5px 12px;font-size:12px;cursor:pointer;"'
                        . ' onclick="fetch(\'/business/payRefundStatus?sync=1&amp;order_no=' . e(rawurlencode((string)$payOrder['order_no'])) . '\',{credentials:\'same-origin\'}).then(function(){location.reload();});">刷新退款状态</button>';
                }
                $feeCfg   = \model\PaymentModel::feeConfig((string)$row['biz_type']);
                $canApply = ($payStatus === 1
                    && in_array($refundStatus, [\qbcms\Core\Db\BusinessSchema::REFUND_NONE, \qbcms\Core\Db\BusinessSchema::REFUND_FAILED], true)
                    && !empty($feeCfg['refundable']));
                if ($canApply) {
                    $payHtml .= '<details style="margin-top:6px;">'
                        . '<summary style="cursor:pointer;color:#1a73e8;font-size:13px;">申请退款</summary>'
                        . '<form method="post" action="/business/payRefundApply" style="margin-top:6px;max-width:420px;">'
                        . (function_exists('csrf_field') ? csrf_field() : '')
                        . '<input type="hidden" name="order_no" value="' . e((string)$payOrder['order_no']) . '">'
                        . '<textarea name="reason" rows="2" required minlength="5" placeholder="请说明退款原因（至少 5 个字）" style="width:100%;box-sizing:border-box;padding:6px 8px;border:1px solid #dfe3e8;border-radius:6px;font-size:13px;"></textarea>'
                        . '<button type="submit" style="margin-top:6px;border:0;border-radius:6px;background:#1a73e8;color:#fff;padding:7px 16px;font-size:13px;cursor:pointer;">提交退款申请</button>'
                        . '</form></details>';
                }
                if ($payStatus === 2) {
                    $payHtml .= '<div style="color:#64748b;font-size:12px;margin-top:2px;">费用已退还，本次业务已取消。</div>';
                }
            }
            $html .= '<div class="biz-detail-row"><span class="biz-detail-label">费用</span>'
                   . '<span class="biz-detail-value">' . $payHtml . '</span></div>';
        }

        // 交易型业务的收款信息（交易记录由受理时生成，收款/退款由工作人员登记）
        try {
            $trade = (new \model\TradeModel())->findByBusiness((int)$row['id']);
        } catch (\Throwable $e) {
            $trade = null;
        }
        if ($trade) {
            $payLabel  = \model\TradeModel::payLabel((int)$trade['pay_status']);
            $amountFen = (int)$trade['amount'];
            $amount    = \model\TradeModel::yuan($amountFen);
            $qty       = (int)$trade['quantity'];
            $isPending = ((int)$trade['pay_status'] === \qbcms\Core\Db\BusinessSchema::PAY_PENDING);
            $payTip    = '';
            if ($isPending) {
                $payTip = '<div style="color:#b45309;font-size:12px;margin-top:2px;">请按工作人员告知的方式付款，收款后由工作人员确认，状态会自动更新。</div>';
            }
            // 已作废（业务被拒绝/取消）：不展示金额，避免会员误以为还要付款
            $isVoid = ((int)$trade['pay_status'] === \qbcms\Core\Db\BusinessSchema::PAY_VOID);
            // 金额为 0 表示系统无法可靠估算（阶梯费率、期限未注明等）：不展示金额，只提示待核定
            if ($isVoid) {
                $amountHtml = '<span style="color:#64748b;font-weight:600;">已作废</span>';
            } elseif ($amountFen > 0) {
                $amountHtml = '¥' . e($amount) . ($qty > 1 ? ' × ' . $qty . ' 份' : '');
            } else {
                $amountHtml = '<span style="color:#b45309;font-weight:600;">待工作人员核定</span>';
            }
            $feeHint = '';
            if ($isVoid) {
                $feeHint = '<div style="color:#64748b;font-size:12px;margin-top:2px;">该申请已结束，应收金额已作废，无需支付。</div>';
            } elseif ($isPending) {
                if ($amountFen > 0) {
                    $feeHint = '<div style="color:#64748b;font-size:12px;margin-top:2px;">该金额按产品费率与申请期限估算，仅供参考，最终以合同约定为准。</div>';
                } else {
                    $reason = trim((string)$trade['note']);
                    if (preg_match('/^待工作人员核定：(.+)$/su', $reason, $mm)) {
                        $reason = trim($mm[1]);
                    }
                    $feeHint = '<div style="color:#64748b;font-size:12px;margin-top:2px;">'
                        . ($reason !== '' ? '该产品暂无法自动估算应收费用（' . e($reason) . '）；' : '该产品暂无法自动估算应收费用；')
                        . '工作人员核定后会告知具体金额。</div>';
                }
            }
            // 已作废时金额位已写明「已作废」，不再叠一个字面相同的状态徽标
            $badgeHtml = $isVoid ? '' : ' <span class="biz-pay-badge is-' . (int)$trade['pay_status'] . '">' . e($payLabel) . '</span>';
            $html .= '<div class="biz-detail-row"><span class="biz-detail-label">应收金额</span>'
                   . '<span class="biz-detail-value">' . $amountHtml
                   . $badgeHtml
                   . $feeHint . $payTip . '</span></div>';
        }
        $html .= '</div>';

        if (!$canEnter) {
            $html .= '<p class="no-data">该业务对应的栏目当前已下线或暂无权限，入口不可再办理；本条历史记录仍保留。</p>';
        }

        $html .= '<h3 class="biz-group-title">提交内容</h3>';
        if (empty($items)) {
            $html .= '<p class="no-data">无字段快照。</p>';
        } else {
            $html .= '<table class="contribution-table"><tbody>';
            foreach ($items as $it) {
                $label = (isset($it['label']) && $it['label'] !== '')
                    ? (string)$it['label']
                    : (string)(isset($it['name']) ? $it['name'] : '');
                $val = isset($it['value']) ? $it['value'] : '';
                if (is_array($val)) {
                    $val = implode('、', array_map(function ($v) {
                        return is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE);
                    }, $val));
                }
                $html .= '<tr><td class="biz-detail-label" style="width:150px">' . e($label) . '</td>'
                       . '<td>' . $this->renderPayloadValueCell($val) . '</td></tr>';
            }
$html .= '</tbody></table>';
        }

        // 流转记录：处理意见不再只显示最后一次，历次意见都可回看
        $html .= '<h3 class="biz-group-title">流转记录</h3>';
        if (empty($logs)) {
            $html .= '<p class="no-data">暂无流转记录（升级前的历史状态未记录）。</p>';
        } else {
            $html .= '<table class="contribution-table"><tbody>';
            foreach ($logs as $lg) {
                $eventText = $lg['event'] === 'supplement' ? '补充资料'
                           : ($lg['event'] === 'cancel' ? '会员撤回'
                           : ($lg['event'] === 'resubmit' ? '修改重提' : '状态变更'));
                $flow = $lg['event'] === 'supplement'
                    ? (string)$lg['to_label']
                    : trim((string)$lg['from_label'] . ' → ' . (string)$lg['to_label']);
                $html .= '<tr><td class="biz-detail-label" style="width:150px">' . e($lg['time_text']) . '</td>'
                       . '<td>' . e($eventText)
                       . ($flow !== '' ? ' · ' . e($flow) : '')
                       . ($lg['note'] !== '' ? '<div style="color:#64748b;font-size:12px;margin-top:2px;">' . e($lg['note']) . '</div>' : '')
                       . '</td></tr>';
            }
            $html .= '</tbody></table>';
        }

        // 阶段进度：多环节业务的线上标注（无阶段模板的业务自动跳过）
        try {
            $stageService = new \qbcms\Core\StageService();
            $stageService->ensureForBusiness($row);
            $progress = $stageService->progressFor((int)$row['id']);
            if ($progress['total'] > 0) {
                $stageLabels = \qbcms\Core\StageService::statusLabels();
                $html .= '<h3 class="biz-group-title">办理进度（' . (int)$progress['done'] . '/' . (int)$progress['total'] . '）</h3>';
                $html .= '<div class="biz-stage-bar"><span style="width:' . (int)$progress['percent'] . '%"></span></div>';
                $html .= '<table class="contribution-table biz-stage-table"><tbody>';
                foreach ($progress['stages'] as $st) {
                    $stStatus = (int)$st['status'];
                    $label = isset($stageLabels[$stStatus]) ? $stageLabels[$stStatus] : '';
                    $cls = 'is-' . $stStatus;
                    $html .= '<tr class="' . $cls . '"><td class="biz-detail-label" style="width:150px">'
                        . (int)$st['seq'] . '. ' . e((string)$st['name']) . '</td><td>'
                        . '<span class="biz-stage-badge ' . $cls . '">' . e($label) . '</span>';
                    if (!empty($st['finish_time'])) {
                        $html .= ' <span style="color:#94a3b8;font-size:12px;">' . e(format_time((int)$st['finish_time'], 'Y-m-d H:i')) . '</span>';
                    }
                    if (trim((string)$st['note']) !== '') {
                        $html .= '<div style="color:#64748b;font-size:12px;margin-top:2px;">' . e((string)$st['note']) . '</div>';
                    }
                    // 只显示「会员可见」的环节资料；仅内部资料（尽调报告、风险审查表、审批单等）会员端只看到进度
                    $attachments = \qbcms\Core\StageAttachments::visible($st['attachments']);
                    foreach ($attachments as $att) {
                        $attName = trim((string)$att['name']);
                        $html .= '<div style="margin-top:4px;"><a href="' . e((string)$att['path']) . '" target="_blank">'
                            . ($attName !== '' ? '下载：' . e($attName) : '下载资料') . '</a></div>';
                    }
                    $html .= '</td></tr>';
                }
                $html .= '</tbody></table>';
                $html .= '<style>.biz-stage-bar{height:8px;background:#eef2f7;border-radius:4px;overflow:hidden;margin:8px 0 12px}.biz-stage-bar span{display:block;height:100%;background:#1f5fa9}.biz-stage-badge{display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;background:#eef2f7;color:#64748b}.biz-stage-badge.is-1{background:#e0edff;color:#1f5fa9}.biz-stage-badge.is-2{background:#e7f7ed;color:#15803d}.biz-stage-badge.is-3{background:#fff4e5;color:#b45309}.biz-stage-badge.is-5{background:#fdecec;color:#b91c1c}.biz-stage-table tr.is-1 td{background:#f7faff}</style>';
            }
        } catch (\Throwable $e) {
        }

        if (in_array($status, [0, 1], true)) {
            $html .= '<h3 class="biz-group-title">补充资料</h3>';
            $html .= '<form method="post" action="' . e(member_url('businessSupplement')) . '" class="biz-supplement-form">'
                   . '<input type="hidden" name="id" value="' . (int)$row['id'] . '">'
                   . '<textarea name="supplement" rows="3" placeholder="补充说明（如可补充的材料情况），提交后随业务快照保存"></textarea>'
                   . csrf_field()
                   . '<button type="submit" class="btn-submit">提交补充</button></form>';
        }

        if (in_array($status, [0, 1, 4], true)) {
            $html .= '<div class="biz-detail-actions">' . $this->renderRowActions((int)$row['id'], $status, (string)$row['biz_type']) . '</div>';
        }
        return $html;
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
        // 文章与自定义模型共用同一套卡片：标题 / 图片 / 链接口径由 InteractionTarget 统一给出
        $targets = InteractionTarget::resolveMany($list);
        $html = '<div class="member-fav-list">';
        foreach ($list as $i => $row) {
            $target = $targets[$i];
            $resolved = !empty($target['resolved']) && $target['url'] !== '';
            $time = format_time($row['create_time'], 'Y-m-d');
            $thumb = !empty($target['thumb']) ? '<img src="' . e($target['thumb']) . '" alt="" class="fav-thumb">' : '';

            $html .= '<div class="member-fav-card">';
            $html .= '<div class="fav-thumb-wrap">' . $thumb . '</div>';
            $html .= '<div class="fav-info">';
            if ($resolved) {
                $html .= '<a href="' . e($target['url']) . '" class="fav-title" target="_blank">' . e($target['title']) . '</a>';
            } else {
                $html .= '<span class="fav-title fav-title-invalid">' . e($target['title']) . '</span>';
            }
            $html .= '<span class="fav-time">' . e($time) . '</span>';
            $html .= '</div>';
            $html .= '<div class="fav-actions">';
            if ($resolved) {
                $html .= '<a href="' . e($target['url']) . '" class="btn-link" target="_blank">查看</a>';
                $html .= '<a href="javascript:void(0)" class="btn-link btn-danger-link"'
                       . ' data-id="' . (int)$target['id'] . '"'
                       . ' data-target="' . e($target['type']) . '"'
                       . ' data-name="' . e($target['key']) . '"'
                       . ' onclick="unfavoriteArticle(this)">取消收藏</a>';
            } else {
                $html .= '<span class="action-invalid">不可操作</span>';
            }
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
        // 文章与自定义模型共用同一套卡片：标题 / 图片 / 链接口径由 InteractionTarget 统一给出
        $targets = InteractionTarget::resolveMany($list);
        $html = '<div class="member-like-list">';
        foreach ($list as $i => $row) {
            $target = $targets[$i];
            $resolved = !empty($target['resolved']) && $target['url'] !== '';
            $time = format_time($row['create_time'], 'Y-m-d');

            $html .= '<div class="member-like-card">';
            $html .= '<span class="like-icon">&#128077;</span>';
            if ($resolved) {
                $html .= '<a href="' . e($target['url']) . '" class="like-title" target="_blank">' . e($target['title']) . '</a>';
            } else {
                $html .= '<span class="like-title like-title-invalid">' . e($target['title']) . '</span>';
            }
            $html .= '<span class="like-time">' . e($time) . '</span>';
            $html .= '<div class="like-actions">';
            if ($resolved) {
                $html .= '<a href="' . e($target['url']) . '" class="btn-link" target="_blank">查看</a>';
                $html .= '<a href="javascript:void(0)" class="btn-link btn-danger-link"'
                       . ' data-id="' . (int)$target['id'] . '"'
                       . ' data-target="' . e($target['type']) . '"'
                       . ' data-name="' . e($target['key']) . '"'
                       . ' onclick="unlikeArticle(this)">取消点赞</a>';
            } else {
                $html .= '<span class="action-invalid">不可操作</span>';
            }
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
        // 目标列改由 InteractionTarget 按 (target_type, target_key) 解析：
        // 模型 / 专题 / 留言目标的 article_id 会与同号文章撞号，不能直接用文章标题
        $targets = InteractionTarget::resolveMany($list);
        $html = '<table class="contribution-table">';
        $html .= '<thead><tr><th>内容</th><th>所属内容</th><th>时间</th><th>状态</th><th>操作</th></tr></thead>';
        $html .= '<tbody>';
        foreach ($list as $i => $row) {
            $target = $targets[$i];
            $resolved = !empty($target['resolved']) && $target['url'] !== '';
            $statusText = $row['status'] == 1 ? '<span class="badge-ok">已审核</span>' : '<span class="badge-pending">待审核</span>';
            $time = format_time($row['create_time'], 'Y-m-d');
            $content = e(mb_substr($row['content'], 0, 50)) . (mb_strlen($row['content']) > 50 ? '...' : '');
            $editUrl = member_url('editComment', ['id' => (int)$row['id']]);
            $deleteUrl = member_url('deleteComment', ['id' => (int)$row['id']]);
            if ($resolved) {
                $targetCell = '<a href="' . e($target['url']) . '" target="_blank">' . e($target['title']) . '</a>';
            } else {
                $targetCell = '<span class="text-muted">' . e($target['title']) . '</span>';
            }
            // 管理员回复（与留言板回复呈现保持一致；无回复时不渲染）
            $replyHtml = '';
            if (!empty($row['reply'])) {
                $replyTime = !empty($row['reply_time']) ? format_time($row['reply_time'], 'Y-m-d H:i') : '';
                if ($replyTime !== '' && !empty($row['reply_update_time']) && (int)$row['reply_update_time'] > (int)$row['reply_time']) {
                    $replyTime = '首次回复 ' . $replyTime . ' · 最后修改 ' . format_time($row['reply_update_time'], 'Y-m-d H:i');
                }
                $replyHtml = '<div class="member-reply"><div class="member-reply-label">管理员回复</div><div class="member-reply-text">' . nl2br(e($row['reply'])) . '</div>';
                if ($replyTime !== '') {
                    $replyHtml .= '<div class="member-reply-time">' . e($replyTime) . '</div>';
                }
                $replyHtml .= '</div>';
            }
            $html .= '<tr>';
            $html .= '<td>' . $content . $replyHtml . '</td>';
            $html .= '<td>' . $targetCell . '</td>';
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
                if ($replyTime && !empty($row['reply_update_time']) && (int)$row['reply_update_time'] > (int)$row['reply_time']) {
                    $replyTime = '首次回复 ' . $replyTime . ' · 最后修改 ' . format_time($row['reply_update_time'], 'Y-m-d H:i');
                }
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
        $html = '<ul class="member-list">';
        foreach ($list as $row) {
            $statusText = $row['status'] == 1 ? '<span class="badge-ok">已审核</span>' : '<span class="badge-pending">待审核</span>';
            $time = format_time($row['create_time'], 'Y-m-d');
            $editUrl = member_url('editComment', ['id' => (int)$row['id']]);
            $deleteUrl = member_url('deleteComment', ['id' => (int)$row['id']]);
            $html .= '<li>';
            $html .= '<span class="item-status">' . $statusText . '</span>';
            $html .= '<span class="item-title">' . e(mb_substr($row['content'], 0, 40)) . '</span>';
            if (!empty($row['reply'])) {
                $html .= '<span class="item-reply-tag">管理员已回复</span>';
            }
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
