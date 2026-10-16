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
    'system'    => '系统功能',
];
// 防非法 tab 值
if (!isset($tabs[$activeTab])) {
    $activeTab = 'basic';
}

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
                                    <button type="button" class="btn btn-primary" id="logo-upload">上传图片</button>
                                    <button type="button" class="btn btn-primary" id="logo-choose">从文件库选择</button>
                                    <button type="button" class="btn btn-primary" id="logo-clear">清空</button>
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
                                    <button type="button" class="btn btn-primary" id="wechat-qrcode-upload">上传图片</button>
                                    <button type="button" class="btn btn-primary" id="wechat-qrcode-choose">从文件库选择</button>
                                    <button type="button" class="btn btn-primary" id="wechat-qrcode-clear">清空</button>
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
                                        <button type="button" class="btn btn-primary" id="wm-upload">上传图片</button>
                                        <button type="button" class="btn btn-primary" id="wm-choose">从文件库选择</button>
                                        <button type="button" class="btn btn-primary" id="wm-clear">清空</button>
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
                        <input type="password" name="smtp_password" value="<?php echo setting_value($settings, 'smtp_password'); ?>"
                               placeholder="邮箱授权码或密码">
                        <div class="hint">QQ邮箱请使用「授权码」而非登录密码</div>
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

        <!-- ===== Tab: 系统功能 ===== -->
        <div class="tab-panel <?php echo $activeTab === 'system' ? 'active' : ''; ?>" data-panel="system">
            <div class="panel">
                <div class="panel-header"><h3>编辑器设置</h3></div>
                <div class="panel-body">
                    <div class="form-group">
                        <label>富文本编辑器</label>
                        <select name="editor_type" style="max-width: 240px;">
                            <option value="tinymce" <?php echo ($settings['editor_type'] ?? '') === 'tinymce' ? 'selected' : ''; ?>>TinyMCE（国际主流）</option>
                            <option value="ueditor" <?php echo ($settings['editor_type'] ?? 'ueditor') === 'ueditor' ? 'selected' : ''; ?>>UEditor（功能丰富）</option>
                            <option value="kindeditor" <?php echo ($settings['editor_type'] ?? '') === 'kindeditor' ? 'selected' : ''; ?>>KindEditor（兼容旧版）</option>
                        </select>
                        <div class="hint">切换后所有后台富文本输入框将自动加载对应编辑器。保存设置后立即生效，建议先在测试环境验证。</div>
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
                <div class="panel-header"><h3>静态 HTML</h3></div>
                <div class="panel-body">
                    <div class="form-group is-checkbox">
                        <label>启用静态 HTML 生成</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="html_static_enable" value="1"
                                       <?php echo ($settings['html_static_enable'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（系统会自动或手动生成静态 HTML 页面）
                            </label>
                        </div>
                    </div>
                    <div class="form-group is-checkbox">
                        <label>发布/编辑后自动更新静态页</label>
                        <div class="checkbox-group">
                            <label>
                                <input type="checkbox" name="html_static_auto" value="1"
                                       <?php echo ($settings['html_static_auto'] ?? '0') === '1' ? 'checked' : ''; ?>>
                                开启（文章/栏目变更时自动重新生成相关静态文件）
                            </label>
                        </div>
                        <div class="hint">需同时开启「启用静态 HTML 生成」才会生效</div>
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
                            <i class="icon-refresh"></i> 清除模板缓存
                        </button>
                        <span id="clear-cache-msg" class="clear-msg"></span>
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
.thumb-placeholder { font-size: 13px; color: #999; padding: 20px; }
.thumb-info { flex: 1; }
.thumb-info input { margin-bottom: 10px; }
.thumb-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.thumb-actions .btn { font-size: 13px; padding: 4px 12px; }

@media (max-width: 768px) {
    .thumb-layout { flex-direction: column; }
    .thumb-preview { width: 100%; }
}

/* 清除缓存按钮 */
#clear-cache-btn { font-size: 13px; padding: 6px 16px; }
#clear-cache-btn .icon-refresh { display: inline-block; margin-right: 4px; }
.clear-msg { margin-left: 12px; font-size: 13px; color: #52c41a; transition: opacity 0.3s; }
.clear-msg.fade { opacity: 0; }
</style>

<link rel="stylesheet" href="assets/kindeditor/themes/default/default.css">
<script src="assets/kindeditor/kindeditor-all-min.js"></script>
<script src="assets/kindeditor/lang/zh-CN.js"></script>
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
                    } else {
                        msg.textContent = '清除失败';
                    }
                } catch (e) {
                    msg.textContent = '响应异常';
                }
            } else {
                msg.textContent = '请求失败 (' + xhr.status + ')';
            }
            setTimeout(function() { msg.className = 'clear-msg fade'; }, 3000);
        }
    };
    xhr.send();
}

KindEditor.ready(function(K) {
    // 上传 Logo
    K('#logo-upload').click(function() {
        var editor = K.editor({
            uploadJson: 'assets/kindeditor/php/upload_json.php?subdir=image&watermark=0',
            fileManagerJson: 'assets/kindeditor/php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('image', function() {
            editor.plugin.imageDialog({
                showRemote: false,
                clickFn: function(url) {
                    K('#site_logo').val(url);
                    K('#logo-preview').html('<img src="' + url + '" alt="网站 Logo" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });
    K('#logo-choose').click(function() {
        var editor = K.editor({
            fileManagerJson: 'assets/kindeditor/php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('filemanager', function() {
            editor.plugin.filemanagerDialog({
                viewType: 'VIEW',
                dirName: '',
                clickFn: function(url) {
                    K('#site_logo').val(url);
                    K('#logo-preview').html('<img src="' + url + '" alt="网站 Logo" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });
    K('#logo-clear').click(function() {
        K('#site_logo').val('');
        K('#logo-preview').html('<div class="thumb-placeholder">暂无 Logo</div>');
    });

    // 上传微信二维码
    K('#wechat-qrcode-upload').click(function() {
        var editor = K.editor({
            uploadJson: 'assets/kindeditor/php/upload_json.php?subdir=image&watermark=0',
            fileManagerJson: 'assets/kindeditor/php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('image', function() {
            editor.plugin.imageDialog({
                showRemote: false,
                clickFn: function(url) {
                    K('#contact_wechat_qrcode').val(url);
                    K('#wechat-qrcode-preview').html('<img src="' + url + '" alt="微信二维码" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });
    K('#wechat-qrcode-choose').click(function() {
        var editor = K.editor({
            fileManagerJson: 'assets/kindeditor/php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('filemanager', function() {
            editor.plugin.filemanagerDialog({
                viewType: 'VIEW',
                dirName: '',
                clickFn: function(url) {
                    K('#contact_wechat_qrcode').val(url);
                    K('#wechat-qrcode-preview').html('<img src="' + url + '" alt="微信二维码" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });
    K('#wechat-qrcode-clear').click(function() {
        K('#contact_wechat_qrcode').val('');
        K('#wechat-qrcode-preview').html('<div class="thumb-placeholder">暂无二维码</div>');
    });

    // 上传水印图片
    K('#wm-upload').click(function() {
        var editor = K.editor({
            uploadJson: 'assets/kindeditor/php/upload_json.php?subdir=image&watermark=0',
            fileManagerJson: 'assets/kindeditor/php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('image', function() {
            editor.plugin.imageDialog({
                showRemote: false,
                clickFn: function(url) {
                    K('#watermark_image').val(url);
                    K('#watermark-preview').html('<img src="' + url + '" alt="水印预览" style="max-height: 80px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });
    K('#wm-choose').click(function() {
        var editor = K.editor({
            fileManagerJson: 'assets/kindeditor/php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('filemanager', function() {
            editor.plugin.filemanagerDialog({
                viewType: 'VIEW',
                dirName: '',
                clickFn: function(url) {
                    K('#watermark_image').val(url);
                    K('#watermark-preview').html('<img src="' + url + '" alt="水印预览" style="max-height: 80px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });
    K('#wm-clear').click(function() {
        K('#watermark_image').val('');
        K('#watermark-preview').html('<div class="thumb-placeholder">暂无水印</div>');
    });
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