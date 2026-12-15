<?php
/**
 * 下载类内容辅助：多线路下载地址渲染
 *
 * 字段约定（模型字段 download_links，textarea）：
 *   每行一条，格式「线路名|地址」；只写地址时自动命名为「线路二 / 线路三…」。
 *   分隔符兼容半角 | 、全角 ｜ 与制表符。
 *
 * 安全口径：
 *   地址只接受 http(s):// 绝对地址与站内相对路径（以 / 开头且非 //）；
 *   javascript:/data: 等协议、以及缺协议的裸串一律丢弃；
 *   线路名与地址输出前均经 e() 转义。
 *
 * 展示口径：
 *   主下载地址与备用线路合并成一张「下载线路」面板逐行展示，
 *   每行给出序号、线路名、来源（域名或「本站文件」）与下载按钮；
 *   同名同址的重复行自动去重；只有一个下载入口时不输出面板，
 *   由详情页原有的「立即下载」按钮承担，避免出现「共 1 条线路」的空架子。
 *
 * 设计原因：
 *   本项目模板引擎不支持 {if}/{foreach}，多线路无法在模板里循环，
 *   故由此函数预渲染成 HTML 片段，模板只写 {raw:item.download_links_html}。
 */

if (!function_exists('download_link_safe_url')) {
    /**
     * 校验并返回可输出的下载地址；不接受时返回空串
     * @param string $url
     * @return string
     */
    function download_link_safe_url($url)
    {
        $url = trim((string)$url);
        if ($url === '') {
            return '';
        }
        // 绝对地址：仅 http / https
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        // 站内相对路径：以单个 / 开头，排除 //host 形式的协议相对地址
        if ($url[0] === '/' && strpos($url, '//') !== 0) {
            return $url;
        }
        return '';
    }
}

if (!function_exists('download_link_host')) {
    /**
     * 线路来源展示：绝对地址取域名，站内路径统一显示「本站文件」
     * @param string $url
     * @return string
     */
    function download_link_host($url)
    {
        if (preg_match('#^https?://([^/?#]+)#i', (string)$url, $m)) {
            return $m[1];
        }
        return '本站文件';
    }
}

if (!function_exists('download_links_parse')) {
    /**
     * 解析多行线路定义为 [{name, url}, ...]
     * @param string $raw
     * @return array
     */
    function download_links_parse($raw)
    {
        $items = [];
        $raw   = str_replace(["\r\n", "\r"], "\n", (string)$raw);
        if (trim($raw) === '') {
            return $items;
        }
        $lines = explode("\n", $raw);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $name = '';
            $url  = $line;
            // 第一个 | / ｜ / tab 左侧视为线路名，右侧整体视为地址
            if (preg_match('/^(.*?)[\s]*[\|｜\t][\s]*(.*)$/u', $line, $m)) {
                $name = trim($m[1]);
                $url  = trim($m[2]);
            }
            $safe = download_link_safe_url($url);
            if ($safe === '') {
                continue;
            }
            $items[] = ['name' => $name, 'url' => $safe];
        }
        return $items;
    }
}

if (!function_exists('download_links_html')) {
    /**
     * 渲染「下载线路」面板；线路不足 min_items 条时返回空串（模板不留空块）
     *
     * @param string $raw      download_links 字段原始值
     * @param array  $opts     title     面板标题，空串表示不输出标题
     *                         main_url  主下载地址，作为第 1 条线路展示
     *                         main_name 主线路显示名，默认「主线路」
     *                         exclude   需要排除的地址（仅排除无名称的同址行，兼容旧调用）
     *                         min_items 至少多少条才输出面板，默认 1
     * @return string
     */
    function download_links_html($raw, array $opts = [])
    {
        $items    = download_links_parse($raw);
        $title    = array_key_exists('title', $opts) ? (string)$opts['title'] : '下载线路';
        $mainUrl  = isset($opts['main_url']) ? trim((string)$opts['main_url']) : '';
        $mainName = isset($opts['main_name']) ? trim((string)$opts['main_name']) : '';
        $exclude  = isset($opts['exclude']) ? trim((string)$opts['exclude']) : '';
        $minItems = isset($opts['min_items']) ? (int)$opts['min_items'] : 1;

        $all  = [];
        $seen = [];

        // 主下载地址排第 1 行，令「立即下载」与线路面板口径一致
        if ($mainUrl !== '') {
            $safe = download_link_safe_url($mainUrl);
            if ($safe !== '') {
                $name = $mainName !== '' ? $mainName : '主线路';
                $seen[$name . '|' . $safe] = true;
                $all[] = ['name' => $name, 'url' => $safe, 'main' => true];
            }
        }

        // 中文序号：没有线路名时按位置命名（主线路占第 1 个位置）
        $cn = ['一', '二', '三', '四', '五', '六', '七', '八', '九', '十'];

        foreach ($items as $item) {
            // 旧口径的 exclude：仅当该行没有线路名且地址与主地址相同才跳过，
            // 避免「主按钮 + 一条无名重复行」重复展示；
            // 有线路名的同址行（如 电信/移动/联通 指向同一文件）照常保留，它们代表不同入口。
            if ($exclude !== '' && $item['name'] === '' && $item['url'] === $exclude) {
                continue;
            }
            $name = $item['name'];
            if ($name === '') {
                $n    = count($all) + 1;
                $name = '线路' . ($n <= 10 ? $cn[$n - 1] : ('#' . $n));
            }
            $key = $name . '|' . $item['url'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $all[] = ['name' => $name, 'url' => $item['url'], 'main' => false];
        }

        $total = count($all);
        if ($total < 1 || $total < $minItems) {
            return '';
        }

        $html = '<div class="dl-lines-panel">';
        $html .= '<div class="dl-lines-head">';
        if ($title !== '') {
            $html .= '<span class="dl-lines-title">' . e($title) . '</span>';
        }
        $html .= '<span class="dl-lines-count">共 ' . $total . ' 条线路</span>';
        $html .= '</div>';
        $html .= '<ul class="dl-lines-list">';
        foreach ($all as $i => $item) {
            $html .= '<li class="dl-lines-item' . ($item['main'] ? ' is-main' : '') . '">'
                . '<span class="dl-lines-index">' . ($i + 1) . '</span>'
                . '<span class="dl-lines-name">' . e($item['name']) . '</span>'
                . '<span class="dl-lines-host">' . e(download_link_host($item['url'])) . '</span>'
                . '<a class="dl-lines-btn" href="' . e($item['url']) . '"'
                . ' target="_blank" rel="nofollow noopener">下载</a>'
                . '</li>';
        }
        $html .= '</ul>';
        $html .= '</div>';

        return $html;
    }
}