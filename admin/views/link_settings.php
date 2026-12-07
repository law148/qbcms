<?php
/**
 * 友情链接页设置（/link/）
 *
 * 接收变量：
 * @var array $pageSettings  [image, seo_title, seo_keywords, seo_description, template]
 * @var array $templates     模板候选 [存值 => 显示名]
 */

$psTitle     = '友情链接页设置';
$psDesc      = '友链展示页 /link/ 的封面图、SEO 与模板。链接内容仍在「友情链接管理」里维护。';
$psAction    = admin_url('Link', 'saveSettings');
$psPrefix    = 'link';
$psValues    = isset($pageSettings) && is_array($pageSettings) ? $pageSettings : [];
$psTemplates = isset($templates) && is_array($templates) ? $templates : [];
$psDefault   = 'link/list.html';

include __DIR__ . '/page_settings_form.php';