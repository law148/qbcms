<?php
/**
 * 标签云页设置（/tag/）
 *
 * 接收变量：
 * @var array $pageSettings  [image, seo_title, seo_keywords, seo_description, template]
 * @var array $templates     模板候选 [存值 => 显示名]
 */

$psTitle     = '标签云页设置';
$psDesc      = '标签云 /tag/ 的封面图、SEO 与模板。单个标签的文章列表模板仍在标签编辑页里选。';
$psAction    = admin_url('Tag', 'saveSettings');
$psPrefix    = 'tag_cloud';
$psValues    = isset($pageSettings) && is_array($pageSettings) ? $pageSettings : [];
$psTemplates = isset($templates) && is_array($templates) ? $templates : [];
$psDefault   = 'tag_cloud.html';

include __DIR__ . '/page_settings_form.php';