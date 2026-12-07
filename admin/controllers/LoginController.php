<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Captcha;
use qbcms\Core\Log;

/**
 * 后台登录控制器
 * 处理管理员登录和退出
 */
class LoginController extends Controller
{
    /**
     * 登录页面 / 登录处理
     */
    public function index() {
        // 如果已登录，直接跳转到控制台
        ensure_session();
        if (!empty($_SESSION['admin_id'])) {
            redirect(admin_url('Dashboard'));
        }

        // 检查验证码是否开启
        $captchaEnabled = Captcha::isEnabled('admin_login');

        // GET 请求显示登录页
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->adminRender('login', [
                'error'           => '',
                'captcha_enabled' => $captchaEnabled,
            ]);
            return;
        }

        // POST 处理登录
        $username = input('username', '', 'post');
        $password = input('password', '', 'post');
        $identity = strtolower(trim($username));
        $clientIp = get_client_ip();

        if (empty($username) || empty($password)) {
            $this->adminRender('login', [
                'error'           => '请输入用户名和密码',
                'captcha_enabled' => $captchaEnabled,
            ]);
            return;
        }

        // 登录防爆破：锁定检查（15 分钟窗口内失败 5 次锁 30 分钟）
        $lockRemain = login_attempt_lock_remaining('admin', $identity);
        if ($lockRemain > 0) {
            $this->adminRender('login', [
                'error'           => '失败次数过多，账号已临时锁定，请 ' . ceil($lockRemain / 60) . ' 分钟后再试',
                'captcha_enabled' => $captchaEnabled,
            ]);
            return;
        }

        // 验证码校验（仅在开启时）
        if ($captchaEnabled) {
            $captchaInput = input('captcha', '', 'post');
            if (!Captcha::verify($captchaInput, 'admin_login')) {
                $this->adminRender('login', [
                    'error'           => '验证码错误或已过期',
                    'captcha_enabled' => $captchaEnabled,
                ]);
                return;
            }
        }

        $adminModel = $this->model('Admin');
        $admin = $adminModel->verifyLogin($username, $password);

        if (!$admin) {
            // 记录失败次数
            login_attempt_fail('admin', $identity, $clientIp);
            $this->adminRender('login', [
                'error'           => '用户名或密码错误',
                'captcha_enabled' => $captchaEnabled,
            ]);
            return;
        }

        // 登录成功：清除失败记录 + 会话固定防护
        login_attempt_clear('admin', $identity);
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $admin['id'];
        $_SESSION['admin_username'] = $admin['username'];
        $_SESSION['admin_nickname'] = isset($admin['nickname']) ? (string)$admin['nickname'] : '';
        $_SESSION['admin_last_active'] = time();

        // 加载角色权限到 session
        $adminData = $adminModel->getById($admin['id']);
        if ($adminData && $adminData['role_id']) {
            $_SESSION['admin_role_id'] = $adminData['role_id'];
            $_SESSION['admin_permissions'] = \model\AdminRoleModel::parsePermissions($adminData['role_permissions'] ?? '');
        } else {
            $_SESSION['admin_role_id'] = 0;
            $_SESSION['admin_permissions'] = ['dashboard'];
        }

        // 更新登录信息
        $adminModel->updateLoginInfo($admin['id'], get_client_ip());

        Log::record('login', 'login', $admin['id'], $username);

        // 跳转到控制台
        redirect(admin_url('Dashboard'));
    }

    /**
     * 退出登录
     */
    public function logout() {
        ensure_session();
        // 记录登出日志
        if (!empty($_SESSION['admin_id'])) {
            Log::record('login', 'logout', $_SESSION['admin_id'], $_SESSION['admin_username'] ?? '');
        }
        // 只清后台身份键：前后台可能共用同一会话，session_destroy() 会连带清掉会员登录态
        admin_clear_session();
        redirect(admin_url('Login'));
    }
}
