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

        // M1 修复：SMTP 密码不向视图回显（表单留空即不修改，另有「清除」勾选项）
        $smtpPasswordSet = trim((string)($settings['smtp_password'] ?? '')) !== '';
        $settings['smtp_password'] = '';

        // 短信密钥同 SMTP 一致：不回显，表单留空即不修改
        $smsSecretSet = trim((string)($settings['sms_access_secret'] ?? '')) !== '';
        $settings['sms_access_secret'] = '';

        $roleModel = $this->model('MemberRole');
        $roles = $roleModel->getAllRoles();

        $this->adminDisplay('settings', [
            'settings' => $settings,
            'admin'    => $this->getAdmin(),
            'saved'    => $saved,
            'roles'    => $roles,
            'smtp_password_set' => $smtpPasswordSet,
            'sms_secret_set'    => $smsSecretSet,
            'sms_logs'          => \qbcms\Core\Sms::recent(8),
            'isSuperAdmin'      => $this->isSuperAdmin(),
        ]);
    }

    /**
     * M1 修复：计算 SMTP 密码的入库值
     *
     * 规则（后台表单不回显真实密码）：
     *   - 勾选「清除已保存的密码」→ 置空；
     *   - 提交了非空密码 → 加密后入库，库中不再出现明文；
     *   - 留空 → 保留库中现值（留空即不修改）；若现值是历史明文，顺带加密升级。
     * 加密失败时回退为原值，避免把已有配置写坏。
     *
     * @param  object $settingsModel SettingsModel 实例
     * @return string 入库值（空串 / 历史明文 / 密文）
     */
    private function resolveSmtpPassword($settingsModel) {
        $stored = (string)$settingsModel->get('smtp_password', '');

        if (input('smtp_password_clear', '', 'post') === '1') {
            return '';
        }

        $input = trim((string)input('smtp_password', '', 'post'));
        if ($input !== '') {
            return $this->encryptSecret($input, $stored);
        }

        // 留空 = 不修改；仅当现值仍是明文时才做升级
        if ($stored !== '' && !\qbcms\Core\SecretBox::isEncrypted($stored)) {
            return $this->encryptSecret($stored, $stored);
        }
        return $stored;
    }

    /**
     * 加密敏感值，失败时回退（不抛异常中断保存）
     *
     * @param  string $plain    待加密明文
     * @param  string $fallback 失败时的回退值
     * @param  string $label    日志中的字段名
     * @return string
     */
    private function encryptSecret($plain, $fallback, $label = 'SMTP 密码') {
        try {
            if (!class_exists(\qbcms\Core\SecretBox::class) && defined('CORE_PATH')) {
                $__secretBox = CORE_PATH . '/SecretBox.php';
                if (is_file($__secretBox)) {
                    require_once $__secretBox;
                }
                unset($__secretBox);
            }
            return \qbcms\Core\SecretBox::encrypt($plain);
        } catch (\Throwable $e) {
            Log::record('setting', 'edit', 0, $label . ' 加密失败，已保留原值');
            return $fallback;
        }
    }

    /**
     * 通用密钥入库值：清除 / 新值加密 / 留空保留并顺带升级历史明文
     *
     * @param  object $settingsModel
     * @param  string $field 设置键名（需有配套的 {field}_clear 勾选项）
     * @param  string $label 日志与提示用名称
     * @return string
     */
    private function resolveSecretField($settingsModel, $field, $label) {
        $stored = (string)$settingsModel->get($field, '');

        if (input($field . '_clear', '', 'post') === '1') {
            return '';
        }

        $val = trim((string)input($field, '', 'post'));
        if ($val === '') {
            if ($stored === '' || \qbcms\Core\SecretBox::isEncrypted($stored)) {
                return $stored;
            }
            // 历史明文：借本次保存升级为密文
            $val = $stored;
        }

        return $this->encryptSecret($val, $stored, $label);
    }

    /**
     * 模板变量顺序归一化：逗号/空格/中文逗号分隔，只保留合法变量名
     *
     * @param  string $raw
     * @param  string $default
     * @return string 逗号分隔的变量名，如 "code" 或 "name,content"
     */
    private function normalizeVarList($raw, $default) {
        $names = [];
        foreach (preg_split('/[\s,，]+/', (string)$raw) as $name) {
            $name = trim($name);
            if ($name === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/', $name)) {
                continue;
            }
            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        return $names ? implode(',', $names) : $default;
    }

    /**
     * 支付类密钥入库值：清除 / 新值加密 / 留空保留并顺带升级历史明文
     *
     * SEC-04：支付私钥、APIv3 密钥、聚合密钥不得以明文落库。
     * 加密失败时保留原值并记录日志，避免静默清空导致支付不可用。
     *
     * @param  object $settingsModel SettingsModel 实例
     * @param  string $field         设置键名
     * @return string 入库值（空串 / 历史值 / 密文）
     */
    private function resolvePaySecret($settingsModel, $field) {
        $stored = (string)$settingsModel->get($field, '');

        if (input($field . '_clear', '', 'post') === '1') {
            return '';
        }

        $val = trim((string)input($field, '', 'post'));
        if ($val === '') {
            if ($stored === '' || \qbcms\Core\SecretBox::isEncrypted($stored)) {
                return $stored;
            }
            // 历史明文：借本次保存升级为密文
            $val = $stored;
        }

        try {
            if (!class_exists(\qbcms\Core\SecretBox::class) && defined('CORE_PATH')) {
                $__secretBox = CORE_PATH . '/SecretBox.php';
                if (is_file($__secretBox)) {
                    require_once $__secretBox;
                }
                unset($__secretBox);
            }
            return \qbcms\Core\SecretBox::encrypt($val);
        } catch (\Throwable $e) {
            Log::record('setting', 'edit', 0, '支付密钥加密失败，' . $field . ' 保留原值');
            return $stored;
        }
    }

    /**
     * 模拟支付开关入库值（SEC-05）
     *
     * 仅超级管理员（权限含 * 或角色 ID 为 1）可改变开关状态；普通管理员提交时保留库中现值，
     * 若其尝试开启则记录日志但不生效。
     *
     * @param  object $settingsModel SettingsModel 实例
     * @return string '1' 或 '0'
     */
    private function isSuperAdmin() {
        return in_array('*', $_SESSION['admin_permissions'] ?? [], true)
            || (int)($_SESSION['admin_role_id'] ?? 0) === 1;
    }

    private function resolvePaySandbox($settingsModel) {
        $requested = (input('pay_sandbox', '', 'post') === '1');
        if ($this->isSuperAdmin()) {
            return $requested ? '1' : '0';
        }
        $current = (string)$settingsModel->get('pay_sandbox', '0');
        if ($requested && $current !== '1') {
            Log::record('setting', 'edit', 0, '非超级管理员尝试开启模拟支付，已拒绝');
        }
        return $current;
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
            // 支付设置：渠道接入参数（私钥/密钥类单独处理，不回显、留空不修改）
            'pay_wechat_appid',
            'pay_wechat_mchid',
            'pay_wechat_serial_no',
            'pay_wechat_notify',
            'pay_wechat_refund_notify',
            'pay_wechat_platform_cert',
            'pay_alipay_appid',
            'pay_alipay_public_key',
            'pay_alipay_gateway',
            'pay_alipay_notify',
            'pay_aggregate_url',
            'pay_aggregate_mchid',
            'pay_aggregate_pay_path',
            'pay_aggregate_refund_path',
            'pay_aggregate_query_path',
            'pay_aggregate_notify',
            'pay_ca_bundle',
        ];

        $data = [];
        foreach ($fields as $field) {
            $data[$field] = input($field, '', 'post');
        }

        // 编辑器类型: 仅接受已注册驱动 id（内置 + 已启用插件驱动），非法值回退为已保存值/默认值
        if (!class_exists(\qbcms\Core\Editor::class)) {
            $__editorCore = dirname(__DIR__, 2) . '/app/Core/Editor.php';
            if (is_file($__editorCore)) {
                require_once $__editorCore;
            }
            unset($__editorCore);
        }
        $editorType = trim((string)($data['editor_type'] ?? ''));
        $editorOptions = \qbcms\Core\Editor::options();
        if (!isset($editorOptions[$editorType])) {
            $data['editor_type'] = (string)$settingsModel->get('editor_type', \qbcms\Core\Editor::DEFAULT_EDITOR);
        }

        // 支付类型启用：勾选=1，未勾选=0
        $data['pay_wechat_enabled']    = (input('pay_wechat_enabled', '', 'post')    === '1') ? '1' : '0';
        $data['pay_alipay_enabled']    = (input('pay_alipay_enabled', '', 'post')    === '1') ? '1' : '0';
        $data['pay_aggregate_enabled'] = (input('pay_aggregate_enabled', '', 'post') === '1') ? '1' : '0';

        // 支付模式：仅接受白名单值，非法回退到默认（微信 native / 支付宝 qr）
        $wxMode = trim((string)input('pay_wechat_pay_mode', 'native', 'post'));
        $data['pay_wechat_pay_mode'] = in_array($wxMode, ['native', 'jsapi', 'h5'], true) ? $wxMode : 'native';
        $aliMode = trim((string)input('pay_alipay_pay_mode', 'qr', 'post'));
        $data['pay_alipay_pay_mode'] = in_array($aliMode, ['qr', 'page'], true) ? $aliMode : 'qr';

        // 待支付订单有效期（分钟）：5–1440，默认 30
        $expire = (int)input('pay_expire_minutes', 30, 'post');
        $data['pay_expire_minutes'] = (string)max(5, min(1440, $expire));

        // SEC-05：模拟支付属高风险开关，只允许超级管理员修改
        $data['pay_sandbox'] = $this->resolvePaySandbox($settingsModel);

        // 网关地址必须为 http(s)，留空则用渠道默认地址
        $gw = trim((string)input('pay_alipay_gateway', '', 'post'));
        if ($gw !== '' && !preg_match('#^https?://#i', $gw)) {
            $gw = '';
        }
        $data['pay_alipay_gateway'] = $gw;

        // 私钥/密钥：不回显；留空=保留库中现值；勾选「清除」才置空
        // SEC-04：入库前统一走 SecretBox 加密，历史明文在保存时顺带升级为密文
        $secretFields = [
            'pay_wechat_private_key',
            'pay_wechat_apiv3_key',
            'pay_wechat_key',
            'pay_alipay_private_key',
            'pay_aggregate_key',
        ];
        foreach ($secretFields as $sf) {
            $data[$sf] = $this->resolvePaySecret($settingsModel, $sf);
        }

        // 聚合接口路径：留空用默认；补前导斜杠，避免拼接出双斜杠或相对路径
        foreach (['pay_aggregate_pay_path' => '/pay', 'pay_aggregate_refund_path' => '/refund', 'pay_aggregate_query_path' => '/query'] as $pf => $def) {
            $pv = trim((string)($data[$pf] ?? ''));
            if ($pv === '') {
                $pv = $def;
            }
            if (strpos($pv, '/') !== 0) {
                $pv = '/' . $pv;
            }
            $data[$pf] = $pv;
        }

        // 会员投稿是否可使用编辑器: 勾选=1, 未勾选=0（默认 1，保持既有行为）
        $data['member_contribution_editor'] = (input('member_contribution_editor', '', 'post') === '1') ? '1' : '0';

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
        $data['search_model']     = (input('search_model', '', 'post')     === '1') ? '1' : '0';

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

        // SMTP 配置（M1 修复：密码不回显、留空不改、库中只存密文）
        $data['smtp_host']       = input('smtp_host', '', 'post');
        $data['smtp_port']       = input('smtp_port', '587', 'post');
        $data['smtp_secure']     = input('smtp_secure', 'tls', 'post');
        $data['smtp_username']   = input('smtp_username', '', 'post');
        $data['smtp_password']   = $this->resolveSmtpPassword($settingsModel);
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
        // 业务通知：业务提交/状态变更/审核结果等邮件总开关（站内信不受影响）
        $data['notify_business']      = (input('notify_business', '', 'post')      === '1') ? '1' : '0';
        $data['notify_register']      = (input('notify_register', '', 'post')      === '1') ? '1' : '0';
        $data['notify_new_guestbook'] = (input('notify_new_guestbook', '', 'post') === '1') ? '1' : '0';
        $data['notify_new_comment']   = (input('notify_new_comment', '', 'post')   === '1') ? '1' : '0';
        $data['notify_password_reset']= (input('notify_password_reset', '', 'post') === '1') ? '1' : '0';

        // ===== 短信通知 =====
        // 密钥同 SMTP：不回显、留空不改、库中只存密文
        $data['sms_enabled']  = (input('sms_enabled', '', 'post') === '1') ? '1' : '0';
        $smsProvider = strtolower(trim((string)input('sms_provider', 'aliyun', 'post')));
        $data['sms_provider'] = in_array($smsProvider, ['aliyun', 'tencent', 'custom'], true) ? $smsProvider : 'aliyun';
        $data['sms_access_key']    = trim((string)input('sms_access_key', '', 'post'));
        $data['sms_access_secret'] = $this->resolveSecretField($settingsModel, 'sms_access_secret', '短信 AccessKey Secret');
        $data['sms_app_id']        = trim((string)input('sms_app_id', '', 'post'));
        $data['sms_sign_name']     = trim((string)input('sms_sign_name', '', 'post'));

        // 地域：阿里云默认 cn-hangzhou，腾讯云默认 ap-guangzhou，由 Sms 类兜底
        $data['sms_region'] = preg_match('/^[A-Za-z0-9\-]{0,32}$/', trim((string)input('sms_region', '', 'post')))
            ? trim((string)input('sms_region', '', 'post'))
            : '';

        // 接口地址：自定义服务商必填；官方服务商留空即用默认域名
        $smsEndpoint = trim((string)input('sms_endpoint', '', 'post'));
        if ($smsEndpoint !== '' && !preg_match('#^https?://#i', $smsEndpoint)) {
            $smsEndpoint = '';
        }
        $data['sms_endpoint'] = $smsEndpoint;

        // 模板 ID 只接受字母数字下划线短横线，避免拼接进请求体时出现异常字符
        foreach (['sms_tpl_code', 'sms_tpl_notify'] as $tplField) {
            $tplVal = trim((string)input($tplField, '', 'post'));
            $data[$tplField] = preg_match('/^[A-Za-z0-9_\-]{0,64}$/', $tplVal) ? $tplVal : '';
        }
        $data['sms_tpl_code_params']   = $this->normalizeVarList(input('sms_tpl_code_params', 'code', 'post'), 'code');
        $data['sms_tpl_notify_params'] = $this->normalizeVarList(input('sms_tpl_notify_params', 'content', 'post'), 'content');

        // 自定义接口
        $data['sms_custom_method']  = strtoupper(trim((string)input('sms_custom_method', 'POST', 'post'))) === 'GET' ? 'GET' : 'POST';
        $data['sms_custom_body']    = mb_substr((string)input('sms_custom_body', '', 'post'), 0, 2000);
        $data['sms_custom_headers'] = mb_substr((string)input('sms_custom_headers', '', 'post'), 0, 1000);
        $data['sms_custom_success'] = mb_substr(trim((string)input('sms_custom_success', '', 'post')), 0, 64);

        // 发送策略：单号每日上限 1–1000（默认 10）；最小间隔 0–3600 秒（默认 60）
        $data['sms_daily_limit']  = (string)max(1, min(1000, (int)input('sms_daily_limit', 10, 'post')));
        $data['sms_min_interval'] = (string)max(0, min(3600, (int)input('sms_min_interval', 60, 'post')));

        // 管理员手机号：只保留合法 11 位号码，非法值不落库
        $data['sms_admin_phone'] = \qbcms\Core\Sms::normalizePhone((string)input('sms_admin_phone', '', 'post'));

        // 通知开关
        $data['sms_notify_register'] = (input('sms_notify_register', '', 'post') === '1') ? '1' : '0';
        $data['sms_notify_business'] = (input('sms_notify_business', '', 'post') === '1') ? '1' : '0';
        $data['sms_admin_guestbook'] = (input('sms_admin_guestbook', '', 'post') === '1') ? '1' : '0';
        $data['sms_admin_comment']   = (input('sms_admin_comment', '', 'post')   === '1') ? '1' : '0';
        $data['sms_admin_business']  = (input('sms_admin_business', '', 'post')  === '1') ? '1' : '0';

        // 会员功能开关
        $data['member_register']      = (input('member_register', '', 'post')      === '1') ? '1' : '0';
        $data['member_login']       = (input('member_login', '', 'post')       === '1') ? '1' : '0';

        // 默认注册角色
        $data['member_register_default_role'] = (int)input('member_register_default_role', '1', 'post');

// 伪静态地址开关：仅在表单提交了该字段时写入，避免旧表单/旧页面误把站点切成完全动态
        if (array_key_exists('url_rewrite', $_POST)) {
            $data['url_rewrite'] = (input('url_rewrite', '', 'post') === '1') ? '1' : '0';
        }

        // SQLite 并发优化（WAL）：仅在表单提交了该字段时写入
        if (array_key_exists('sqlite_wal', $_POST)) {
            $data['sqlite_wal'] = (input('sqlite_wal', '', 'post') === '1') ? '1' : '0';
        }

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

        // 上传图片自动压缩配置：单文件上限（字节）/ 最大边长（像素）/ 编码质量（1–100）
        if (!class_exists(\qbcms\Core\MediaPicker::class)) {
            $__mpCore = dirname(__DIR__, 2) . '/app/Core/MediaPicker.php';
            if (is_file($__mpCore)) {
                require_once $__mpCore;
            }
            unset($__mpCore);
        }

        // 图片单文件上限：表单以 MB 输入与回显（更直观），落库仍是字节；仅作用于图片。
        // 0 = 不限制；上限 100MB。
        // 两点保护：① 字段缺失（非本表单提交）时保留原值，避免被清空；
        //           ② 提交值与回显 MB 一致时保留原字节值，避免 2 位小数四舍五入造成反复保存时数值漂移。
        $storedBytes = (int)$settingsModel->get('upload_max_size', \qbcms\Core\MediaPicker::DEFAULT_MAX_SIZE);
        $storedMb    = $storedBytes / 1048576;
        if (!isset($_POST['upload_max_size_mb'])) {
            $bytes = $storedBytes;
        } else {
            $inputMb = trim((string)$_POST['upload_max_size_mb']);
            if ($inputMb === '') {
                $bytes = 0;
            } elseif (abs((float)$inputMb - $storedMb) < 0.005) {
                $bytes = $storedBytes;
            } else {
                $bytes = (int)round(((float)$inputMb) * 1048576);
            }
        }
        $data['upload_max_size'] = (string)max(0, min(104857600, $bytes));

        // 附件单文件上限：与图片上限相互独立（0 = 不限制，上限 100MB，默认 10MB）。
        // 同样做「字段缺失保留原值」「MB 回显一致则保留原字节」两点保护，避免反复保存漂移。
        $storedAttach   = (int)$settingsModel->get('upload_attachment_max_size', \qbcms\Core\MediaPicker::DEFAULT_ATTACHMENT_MAX_SIZE);
        $storedAttachMb = $storedAttach / 1048576;
        if (!isset($_POST['upload_attachment_max_size_mb'])) {
            $attachBytes = $storedAttach;
        } else {
            $attachInputMb = trim((string)$_POST['upload_attachment_max_size_mb']);
            if ($attachInputMb === '') {
                $attachBytes = 0;
            } elseif (abs((float)$attachInputMb - $storedAttachMb) < 0.005) {
                $attachBytes = $storedAttach;
            } else {
                $attachBytes = (int)round(((float)$attachInputMb) * 1048576);
            }
        }
        $data['upload_attachment_max_size'] = (string)max(0, min(104857600, $attachBytes));

        // 图片最大边长（像素）：0 = 不缩放；上限 20000
        $maxEdge = (int)input('upload_image_max_edge', \qbcms\Core\MediaPicker::DEFAULT_MAX_EDGE, 'post');
        $data['upload_image_max_edge'] = (string)max(0, min(20000, $maxEdge));

        // 图片编码质量（1–100）
        $quality = (int)input('upload_image_quality', \qbcms\Core\MediaPicker::DEFAULT_QUALITY, 'post');
        $data['upload_image_quality'] = (string)max(1, min(100, $quality));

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

        // 清除后重新统计并回传实时状态：前端可就地刷新“当前缓存文件数/体积”，
        // 避免下次打开仍显示清除前的旧状态（或把上一次的清除结果误当成当前状态）
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => true,
            'cleared' => $cleared,
            'stats'   => self::getTplCacheStats(5),
        ]);
        exit;
    }

    /**
     * 发送测试短信（AJAX）
     *
     * 只使用「已保存」的配置发送，页面上未保存的修改不参与测试——
     * 否则测试通过、保存后失效的情况反而更难排查。
     */
    public function testSms() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '非法请求'], 405);
        }

        $phone = \qbcms\Core\Sms::normalizePhone((string)input('phone', '', 'post'));
        if ($phone === '') {
            $this->json(['success' => false, 'message' => '请输入正确的 11 位手机号']);
        }

        $content = trim((string)input('content', '', 'post'));
        if ($content === '') {
            $siteName = function_exists('site_config') ? (string)site_config('site_name', '本站') : '本站';
            $content = '【' . $siteName . '】短信通知测试，收到本条即表示配置可用。';
        }

        $res = \qbcms\Core\Sms::notify($phone, $content, ['content' => $content]);

        Log::record(
            'setting',
            'edit',
            0,
            '短信测试发送 ' . \qbcms\Core\Sms::maskPhone($phone),
            null,
            !empty($res['ok']) ? '成功' : ('失败：' . $res['message'])
        );

        $this->json([
            'success'    => !empty($res['ok']),
            'message'    => (string)$res['message'],
            'phone'      => \qbcms\Core\Sms::maskPhone($phone),
            'request_id' => (string)($res['request_id'] ?? ''),
        ]);
    }

}
