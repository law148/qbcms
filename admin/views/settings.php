<?php
/**
 * 网站设置视图（横向 Tab 版）
 *
 * 接收变量：
 * @var array $settings  网站设置键值对
 * @var array $admin     管理员信息
 * @var int   $saved     是否保存成功（1=是）
 */

// 便捷取值函数
if (!function_exists('setting_value')) {
    function setting_value($settings, $key, $default = '') {
        return e($settings[$key] ?? $default);
    }
}

// 当前激活的 Tab（URL 参数或默认 basic）
$activeTab = input('tab', 'basic', 'get');
$tabs = [
    'basic'     => '基本信息',
    'seo'       => 'SEO优化',
    'captcha'   => '安全验证',
    'security'  => '内容过滤',
    'watermark' => '水印图片',
    'email'     => '邮件通知',
    'sms'       => '短信通知',
    'payment'   => '支付设置',
    'system'    => '系统功能',
];

// 防非法 tab 值
if (!isset($tabs[$activeTab])) {
    $activeTab = 'basic';
}

// 编辑器驱动管理器（阶段1：下拉由已注册驱动动态生成）
if (!class_exists(\qbcms\Core\Editor::class)) {
    $__editorCore = dirname(__DIR__, 2) . '/app/Core/Editor.php';
    if (is_file($__editorCore)) {
        require_once $__editorCore;
    }
    unset($__editorCore);
}
$editorOptions = \qbcms\Core\Editor::options();
$editorAllOptions = \qbcms\Core\Editor::allOptions();
$editorCurrent = (string)($settings['editor_type'] ?? '');
if ($editorCurrent === '') {
    $editorCurrent = \qbcms\Core\Editor::DEFAULT_EDITOR;
}

// 图片上传/浏览统一入口（MediaPicker 派生，替代硬编码端点）
require_once __DIR__ . '/media.php';

// 上传文件类型配置: 预置安全类型池(只可勾选) + 已保存值解码
$uploadTypePool = upload_type_pool();
$uploadTypeLabels = [
    'image'   => '图片',
    'video'   => '视频',
    'audio'   => '音频',
    'doc'     => '文档',
    'archive' => '压缩包',
];
$uploadAllowedMap = [];
$uploadRaw = $settings['upload_allowed_types'] ?? '';
if (is_string($uploadRaw) && $uploadRaw !== '') {
    $decoded = json_decode($uploadRaw, true);
    if (is_array($decoded)) {
        foreach ($uploadTypePool as $cat => $exts) {
            $picked = isset($decoded[$cat]) && is_array($decoded[$cat])
                ? array_values(array_intersect($exts, array_map('strtolower', $decoded[$cat])))
                : [];
            if (!empty($picked)) {
                $uploadAllowedMap[$cat] = $picked;
            }
        }
    }
    // 保险: 配置异常时兜底为仅图片
    if (empty($uploadAllowedMap['image'])) {
        $uploadAllowedMap['image'] = $uploadTypePool['image'];
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success">
    <strong>✓ 保存成功！</strong> 网站设置已更新。
</div>
<?php endif; ?>

<div class="page-header">
    <h2>网站设置</h2>
    <p class="page-desc">管理网站基础信息，这些配置将应用到前台模板和后台界面。</p>
</div>

<form method="post" action="<?php echo admin_url('Settings'); ?>" class="settings-form">
    <input type="hidden" name="tab" id="tabInput" value="<?php echo e($activeTab); ?>">

    <!-- Tab 导航 -->
    <div class="tab-nav">
        <?php foreach ($tabs as $key => $label): ?>
        <div class="tab-item <?php echo $key === $activeTab ? 'active' : ''; ?>" data-tab="<?php echo e($key); ?>">
            <?php echo e($label); ?>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="tab-panels">

        <!-- ===== Tab: 基本信息 ===== -->
        <div class="tab-panel <?php echo $activeTab === 'basic' ? 'active' : ''; ?>" data-panel="basic">
            <div class="panel">
                <div class="panel-header"><h3>基本信息</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>网站名称 <span class="required">*</span></label>
                        <input type="text" name="site_name" value="<?php echo setting_value($settings, 'site_name'); ?>"
                               placeholder="如：我的个人网站" required>
                    </div>
                    <div class="form-group">
                        <label>网站 Logo</label>
                        <div class="thumb-layout">
                            <div class="thumb-preview" id="logo-preview">
                                <?php if (!empty($settings['site_logo'])): ?>
                                <img src="<?php echo e($settings['site_logo']); ?>" alt="网站 Logo" style="max-height: 140px; max-width: 100%; object-fit: cover;">
                                <?php else: ?>
                                <div class="thumb-placeholder">暂无 Logo</div>
                                <?php endif; ?>
                            </div>
                            <div class="thumb-info">
                                <input type="text" name="site_logo" id="site_logo" value="<?php echo setting_value($settings, 'site_logo'); ?>" placeholder="图片 URL 或上传后自动填充" class="form-control">
                                <div class="thumb-actions">
                                    <?php echo \qbcms\Core\MediaPicker::pickerMarkup('site_logo', [
                                        'browse_scope'  => 'content',
                                        'preview_id'   => 'logo-preview',
                                        'button_text'  => '上传图片',
                                        'button_class' => 'btn btn-primary',
                                        'subdir'       => 'image',
                                        'watermark'    => false,
                                        'with_browse'  => true,
                                        'browse_text'  => '从文件库选择',
                                        'browse_dir'   => 'image',
                                        'clear_text'   => '清空',
                                        'clear_class'  => 'btn btn-primary',
                                        'placeholder'  => '<div class="thumb-placeholder">暂无 Logo</div>',
                                    ]); ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>网站地址</label>
                        <input type="text" name="site_url" value="<?php echo setting_value($settings, 'site_url'); ?>"
                               placeholder="如：https://www.example.com（留空则自动识别）">
                        <div class="hint">留空时系统自动检测当前域名，填写后固定使用该地址</div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>网站状态</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="site_status" value="1"
                                       <?php echo ($settings['site_status'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                开放访问（取消勾选则关闭网站）
                            </label>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>关闭提示语</label>
                        <input type="text" name="site_close_reason" value="<?php echo setting_value($settings, 'site_close_reason'); ?>"
                               placeholder="如：网站维护中，请稍后访问...">
                        <div class="hint">网站关闭时向访客显示的提示信息</div>
                    </div>
                    <div class="form-group">
                        <label>前台主题模板</label>
                        <select name="template">
                            <?php
                            $templateDir = dirname(__DIR__, 2) . '/template';
                            $currentTpl = $settings['template'] ?? 'default';
                            $dirs = glob($templateDir . '/*', GLOB_ONLYDIR);
                            foreach ($dirs as $dir) {
                                $name = basename($dir);
                                $selected = ($name === $currentTpl) ? 'selected' : '';
                                echo '<option value="' . e($name) . '" ' . $selected . '>' . e($name) . '</option>';
                            }
                            ?>
                        </select>
                        <div class="hint">切换后前台将使用对应主题目录下的模板文件（template/目录下）</div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>联系方式</h3></div>
                <div class="panel-body">
                    <div class="form-row">
                        <div class="form-group">
                            <label>站长邮箱</label>
                            <input type="email" name="site_email" value="<?php echo setting_value($settings, 'site_email'); ?>"
                                   placeholder="admin@example.com">
                        </div>
                        <div class="form-group">
                            <label>QQ 号</label>
                            <input type="text" name="site_qq" value="<?php echo setting_value($settings, 'site_qq'); ?>"
                                   placeholder="如：123456789">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>微信号</label>
                        <input type="text" name="site_wechat" value="<?php echo setting_value($settings, 'site_wechat'); ?>"
                               placeholder="如：mywechat">
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label>电话号码</label>
                            <input type="text" name="contact_phone" value="<?php echo setting_value($settings, 'contact_phone'); ?>"
                                   placeholder="如：010-12345678">
                        </div>
                        <div class="form-group">
                            <label>联系地址</label>
                            <input type="text" name="contact_address" value="<?php echo setting_value($settings, 'contact_address'); ?>"
                                   placeholder="如：北京市朝阳区xxx路xxx号">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>微信二维码</label>
                        <div class="thumb-layout">
                            <div class="thumb-preview" id="wechat-qrcode-preview">
                                <?php if (!empty($settings['contact_wechat_qrcode'])): ?>
                                <img src="<?php echo e($settings['contact_wechat_qrcode']); ?>" alt="微信二维码" style="max-height: 140px; max-width: 100%; object-fit: cover;">
                                <?php else: ?>
                                <div class="thumb-placeholder">暂无二维码</div>
                                <?php endif; ?>
                            </div>
                            <div class="thumb-info">
                                <input type="text" name="contact_wechat_qrcode" id="contact_wechat_qrcode" value="<?php echo setting_value($settings, 'contact_wechat_qrcode'); ?>" placeholder="图片 URL 或上传后自动填充" class="form-control">
                                <div class="thumb-actions">
                                    <?php echo \qbcms\Core\MediaPicker::pickerMarkup('contact_wechat_qrcode', [
                                        'browse_scope'  => 'content',
                                        'preview_id'   => 'wechat-qrcode-preview',
                                        'button_text'  => '上传图片',
                                        'button_class' => 'btn btn-primary',
                                        'subdir'       => 'image',
                                        'watermark'    => false,
                                        'with_browse'  => true,
                                        'browse_text'  => '从文件库选择',
                                        'browse_dir'   => 'image',
                                        'clear_text'   => '清空',
                                        'clear_class'  => 'btn btn-primary',
                                        'placeholder'  => '<div class="thumb-placeholder">暂无二维码</div>',
                                    ]); ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>备案信息</h3></div>
                <div class="panel-body">
                    <div class="form-row">
                        <div class="form-group">
                            <label>ICP 备案号</label>
                            <input type="text" name="site_icp" value="<?php echo setting_value($settings, 'site_icp'); ?>"
                                   placeholder="如：京ICP备12345678号">
                        </div>
                        <div class="form-group">
                            <label>公安备案号</label>
                            <input type="text" name="site_beian" value="<?php echo setting_value($settings, 'site_beian'); ?>"
                                   placeholder="如：京公网安备11010502000000号">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>版权信息</label>
                        <input type="text" name="site_copyright" value="<?php echo setting_value($settings, 'site_copyright'); ?>"
                               placeholder="如：© 2024 我的网站 版权所有">
                    </div>
                </div>
            </div>
        </div>

        <!-- ===== Tab: SEO优化 ===== -->
        <div class="tab-panel <?php echo $activeTab === 'seo' ? 'active' : ''; ?>" data-panel="seo">
            <div class="panel">
                <div class="panel-header"><h3>SEO 设置</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>网站关键词</label>
                        <input type="text" name="site_keywords" value="<?php echo setting_value($settings, 'site_keywords'); ?>"
                               placeholder="多个关键词用英文逗号分隔">
                        <div class="hint">搜索引擎优化的 meta keywords 标签内容</div>
                    </div>
                    <div class="form-group">
                        <label>网站描述</label>
                        <textarea name="site_description" rows="3"
                                  placeholder="网站一句话简介，用于搜索引擎显示"><?php echo setting_value($settings, 'site_description'); ?></textarea>
                        <div class="hint">搜索引擎优化的 meta description 标签内容，建议 50-100 字</div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>统计代码</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>第三方统计代码</label>
                        <textarea name="site_stats_code" rows="6"
                                  placeholder="如百度统计、Google Analytics 等，直接粘贴完整 JS 代码片段"><?php echo $settings['site_stats_code'] ?? ''; ?></textarea>
                        <div class="hint">支持 HTML/JS 代码片段，将输出到前台页面底部（通常位于 &lt;/body&gt; 标签之前）</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ===== Tab: 安全验证 ===== -->
        <div class="tab-panel <?php echo $activeTab === 'captcha' ? 'active' : ''; ?>" data-panel="captcha">
            <div class="panel">
                <div class="panel-header"><h3>验证码设置</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>后台登录验证码</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="captcha_admin_login" value="1"
                                       <?php echo ($settings['captcha_admin_login'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（后台管理员登录页显示并校验验证码）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>会员登录/注册验证码</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="captcha_member_login" value="1"
                                       <?php echo ($settings['captcha_member_login'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（会员登录和注册页显示并校验验证码）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>评论验证码</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="captcha_comment" value="1"
                                       <?php echo ($settings['captcha_comment'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（文章评论提交前需输入验证码）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>留言验证码</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="captcha_guestbook" value="1"
                                       <?php echo ($settings['captcha_guestbook'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（留言板提交前需输入验证码）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>投稿验证码</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="captcha_contribution" value="1"
                                       <?php echo ($settings['captcha_contribution'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（会员投稿提交前需输入验证码）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>友情链接申请验证码</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="captcha_link" value="1"
                                       <?php echo ($settings['captcha_link'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（友情链接申请提交前需输入验证码）
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>会话安全</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>后台无操作自动登出时间（分钟）</label>
                        <input type="number" name="admin_session_timeout" min="0" max="720" step="1"
                               value="<?php echo (int)($settings['admin_session_timeout'] ?? '30'); ?>"
                               style="max-width:200px;" placeholder="30">
                        <div class="hint">管理员登录后台后，连续该时长无任何操作将自动登出，需重新登录。设为 0 表示永不超时（不推荐，存在安全风险）；推荐 10~120 分钟。</div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>访问控制（IP 黑白名单）</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>访问控制</label>
                        <div class="checkbox-group">
                            <select name="ip_access_mode" id="ip_access_mode" style="min-width:200px;padding:6px 10px;border:1px solid #ddd;border-radius:6px;">
                                <option value="0" <?php echo ($settings['ip_access_mode'] ?? '0') === '0' ? 'selected' : ''; ?>>关闭（不限制访问）</option>
                                <option value="1" <?php echo ($settings['ip_access_mode'] ?? '0') === '1' ? 'selected' : ''; ?>>白名单模式（仅允许下列 IP 访问后台）</option>
                                <option value="2" <?php echo ($settings['ip_access_mode'] ?? '0') === '2' ? 'selected' : ''; ?>>黑名单模式（禁止下列 IP 访问后台）</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>白名单列表</label>
                        <div class="checkbox-group" style="width:100%;">
                            <textarea name="ip_whitelist" rows="5" style="width:100%;max-width:560px;padding:8px 10px;border:1px solid #ddd;border-radius:6px;font-family:Consolas,monospace;font-size:13px;line-height:1.6;box-sizing:border-box;"
                                placeholder="每行一个 IP 或网段，支持：# 注释&#10;192.168.1.100&#10;192.168.1.*&#10;10.0.0.0/8&#10;&#10;注意：当前访问 IP 为 <?php echo e(get_client_ip()); ?>，请确保其已列入白名单，否则保存后将被拒之门外！"><?php echo e($settings['ip_whitelist'] ?? ''); ?></textarea>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>黑名单列表</label>
                        <div class="checkbox-group" style="width:100%;">
                            <textarea name="ip_blacklist" rows="5" style="width:100%;max-width:560px;padding:8px 10px;border:1px solid #ddd;border-radius:6px;font-family:Consolas,monospace;font-size:13px;line-height:1.6;box-sizing:border-box;"
                                placeholder="每行一个 IP 或网段，支持：# 注释&#10;203.0.113.5&#10;198.51.100.*&#10;192.0.2.0/24"><?php echo e($settings['ip_blacklist'] ?? ''); ?></textarea>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>安全提示</label>
                        <div class="checkbox-group" style="font-size:13px;color:#888;line-height:1.8;">
                            白名单模式下仅列表内 IP 可访问后台（含登录页）；建议先加入自己 IP 再启用。<br>
                            若误锁，可通过服务器修改数据库 settings 表，将 ip_access_mode 设为 0 解除。
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ===== Tab: 内容过滤 ===== -->
        <div class="tab-panel <?php echo $activeTab === 'security' ? 'active' : ''; ?>" data-panel="security">
            <div class="panel">
                <div class="panel-header"><h3>敏感词过滤</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>内容过滤</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="sensitive_filter_enabled" value="1"
                                       <?php echo ($settings['sensitive_filter_enabled'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（对前台评论、留言、投稿及后台文章自动替换敏感词为 * 号）
                            </label>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>敏感词库</label>
                        <textarea name="sensitive_words" rows="12"
                                  placeholder="每行一个关键词，支持 * 通配符。命中后将自动替换为等长 * 号。&#10;示例：&#10;色情&#10;法*功&#10;习近平&#10;炸弹&#10;杀人&#10;台独&#10;***"><?php echo e($settings['sensitive_words'] ?? ''); ?></textarea>
                        <div class="hint" style="color:#999;font-size:12px;margin-top:6px;">
                            <strong>说明：</strong>每行一词，支持 <code>*</code> 作为通配符（如 <code>法*功</code> 可匹配 <code>法轮功</code>）。<br>
                            开启后前台评论、留言、会员投稿及后台文章保存时将自动扫描并替换命中词为等长 <code>*</code> 号，同时记录命中日志到数据库。<br>
                            日志保留 90 天，可在需要时导出用于公安网安报备。
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ===== Tab: 水印图片 ===== -->
        <div class="tab-panel <?php echo $activeTab === 'watermark' ? 'active' : ''; ?>" data-panel="watermark">
            <div class="panel">
                <div class="panel-header"><h3>图片水印</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>水印开关</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="watermark_enabled" value="1"
                                       <?php echo ($settings['watermark_enabled'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（新上传的图片将自动添加水印）
                            </label>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>水印类型</label>
                        <div class="radio-group">
                            <label>
                                <input type="radio" name="watermark_type" value="text"
                                       <?php echo ($settings['watermark_type'] ?? 'text') === 'text' ? 'checked' : ''; ?>>
                                文字水印
                            </label>
                            <label>
                                <input type="radio" name="watermark_type" value="image"
                                       <?php echo ($settings['watermark_type'] ?? 'text') === 'image' ? 'checked' : ''; ?>>
                                图片水印
                            </label>
                        </div>
                    </div>
                    <div id="watermark-text-options">
                        <div class="form-group">
                            <label>水印文字</label>
                            <input type="text" name="watermark_text" value="<?php echo setting_value($settings, 'watermark_text'); ?>"
                                   placeholder="如：www.example.com">
                        </div>
                        <div class="form-group">
                            <label>文字颜色</label>
                            <input type="color" name="watermark_color" value="<?php echo $settings['watermark_color'] ?? '#FFFFFF'; ?>"
                                   style="width: 80px; padding: 2px; height: 32px;">
                        </div>
                        <div class="form-group">
                            <label>文字大小</label>
                            <input type="number" name="watermark_size" value="<?php echo $settings['watermark_size'] ?? '16'; ?>"
                                   min="8" max="72" style="width: 80px;">
                            <span class="hint">像素，建议 12-24</span>
                        </div>
                    </div>
                    <div id="watermark-image-options" style="display:none;">
                        <div class="form-group">
                            <label>水印图片</label>
                            <div class="thumb-layout" style="align-items: center;">
                                <div class="thumb-preview" id="watermark-preview" style="width: 120px; min-height: 80px;">
                                    <?php if (!empty($settings['watermark_image'])): ?>
                                    <img src="<?php echo e($settings['watermark_image']); ?>" alt="水印预览" style="max-height: 80px; max-width: 100%; object-fit: cover;">
                                    <?php else: ?>
                                    <div class="thumb-placeholder">暂无水印</div>
                                    <?php endif; ?>
                                </div>
                                <div class="thumb-info">
                                    <input type="text" name="watermark_image" id="watermark_image" value="<?php echo setting_value($settings, 'watermark_image'); ?>" placeholder="图片 URL 或上传后自动填充" class="form-control">
                                    <div class="thumb-actions">
                                        <?php echo \qbcms\Core\MediaPicker::pickerMarkup('watermark_image', [
                                            'browse_scope'  => 'content',
                                            'preview_id'   => 'watermark-preview',
                                            'button_text'  => '上传图片',
                                            'button_class' => 'btn btn-primary',
                                            'subdir'       => 'image',
                                            'watermark'    => false,
                                            'with_browse'  => true,
                                            'browse_text'  => '从文件库选择',
                                            'browse_dir'   => 'image',
                                            'clear_text'   => '清空',
                                            'clear_class'  => 'btn btn-primary',
                                            'placeholder'  => '<div class="thumb-placeholder">暂无水印</div>',
                                        ]); ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>水印位置</label>
                        <div class="watermark-position-grid">
                            <?php
                            $wmPos = (int)($settings['watermark_position'] ?? 9);
                            for ($i = 1; $i <= 9; $i++):
                            ?>
                            <label class="pos-cell <?php echo $wmPos === $i ? 'active' : ''; ?>">
                                <input type="radio" name="watermark_position" value="<?php echo $i; ?>"
                                       <?php echo $wmPos === $i ? 'checked' : ''; ?>>
                                <span class="pos-dot"></span>
                            </label>
                            <?php endfor; ?>
                        </div>
                        <div class="hint">点击选择水印位置，默认右下角</div>
                    </div>
                    <div class="form-group">
                        <label>透明度</label>
                        <input type="range" name="watermark_opacity" value="<?php echo $settings['watermark_opacity'] ?? '50'; ?>"
                               min="0" max="100" style="width: 200px; vertical-align: middle;">
                        <span id="opacity-value"><?php echo $settings['watermark_opacity'] ?? '50'; ?>%</span>
                        <span class="hint">0=完全透明，100=完全不透明</span>
                    </div>
                    <div class="form-group">
                        <label>边距</label>
                        <input type="number" name="watermark_margin" value="<?php echo $settings['watermark_margin'] ?? '10'; ?>"
                               min="0" max="100" style="width: 80px;">
                        <span class="hint">像素，水印到图片边缘的距离</span>
                    </div>
                    <div class="form-group">
                        <label>最小触发尺寸</label>
                        <div style="display: flex; gap: 16px; align-items: center;">
                            <div>
                                <input type="number" name="watermark_min_width" value="<?php echo $settings['watermark_min_width'] ?? '200'; ?>"
                                       min="1" max="9999" style="width: 80px;">
                                <span class="hint">宽度 ≥ 此值才加水印</span>
                            </div>
                            <div>
                                <input type="number" name="watermark_min_height" value="<?php echo $settings['watermark_min_height'] ?? '100'; ?>"
                                       min="1" max="9999" style="width: 80px;">
                                <span class="hint">高度 ≥ 此值才加水印</span>
                            </div>
                        </div>
                    </div>
                    <?php if (!\qbcms\Core\Watermark::isSupported()): ?>
                    <div class="alert alert-error">
                        <strong>警告：</strong>当前服务器未启用 PHP GD 扩展，水印功能无法使用。请联系服务器管理员开启 gd 扩展。
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===== Tab: 邮件通知 ===== -->
        <div class="tab-panel <?php echo $activeTab === 'email' ? 'active' : ''; ?>" data-panel="email">
            <div class="panel">
                <div class="panel-header"><h3>SMTP 邮箱设置</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>SMTP 服务器</label>
                        <input type="text" name="smtp_host" value="<?php echo setting_value($settings, 'smtp_host'); ?>"
                               placeholder="如：smtp.qq.com 或 smtp.gmail.com">
                        <div class="hint">邮件发送服务器地址，留空则使用 PHP mail() 函数</div>
                    </div>
                    <div class="form-group" style="display: flex; gap: 16px;">
                        <div style="flex: 1;">
                            <label>端口</label>
                            <input type="number" name="smtp_port" value="<?php echo $settings['smtp_port'] ?? '587'; ?>"
                                   min="1" max="65535" style="width: 100%;">
                        </div>
                        <div style="flex: 1;">
                            <label>加密方式</label>
                            <select name="smtp_secure" style="width: 100%;">
                                <option value="tls" <?php echo ($settings['smtp_secure'] ?? 'tls') === 'tls' ? 'selected' : ''; ?>>TLS（端口 587）</option>
                                <option value="ssl" <?php echo ($settings['smtp_secure'] ?? '') === 'ssl' ? 'selected' : ''; ?>>SSL（端口 465）</option>
                                <option value="" <?php echo ($settings['smtp_secure'] ?? '') === '' ? 'selected' : ''; ?>>无加密（端口 25）</option>
                            </select>
                            <div class="hint" style="margin-top:4px; color:#888;">端口与加密需匹配：465 选 SSL，587 选 TLS，25 选无加密</div>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>SMTP 账号</label>
                        <input type="text" name="smtp_username" value="<?php echo setting_value($settings, 'smtp_username'); ?>"
                               placeholder="如：yourname@qq.com">
                    </div>
                    <div class="form-group">
                        <label>SMTP 密码 / 授权码</label>
                        <input type="password" name="smtp_password" value=""
                               autocomplete="new-password"
                               placeholder="<?php echo !empty($smtp_password_set) ? '已保存，留空表示不修改' : '邮箱授权码或密码'; ?>">
                        <div class="hint">QQ邮箱请使用「授权码」而非登录密码；密码加密后存储，页面不显示已保存的密码，留空提交即保留原值</div>
                        <?php if (!empty($smtp_password_set)): ?>
                        <label class="hint" style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap;margin-top:6px;cursor:pointer;">
                            <input type="checkbox" name="smtp_password_clear" value="1" style="flex:none;margin:0;"> 清除已保存的密码
                        </label>
                        <?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label>发件人名称</label>
                        <input type="text" name="smtp_from_name" value="<?php echo setting_value($settings, 'smtp_from_name'); ?>"
                               placeholder="如：网站管理员">
                        <div class="hint">留空则使用网站名称</div>
                    </div>
                    <div class="form-group">
                        <label>发件人邮箱</label>
                        <input type="email" name="smtp_from_email" value="<?php echo setting_value($settings, 'smtp_from_email'); ?>"
                               placeholder="如：noreply@yourdomain.com">
                        <div class="hint">留空则使用 SMTP 账号</div>
                    </div>
                    <div class="form-group">
                        <label>管理员通知邮箱</label>
                        <textarea name="notify_admin_email" rows="3" style="width:100%;max-width:560px;padding:8px 10px;border:1px solid #ddd;border-radius:6px;font-family:Consolas,monospace;font-size:13px;line-height:1.6;box-sizing:border-box;"
                                  placeholder="admin@example.com&#10;support@example.com"><?php echo e($settings['notify_admin_email'] ?? ''); ?></textarea>
                        <div class="hint">多个邮箱用英文逗号、分号或换行分隔，用于接收注册、留言、评论等系统通知</div>
                    </div>

                    <div class="panel-header" style="margin-top: 20px; padding-top: 16px; border-top: 1px solid #eee;">
                        <h4 style="font-size: 14px;">邮件通知开关</h4>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>业务通知</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="notify_business" value="1"
                                       <?php echo ($settings['notify_business'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（业务提交受理、状态变更、审核结果等发送邮件给会员；管理员的新业务提醒邮件也受本开关控制）
                            </label>
                        </div>
                        <div class="hint" style="color:#b45309;">本开关只控制邮件；站内消息（会员中心「我的消息」）始终写入，不受影响。未配置 SMTP 或会员无邮箱时同样不会发出。</div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>注册成功通知</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="notify_register" value="1"
                                       <?php echo ($settings['notify_register'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（用户注册成功后发送欢迎邮件到用户邮箱）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>新留言通知</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="notify_new_guestbook" value="1"
                                       <?php echo ($settings['notify_new_guestbook'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（有新留言时通知管理员邮箱）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>新评论通知</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="notify_new_comment" value="1"
                                       <?php echo ($settings['notify_new_comment'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（有新评论时通知管理员邮箱）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>找回密码</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="notify_password_reset" value="1"
                                       <?php echo ($settings['notify_password_reset'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（允许用户通过邮箱找回密码）
                            </label>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ===== Tab: 短信通知 ===== -->
        <div class="tab-panel <?php echo $activeTab === 'sms' ? 'active' : ''; ?>" data-panel="sms">
            <?php
            // 已开启但接入参数不全时给出提示，避免“开关是开的却发不出去”
            $smsConfigWarning = '';
            try {
                if (($settings['sms_enabled'] ?? '0') === '1' && !\qbcms\Core\Sms::fromSettings()->isConfigured()) {
                    $smsConfigWarning = '短信通知已开启，但服务商接入参数不完整（接入密钥 / 签名 / 应用 ID / 接口地址），当前无法发出短信。';
                }
            } catch (\Throwable $__e) {
                $smsConfigWarning = '';
            }
            ?>
            <?php if ($smsConfigWarning !== ''): ?>
            <div class="alert alert-warning" style="background:#fff7e6;border:1px solid #ffd591;color:#ad6800;padding:10px 14px;border-radius:6px;margin-bottom:16px;font-size:13px;">
                <?php echo e($smsConfigWarning); ?>
            </div>
            <?php endif; ?>

            <div class="panel">
                <div class="panel-header"><h3>短信服务</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>启用短信通知</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="sms_enabled" value="1"
                                       <?php echo ($settings['sms_enabled'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（按下方场景向会员 / 管理员手机号发送短信）
                            </label>
                        </div>
                        <div class="hint" style="color:#b45309;">短信与邮件、站内信相互独立：本开关只控制短信通道，关闭后不影响邮件与站内消息，也不会中断注册、留言、业务流转等主流程。</div>
                    </div>

                    <div class="form-group">
                        <label>服务商</label>
                        <select name="sms_provider" style="max-width: 320px;">
                            <?php $__smsProvider = $settings['sms_provider'] ?? 'aliyun'; ?>
                            <option value="aliyun"  <?php echo $__smsProvider === 'aliyun'  ? 'selected' : ''; ?>>阿里云短信（dysmsapi）</option>
                            <option value="tencent" <?php echo $__smsProvider === 'tencent' ? 'selected' : ''; ?>>腾讯云短信（sms.tencentcloudapi）</option>
                            <option value="custom"  <?php echo $__smsProvider === 'custom'  ? 'selected' : ''; ?>>自定义 HTTP 接口</option>
                        </select>
                        <div class="hint">切换服务商后需重新填写密钥与模板 ID；模板参数顺序可保持不变。</div>
                    </div>

                    <div class="form-group" style="display: flex; gap: 16px; flex-wrap: wrap;">
                        <div style="flex: 1; min-width: 260px;">
                            <label>AccessKey ID / SecretId</label>
                            <input type="text" name="sms_access_key" value="<?php echo setting_value($settings, 'sms_access_key'); ?>"
                                   placeholder="阿里云 AccessKeyId 或腾讯云 SecretId">
                        </div>
                        <div style="flex: 1; min-width: 260px;">
                            <label>AccessKey Secret / SecretKey</label>
                            <input type="password" name="sms_access_secret" value="" autocomplete="new-password"
                                   placeholder="<?php echo !empty($sms_secret_set) ? '已保存，留空表示不修改' : '填写接入密钥'; ?>">
                            <div class="hint">加密后存储，页面不显示已保存的密钥，留空提交即保留原值</div>
                            <?php if (!empty($sms_secret_set)): ?>
                            <label class="hint" style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap;margin-top:6px;cursor:pointer;">
                                <input type="checkbox" name="sms_access_secret_clear" value="1" style="flex:none;margin:0;"> 清除已保存的密钥
                            </label>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="form-group" style="display: flex; gap: 16px; flex-wrap: wrap;">
                        <div style="flex: 1; min-width: 240px;">
                            <label>短信签名</label>
                            <input type="text" name="sms_sign_name" value="<?php echo setting_value($settings, 'sms_sign_name'); ?>"
                                   placeholder="如：启步网络">
                            <div class="hint">必须与短信服务商控制台中已审核通过的签名完全一致</div>
                        </div>
                        <div style="flex: 1; min-width: 240px;">
                            <label>短信应用 ID（腾讯云 SdkAppId）</label>
                            <input type="text" name="sms_app_id" value="<?php echo setting_value($settings, 'sms_app_id'); ?>"
                                   placeholder="腾讯云必填，如 1400xxxxxx；阿里云留空">
                        </div>
                    </div>

                    <div class="form-group" style="display: flex; gap: 16px; flex-wrap: wrap;">
                        <div style="flex: 1; min-width: 240px;">
                            <label>地域（Region）</label>
                            <input type="text" name="sms_region" value="<?php echo setting_value($settings, 'sms_region'); ?>"
                                   placeholder="阿里云 cn-hangzhou；腾讯云 ap-guangzhou">
                            <div class="hint">留空按服务商默认地域处理</div>
                        </div>
                        <div style="flex: 1; min-width: 240px;">
                            <label>接口地址</label>
                            <input type="text" name="sms_endpoint" value="<?php echo setting_value($settings, 'sms_endpoint'); ?>"
                                   placeholder="自定义服务商必填，如 https://sms.example.com/api/send">
                            <div class="hint">阿里云 / 腾讯云留空即使用官方域名；自定义服务商必须填完整 http(s) 地址</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>短信模板</h3></div>
                <div class="panel-body">
                    <div class="form-group" style="display: flex; gap: 16px; flex-wrap: wrap;">
                        <div style="flex: 1; min-width: 240px;">
                            <label>验证码模板 ID</label>
                            <input type="text" name="sms_tpl_code" value="<?php echo setting_value($settings, 'sms_tpl_code'); ?>"
                                   placeholder="如 SMS_123456789 或 1234567">
                        </div>
                        <div style="flex: 1; min-width: 240px;">
                            <label>验证码模板变量顺序</label>
                            <input type="text" name="sms_tpl_code_params" value="<?php echo setting_value($settings, 'sms_tpl_code_params', 'code'); ?>"
                                   placeholder="code">
                            <div class="hint">默认 code；多个变量用英文逗号分隔</div>
                        </div>
                    </div>
                    <div class="form-group" style="display: flex; gap: 16px; flex-wrap: wrap;">
                        <div style="flex: 1; min-width: 240px;">
                            <label>通知模板 ID</label>
                            <input type="text" name="sms_tpl_notify" value="<?php echo setting_value($settings, 'sms_tpl_notify'); ?>"
                                   placeholder="如 SMS_987654321">
                        </div>
                        <div style="flex: 1; min-width: 240px;">
                            <label>通知模板变量顺序</label>
                            <input type="text" name="sms_tpl_notify_params" value="<?php echo setting_value($settings, 'sms_tpl_notify_params', 'content'); ?>"
                                   placeholder="content 或 name,content">
                            <div class="hint">默认 content；正文中的 {site_name} 会自动替换为网站名称</div>
                        </div>
                    </div>
                    <div class="hint" style="font-size:12px;color:#8c8c8c;line-height:1.7;">
                        模板需先在服务商控制台提交审核，审核通过后把模板 ID 填到这里。变量顺序表示「按顺序取哪些值」：阿里云按变量名组装成 JSON（键为变量名），腾讯云按顺序组装成参数数组；同一个模板在两家服务商之间切换时，只要变量顺序一致即可复用本配置。通知类短信只发正文摘要，完整内容仍以站内信与邮件为准。
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>自定义接口（服务商选「自定义 HTTP 接口」时生效）</h3></div>
                <div class="panel-body">
                    <div class="form-group" style="display: flex; gap: 16px; flex-wrap: wrap;">
                        <div style="min-width: 200px;">
                            <label>请求方法</label>
                            <select name="sms_custom_method" style="max-width: 160px;">
                                <?php $__smsMethod = $settings['sms_custom_method'] ?? 'POST'; ?>
                                <option value="POST" <?php echo $__smsMethod === 'POST' ? 'selected' : ''; ?>>POST</option>
                                <option value="GET"  <?php echo $__smsMethod === 'GET'  ? 'selected' : ''; ?>>GET</option>
                            </select>
                        </div>
                        <div style="flex: 1; min-width: 260px;">
                            <label>成功关键字</label>
                            <input type="text" name="sms_custom_success" value="<?php echo setting_value($settings, 'sms_custom_success'); ?>"
                                   placeholder="如 success 或 code:0">
                            <div class="hint">响应体包含该关键字即视为成功；留空则只判断 HTTP 2xx</div>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>报文体模板</label>
                        <textarea name="sms_custom_body" rows="3"
                                  style="width:100%;max-width:640px;padding:8px 10px;border:1px solid #ddd;border-radius:6px;font-family:Consolas,monospace;font-size:13px;line-height:1.6;box-sizing:border-box;"
                                  placeholder="phone={phone}&content={content}&sign={sign}"><?php echo e($settings['sms_custom_body'] ?? ''); ?></textarea>
                        <div class="hint">可用占位符：{phone} 手机号、{template_id} 模板 ID、{sign} 签名、{content} 正文、{params} 全部变量 JSON；也可直接用变量名，如验证码模板写 {code}。GET 请求会拼到查询串</div>
                    </div>
                    <div class="form-group">
                        <label>请求头（每行一个，可留空）</label>
                        <textarea name="sms_custom_headers" rows="2"
                                  style="width:100%;max-width:640px;padding:8px 10px;border:1px solid #ddd;border-radius:6px;font-family:Consolas,monospace;font-size:13px;line-height:1.6;box-sizing:border-box;"
                                  placeholder="Authorization: Bearer xxxx"><?php echo e($settings['sms_custom_headers'] ?? ''); ?></textarea>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>发送策略</h3></div>
                <div class="panel-body">
                    <div class="form-group" style="display: flex; gap: 16px; flex-wrap: wrap;">
                        <div style="min-width: 240px;">
                            <label>单号每日上限（条）</label>
                            <input type="number" name="sms_daily_limit" min="1" max="1000"
                                   value="<?php echo (int)setting_value($settings, 'sms_daily_limit', 10); ?>"
                                   style="max-width: 160px;">
                            <div class="hint">同一手机号每天最多成功发送的条数，默认 10，防止被刷</div>
                        </div>
                        <div style="min-width: 240px;">
                            <label>最小发送间隔（秒）</label>
                            <input type="number" name="sms_min_interval" min="0" max="3600"
                                   value="<?php echo (int)setting_value($settings, 'sms_min_interval', 60); ?>"
                                   style="max-width: 160px;">
                            <div class="hint">同一手机号两次成功发送之间的最短间隔，默认 60 秒；0 表示不限制</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>短信通知开关</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>注册成功欢迎短信</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="sms_notify_register" value="1"
                                       <?php echo ($settings['sms_notify_register'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（会员注册时填写了手机号，则发送一条欢迎短信）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>业务通知</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="sms_notify_business" value="1"
                                       <?php echo ($settings['sms_notify_business'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（业务受理、状态变更时向会员手机号发送短信）
                            </label>
                        </div>
                        <div class="hint" style="color:#b45309;">仅发送状态摘要，完整内容与处理意见请到会员中心「我的消息」查看；站内信与邮件不受本开关影响。</div>
                    </div>

                    <div class="panel-header" style="margin-top: 20px; padding-top: 16px; border-top: 1px solid #eee;">
                        <h4 style="font-size: 14px;">管理员提醒</h4>
                    </div>
                    <div class="form-group">
                        <label>管理员手机号</label>
                        <input type="text" name="sms_admin_phone" value="<?php echo setting_value($settings, 'sms_admin_phone'); ?>"
                               placeholder="如 13800138000" style="max-width: 260px;">
                        <div class="hint">接收新留言、新评论、新业务等提醒的号码；留空则管理员短信提醒不生效</div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>新留言提醒</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="sms_admin_guestbook" value="1"
                                       <?php echo ($settings['sms_admin_guestbook'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                有新留言时短信通知管理员
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>新评论提醒</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="sms_admin_comment" value="1"
                                       <?php echo ($settings['sms_admin_comment'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                有新评论时短信通知管理员
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>新业务提醒</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="sms_admin_business" value="1"
                                       <?php echo ($settings['sms_admin_business'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                有新业务提交 / 会员补充资料时短信通知管理员
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>发送测试</h3></div>
                <div class="panel-body">
                    <div class="form-group" style="display: flex; gap: 16px; flex-wrap: wrap; align-items: flex-start;">
                        <div style="min-width: 240px;">
                            <label>接收手机号</label>
                            <input type="text" id="sms-test-phone" value="" placeholder="11 位手机号" style="max-width: 220px;">
                        </div>
                        <div style="flex: 1; min-width: 280px;">
                            <label>测试内容（可留空）</label>
                            <input type="text" id="sms-test-content" value="" placeholder="留空则发送默认测试文案" style="max-width: 420px;">
                        </div>
                    </div>
                    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                        <button type="button" class="btn btn-default" id="sms-test-btn" onclick="testSms()">发送测试短信</button>
                        <span id="sms-test-result" style="font-size:13px;"></span>
                    </div>
                    <div class="hint" style="margin-top:8px;">测试使用「已保存」的配置发送：请先保存设置再测试。测试短信受每日上限与最小间隔限制。</div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>最近发送记录</h3></div>
                <div class="panel-body">
                    <?php if (empty($sms_logs)): ?>
                    <div class="hint">暂无发送记录。首次发送成功后，这里会显示最近 8 条投递结果。</div>
                    <?php else: ?>
                    <div style="overflow-x:auto;">
                        <table class="data-table" style="width:100%;font-size:13px;">
                            <thead>
                                <tr>
                                    <th style="text-align:left;padding:8px 10px;">时间</th>
                                    <th style="text-align:left;padding:8px 10px;">手机号</th>
                                    <th style="text-align:left;padding:8px 10px;">场景</th>
                                    <th style="text-align:left;padding:8px 10px;">模板</th>
                                    <th style="text-align:left;padding:8px 10px;">结果</th>
                                    <th style="text-align:left;padding:8px 10px;">说明</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($sms_logs as $__log): ?>
                                <tr>
                                    <td style="padding:8px 10px;white-space:nowrap;"><?php echo e(date('m-d H:i:s', (int)$__log['created_at'])); ?></td>
                                    <td style="padding:8px 10px;white-space:nowrap;"><?php echo e(\qbcms\Core\Sms::maskPhone($__log['phone'])); ?></td>
                                    <td style="padding:8px 10px;"><?php echo ($__log['scene'] ?? '') === 'code' ? '验证码' : '通知'; ?></td>
                                    <td style="padding:8px 10px;"><?php echo e($__log['template'] ?? ''); ?></td>
                                    <td style="padding:8px 10px;white-space:nowrap;">
                                        <?php if ((int)$__log['status'] === 1): ?>
                                        <span style="color:#16a34a;">成功</span>
                                        <?php else: ?>
                                        <span style="color:#dc2626;">失败</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding:8px 10px;color:#666;"><?php echo e(mb_substr((string)($__log['message'] ?? ''), 0, 40)); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===== Tab: 支付设置 ===== -->
        <div class="tab-panel <?php echo $activeTab === 'payment' ? 'active' : ''; ?>" data-panel="payment">
            <div class="panel">
                <div class="panel-header"><h3>接入说明</h3></div>
                <div class="panel-body">
                    <p style="margin:0 0 10px;color:#475569;font-size:13px;line-height:1.8;">
                        这里的参数供本站服务端调用渠道接口（下单、退款、查询）与校验渠道回调使用，前台页面不会输出凭据。
                        至少启用一种渠道并填全必填项后，业务类型里开启的「先付费才受理」才会真正生效。
                    </p>
                    <ul style="margin:0;padding-left:18px;color:#64748b;font-size:13px;line-height:1.9;">
                        <li>回调地址必须是<strong>公网可达的 HTTPS 地址</strong>；本机地址、内网地址渠道无法通知，订单会一直停在待支付。</li>
                        <li>统一回调入口：<code>/pay_notify.php?channel=wechat</code>、<code>?channel=alipay</code>、<code>?channel=aggregate</code>；免登录、免 CSRF，凭验签放行。</li>
                        <li>私钥与密钥<strong>不在页面回显</strong>；留空表示保持已保存的值，勾选「清除」才会删除。</li>
                        <li>支付成功以渠道异步通知为准；前台轮询查询仅作展示加速，不作为记账依据。</li>
                    </ul>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>启用的支付渠道</h3></div>
                <div class="panel-body">
                    <?php
                    $__payMethods = [
                        'wechat'    => '微信支付',
                        'alipay'    => '支付宝',
                        'aggregate' => '聚合支付',
                    ];
                    ?>
                    <div class="form-group is-checkbox">
                        <label>渠道开关</label>
                        <div class="checkbox-group">
                            <?php foreach ($__payMethods as $__mk => $__ml): ?>
                            <label style="display:inline-flex;align-items:center;gap:6px;margin-right:18px;">
                                <input type="checkbox" name="pay_<?php echo e($__mk); ?>_enabled" value="1"
                                       <?php echo (string)($settings['pay_' . $__mk . '_enabled'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                <?php echo e($__ml); ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="hint">未勾选的渠道不会出现在支付页。业务类型里若单独勾选了支付方式，则以业务类型的配置为准。</div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>微信支付（APIv3）</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>AppID</label>
                        <input type="text" name="pay_wechat_appid" value="<?php echo setting_value($settings, 'pay_wechat_appid'); ?>" placeholder="公众号或小程序 AppID，如 wx1234567890abcdef">
                        <div class="hint">需与商户号完成绑定；Native 扫码、H5 支付都要求 AppID 与商户号匹配。</div>
                    </div>
                    <div class="form-group">
                        <label>商户号 MchID</label>
                        <input type="text" name="pay_wechat_mchid" value="<?php echo setting_value($settings, 'pay_wechat_mchid'); ?>" placeholder="如 1900000109">
                    </div>
                    <div class="form-group">
                        <label>商户 API 证书序列号</label>
                        <input type="text" name="pay_wechat_serial_no" value="<?php echo setting_value($settings, 'pay_wechat_serial_no'); ?>" placeholder="如 5157F09EFDC096DE15EBE81A47057A7232F1B8E1">
                        <div class="hint">商户平台「账户中心 → API 安全 → 商户 API 证书」里可查看；用于请求头 <code>serial_no</code>。</div>
                    </div>
                    <div class="form-group">
                        <label>商户 API 私钥（apiclient_key.pem）</label>
                        <textarea name="pay_wechat_private_key" rows="4" style="width:100%;max-width:640px;padding:8px 10px;border:1px solid #ddd;border-radius:6px;font-family:Consolas,monospace;font-size:12px;line-height:1.6;box-sizing:border-box;" placeholder="<?php echo (string)($settings['pay_wechat_private_key'] ?? '') !== '' ? '已保存（留空不修改）' : '-----BEGIN PRIVATE KEY----- ...'; ?>"><?php echo ''; ?></textarea>
                        <div class="hint">粘贴 PEM 全文（含 BEGIN/END 行）。用于给下单、退款、查询请求做 RSA-SHA256 签名。</div>
                        <label style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap;font-weight:400;font-size:12px;color:#b45309;">
                            <input type="checkbox" name="pay_wechat_private_key_clear" value="1" style="flex:none;margin:0;"> 清除已保存的私钥
                        </label>
                    </div>
                    <div class="form-group">
                        <label>APIv3 密钥</label>
                        <input type="password" name="pay_wechat_apiv3_key" value="" autocomplete="new-password"
                               placeholder="<?php echo (string)($settings['pay_wechat_apiv3_key'] ?? '') !== '' ? '已保存（留空不修改）' : '32 位 APIv3 密钥'; ?>">
                        <div class="hint">在商户平台「账户中心 → API 安全 → APIv3 密钥」设置，32 位字母数字；用于解密回调 resource。</div>
                        <label style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap;font-weight:400;font-size:12px;color:#b45309;">
                            <input type="checkbox" name="pay_wechat_apiv3_key_clear" value="1" style="flex:none;margin:0;"> 清除已保存的密钥
                        </label>
                    </div>
                    <div class="form-group">
                        <label>微信支付平台证书（或公钥）</label>
                        <textarea name="pay_wechat_platform_cert" rows="4" style="width:100%;max-width:640px;padding:8px 10px;border:1px solid #ddd;border-radius:6px;font-family:Consolas,monospace;font-size:12px;line-height:1.6;box-sizing:border-box;" placeholder="-----BEGIN CERTIFICATE-----&#10;...&#10;-----END CERTIFICATE-----"><?php echo e($settings['pay_wechat_platform_cert'] ?? ''); ?></textarea>
                        <div class="hint">用于校验回调与接口应答的 <code>Wechatpay-Signature</code>。可填平台证书 PEM，或微信支付公钥 PEM；留空时回调一律拒绝（调试期可先留空，但上线前必须补全）。</div>
                    </div>
                    <div class="form-group">
                        <label>支付方式</label>
                        <select name="pay_wechat_pay_mode" style="max-width:260px;">
                            <?php $__wxMode = (string)($settings['pay_wechat_pay_mode'] ?? 'native'); ?>
                            <option value="native" <?php echo $__wxMode === 'native' ? 'selected' : ''; ?>>Native 扫码（PC 站推荐）</option>
                            <option value="jsapi" <?php echo $__wxMode === 'jsapi' ? 'selected' : ''; ?>>JSAPI（公众号内支付，需 openid）</option>
                            <option value="h5" <?php echo $__wxMode === 'h5' ? 'selected' : ''; ?>>H5（手机浏览器）</option>
                        </select>
                        <div class="hint">Native 返回二维码链接，由本站生成二维码；JSAPI 需要会员已绑定微信 openid，未接入微信登录时请用 Native 或 H5。</div>
                    </div>
                    <div class="form-group">
                        <label>支付回调地址</label>
                        <input type="text" name="pay_wechat_notify" value="<?php echo setting_value($settings, 'pay_wechat_notify'); ?>" placeholder="https://yourdomain.com/pay_notify.php?channel=wechat">
                    </div>
                    <div class="form-group">
                        <label>退款回调地址</label>
                        <input type="text" name="pay_wechat_refund_notify" value="<?php echo setting_value($settings, 'pay_wechat_refund_notify'); ?>" placeholder="留空则沿用支付回调地址">
                        <div class="hint">微信退款结果异步通知；留空时使用支付回调入口（内部按事件类型区分）。</div>
                    </div>
                    <div class="form-group">
                        <label>APIv2 密钥（旧接口用）</label>
                        <input type="password" name="pay_wechat_key" value="" autocomplete="new-password"
                               placeholder="<?php echo (string)($settings['pay_wechat_key'] ?? '') !== '' ? '已保存（留空不修改）' : '可留空'; ?>">
                        <div class="hint">仅历史接口需要；本版本走 APIv3，可留空。</div>
                        <label style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap;font-weight:400;font-size:12px;color:#b45309;">
                            <input type="checkbox" name="pay_wechat_key_clear" value="1" style="flex:none;margin:0;"> 清除已保存的密钥
                        </label>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>支付宝</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>AppID</label>
                        <input type="text" name="pay_alipay_appid" value="<?php echo setting_value($settings, 'pay_alipay_appid'); ?>" placeholder="如 2021000000000000">
                    </div>
                    <div class="form-group">
                        <label>应用私钥</label>
                        <textarea name="pay_alipay_private_key" rows="4" style="width:100%;max-width:640px;padding:8px 10px;border:1px solid #ddd;border-radius:6px;font-family:Consolas,monospace;font-size:12px;line-height:1.6;box-sizing:border-box;" placeholder="<?php echo (string)($settings['pay_alipay_private_key'] ?? '') !== '' ? '已保存（留空不修改）' : 'MIIEv...（应用私钥，PKCS#8）'; ?>"><?php echo ''; ?></textarea>
                        <div class="hint">开放平台「应用详情 → 开发设置 → 接口加签方式」生成；签名算法 RSA2。</div>
                        <label style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap;font-weight:400;font-size:12px;color:#b45309;">
                            <input type="checkbox" name="pay_alipay_private_key_clear" value="1" style="flex:none;margin:0;"> 清除已保存的私钥
                        </label>
                    </div>
                    <div class="form-group">
                        <label>支付宝公钥</label>
                        <textarea name="pay_alipay_public_key" rows="3" style="width:100%;max-width:640px;padding:8px 10px;border:1px solid #ddd;border-radius:6px;font-family:Consolas,monospace;font-size:12px;line-height:1.6;box-sizing:border-box;" placeholder="MIIBI...（支付宝公钥，非应用公钥）"><?php echo e($settings['pay_alipay_public_key'] ?? ''); ?></textarea>
                        <div class="hint">用于验证支付宝回调与接口应答签名；填「支付宝公钥」，不要填「应用公钥」。</div>
                    </div>
                    <div class="form-group">
                        <label>支付方式</label>
                        <select name="pay_alipay_pay_mode" style="max-width:260px;">
                            <?php $__aliMode = (string)($settings['pay_alipay_pay_mode'] ?? 'qr'); ?>
                            <option value="qr" <?php echo $__aliMode === 'qr' ? 'selected' : ''; ?>>扫码支付（当面付预下单）</option>
                            <option value="page" <?php echo $__aliMode === 'page' ? 'selected' : ''; ?>>电脑网站支付（跳转收银台）</option>
                        </select>
                        <div class="hint">扫码模式返回二维码链接；电脑网站支付跳转支付宝收银台，需签约「电脑网站支付」。</div>
                    </div>
                    <div class="form-group">
                        <label>网关地址</label>
                        <input type="text" name="pay_alipay_gateway" value="<?php echo setting_value($settings, 'pay_alipay_gateway'); ?>" placeholder="留空使用 https://openapi.alipay.com/gateway.do">
                        <div class="hint">正式环境 <code>https://openapi.alipay.com/gateway.do</code>；沙箱环境 <code>https://openapi-sandbox.dl.alipaydev.com/gateway.do</code>。</div>
                    </div>
                    <div class="form-group">
                        <label>回调地址</label>
                        <input type="text" name="pay_alipay_notify" value="<?php echo setting_value($settings, 'pay_alipay_notify'); ?>" placeholder="https://yourdomain.com/pay_notify.php?channel=alipay">
                        <div class="hint">支付宝异步通知地址；退款结果也通过该地址通知（按 refund_fee / trade_status 区分）。</div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>聚合支付</h3></div>
                <div class="panel-body">
                    <p style="margin:0 0 12px;color:#64748b;font-size:13px;line-height:1.8;">
                        本系统按「通用 HMAC-SHA256 协议」对接：请求体 JSON，除 <code>sign</code> 外的字段按参数名升序拼 <code>k=v&amp;</code>，
                        以商户密钥做 HMAC-SHA256（hex）得到 <code>sign</code>。服务商的字段名或签名规则不同的话，需要按其文档调整 <code>app/Core/PaymentClient.php</code> 的聚合适配。
                    </p>
                    <div class="form-group">
                        <label>网关地址</label>
                        <input type="text" name="pay_aggregate_url" value="<?php echo setting_value($settings, 'pay_aggregate_url'); ?>" placeholder="如 https://pay.example.com">
                        <div class="hint">只填到域名（或含统一前缀），下单/退款/查询路径在下面分别配置。</div>
                    </div>
                    <div class="form-group">
                        <label>商户号</label>
                        <input type="text" name="pay_aggregate_mchid" value="<?php echo setting_value($settings, 'pay_aggregate_mchid'); ?>" placeholder="聚合平台分配的商户号">
                    </div>
                    <div class="form-group">
                        <label>签名密钥</label>
                        <input type="password" name="pay_aggregate_key" value="" autocomplete="new-password"
                               placeholder="<?php echo (string)($settings['pay_aggregate_key'] ?? '') !== '' ? '已保存（留空不修改）' : '聚合平台分配的密钥'; ?>">
                        <label style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap;font-weight:400;font-size:12px;color:#b45309;">
                            <input type="checkbox" name="pay_aggregate_key_clear" value="1" style="flex:none;margin:0;"> 清除已保存的密钥
                        </label>
                    </div>
                    <div class="form-group">
                        <label>下单路径</label>
                        <input type="text" name="pay_aggregate_pay_path" value="<?php echo setting_value($settings, 'pay_aggregate_pay_path', '/pay'); ?>" placeholder="/pay">
                    </div>
                    <div class="form-group">
                        <label>退款路径</label>
                        <input type="text" name="pay_aggregate_refund_path" value="<?php echo setting_value($settings, 'pay_aggregate_refund_path', '/refund'); ?>" placeholder="/refund">
                    </div>
                    <div class="form-group">
                        <label>查询路径</label>
                        <input type="text" name="pay_aggregate_query_path" value="<?php echo setting_value($settings, 'pay_aggregate_query_path', '/query'); ?>" placeholder="/query">
                        <div class="hint">订单查询与退款查询共用该路径，请求体用 <code>action=order|refund</code> 区分。</div>
                    </div>
                    <div class="form-group">
                        <label>回调地址</label>
                        <input type="text" name="pay_aggregate_notify" value="<?php echo setting_value($settings, 'pay_aggregate_notify'); ?>" placeholder="https://yourdomain.com/pay_notify.php?channel=aggregate">
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>订单与调试</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>待支付订单有效期（分钟）</label>
                        <input type="number" name="pay_expire_minutes" min="5" max="1440" style="width:120px;"
                               value="<?php echo (int)($settings['pay_expire_minutes'] ?? 30); ?>">
                        <div class="hint">用于支付页提示与渠道订单超时参数；已生成未支付的订单不会自动关闭，需在「支付订单」页手动关闭或等渠道过期。</div>
                    </div>
                    <div class="form-group">
                        <label>HTTPS CA 证书文件（可选）</label>
                        <input type="text" name="pay_ca_bundle" value="<?php echo setting_value($settings, 'pay_ca_bundle'); ?>" placeholder="如 /etc/ssl/certs/ca-certificates.crt 或 C:/php/extras/ssl/cacert.pem">
                        <div class="hint">服务器证书链不完整时会报 <code>unable to get local issuer certificate</code>；指定 CA 文件（PEM）后即可正常访问渠道 HTTPS 接口。留空则沿用 PHP 的 <code>curl.cainfo</code> 或系统默认。</div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>模拟支付</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="pay_sandbox" value="1"
                                       <?php echo (string)($settings['pay_sandbox'] ?? '0') === '1' ? 'checked' : ''; ?>
                                       <?php echo empty($isSuperAdmin) ? 'disabled' : ''; ?>>
                                开启（仅测试环境：支付页出现「模拟支付成功」，不调用渠道）
                            </label>
                        </div>
                        <?php if (empty($isSuperAdmin)): ?>
                            <div class="hint">仅超级管理员可修改此开关。</div>
                        <?php endif; ?>
                        <div class="hint" style="color:#b45309;">生产环境必须关闭：开启后任何会员都能不付款直接把订单标记为已支付。</div>
                    </div>
                </div>
            </div>
        </div>

<div class="tab-panel <?php echo $activeTab === 'system' ? 'active' : ''; ?>" data-panel="system">
            <div class="panel">
                <div class="panel-header"><h3>编辑器设置</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>富文本编辑器</label>
                        <select name="editor_type" style="max-width: 240px;">
                            <?php foreach ($editorOptions as $__eid => $__etitle): ?>
                            <option value="<?php echo e($__eid); ?>" <?php echo $__eid === $editorCurrent ? 'selected' : ''; ?>><?php echo e($__etitle); ?></option>
                            <?php endforeach; ?>
                            <?php if (!isset($editorOptions[$editorCurrent])): ?>
                            <option value="<?php echo e($editorCurrent); ?>" selected><?php echo e($editorAllOptions[$editorCurrent] ?? $editorCurrent); ?></option>
                            <?php endif; ?>
                        </select>
                        <div class="hint">切换后所有后台富文本输入框将自动加载对应编辑器。保存设置后立即生效，建议先在测试环境验证。</div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>会员投稿编辑器</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="member_contribution_editor" value="1"
                                       <?php echo ($settings['member_contribution_editor'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                允许会员投稿使用富文本编辑器
                            </label>
                        </div>
                        <div class="hint">仅影响前台会员投稿（我要投稿 / 编辑投稿）页面：关闭后投稿正文仅提供纯文本输入框（内容会按纯文本保存）。后台富文本编辑器不受影响。</div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>上传文件类型</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label style="align-self: flex-start; margin-top: 6px;">允许上传的类型</label>
                        <div style="flex: 1; min-width: 260px;">
                            <?php foreach ($uploadTypePool as $cat => $exts): ?>
                            <div class="upload-type-cat">
                                <div class="upload-type-cat-name"><?php echo e($uploadTypeLabels[$cat] ?? $cat); ?></div>
                                <div class="upload-type-exts">
                                    <?php foreach ($exts as $ext): ?>
                                    <label class="upload-type-item">
                                        <input type="checkbox" name="upload_allowed_types[]" value="<?php echo e($ext); ?>"
                                               <?php echo in_array($ext, $uploadAllowedMap[$cat] ?? [], true) ? 'checked' : ''; ?>>
                                        <span>.<?php echo e($ext); ?></span>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                            <div class="hint" style="margin-top:8px;">
                                系统预置安全类型池，只能勾选不能自定义。该配置同时作用于所有富文本编辑器的上传白名单与后台「上传文件管理」可见/可删范围；为安全起见，不允许上传 PHP/HTML/JS 等可执行或脚本文本类型，且至少保留图片类。
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>图片上传与自动压缩</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>图片单文件上限（MB）</label>
                        <?php
                        // 库里按字节存储，这里以 MB 回显（去掉多余的 0），保存时由控制器换算回字节
                        $__maxBytes = (int)(isset($settings['upload_max_size']) ? $settings['upload_max_size'] : \qbcms\Core\MediaPicker::DEFAULT_MAX_SIZE);
                        $__maxMb    = $__maxBytes / 1048576;
                        $__maxText  = $__maxBytes <= 0 ? '0' : rtrim(rtrim(number_format($__maxMb, 2, '.', ''), '0'), '.');
                        ?>
                        <input type="number" name="upload_max_size_mb" min="0" max="100" step="0.1"
                               value="<?php echo e($__maxText); ?>"
                               class="form-control" style="max-width: 220px;">
                        <div class="hint" style="flex:1;">
                            单位 <strong>MB</strong>，0 = 不限制（上限 100 MB）。图片会先接收（源文件上限 25MB）再自动压缩，最终按本值校验压缩结果。本项只作用于图片，附件大小见下方「附件上传」。默认约 1 MB。
                        </div>
                    </div>
                    <div class="form-group">
                        <label>图片最大边长（像素）</label>
                        <input type="number" name="upload_image_max_edge" min="0" max="20000" step="100"
                               value="<?php echo (int)setting_value($settings, 'upload_image_max_edge', \qbcms\Core\MediaPicker::DEFAULT_MAX_EDGE); ?>"
                               class="form-control" style="max-width: 220px;">
                        <div class="hint" style="flex:1;">
                            上传后按长边等比缩放到该值；0 = 不缩放。默认 2000。仅对 JPG/JPEG、PNG、BMP 生效（GIF/WebP 可能含动画帧，不做重编码）。
                        </div>
                    </div>
                    <div class="form-group">
                        <label>图片编码质量（1–100）</label>
                        <input type="number" name="upload_image_quality" min="1" max="100" step="1"
                               value="<?php echo (int)setting_value($settings, 'upload_image_quality', \qbcms\Core\MediaPicker::DEFAULT_QUALITY); ?>"
                               class="form-control" style="max-width: 220px;">
                        <div class="hint" style="flex:1;">
                            JPEG 按该质量重编码（数值越小体积越小）；PNG 为无损格式，固定按最高压缩级别处理，不使用该值。默认 82。
                        </div>
                    </div>
                    <?php if (!\qbcms\Core\MediaPicker::gdAvailable()): ?>
                    <div class="hint" style="color:#c0392b;">当前服务器未启用 GD 扩展：图片不会压缩，将按原样保存。</div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>附件上传</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>附件单文件上限（MB）</label>
                        <?php
                        // 与图片上限分开存储（字节）；这里以 MB 回显，保存时换算回字节
                        $__attachBytes = (int)(isset($settings['upload_attachment_max_size']) ? $settings['upload_attachment_max_size'] : \qbcms\Core\MediaPicker::DEFAULT_ATTACHMENT_MAX_SIZE);
                        $__attachMb    = $__attachBytes / 1048576;
                        $__attachText  = $__attachBytes <= 0 ? '0' : rtrim(rtrim(number_format($__attachMb, 2, '.', ''), '0'), '.');
                        ?>
                        <input type="number" name="upload_attachment_max_size_mb" min="0" max="100" step="0.1"
                               value="<?php echo e($__attachText); ?>"
                               class="form-control" style="max-width: 220px;">
                        <div class="hint" style="flex:1;">
                            单位 <strong>MB</strong>，0 = 不限制（上限 100 MB）。作用于文档、压缩包、音视频等<strong>非图片附件</strong>，直接按源文件大小校验；图片仍按上方「图片单文件上限」校验，两者互不影响。默认 10 MB。富文本编辑器的文件/视频上传若另有上限，两者同时生效，实际以较小值为准。
                        </div>
                    </div>
                </div>
            </div>

<?php
            // 伪静态地址开关：与 url_rewrite_enabled() 同口径（设置优先，缺省回退常量）
            $__rewriteSetting = isset($settings['url_rewrite']) ? (string)$settings['url_rewrite'] : '';
            if ($__rewriteSetting === '1') {
                $__rewriteOn = true;
            } elseif ($__rewriteSetting === '0') {
                $__rewriteOn = false;
            } else {
                $__rewriteOn = defined('URL_REWRITE') ? (bool)URL_REWRITE : true;
            }
            ?>
            <div class="panel">
                <div class="panel-header"><h3>伪静态地址</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>启用伪静态地址</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="hidden" name="url_rewrite" value="0">
                                <input type="checkbox" name="url_rewrite" value="1"
                                       <?php echo $__rewriteOn ? 'checked' : ''; ?>>
                                开启（前台链接为 /{栏目别名}/、/{id}.html 等简洁地址）
                            </label>
                        </div>
                        <div class="hint">
                            关闭即「完全动态」：全站链接改为 <code>/index.php?c=X&amp;a=Y</code>，旧伪静态地址自动 301 到查询串地址。
                            此模式下静态 HTML 自动停用（不生成、不读取），需要时先切回伪静态并重新生成。
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>静态 HTML</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>启用静态 HTML 生成</label>
                        <div class="checkbox-group">
                            <label>
                                <?php if ($__rewriteOn): ?>
                                <input type="checkbox" name="html_static_enable" value="1"
                                       <?php echo ($settings['html_static_enable'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（系统会自动或手动生成静态 HTML 页面）
                                <?php else: ?>
                                <input type="hidden" name="html_static_enable" value="<?php echo ($settings['html_static_enable'] ?? '0') === '1' ? '1' : '0'; ?>">
                                <span class="hint" style="margin: 0;">完全动态模式下不可用，当前值保持不变</span>
                                <?php endif; ?>
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>发布/编辑后自动更新静态页</label>
                        <div class="checkbox-group">
                            <label>
                                <?php if ($__rewriteOn): ?>
                                <input type="checkbox" name="html_static_auto" value="1"
                                       <?php echo ($settings['html_static_auto'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（文章/栏目变更时自动重新生成相关静态文件）
                                <?php else: ?>
                                <input type="hidden" name="html_static_auto" value="<?php echo ($settings['html_static_auto'] ?? '0') === '1' ? '1' : '0'; ?>">
                                <span class="hint" style="margin: 0;">完全动态模式下不可用</span>
                                <?php endif; ?>
                            </label>
                        </div>
                        <div class="hint">需同时开启「启用静态 HTML 生成」才会生效</div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>数据库并发</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>启用 SQLite WAL</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="hidden" name="sqlite_wal" value="0">
                                <input type="checkbox" name="sqlite_wal" value="1"
                                       <?php echo ($settings['sqlite_wal'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（读写并行，适合并发访问较多的站点）
                            </label>
                        </div>
                        <div class="hint">
                            仅对 SQLite 生效，切换后下一次请求生效；开启后 data/ 下会出现 <code>-wal</code>、<code>-shm</code> 文件，属正常现象。
                            MySQL 站点无影响。
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>模板缓存</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>前台模板缓存</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="tpl_cache" value="1"
                                       <?php echo ($settings['tpl_cache'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（模板解析结果将缓存到文件，提升页面加载速度；修改模板后自动失效）
                            </label>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>缓存操作</label>
                        <button type="button" class="btn btn-outline" id="clear-cache-btn" onclick="clearTplCache()">
                            <i class="icon-refresh"></i> 清除缓存
                        </button>
                        <span id="clear-cache-msg" class="clear-msg"></span>
                        <?php $cacheStatsNow = \qbcms\Core\Controller::getTplCacheStats(0); ?>
                        <div id="clear-cache-stats" style="margin-top:6px;font-size:13px;color:#888;">
                            当前缓存：<?php echo (int)$cacheStatsNow['count']; ?> 个文件 / <?php echo e($cacheStatsNow['size']); ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>站内搜索</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>搜索范围设置</label>
                        <div class="checkbox-list">
                            <div class="checkbox-group">
                                <label>
                                    <input type="checkbox" name="search_article" value="1"
                                           <?php echo ($settings['search_article'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                    允许搜文章（默认开启）
                                </label>
                            </div>
                            <div class="checkbox-group">
                                <label>
                                    <input type="checkbox" name="search_author" value="1"
                                           <?php echo ($settings['search_author'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                    允许搜作者（默认开启）
                                </label>
                            </div>
                            <div class="checkbox-group">
                                <label>
                                    <input type="checkbox" name="search_comment" value="1"
                                           <?php echo ($settings['search_comment'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                    允许搜评论（默认开启）
                                </label>
                            </div>
                            <div class="checkbox-group">
                                <label>
                                    <input type="checkbox" name="search_guestbook" value="1"
                                           <?php echo ($settings['search_guestbook'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                    允许搜留言（默认开启）
                                </label>
                            </div>
                            <div class="checkbox-group">
                                <label>
                                    <input type="checkbox" name="search_model" value="1"
                                           <?php echo ($settings['search_model'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                    允许搜自定义模型内容（标题、摘要、正文）
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>内容审核</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>评论审核</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="comment_audit" value="1"
                                       <?php echo ($settings['comment_audit'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（评论提交后需管理员审核才显示）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>留言审核</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="guestbook_audit" value="1"
                                       <?php echo ($settings['guestbook_audit'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（留言提交后需管理员审核才显示）
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header"><h3>会员功能</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>会员注册</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="member_register" value="1"
                                       <?php echo ($settings['member_register'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                开启（允许新用户注册会员账号）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>会员登录</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="member_login" value="1"
                                       <?php echo ($settings['member_login'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                开启（允许会员用户登录系统）
                            </label>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>默认注册角色</label>
                        <select name="member_register_default_role" class="form-control" style="max-width: 240px;">
                            <?php foreach ($roles as $role): ?>
                            <option value="<?php echo (int)$role['id']; ?>"
                                    <?php echo ((int)($settings['member_register_default_role'] ?? '1') === (int)$role['id']) ? 'selected' : ''; ?>>
                                <?php echo e($role['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="hint">新用户注册时自动分配的角色</div>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <div class="form-actions fixed">
        <button type="submit" class="btn btn-primary">保存设置</button>
    </div>
</form>

<style>
/* ===== Tab 导航 ===== */
.tab-nav {
    display: flex;
    gap: 0;
    border-bottom: 2px solid #e2e8f0;
    margin-bottom: 20px;
    background: #fff;
    border-radius: 8px 8px 0 0;
    padding: 0 4px;
    overflow-x: auto;
}
.tab-item {
    padding: 12px 20px;
    cursor: pointer;
    font-size: 14px;
    color: #64748b;
    border-bottom: 2px solid transparent;
    transition: all 0.2s;
    white-space: nowrap;
    user-select: none;
}
.tab-item:hover {
    color: #4A6CF7;
    border-bottom-color: #cbd5e1;
}
.tab-item.active {
    color: #4A6CF7;
    border-bottom-color: #4A6CF7;
    font-weight: 500;
}

/* Tab 面板 */
.tab-panels {}
.tab-panel {
    display: none;
}
.tab-panel.active {
    display: block;
}

/* 固定保存栏 */
.form-actions.fixed {
    position: sticky;
    bottom: 0;
    background: #f5f6fa;
    padding: 16px 0;
    margin-top: 8px;
    z-index: 10;
}

/* checkbox 项横向排列 */
.form-group:has(.checkbox-group) {
    display: flex;
    align-items: baseline;
    gap: 16px;
    flex-wrap: wrap;
}
.form-group:has(.checkbox-group) > label {
    margin-bottom: 0;
    min-width: 140px;
    flex-shrink: 0;
}
.form-group:has(.checkbox-group) .checkbox-group label {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 0;
}

/* 上传文件类型分类面板 */
.upload-type-cat {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 8px 0;
    border-bottom: 1px dashed #e2e8f0;
}
.upload-type-cat:last-child {
    border-bottom: none;
}
.upload-type-cat-name {
    min-width: 64px;
    font-size: 13px;
    font-weight: 600;
    color: #475569;
    line-height: 28px;
    flex-shrink: 0;
}
.upload-type-exts {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 14px;
}
.upload-type-item {
    display: flex;
    align-items: center;
    gap: 4px;
    font-size: 13px;
    color: #334155;
    cursor: pointer;
    user-select: none;
}
.upload-type-item:hover {
    color: #4A6CF7;
}

/* 水印位置九宫格 */
.watermark-position-grid {
    display: grid;
    grid-template-columns: repeat(3, 36px);
    gap: 4px;
    margin-top: 4px;
}
.watermark-position-grid .pos-cell {
    width: 36px;
    height: 36px;
    border: 1px solid #ddd;
    border-radius: 4px;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.2s;
    position: relative;
}
.watermark-position-grid .pos-cell:hover {
    border-color: #4A6CF7;
    background: #f5f7ff;
}
.watermark-position-grid .pos-cell.active {
    border-color: #4A6CF7;
    background: #eef1ff;
}
.watermark-position-grid .pos-cell input {
    position: absolute;
    opacity: 0;
    width: 0;
    height: 0;
}
.watermark-position-grid .pos-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #ddd;
    display: block;
}
.watermark-position-grid .pos-cell.active .pos-dot {
    background: #4A6CF7;
}

/* radio 组横向排列 */
.radio-group {
    display: flex;
    gap: 20px;
    align-items: center;
}
.radio-group label {
    display: flex;
    align-items: center;
    gap: 4px;
    cursor: pointer;
    font-weight: normal;
    color: #555;
}

/* Logo / 二维码区域 */
.thumb-layout { display: flex; gap: 16px; align-items: flex-start; }
.thumb-preview { width: 200px; min-height: 100px; border: 1px solid #e8e8e8; border-radius: 6px; background: #fff; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.thumb-preview img { max-height: 140px; max-width: 100%; object-fit: cover; }
#watermark-preview img { max-height: 80px; max-width: 100%; object-fit: cover; }
.thumb-placeholder { font-size: 13px; color: #999; padding: 20px; }
.thumb-info { flex: 1; }
.thumb-info input { margin-bottom: 10px; }
.thumb-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.thumb-actions .btn { font-size: 13px; padding: 4px 12px; }

@media (max-width: 768px) {
    .thumb-layout { flex-direction: column; }
    .thumb-preview { width: 100%; }
}

/* 短信通知：并排字段里的输入框占满所在列（默认 400px 上限在双列布局下会留白） */
.tab-panel[data-panel="sms"] .form-group > div > input { max-width: 100%; }

/* 清除缓存按钮 */
#clear-cache-btn { font-size: 13px; padding: 6px 16px; }
#clear-cache-btn .icon-refresh { display: inline-block; margin-right: 4px; }
.clear-msg { margin-left: 12px; font-size: 13px; color: #52c41a; transition: opacity 0.3s; }
.clear-msg.fade { opacity: 0; }
</style>

<script>
/** Tab 切换 */
document.addEventListener('DOMContentLoaded', function() {
    var tabItems = document.querySelectorAll('.tab-item');
    var tabPanels = document.querySelectorAll('.tab-panel');
    var tabInput = document.getElementById('tabInput');

    tabItems.forEach(function(item) {
        item.addEventListener('click', function() {
            var tab = this.dataset.tab;
            // 切换导航高亮
            tabItems.forEach(function(t) { t.classList.remove('active'); });
            this.classList.add('active');
            // 切换面板显示
            tabPanels.forEach(function(p) { p.classList.remove('active'); });
            document.querySelector('.tab-panel[data-panel="' + tab + '"]').classList.add('active');
            // 更新隐藏字段，确保保存时带上当前 tab
            tabInput.value = tab;
            // 同步 URL（不影响后退历史）
            if (history.replaceState) {
                var url = new URL(window.location.href);
                url.searchParams.set('tab', tab);
                history.replaceState(null, '', url);
            }
        });
    });
});

/** 清除模板缓存 */
function clearTplCache() {
    var btn = document.getElementById('clear-cache-btn');
    var msg = document.getElementById('clear-cache-msg');
    var statsBox = document.getElementById('clear-cache-stats');
    if (btn.disabled) return;
    btn.disabled = true;
    msg.textContent = '清除中…';
    msg.className = 'clear-msg';

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("Settings", "clearCache"); ?>', true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            btn.disabled = false;
            if (xhr.status === 200) {
                try {
                    var res = JSON.parse(xhr.responseText);
                    if (res.success) {
                        msg.textContent = '已清除 ' + res.cleared + ' 个缓存文件';
                        // 清除后立即刷新“当前缓存”状态，避免下次打开仍显示清除前的旧数字
                        if (statsBox && res.stats) {
                            statsBox.textContent = '当前缓存：' + (parseInt(res.stats.count, 10) || 0)
                                + ' 个文件 / ' + (res.stats.size || '0 B');
                        }
                    } else {
                        msg.textContent = '清除失败';
                    }
                } catch (e) {
                    msg.textContent = '响应异常';
                }
            } else {
                msg.textContent = '请求失败 (' + xhr.status + ')';
            }
            // 提示淡出后清空文案：避免下次打开弹层时把上一次的清除结果误当成当前状态
            setTimeout(function() {
                msg.className = 'clear-msg fade';
                msg.textContent = '';
            }, 3000);
        }
    };
    xhr.send();
}

// 图片选择统一入口（MediaPicker：本地选择 + 上传 + 文件库）
<?php echo \qbcms\Core\MediaPicker::pickerJS(); ?>

/** 发送测试短信（使用已保存的配置） */
function testSms() {
    var btn = document.getElementById('sms-test-btn');
    var result = document.getElementById('sms-test-result');
    var phoneEl = document.getElementById('sms-test-phone');
    var contentEl = document.getElementById('sms-test-content');
    if (!btn || !result) return;
    var phone = phoneEl ? phoneEl.value.replace(/[\s\-]/g, '') : '';
    var content = contentEl ? contentEl.value : '';
    if (!/^1[3-9]\d{9}$/.test(phone)) {
        result.style.color = '#dc2626';
        result.textContent = '请输入正确的 11 位手机号';
        return;
    }
    if (btn.disabled) return;
    btn.disabled = true;
    result.style.color = '#8c8c8c';
    result.textContent = '发送中…';

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("Settings", "testSms"); ?>', true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.onreadystatechange = function() {
        if (xhr.readyState !== 4) return;
        btn.disabled = false;
        var res = null;
        try { res = JSON.parse(xhr.responseText); } catch (e) { res = null; }
        if (!res) {
            result.style.color = '#dc2626';
            result.textContent = '请求失败（' + xhr.status + '）';
            return;
        }
        result.style.color = res.success ? '#16a34a' : '#dc2626';
        result.textContent = res.success
            ? ('发送成功 → ' + (res.phone || ''))
            : ('发送失败：' + res.message);
    };
    xhr.send('phone=' + encodeURIComponent(phone) + '&content=' + encodeURIComponent(content));
}

// 测试输入框里回车不提交整张设置表单（避免误保存）
document.addEventListener('keydown', function(e) {
    if (e.key === 'Enter' && e.target && (e.target.id === 'sms-test-phone' || e.target.id === 'sms-test-content')) {
        e.preventDefault();
        testSms();
    }
});

// 水印类型切换
document.addEventListener('DOMContentLoaded', function() {
    var wmTypeInputs = document.querySelectorAll('input[name="watermark_type"]');
    var textOpts = document.getElementById('watermark-text-options');
    var imageOpts = document.getElementById('watermark-image-options');

    function updateWatermarkType() {
        var type = document.querySelector('input[name="watermark_type"]:checked').value;
        if (type === 'text') {
            textOpts.style.display = '';
            imageOpts.style.display = 'none';
        } else {
            textOpts.style.display = 'none';
            imageOpts.style.display = '';
        }
    }

    wmTypeInputs.forEach(function(input) {
        input.addEventListener('change', updateWatermarkType);
    });
    updateWatermarkType();

    // 透明度滑块实时显示
    var opacityRange = document.querySelector('input[name="watermark_opacity"]');
    var opacityValue = document.getElementById('opacity-value');
    if (opacityRange && opacityValue) {
        opacityRange.addEventListener('input', function() {
            opacityValue.textContent = this.value + '%';
        });
    }

    // 九宫格位置点击效果
    var posCells = document.querySelectorAll('.watermark-position-grid .pos-cell');
    posCells.forEach(function(cell) {
        cell.addEventListener('click', function() {
            posCells.forEach(function(c) { c.classList.remove('active'); });
            this.classList.add('active');
            var radio = this.querySelector('input[type="radio"]');
            if (radio) radio.checked = true;
        });
    });
});
</script>