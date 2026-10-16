<?php
/**
 * 相册插件钩子注册
 *
 * 本文件在插件启用时及每次请求 boot() 时加载。
 * 仅注册模板标签，不改动核心。
 */
use qbcms\Core\View;
use qbcms\Core\Database;

// {qbcms:album} 块标签：在任意前台模板输出相册封面墙
// 用法：{qbcms:album limit=4}...{/qbcms:album}
// 支持属性：limit 数量，private=0 仅公开
View::registerTagMeta('album', [
    'model'       => 'album',
    'category'    => '内容模块',
    'description' => '相册封面墙标签，输出相册列表及封面图，支持限制数量和隐私过滤。',
    'params' => [
        ['name' => 'limit',   'default' => '6', 'desc' => '输出相册数量'],
        ['name' => 'private', 'default' => '0', 'desc' => '是否包含私密相册：0=仅公开（默认），1=登录后含私密'],
    ],
    'fields' => ['title', 'url', 'cover_image', 'photo_count', 'id'],
    'example' => '{qbcms:album limit="4" private="0"}' . "\n" .
                 '    <div class="album-item">' . "\n" .
                 '        <a href="[field:url]"><img src="[field:cover_image]" alt="[field:title]"></a>' . "\n" .
                 '        <span>[field:title] ([field:photo_count] 张)</span>' . "\n" .
                 '    </div>' . "\n" .
                 '{/qbcms:album}',
]);

View::registerTag('album', function ($content, $attrs, $data) {
    $limit = isset($attrs['limit']) ? max(1, (int)$attrs['limit']) : 6;
    $private = isset($attrs['private']) ? (int)$attrs['private'] : 0;

    $db = Database::getInstance();
    $albumTable = $db->table('album');
    $photoTable = $db->table('album_photo');

    // 已登录会员可含私密，未登录仅公开
    $logged = function_exists('member_is_logged_in') && member_is_logged_in();
    $where = "a.status = 1";
    $params = [];
    if (!$private || !$logged) {
        $where .= " AND a.is_private = 0";
    }

    $sql = "SELECT a.*, "
         . "(SELECT p.image_path FROM {$photoTable} p WHERE p.album_id = a.id AND p.status = 1 AND p.is_deleted = 0 "
         . " ORDER BY p.sort ASC, p.id ASC LIMIT 1) AS cover_image, "
         . "(SELECT COUNT(*) FROM {$photoTable} p WHERE p.album_id = a.id AND p.status = 1 AND p.is_deleted = 0) AS photo_count "
         . "FROM {$albumTable} a WHERE {$where} ORDER BY a.sort ASC, a.id DESC LIMIT " . (int)$limit;

    $albums = [];
    try {
        $albums = $db->fetchAll($sql, $params);
    } catch (\Exception $e) {
        return '<!-- 相册插件未安装 -->' . $content;
    }

    if (empty($albums)) {
        return '';
    }

    // 优先读取插件可编辑模板（templates/ 目录，后台「模板管理」可在线修改）；
    // 模板不存在时回退到内置默认结构，保证插件在未提供模板文件时仍可渲染。
    $tplDir  = __DIR__ . '/templates';
    $tplMain = $tplDir . '/album_widget.html';
    $tplItem = $tplDir . '/album_widget_item.html';

    $mainHtml = is_file($tplMain) ? file_get_contents($tplMain) : '<div class="album-widget">
{{ALBUM_ITEMS}}
</div>';
    $itemTpl  = is_file($tplItem) ? file_get_contents($tplItem) : '<div class="album-widget-item">
    <a class="album-widget-cover" href="{{URL}}">
        <img src="{{COVER}}" alt="{{TITLE}}" loading="lazy">
        <span class="album-widget-badge">{{COUNT}} 张</span>
        <span class="album-widget-title">{{TITLE}}</span>
    </a>
</div>';

    // 渲染单个相册项（占位符：URL/COVER/TITLE/COUNT）
    $itemsHtml = '';
    foreach ($albums as $album) {
        $cover = !empty($album['cover_image']) ? $album['cover_image'] : '/static/common/images/no-image.png';
        $itemsHtml .= strtr($itemTpl, [
            '{{URL}}'   => '/album-' . (int)$album['id'] . '.html',
            '{{COVER}}' => e($cover),
            '{{TITLE}}' => e($album['title']),
            '{{COUNT}}' => (int)$album['photo_count'],
        ]);
    }

    // 合并进主模板
    $html = str_replace('{{ALBUM_ITEMS}}', $itemsHtml, $mainHtml);

    return $html . $content;
});