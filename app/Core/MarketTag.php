<?php
namespace qbcms\Core;

/**
 * 市场前台标签
 *
 * 用法（自闭合与块级两种写法均支持；块级写法忽略标签体）：
 *   {qbcms:market type="theme" num="8"}
 *   {qbcms:market type="plugin" num="24"}
 *
 * 数据来自 update.qbcms.com 的插件 / 主题清单（与后台「应用中心」同源），
 * 取数与缓存由 MarketFeed 负责；本类只做展示，不写库、不下载、不校验安装包。
 */
class MarketTag
{
    /** 单次最多输出条数 */
    const MAX_NUM = 60;

    /**
     * 幂等注册本标签
     *
     * 与 DynamicContentTag 同理：静态化生成在后台进程内渲染前台模板，
     * 不经过 index.php 的注册代码，因此后台静态生成入口也需调用本方法。
     */
    public static function register()
    {
        View::registerTag('market', [__CLASS__, 'render']);
        View::registerTagMeta('market', [
            'model'       => 'market',
            'category'    => '市场',
            'official_only' => true,
            'description' => '市场卡片标签：从更新服务器读取插件或主题清单，输出封面、标题、简介、版本与下载入口。官网「市场」栏目专用。',
            'params'      => [
                ['name' => 'type', 'default' => 'plugin', 'desc' => 'plugin=插件市场，theme=主题市场'],
                ['name' => 'num',  'default' => '12',     'desc' => '输出条数，上限 ' . self::MAX_NUM],
                ['name' => 'empty','default' => '',       'desc' => '清单为空或取数失败时显示的提示文案，留空则不输出'],
            ],
            'example'     => '<div class="market-wrap">{qbcms:market type="theme" num="6"}{/qbcms:market}</div>',
        ]);
    }

    /**
     * 渲染市场卡片
     *
     * @param string $content 标签体（块级写法下存在，本标签不使用）
     * @param array  $attrs   标签属性
     * @param array  $data    模板上下文
     * @return string
     */
    public static function render($content = '', $attrs = [], $data = [])
    {
        $type = isset($attrs['type']) ? strtolower(trim((string)$attrs['type'])) : 'plugin';
        if ($type !== 'theme') {
            $type = 'plugin';
        }
        $num = isset($attrs['num']) ? (int)$attrs['num'] : 12;
        if ($num <= 0) {
            $num = 12;
        }
        if ($num > self::MAX_NUM) {
            $num = self::MAX_NUM;
        }

        try {
            $feed = new MarketFeed($type);
            $items = $feed->getItems();
        } catch (\Throwable $e) {
            $items = [];
        }
        if (empty($items)) {
            $empty = isset($attrs['empty']) ? trim((string)$attrs['empty']) : '';
            return $empty === '' ? '' : '<div class="market-empty">' . self::h($empty) . '</div>';
        }
        $items = array_slice($items, 0, $num);

        $html = '<div class="market-grid">';
        foreach ($items as $item) {
            $html .= self::card($item);
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * 单张卡片
     */
    private static function card(array $item)
    {
        $title  = self::h($item['title']);
        $desc   = self::h(self::short($item['description'], 88));
        $authorText = (string)($item['author'] ?? '');
        $official = !empty($item['official']);
        if (!$official && class_exists('\\plugin\\market\\core\\MarketSubmission')) {
            try {
                $submission = \plugin\market\core\MarketSubmission::submissionFor(
                    (string)($item['type'] ?? ''),
                    (string)($item['name'] ?? ''),
                    (string)($item['latest_version'] ?? '')
                );
                if ($submission) {
                    $authorText = \plugin\market\core\MarketSubmission::displayAuthor($submission, $authorText);
                }
            } catch (\Throwable $e) {
                // 市场页保持可用，投稿人解析失败时回退到清单作者
            }
        }
        $author = self::h($authorText);
        $badge = $official
            ? '<span class="market-badge is-official">官方</span>'
            : '<span class="market-badge is-submitted">投稿</span>';
        $detailUrl = '/market/' . ($item['type'] === 'theme' ? 'theme' : 'plugin')
            . '/' . rawurlencode((string)$item['name']);

        $cover = '';
        if (!empty($item['cover'])) {
            $cover = '<img class="market-cover-img" src="' . self::h($item['cover'])
                . '" alt="' . $title . '" loading="lazy">';
        } else {
            // 无封面时用首字色块占位，避免破图；插件图标为字符实体也一并走占位
            $cover = '<span class="market-cover-ph" aria-hidden="true">'
                . self::h(mb_substr($item['title'], 0, 1, 'UTF-8')) . '</span>';
        }

        $meta = [];
        $meta[] = 'v' . self::h($item['latest_version']);
        if ($item['release_date'] !== '') {
            $meta[] = self::h($item['release_date']);
        }
        if ((int)$item['size'] > 0) {
            $meta[] = self::size((int)$item['size']);
        }
        $metaHtml = '';
        foreach ($meta as $m) {
            $metaHtml .= '<span>' . $m . '</span>';
        }

        $req = '';
        if ($item['requires'] !== '') {
            $req = '<p class="market-req">需要 QBCMS ≥ ' . self::h($item['requires']) . '</p>';
        }

        $actions = '';
        $actions .= '<a class="btn btn-ghost btn-sm" href="' . self::h($detailUrl) . '">详情</a>';
        if ($item['download_url'] !== '') {
            $actions .= '<a class="btn btn-primary btn-sm" href="' . self::h($item['download_url'])
                . '" rel="nofollow">下载</a>';
        }
        if ($item['homepage'] !== '') {
            $actions .= '<a class="btn btn-ghost btn-sm" href="' . self::h($item['homepage'])
                . '" rel="nofollow noopener" target="_blank">主页</a>';
        }

        $foot = '';
        if ($author !== '') {
            $foot .= '<span class="market-author"><span class="market-author-label">'
                . ($official ? '官方发布' : '投稿者') . '</span> · ' . $author . '</span>';
        }
        if ($actions !== '') {
            $foot .= '<span class="market-actions">' . $actions . '</span>';
        }

        return '<article class="market-card reveal" data-market-item="' . self::h($item['name']) . '">'
            . '<a class="market-cover market-cover-link" href="' . self::h($detailUrl) . '">' . $cover . '</a>'
            . '<div class="market-body">'
            . '<h3 class="market-title"><a href="' . self::h($detailUrl) . '">' . $title . '</a>' . $badge . '</h3>'
            . ($desc !== '' ? '<p class="market-desc">' . $desc . '</p>' : '')
            . '<div class="market-meta">' . $metaHtml . '</div>'
            . $req
            . ($foot !== '' ? '<div class="market-foot">' . $foot . '</div>' : '')
            . '</div>'
            . '</article>';
    }

    /**
     * 截断文本（按字符，UTF-8）
     */
    private static function short($text, $limit)
    {
        $text = trim((string)$text);
        if ($text === '' || mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }
        return mb_substr($text, 0, $limit, 'UTF-8') . '…';
    }

    /**
     * 体积格式化
     */
    private static function size($bytes)
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024) . ' KB';
        }
        return $bytes . ' B';
    }

    /**
     * HTML 转义
     */
    private static function h($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}