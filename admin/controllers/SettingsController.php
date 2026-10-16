<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 网站设置控制器
 * 管理网站基础信息（名称、邮箱、QQ、微信、备案号等）
 */
class SettingsController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 显示设置表单 / 保存设置
     */
    public function index() {
        $settingsModel = $this->model('Settings');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->save($settingsModel);
        }

        $settings = $settingsModel->getAll();
        $saved = (int)input('saved', 0, 'get');

        $roleModel = $this->model('MemberRole');
        $roles = $roleModel->getAllRoles();

        $this->adminDisplay('settings', [
            'settings' => $settings,
            'admin'    => $this->getAdmin(),
            'saved'    => $saved,
            'roles'    => $roles,
        ]);
    }

    /**
     * 保存设置数据
     */
    private function save($settingsModel) {
        $fields = [
            'site_name',
            'site_logo',
            'site_url',
            'site_email',
            'site_qq',
            'site_wechat',
            'contact_phone',
            'contact_address',
            'contact_wechat_qrcode',
            'site_icp',
            'site_beian',
            'site_keywords',
            'site_description',
            'site_copyright',
            'site_status',
            'site_close_reason',
            'template',
            'comment_audit',
            'guestbook_audit',
            'site_stats_code',
            'editor_type',
        ];

        $data = [];
        foreach ($fields as $field) {
            $data[$field] = input($field, '', 'post');
        }

        // 验证码开关: 勾选=1, 未勾选=0
        $data['captcha_admin_login']    = (input('captcha_admin_login', '', 'post')    === '1') ? '1' : '0';
        $data['captcha_member_login']   = (input('captcha_member_login', '', 'post')   === '1') ? '1' : '0';
        $data['captcha_contribution']   = (input('captcha_contribution', '', 'post')   === '1') ? '1' : '0';
        $data['captcha_comment']        = (input('captcha_comment', '', 'post')        === '1') ? '1' : '0';
        $data['captcha_guestbook']      = (input('captcha_guestbook', '', 'post')      === '1') ? '1' : '0';
        $data['captcha_link']           = (input('captcha_link', '', 'post')           === '1') ? '1' : '0';

        // 后台会话空闲超时（分钟）：0 = 永不超时，默认 30，上限 720（12 小时）
        $adminTimeout = (int)input('admin_session_timeout', '30', 'post');
        $data['admin_session_timeout'] = (string)max(0, min(720, $adminTimeout));

        // 站内搜索范围: 勾选=1, 未勾选=0
        $data['search_article']   = (input('search_article', '', 'post')   === '1') ? '1' : '0';
        $data['search_author']    = (input('search_author', '', 'post')    === '1') ? '1' : '0';
        $data['search_comment']   = (input('search_comment', '', 'post')   === '1') ? '1' : '0';
        $data['search_guestbook'] = (input('search_guestbook', '', 'post') === '1') ? '1' : '0';

        // 模板缓存: 勾选=1, 未勾选=0
        $data['tpl_cache'] = (input('tpl_cache', '', 'post') === '1') ? '1' : '0';

        // 水印配置: 复选框处理
        $data['watermark_enabled'] = (input('watermark_enabled', '', 'post') === '1') ? '1' : '0';

        // 水印文字/图片通用字段
        $data['watermark_type']     = input('watermark_type', 'text', 'post');
        $data['watermark_text']     = input('watermark_text', '', 'post');
        $data['watermark_color']    = input('watermark_color', '#FFFFFF', 'post');
        $data['watermark_size']     = input('watermark_size', '16', 'post');
        $data['watermark_opacity']  = input('watermark_opacity', '50', 'post');
        $data['watermark_position'] = input('watermark_position', '9', 'post');
        $data['watermark_margin']   = input('watermark_margin', '10', 'post');
        $data['watermark_image']    = input('watermark_image', '', 'post');
        $data['watermark_angle']    = input('watermark_angle', '0', 'post');
        $data['watermark_min_width']  = input('watermark_min_width', '200', 'post');
        $data['watermark_min_height'] = input('watermark_min_height', '100', 'post');

        // SMTP 配置
        $data['smtp_host']       = input('smtp_host', '', 'post');
        $data['smtp_port']       = input('smtp_port', '587', 'post');
        $data['smtp_secure']     = input('smtp_secure', 'tls', 'post');
        $data['smtp_username']   = input('smtp_username', '', 'post');
        $data['smtp_password']   = input('smtp_password', '', 'post');
        $data['smtp_from_name']  = input('smtp_from_name', '', 'post');
        $data['smtp_from_email'] = input('smtp_from_email', '', 'post');

        // IP 访问控制（黑白名单）
        $data['ip_access_mode'] = input('ip_access_mode', '0', 'post');
        if (!in_array($data['ip_access_mode'], ['0', '1', '2'])) {
            $data['ip_access_mode'] = '0';
        }
        $data['ip_whitelist'] = input('ip_whitelist', '', 'post');
        $data['ip_blacklist'] = input('ip_blacklist', '', 'post');

        // 邮件通知开关
        $data['notify_admin_email']   = input('notify_admin_email', '', 'post');
        $data['notify_register']      = (input('notify_register', '', 'post')      === '1') ? '1' : '0';
        $data['notify_new_guestbook'] = (input('notify_new_guestbook', '', 'post') === '1') ? '1' : '0';
        $data['notify_new_comment']   = (input('notify_new_comment', '', 'post')   === '1') ? '1' : '0';
        $data['notify_password_reset']= (input('notify_password_reset', '', 'post') === '1') ? '1' : '0';

        // 会员功能开关
        $data['member_register']      = (input('member_register', '', 'post')      === '1') ? '1' : '0';
        $data['member_login']       = (input('member_login', '', 'post')       === '1') ? '1' : '0';

        // 默认注册角色
        $data['member_register_default_role'] = (int)input('member_register_default_role', '1', 'post');

        // 静态 HTML 开关
        $data['html_static_enable'] = (input('html_static_enable', '', 'post') === '1') ? '1' : '0';
        $data['html_static_auto']   = (input('html_static_auto', '', 'post')   === '1') ? '1' : '0';

        // 内容安全：敏感词过滤开关 + 词库
        $data['sensitive_filter_enabled'] = (input('sensitive_filter_enabled', '', 'post') === '1') ? '1' : '0';
        $data['sensitive_words'] = input('sensitive_words', '', 'post');

        // site_status 复选框: 勾选=1, 未勾选=0
        $data['site_status'] = ($data['site_status'] === '1') ? '1' : '0';

        // 清除静态缓存，使 site_config() 下次读取时重新从数据库加载
        // site_config() 使用 static $configs，同一请求内不会重新读取，
        // 但保存后新请求会读到新值

        // L7 修复：site_stats_code（统计代码）仅超级管理员可修改，
        // 普通管理员提交时以库中现值覆盖，防止低权限账号写入脚本
        $adminPerms = $_SESSION['admin_permissions'] ?? [];
        if (!in_array('*', $adminPerms, true)) {
            $data['site_stats_code'] = $settingsModel->get('site_stats_code', '');
        }

        // 上传文件类型配置: 复选框组(预置安全类型池), 保存为 JSON
        // 仅允许勾选预置类型, 过滤任何自定义/非法扩展名
        $typePool  = upload_type_pool();
        $selected  = input('upload_allowed_types', [], 'post');
        if (!is_array($selected)) {
            $selected = [];
        }
        $selected = array_map('strtolower', array_map('trim', $selected));
        $allowedTypes = [];
        foreach ($typePool as $category => $exts) {
            $picked = array_values(array_intersect($exts, $selected));
            if (!empty($picked)) {
                $allowedTypes[$category] = $picked;
            }
        }
        // 图片类兜底: 不允许全部关闭, 至少保留默认图片类型
        if (empty($allowedTypes['image'])) {
            $allowedTypes['image'] = $typePool['image'];
        }
        $data['upload_allowed_types'] = json_encode($allowedTypes, JSON_UNESCAPED_UNICODE);

        $settingsModel->setBatch($data);

        // 保存设置后自动清除模板缓存，确保前台立即生效
        $this->clearTplCache();

        Log::record('setting', 'edit', 0, '网站设置');

        // PRG 模式: 重定向避免重复提交，保持当前 Tab
        $tab = input('tab', 'basic', 'post');
        redirect(admin_url('Settings', 'index', ['saved' => 1, 'tab' => $tab]));
    }

    /**
     * 清除模板缓存（AJAX 接口）
     */
    public function clearCache() {
        // M1 修复：缓存清理操作强制 POST，防止 CSRF 诱导
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => '非法请求']);
            exit;
        }
        $this->checkAdminLogin();

        $cleared = $this->clearTplCache();

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => true,
            'cleared' => $cleared,
        ]);
        exit;
    }

}
