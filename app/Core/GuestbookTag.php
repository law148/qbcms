<?php
namespace qbcms\Core;

use qbcms\Core\View;

/**
 * 留言板模板标签解析器
 * 供 View.php 内部调用，解析 {qbcms:guestbook} / {qbcms:guestbook_pagination}
 * 以及 {qbcms:guestbook_form} 表单标签
 *
 * === 列表标签 ===
 *   {qbcms:guestbook num="4" page="true" order="desc" by="id"}
 *   <li class="guestbook-item">
 *       <span>[field:author]</span>
 *       <span>[field:time]</span>
 *       <div>[field:content]</div>
 *   </li>
 *   {/qbcms:guestbook}
 *   {qbcms:guestbook_pagination}{/qbcms:guestbook_pagination}
 *
 * 列表可用字段：
 *   [field:id] [field:author] [field:email] [field:phone] [field:content]
 *   [field:time] [field:reply] [field:reply_time] [field:reply_update_time] [field:reply_edited] [field:reply_admin]
 *   [field:category_name] [field:category_id] [field:is_private]
 *   [field:member_avatar] [field:member_username] [field:member_display_name]
 *   [field:private_badge] [field:reply_html] [field:avatar_html]
 *   [field:category_class]
 *
 * === 表单标签（块级，支持自由布局） ===
 *   {qbcms:guestbook_form}
 *   <form method="post" action="[field:action]" class="guestbook-form">
 *       [field:category_html]
 *       [field:author_input]
 *       [field:email_input]
 *       [field:phone_input]
 *       [field:content_input]
 *       [field:private_checkbox]
 *       [field:captcha_html]
 *       [field:submit_button]
 *   </form>
 *   {/qbcms:guestbook_form}
 *
 * 表单可用字段：
 *   [field:action]           表单提交 URL
 *   [field:category_html]    分类选择下拉框（有分类时输出完整 HTML，无分类时为空）
 *   [field:author_input]     昵称输入框（已登录自动填充并 readonly）
 *   [field:email_input]      邮箱输入框（已登录自动填充并 readonly）
 *   [field:phone_input]      电话输入框
 *   [field:content_input]    留言内容 textarea
 *   [field:private_checkbox]  私密留言复选框（仅登录会员输出 HTML，游客为空）
 *   [field:captcha_html]     验证码区域（含开关判断，关闭时为空）
 *   [field:submit_button]    提交按钮
 */
class GuestbookTag
{
    /**
     * 解析 {qbcms:guestbook} 成对标签
     * @param string $content 标签内部模板片段
     * @param array  $attrs   标签属性
     * @param View   $view    当前 View 实例（用于存储分页 HTML）
     * @return string
     */
    public static function parse($content, $attrs, $view = null)
    {
        $num = isset($attrs['num']) ? (int)$attrs['num'] : 10;
        $pageEnabled = isset($attrs['page']) && $attrs['page'] === 'true';
        $order = isset($attrs['order']) ? strtolower($attrs['order']) : 'desc';
        $by = isset($attrs['by']) ? $attrs['by'] : 'id';

        $page = max(1, (int)input('page', 1, 'get'));
        $catId = (int)input('cat_id', 0, 'get');

        // 当前会员 ID（用于私密留言过滤）
        $memberId = 0;
        if (member_is_logged_in()) {
            $member = member_current();
            $memberId = (int)($member['id'] ?? 0);
        }

        // 查询数据
        $model = new \model\GuestbookModel();
        $data = $model->getList($page, $num, $memberId, $catId);

        // 存储分页 HTML 到 View 实例，供 guestbook_pagination 使用
        if ($view instanceof View) {
            if ($pageEnabled && $data['totalPages'] > 1) {
                $view->setPaginationHtml(self::buildPagination($page, $data['totalPages'], $catId));
            } else {
                $view->setPaginationHtml('');
            }
        }

        if (empty($data['list'])) {
            return '<li class="guestbook-empty">暂无留言，快来发表第一条留言吧！</li>';
        }

        $result = '';
        foreach ($data['list'] as $row) {
            $result .= self::replaceFields($content, self::formatRow($row));
        }
        return $result;
    }

    /**
     * 解析 {qbcms:guestbook_pagination} 分页标签
     * @param View|null $view 当前 View 实例
     * @return string
     */
    public static function parsePagination($view = null)
    {
        if ($view instanceof View) {
            return $view->getPaginationHtml();
        }
        return '';
    }

    /**
     * 解析 {qbcms:guestbook_form} 表单标签
     * 控制器预渲染各字段 HTML 后注入 data，本方法只做占位符替换
     * @param string $content 标签内部模板片段
     * @param array  $data    预渲染字段（action / category_html / author_input / email_input / phone_input / content_input / private_checkbox / captcha_html / submit_button）
     * @return string
     */
    public static function parseForm($content, $data = [])
    {
        return preg_replace_callback('/\[field:(\w+)\]/', function ($matches) use ($data) {
            $field = $matches[1];
            return $data[$field] ?? '';
        }, $content);
    }

    /**
     * 格式化单条留言数据为模板可用字段
     */
    private static function formatRow($row)
    {
        $authorName = !empty($row['member_display_name']) ? $row['member_display_name'] : ($row['author'] ?? '');
        $isPrivate = !empty($row['is_private']);
        $hasReply = !empty($row['reply']);

        $formatted = $row;
        $formatted['time'] = !empty($row['create_time']) ? format_time($row['create_time'], 'Y-m-d H:i') : '';
        $formatted['author'] = $authorName;
        $formatted['category_name'] = !empty($row['category_name']) ? $row['category_name'] : '未分类';
        $formatted['category_class'] = 'cat-' . (int)($row['category_id'] ?? 0);

        // 私密标记
        $formatted['private_badge'] = $isPrivate
            ? '<span class="guestbook-private-badge">私密</span>'
            : '';
        $formatted['is_private_class'] = $isPrivate ? ' guestbook-private' : '';

        // 头像 HTML（优先会员头像，否则取首字）
        if (!empty($row['member_avatar'])) {
            $formatted['avatar_html'] = '<div class="guestbook-avatar">'
                . '<img src="' . e($row['member_avatar']) . '" alt="' . e($authorName) . '" style="width:100%;height:100%;object-fit:cover;border-radius:50%;">'
                . '</div>';
        } else {
            $formatted['avatar_html'] = '<div class="guestbook-avatar">' . e(mb_substr($authorName, 0, 1)) . '</div>';
        }

        // 回复时间派生字段：「首次回复时间」与「最后修改时间」语义分离
        // reply_time        = 首次回复时间（回复时效判定基准，修改回复不会改变它）
        // reply_update_time = 最后修改时间（每次保存都刷新）
        // reply_edited      = 是否被修改过（1/0，供模板做条件判断）
        $formatted['reply_time'] = !empty($row['reply_time']) ? format_time($row['reply_time'], 'Y-m-d H:i') : '';
        $formatted['reply_update_time'] = !empty($row['reply_update_time'])
            ? format_time($row['reply_update_time'], 'Y-m-d H:i')
            : $formatted['reply_time'];
        $formatted['reply_edited'] = (!empty($row['reply_time']) && !empty($row['reply_update_time'])
            && (int)$row['reply_update_time'] > (int)$row['reply_time']) ? 1 : 0;

        // 管理员回复 HTML
        if ($hasReply) {
            $replyAdmin = !empty($row['reply_admin']) ? $row['reply_admin'] : '管理员';
            $replyMeta = $formatted['reply_time'];
            if (!empty($formatted['reply_edited'])) {
                $replyMeta .= '（最后修改 ' . $formatted['reply_update_time'] . '）';
            }
            $formatted['reply_html'] = '<div class="guestbook-reply">'
                . '<div class="guestbook-reply-header">' . e($replyAdmin) . ' 回复'
                . ($replyMeta ? ' <span class="guestbook-reply-time">' . e($replyMeta) . '</span>' : '')
                . '</div>'
                . '<div class="guestbook-reply-body">' . nl2br(e($row['reply'])) . '</div>'
                . '</div>';
        } else {
            $formatted['reply_html'] = '';
        }

        return $formatted;
    }

    /**
     * 字段占位符替换（兼容 [field:xxx] 语法）
     * 与 View::replaceFields 行为一致：除白名单字段外全部转义
     */
    private static function replaceFields($content, $data)
    {
        $htmlFields = ['reply_html', 'avatar_html', 'private_badge'];
        return preg_replace_callback('/\[field:(\w+)\]/', function ($matches) use ($data, $htmlFields) {
            $field = $matches[1];
            $val = $data[$field] ?? '';
            if (in_array($field, $htmlFields, true)) {
                return $val;
            }
            $safe = is_string($val) || is_numeric($val) ? e(strval($val)) : '';
            // 兜底：清洗模板标签，防止用户输入中的 {qbcms:...} 在展示时二次解析
            return strip_template_tags($safe);
        }, $content);
    }

    /**
     * 构建留言板分页 HTML
     */
    private static function buildPagination($current, $total, $catId = 0)
    {
        if ($total <= 1) return '';

        $params = $catId > 0 ? ['cat_id' => $catId] : [];

        $html = '<div class="pagination">';
        // 上一页
        if ($current > 1) {
            $html .= '<a href="' . url('Guestbook', 'index', array_merge(['page' => $current - 1], $params)) . '">&laquo; 上一页</a>';
        } else {
            $html .= '<span class="disabled">&laquo; 上一页</span>';
        }
        // 页码
        for ($i = 1; $i <= $total; $i++) {
            if ($i == $current) {
                $html .= '<span class="current">' . $i . '</span>';
            } else {
                $html .= '<a href="' . url('Guestbook', 'index', array_merge(['page' => $i], $params)) . '">' . $i . '</a>';
            }
        }
        // 下一页
        if ($current < $total) {
            $html .= '<a href="' . url('Guestbook', 'index', array_merge(['page' => $current + 1], $params)) . '">下一页 &raquo;</a>';
        } else {
            $html .= '<span class="disabled">下一页 &raquo;</span>';
        }
        $html .= '</div>';

        return $html;
    }
}
