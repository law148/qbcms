<?php
namespace qbcms\Core;

/**
 * 模板标签语法校验（v1.10.1）
 *
 * 从 admin\TemplateController 抽出，供两处复用：
 *   1. 模板在线编辑（保存模板文件前校验）；
 *   2. 自定义内容片段（保存片段前校验）。
 *
 * 只校验「结构」不校验语义：标签开闭配对、多余闭合、{if}/{foreach} 数量配对。
 * 报错带行号（片段没有文件路径，行号是用户定位问题的唯一线索）。
 *
 * 扫描方式：按标签在内容中出现的**先后顺序**逐个入栈/出栈。
 * 早期实现是「同一行先收集全部开标签、再收集全部闭标签」，导致一行内写两个块标签
 * （如 `{qbcms:arclist…}{/qbcms:arclist}{qbcms:catlist…}{/qbcms:catlist}`）被误判为不匹配，
 * 已改为按位置顺序扫描。
 *
 * 有哪些标签需要闭合，以 `View::blockTagNames()` 为唯一事实来源（取标签注册表中示例
 * 含 `{/qbcms:标签名}` 的条目 + custom）：
 *   - 需要闭合：arclist、article、contentlist、content、catlist、category、linklist、
 *     tagcloud、topiclist、topic、page、guestbook、guestbook_form、custom、slider（成对写法）；
 *   - 不需要闭合：全部站点变量（site_/contact_/guestbook_ 前缀）、page_url、search_url、
 *     link_apply_url、topic_list_url、tag_cloud_url、guestbook_pagination、pagination，
 *     以及插件注册的单形式标签、未登记的标签（按单标签处理，不再要求闭合）。
 *   - slider 两种写法都支持：成对形式的两端标签先被抹成等长空白，剩余单形式直接跳过。
 */
class TemplateTags
{
    /**
     * 校验内容中的 qbcms 标签结构
     *
     * @param string $content 模板内容或片段内容
     * @return array ['valid' => bool, 'message' => string, 'line' => int|null]
     */
    public static function validate($content) {
        // 成对 slider（{qbcms:slider ...}...{/qbcms:slider}）先处理：
        // 只把两端的标签本身替换为等长空白（保留标签体与换行，行号不变），
        // 避免下方「单形式跳过」规则把成对写法误报为多余的闭合标签
        $content = preg_replace_callback(
            '/(\{qbcms:(slider|custom)[^}]*\})(.*?)(\{\/qbcms:\2\})/s',
            function ($m) {
                return preg_replace('/[^\n]/', ' ', $m[1])
                     . $m[3]
                     . preg_replace('/[^\n]/', ' ', $m[4]);
            },
            $content
        );

        // 只有登记为「成对标签」的才要求闭合；其余（站点变量、*_url、插件单标签、
        // 未登记标签）一律按单标签处理，避免把 search_url/tag_cloud_url 这类误报成未闭合
        $blockTags = self::blockTags();

        // 按出现顺序扫描：{[1] 整体} {[2] 开标签名} {[3] 整体} {[4] 闭标签名}
        $pattern = '/(\{qbcms:(\w+)[^}]*\})|(\{\/qbcms:(\w+)\})/';
        $stack = [];
        if (preg_match_all($pattern, $content, $tokens, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($tokens as $token) {
                $isOpen = isset($token[2]) && $token[2][0] !== '';
                $tag    = $isOpen ? $token[2][0] : (isset($token[4]) ? $token[4][0] : '');
                if ($tag === '') {
                    continue;
                }
                $lineNum = substr_count(substr($content, 0, $token[0][1]), "\n") + 1;

                if ($isOpen) {
                    // slider 与 custom 支持单/成对两种写法：成对写法已在开头抹除，
                    // 此处剩余的均为单形式（{qbcms:slider name="x"}、{qbcms:custom name="x"}），无需闭合
                    if ($tag === 'slider' || $tag === 'custom') {
                        continue;
                    }
                    // 只有成对标签要求闭合；单标签/未登记标签直接跳过
                    if (!in_array($tag, $blockTags, true)) {
                        continue;
                    }
                    $stack[] = ['tag' => $tag, 'line' => $lineNum];
                    continue;
                }

                if (empty($stack)) {
                    return [
                        'valid'   => false,
                        'message' => '多余的闭合标签 {/qbcms:' . $tag . '}（第' . $lineNum . '行）：该标签没有对应的 {qbcms:' . $tag . '} 开启标签，或它本身是单标签、不需要闭合',
                        'line'    => $lineNum,
                    ];
                }
                $last = array_pop($stack);
                if ($last['tag'] !== $tag) {
                    return [
                        'valid'   => false,
                        'message' => '标签不匹配：开启 {qbcms:' . $last['tag'] . '}（第' . $last['line'] . '行）与关闭 {/qbcms:' . $tag . '}（第' . $lineNum . '行）不配对',
                        'line'    => $lineNum,
                    ];
                }
            }
        }

        if (!empty($stack)) {
            $last = end($stack);
            return [
                'valid'   => false,
                'message' => '标签未闭合：{qbcms:' . $last['tag'] . '}（第' . $last['line'] . '行）缺少对应的 {/qbcms:' . $last['tag'] . '}',
                'line'    => $last['line'],
            ];
        }

        // 检查 {if} / {/if} 配对（简单计数）
        $ifOpen = substr_count($content, '{if');
        $ifClose = substr_count($content, '{/if}');
        if ($ifOpen !== $ifClose) {
            return ['valid' => false, 'message' => '{if} 与 {/if} 数量不匹配（开启 ' . $ifOpen . '，关闭 ' . $ifClose . '）'];
        }

        // 检查 {foreach} / {/foreach} 配对
        $forOpen = substr_count($content, '{foreach');
        $forClose = substr_count($content, '{/foreach}');
        if ($forOpen !== $forClose) {
            return ['valid' => false, 'message' => '{foreach} 与 {/foreach} 数量不匹配（开启 ' . $forOpen . '，关闭 ' . $forClose . '）', 'line' => null];
        }

        return ['valid' => true, 'message' => '', 'line' => null];
    }

    /**
     * 需要成对闭合的标签清单（唯一事实来源：View::blockTagNames()）
     *
     * @return array
     */
    private static function blockTags() {
        if (class_exists('\\qbcms\\Core\\View') && method_exists('\\qbcms\\Core\\View', 'blockTagNames')) {
            return \qbcms\Core\View::blockTagNames();
        }
        // 兜底（View 不可用时）：与内置块标签保持一致
        return [
            'arclist', 'article', 'contentlist', 'content', 'catlist', 'category',
            'linklist', 'tagcloud', 'topiclist', 'topic', 'page', 'guestbook',
            'guestbook_form', 'custom', 'slider',
        ];
    }
}