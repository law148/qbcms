<?php
/**
 * 留言板设置页（/guestbook.html 的封面图、SEO 与模板）
 *
 * 四类功能页面（专题列表 / 留言板 / 标签云 / 友情链接）共用同一个表单片段，
 * 栏目里不再承担这些字段，栏目只负责「放哪、叫什么、开不开」。
 *
 * 接收变量：
 * @var array $pageSettings  [image, seo_title, seo_keywords, seo_description, template]
 * @var array $templates     模板候选 [存值 => 显示名]
 */

$psTitle     = '留言板设置';
$psDesc      = '留言板 /guestbook.html 的封面图、SEO 与模板。留言分类、审核等业务设置仍在「留言管理」里。';
$psAction    = admin_url('GuestbookCategory', 'saveSettings');
$psPrefix    = 'guestbook';
$psValues    = isset($pageSettings) && is_array($pageSettings) ? $pageSettings : [];
$psTemplates = isset($templates) && is_array($templates) ? $templates : [];
$psDefault   = 'guestbook.html';

include __DIR__ . '/page_settings_form.php';