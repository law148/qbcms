<?php
/**
 * 专题列表页设置（/topic/）
 *
 * 接收变量：
 * @var array $pageSettings  [image, seo_title, seo_keywords, seo_description, template]
 * @var array $templates     模板候选 [存值 => 显示名]
 */

$psTitle     = '专题列表页设置';
$psDesc      = '专题聚合页 /topic/ 的封面图、SEO 与模板。单个专题的封面与模板仍在该专题编辑页里选。';
$psAction    = admin_url('Topic', 'saveSettings');
$psPrefix    = 'topic_list';
$psValues    = isset($pageSettings) && is_array($pageSettings) ? $pageSettings : [];
$psTemplates = isset($templates) && is_array($templates) ? $templates : [];
$psDefault   = 'topic_list.html';

include __DIR__ . '/page_settings_form.php';