<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 个人信息控制器（管理员自助修改自己的用户名与密码）
 *
 * 设计要点：
 * - 只认 $_SESSION['admin_id']，不接受任何外部传入的账号 ID，天然只能操作自己
 * - 不涉及角色变更、不提供其他账号的任何操作
 * - 权限上不新增权限键、不为既有角色补权限：
 *   基类 Controller::checkAdminPermission() 已对 admin_profile 放行（与 login 同等）
 */
class AdminProfileController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 个人信息页面
     */
    public function index() {
        $error = input('error', '', 'get');
        $success = (int)input('success', 0, 'get');

        $adminModel = $this->model('Admin');
        $me = $adminModel->getById((int)($_SESSION['admin_id'] ?? 0));

        $this->adminDisplay('admin_profile', [
            'me'      => $me,
            'error'   => $error,
            'success' => $success,
            'admin'   => $this->getAdmin(),
        ]);
    }

    /**
     * 保存个人信息（仅当前登录账号）
     */
    public function save() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('AdminProfile'));
        }

        // 只操作当前登录账号
        $id = (int)($_SESSION['admin_id'] ?? 0);
        $adminModel = $this->model('Admin');
        $me = $adminModel->getById($id);
        if (!$me) {
            // 只清后台身份键：前后台可能共用同一会话，session_destroy() 会连带清掉会员登录态
            admin_clear_session();
            redirect(admin_url('Login', 'index'));
        }

        $username = trim(input('username', '', 'post'));
        $oldPassword = input('old_password', '', 'post');
        $newPassword = input('new_password', '', 'post');
        $confirmPassword = input('confirm_password', '', 'post');
        // 中文昵称：仅后台显示用，可随时改；留空即回退显示用户名
        $nickname = normalize_admin_nickname(input('nickname', '', 'post'));

        if ($username === '') {
            redirect(admin_url('AdminProfile', 'index', ['error' => '用户名不能为空']));
        }

        // 统一口径：超级管理员（id=1）的用户名不可修改，与「管理权限 - 管理员账号」编辑页一致
        if ((int)$id === 1 && $username !== $me['username']) {
            redirect(admin_url('AdminProfile', 'index', ['error' => '超级管理员用户名不可修改']));
        }

        // 用户名唯一性校验（排除自己）
        $existing = $adminModel->findByUsername($username);
        if ($existing && (int)$existing['id'] !== $id) {
            redirect(admin_url('AdminProfile', 'index', ['error' => '用户名已被占用，请更换']));
        }

        $data = [];
        $changed = [];

        if ($username !== $me['username']) {
            $data['username'] = $username;
            $changed[] = '用户名';
        }

        $oldNickname = isset($me['nickname']) ? trim((string)$me['nickname']) : '';
        if ($nickname !== $oldNickname) {
            $data['nickname'] = $nickname;
            $changed[] = '昵称';
        }

        // 新密码或确认密码任一非空 = 本次要修改密码
        if ($newPassword !== '' || $confirmPassword !== '') {
            if ($oldPassword === '') {
                redirect(admin_url('AdminProfile', 'index', ['error' => '请输入原密码']));
            }
            if (!password_verify($oldPassword, $me['password'])) {
                redirect(admin_url('AdminProfile', 'index', ['error' => '原密码不正确']));
            }
            if ($newPassword === '') {
                redirect(admin_url('AdminProfile', 'index', ['error' => '请输入新密码']));
            }
            if ($newPassword !== $confirmPassword) {
                redirect(admin_url('AdminProfile', 'index', ['error' => '两次输入的新密码不一致']));
            }
            $strength = validate_password_strength($newPassword);
            if (!$strength['valid']) {
                redirect(admin_url('AdminProfile', 'index', ['error' => $strength['message']]));
            }
            $data['password'] = password_hash($newPassword, PASSWORD_BCRYPT);
            $changed[] = '密码';
        }

        if (empty($data)) {
            redirect(admin_url('AdminProfile', 'index', ['error' => '未做任何修改']));
        }

        $adminModel->updateById($id, $data);

        // 同步会话中的显示名，顶栏立即生效
        $_SESSION['admin_username'] = $username;
        $_SESSION['admin_nickname'] = isset($data['nickname']) ? $data['nickname'] : ($me['nickname'] ?? '');

        // 审计日志：仅记录被修改的字段名，绝不记录密码明文
        Log::record('admin', 'edit', $id, $username, '自助修改：' . implode('、', $changed));

        redirect(admin_url('AdminProfile') . '&success=1');
    }
}
