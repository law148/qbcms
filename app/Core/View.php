<?php
namespace qbcms\Core;

use qbcms\Core\Database;

/**
 * 模板引擎
 * 解析 {qbcms:} 专属标签，渲染前台页面
 *
 * 支持的标签：
 * 1. 包含标签：{include:header.html}
 * 2. 站点变量：{qbcms:site_name} {qbcms:site_email} {qbcms:site_qq} 等
 *    - SEO 回退：site_name/site_keywords/site_description 在内容页按优先级
 *      回退为 article -> topic -> page -> category 的内容字段
 *    - 全局常量：site_name_global / site_keywords_global / site_description_global
 *      始终输出站点配置值，不受页面类型影响
 * 3. 栏目列表：{qbcms:catlist pid="0" num="10"}...{/qbcms:catlist}
 * 4. 文章列表：{qbcms:arclist cid="1" num="10" order="desc" by="time"}...{/qbcms:arclist}
 *    cid="auto" 时自动使用当前栏目 ID；tid="auto" 时自动使用当前专题 ID
 * 5. 单篇文章：{qbcms:article id="1"}...{/qbcms:article}
 * 6. 单个栏目：{qbcms:category id="1"}...{/qbcms:category}
 * 7. 轮播图：{qbcms:slider name="首页Banner"} 或 {qbcms:slider id="1"}...{/qbcms:slider}
 * 8. 友情链接：{qbcms:linklist gid="0" num="20"}...{/qbcms:linklist}
 * 9. 标签云：{qbcms:tagcloud num="30"}...{/qbcms:tagcloud}
 * 10. 专题列表：{qbcms:topiclist num="50"}...{/qbcms:topiclist}
 * 11. 自定义标签：View::registerTag('name', $callback) 注册后可用
 *     {qbcms:name attr="val"}...{/qbcms:name}，或自闭合 {qbcms:name attr="val"}
 *     回调签名 function($content, $attrs, $data)
 * 12. 条件分支：{if $var}...{elseif $var2}...{else}...{/if}
 * 13. 循环：{foreach $list as $item}...[field:name] [field:_n]...{/foreach}
 *
 * 字段占位符：[field:字段名]
 * 如 [field:title] [field:content] [field:time] [field:url] [field:hits]
 *
 * 控制器变量：{var:xxx} 或 {var:array.field}（支持点号访问数组元素）
 */
class View
{
    /**
     * 轮播数据缓存结构盐。
     * 参与 cache/slider 缓存键计算：当轮播缓存的数据结构或链接生成方式发生变化时，
     * 递增该值即可让历史缓存（cache/slider/*.json）自动失效，
     * 避免"升级后旧缓存未被清理、1 小时内仍显示旧链接"的问题。
     */
    const SLIDER_CACHE_SCHEMA = 'v3';

    private $templateDir;
    private $templateName;
    private $currentData = [];
    /** 分页 HTML（由标签解析器设置，供标签输出） */
    private $paginationHtml = '';

    /** 片段（自定义内容）嵌套展开的最大层数：防御自引用与循环引用 */
    const MAX_FRAGMENT_DEPTH = 5;

    /** 当前片段展开深度（单次渲染内有效） */
    private $fragmentDepth = 0;

    /** 当前正在展开的片段名栈（name => true），用于识别自引用/循环引用 */
    private $fragmentStack = [];

    /**
     * 设置分页 HTML（供标签解析器跨调用存储）
     */
    public function setPaginationHtml($html) {
        $this->paginationHtml = $html;
    }

    /**
     * 获取分页 HTML
     */
    public function getPaginationHtml() {
        return $this->paginationHtml;
    }

    /**
     * 获取 View 单例（模板解析器跨调用共享分页数据用）
     * @return static|null
     */
    public static function getCurrent() {
        // 由 render() 调用前在内部暂存，当前版本通过直接传参实现
        return null;
    }

    /** 自定义标签回调表：name => callable($content, $attrs, $data) */
    protected static $customTags = [];

    /** 插件标签元数据表：name => meta array（供标签手册/生成器自动合并） */
    protected static $pluginTagMeta = [];

    public function __construct() {
        $this->templateDir = TEMPLATE_PATH;
        $this->templateName = DEFAULT_TEMPLATE;
    }

    /**
     * 注册自定义标签
     * @param string   $name     标签名（不含 qbcms: 前缀）
     * @param callable $callback 回调 function($content, $attrs, $data)
     */
    public static function registerTag($name, $callback) {
        self::$customTags[$name] = $callback;
    }

    /**
     * 注销自定义标签
     */
    public static function unregisterTag($name) {
        unset(self::$customTags[$name]);
    }

    /**
     * 注册插件标签元数据（供标签手册/生成器自动同步）
     * @param string $name 标签名（不含 qbcms: 前缀）
     * @param array  $meta 元数据，结构与 getTagRegistry() 中一致
     */
    public static function registerTagMeta($name, array $meta) {
        self::$pluginTagMeta[$name] = $meta;
    }

    /**
     * 注销插件标签元数据
     */
    public static function unregisterTagMeta($name) {
        unset(self::$pluginTagMeta[$name]);
    }

    /** 官网版标记：为 false 时，标签手册/生成器不展示标注 official_only 的官网专有标签 */
    protected static $officialEdition = false;

    /**
     * 标记当前运行的是否为官网版
     *
     * 由后台入口按「官网统计模块是否存在」判定后调用（标准版不含该模块）。
     * @param bool $enabled
     */
    public static function setOfficialEdition($enabled) {
        self::$officialEdition = (bool)$enabled;
    }

    /**
     * 当前是否为官网版（默认 false，供标签手册等按需判断）
     * @return bool
     */
    public static function isOfficialEdition() {
        return self::$officialEdition;
    }

    /**
     * 需要成对闭合的标签名清单（v1.10.1）
     *
     * 单一事实来源：取 getTagRegistry() 中示例含 `{/qbcms:标签名}` 的条目，
     * 外加始终支持成对写法的 custom。模板编辑器与「自定义内容」片段的保存校验
     * 只对这份清单里的标签要求闭合，其余一律按单标签处理（站点变量、search_url、
     * tag_cloud_url、page_url、guestbook_pagination、插件单标签等），避免误报。
     *
     * @return array
     */
    public static function blockTagNames() {
        $names = [];
        foreach (self::getTagRegistry() as $name => $meta) {
            if (!empty($meta['example']) && strpos((string)$meta['example'], '{/qbcms:' . $name . '}') !== false) {
                $names[(string)$name] = true;
            }
        }
        $names['custom'] = true;
        // 分页标签未进入标签手册注册表，但模板统一按成对写法使用，纳入需闭合清单
        $names['guestbook_pagination'] = true;
        return array_keys($names);
    }

    /**
     * 内置标签元数据注册表（L1 标签手册数据源）
     * 结构与模板引擎实际解析逻辑一一对应；新增内置标签时在此登记即可自动同步到后台手册
     * 插件通过 registerTagMeta() 注册的元数据会自动合并。
     * @return array
     */
    public static function getTagRegistry() {
        $registry = [
            'arclist' => [
                'model'       => 'article',
                'category'    => '文章',
                'description' => '文章列表标签，按栏目/专题筛选并输出文章条目，支持分页。最常用的内容标签。',
                'params' => [
                    ['name' => 'cid', 'default' => '0', 'desc' => '栏目ID，0=全部；auto=自动取当前栏目（含子栏目）；支持逗号分隔多栏目如 1,2,3（各栏目均含子栏目，合计输出）'],
                    ['name' => 'tid', 'default' => '0', 'desc' => '专题ID，0=全部；auto=自动取当前专题'],
                    ['name' => 'num', 'default' => '10', 'desc' => '输出条数'],
                    ['name' => 'type', 'default' => '0', 'desc' => '文章类型，0=全部'],
                    ['name' => 'by', 'default' => 'time', 'desc' => '排序字段：time=发布时间 hits=点击量 id=ID order=排序值'],
                    ['name' => 'order', 'default' => 'desc', 'desc' => '排序方向：desc=倒序 asc=正序'],
                    ['name' => 'page', 'default' => '', 'desc' => '设为 true 启用分页，配合 {var:pagination} 输出分页栏；多栏目聚合列表以当前页面地址为分页基准'],
                    ['name' => 'thumb', 'default' => '', 'desc' => '封面图筛选：1=只输出有封面图的，0=只输出无封面图的，留空=不过滤。在 SQL 层过滤，分页总数按筛选后统计'],
                ],
                'fields' => ['title', 'url', 'time', 'datetime', 'description', 'thumb', 'thumb_img', 'hits', 'author', 'source', 'keywords', 'id'],
                'example' => '{qbcms:arclist cid="1" num="10" by="time" order="desc"}' . "\n" .
                             '    <li><a href="[field:url]">[field:title]</a> <span>[field:time]</span></li>' . "\n" .
                             '{/qbcms:arclist}',
            ],
            'article' => [
                'model'       => 'article',
                'category'    => '文章',
                'description' => '获取单篇文章的全部字段，一般用于文章详情页或强调某篇指定文章。',
                'params' => [
                    ['name' => 'id', 'default' => '', 'desc' => '文章ID（必填）'],
                ],
                'fields' => ['title', 'url', 'time', 'datetime', 'content', 'description', 'thumb', 'thumb_img', 'hits', 'author', 'source', 'keywords', 'id'],
                'example' => '{qbcms:article id="1"}' . "\n" .
                             '    <h1>[field:title]</h1>' . "\n" .
                             '    <div>[field:content]</div>' . "\n" .
                             '{/qbcms:article}',
            ],
            'contentlist' => [
                'model'       => 'content',
                'category'    => '动态内容',
                'description' => '自定义内容模型列表标签，按「模型 + 栏目」输出内容条目。栏目可用 cid 指定；具体某个自定义模型栏目的现成代码见手册顶部「自定义模型栏目的调用代码」。',
                'params' => [
                    ['name' => 'name', 'default' => '', 'desc' => '内容模型标识（必填），如 product、job；auto=自动取当前页面模型'],
                    ['name' => 'cid', 'default' => '', 'desc' => '栏目ID：留空=不限栏目（跟随当前页面栏目，保持既有行为）；填数字=只输出该栏目（含子栏目）；支持逗号分隔多栏目；auto=自动取当前栏目'],
                    ['name' => 'num', 'default' => '10', 'desc' => '输出条数（上限 100）'],
                    ['name' => 'keyword', 'default' => '', 'desc' => '关键词过滤，按该模型的可搜索字段匹配；auto=取当前搜索词'],
                    ['name' => 'by', 'default' => 'order', 'desc' => '排序字段：order=排序值 time=创建时间 update=更新时间 id=ID；模型启用的置顶/推荐能力也可作为排序别名'],
                    ['name' => 'order', 'default' => 'desc', 'desc' => '排序方向：desc=倒序 asc=正序'],
                    ['name' => 'thumb', 'default' => '', 'desc' => '封面图筛选：1=只输出有图的，0=只输出无图的，留空=不过滤；图片列按该模型的图片类型字段判定'],
                ],
                'fields' => ['title', 'url', 'time', 'datetime', 'model_name', 'id'],
                'example' => '{qbcms:contentlist name="product" cid="4" num="10"}' . "\n" .
                             '    <li><a href="[field:url]">[field:title]</a> <span>[field:time]</span></li>' . "\n" .
                             '{/qbcms:contentlist}',
            ],
            'content' => [
                'model'       => 'content',
                'category'    => '动态内容',
                'description' => '获取单条自定义模型内容的全部字段，一般用于该模型的详情页。',
                'params' => [
                    ['name' => 'name', 'default' => '', 'desc' => '内容模型标识（必填），如 product、job；auto=自动取当前页面模型'],
                    ['name' => 'id', 'default' => '', 'desc' => '内容ID（必填）；auto=自动取当前页面内容ID'],
                ],
                'fields' => ['title', 'url', 'time', 'datetime', 'model_name', 'id'],
                'example' => '{qbcms:content name="product" id="1"}' . "\n" .
                             '    <h1>[field:title]</h1>' . "\n" .
                             '    <div>[field:content]</div>' . "\n" .
                             '{/qbcms:content}',
            ],
            'catlist' => [
                'model'       => 'category',
                'category'    => '栏目',
                'description' => '栏目列表标签，输出指定父栏目下的子栏目。常用于导航或侧边栏目列表。',
                'params' => [
                    ['name' => 'pid', 'default' => '0', 'desc' => '父栏目ID，0=顶级；auto=自动取当前栏目'],
                    ['name' => 'num', 'default' => '20', 'desc' => '输出条数'],
                ],
                'fields' => ['name', 'url', 'alias', 'description', 'keywords', 'id'],
                'example' => '{qbcms:catlist pid="0" num="10"}' . "\n" .
                             '    <a href="[field:url]">[field:name]</a>' . "\n" .
                             '{/qbcms:catlist}',
            ],
            'category' => [
                'model'       => 'category',
                'category'    => '栏目',
                'description' => '获取单个栏目的信息，一般用于栏目封面或栏目标题展示。',
                'params' => [
                    ['name' => 'id', 'default' => '', 'desc' => '栏目ID（必填）'],
                ],
                'fields' => ['name', 'url', 'alias', 'description', 'keywords', 'id'],
                'example' => '{qbcms:category id="1"}' . "\n" .
                             '    <h2>[field:name]</h2>' . "\n" .
                             '    <p>[field:description]</p>' . "\n" .
                             '{/qbcms:category}',
            ],
            'slider' => [
                'model'       => 'global',
                'category'    => '内容模块',
                'description' => '轮播图标签，按名称或ID输出轮播中的所有图片条目（数据有1小时缓存）。',
                'params' => [
                    ['name' => 'name', 'default' => '', 'desc' => '轮播名称（后台轮播图管理中定义）'],
                    ['name' => 'id', 'default' => '', 'desc' => '轮播ID（与 name 二选一）'],
                ],
                'fields' => ['title', 'image', 'image_img', 'link', 'sort_order', 'id'],
                'example' => '{qbcms:slider name="首页Banner"}' . "\n" .
                             '    <div class="banner-item"><a href="[field:link]">[field:image_img]</a></div>' . "\n" .
                             '{/qbcms:slider}',
            ],
            'linklist' => [
                'model'       => 'global',
                'category'    => '内容模块',
                'description' => '友情链接标签，按分组输出已启用且通过审核的友情链接。',
                'params' => [
                    ['name' => 'gid', 'default' => '0', 'desc' => '链接分组ID，0=全部分组'],
                    ['name' => 'num', 'default' => '0', 'desc' => '输出条数，0=不限制'],
                ],
                'fields' => ['name', 'url', 'logo', 'description', 'id'],
                'example' => '{qbcms:linklist gid="0" num="20"}' . "\n" .
                             '    <a href="[field:url]" target="_blank">[field:name]</a>' . "\n" .
                             '{/qbcms:linklist}',
            ],
            'tagcloud' => [
                'model'       => 'global',
                'category'    => '内容模块',
                'description' => '标签云标签，按标签使用数量输出 tags，包含字号字段便于做云效果。',
                'params' => [
                    ['name' => 'num', 'default' => '30', 'desc' => '输出条数'],
                ],
                'fields' => ['name', 'url', 'size', 'count', 'id'],
                'example' => '{qbcms:tagcloud num="30"}' . "\n" .
                             '    <a href="[field:url]" style="font-size:[field:size]px">[field:name]</a>' . "\n" .
                             '{/qbcms:tagcloud}',
            ],
            'topiclist' => [
                'model'       => 'topic',
                'category'    => '内容模块',
                'description' => '专题列表标签，输出全部启用中的专题。',
                'params' => [
                    ['name' => 'num', 'default' => '50', 'desc' => '输出条数'],
                ],
                'fields' => ['title', 'url', 'description', 'image', 'image_img', 'id'],
                'example' => '{qbcms:topiclist num="10"}' . "\n" .
                             '    <a href="[field:url]">[field:title]</a>' . "\n" .
                             '{/qbcms:topiclist}',
            ],
            'topic' => [
                'model'       => 'topic',
                'category'    => '内容模块',
                'description' => '获取单个专题的信息，一般用于专题封面展示。',
                'params' => [
                    ['name' => 'id', 'default' => '', 'desc' => '专题ID（必填）'],
                ],
                'fields' => ['title', 'url', 'description', 'image', 'image_img', 'id'],
                'example' => '{qbcms:topic id="1"}' . "\n" .
                             '    <h2>[field:title]</h2>' . "\n" .
                             '    <div>[field:description]</div>' . "\n" .
                             '{/qbcms:topic}',
            ],
            'page' => [
                'model'       => 'page',
                'category'    => '内容模块',
                'description' => '单页标签，按ID或别名获取单页内容（单页即后台“单页管理”中的数据）。',
                'params' => [
                    ['name' => 'id', 'default' => '', 'desc' => '单页ID'],
                    ['name' => 'alias', 'default' => '', 'desc' => '单页别名（与 id 二选一）'],
                ],
                'fields' => ['name', 'url', 'content', 'keywords', 'description', 'image', 'image_img', 'id'],
                'example' => '{qbcms:page alias="about"}' . "\n" .
                             '    <h1>[field:name]</h1>' . "\n" .
                             '    <div>[field:content]</div>' . "\n" .
                             '{/qbcms:page}',
            ],
            'guestbook' => [
                'model'       => 'guestbook',
                'category'    => '互动',
                'description' => '留言列表标签，输出已审核通过的留言（留言板模块）。',
                'params' => [
                    ['name' => 'num', 'default' => '10', 'desc' => '输出条数'],
                ],
                'fields' => ['author', 'content', 'time', 'reply', 'id'],
                'example' => '{qbcms:guestbook num="10"}' . "\n" .
                             '    <div class="msg"><b>[field:author]</b>：[field:content]</div>' . "\n" .
                             '{/qbcms:guestbook}',
            ],
            'guestbook_form' => [
                'model'       => 'guestbook',
                'category'    => '互动',
                'description' => '留言板表单标签，预渲染各字段 HTML 后供模板自由布局，替代旧版 {var:form_html} 整段字符串。',
                'params'      => [
                    ['name' => 'class', 'default' => 'guestbook-form', 'desc' => '表单 CSS 类名，用于外层 <form> 的 class 属性'],
                ],
                'fields'      => [
                    'action',
                    'category_html',
                    'author_input',
                    'email_input',
                    'phone_input',
                    'content_input',
                    'private_checkbox',
                    'captcha_html',
                    'submit_button',
                ],
                'example'     => '{qbcms:guestbook_form}' . "\n" .
                                 '    <form method="post" action="[field:action]" class="guestbook-form">' . "\n" .
                                 '        [field:category_html]' . "\n" .
                                 '        [field:author_input]' . "\n" .
                                 '        [field:content_input]' . "\n" .
                                 '        [field:private_checkbox]' . "\n" .
                                 '        [field:captcha_html]' . "\n" .
                                 '        [field:submit_button]' . "\n" .
                                 '    </form>' . "\n" .
                                 '{/qbcms:guestbook_form}',
            ],
            'custom' => [
                'model'       => 'global',
                'category'    => '自定义',
                'description' => '自定义标签（L3），引用后台“模板标签 - 自定义标签”中配置的数据源、条件与模板，支持标签级缓存。',
                'params' => [
                    ['name' => 'name', 'default' => '', 'desc' => '自定义标签名称（后台定义，必填）'],
                ],
                'fields' => '由后台自定义标签的“循环体模板”决定（[field:xxx] 对应数据源字段）',
                'example' => '{qbcms:custom name="hot_articles"}' . "\n" .
                             '    <li><a href="[field:url]">[field:title]</a></li>' . "\n" .
                             '{/qbcms:custom}',
            ],
            'include' => [
                'model'       => 'syntax',
                'category'    => '语法',
                'description' => '包含标签，把另一个模板文件的内容原样插入当前位置（支持最多3层嵌套）。',
                'previewable' => false,
                'previewNote' => '包含标签依赖模板文件上下文，后台预览环境缺少前端页面数据，建议在模板中直接使用后通过前台页面查看效果。',
                'params' => [
                    ['name' => 'file', 'default' => '', 'desc' => '模板文件名，如 header.html、footer.html；先在当前主题查找，找不到回退 default 主题'],
                ],
                'fields' => [],
                'example' => '{include:header.html}',
            ],
            'sitevar' => [
                'model'       => 'syntax',
                'category'    => '语法',
                'description' => '站点变量标签，输出站点配置；SEO 三件套在内容页自动回退为文章/专题/单页/栏目的 SEO 字段。',
                'params' => [
                    ['name' => 'site_name', 'default' => '', 'desc' => '站点名称（内容页回退页面SEO标题）'],
                    ['name' => 'site_keywords', 'default' => '', 'desc' => '站点关键词（内容页回退）'],
                    ['name' => 'site_description', 'default' => '', 'desc' => '站点描述（内容页回退）'],
                    ['name' => 'site_name_global', 'default' => '', 'desc' => '站点名称（始终输出站点配置）'],
                    ['name' => 'site_keywords_global', 'default' => '', 'desc' => '站点关键词（始终输出站点配置）'],
                    ['name' => 'site_description_global', 'default' => '', 'desc' => '站点描述（始终输出站点配置）'],
                    ['name' => 'site_logo', 'default' => '', 'desc' => '站点Logo地址'],
                    ['name' => 'site_stats_code', 'default' => '', 'desc' => '统计代码'],
                    ['name' => 'site_email', 'default' => '', 'desc' => '网站邮箱'],
                    ['name' => 'site_qq', 'default' => '', 'desc' => 'QQ号码'],
                    ['name' => 'site_wechat', 'default' => '', 'desc' => '微信号'],
                    ['name' => 'site_url', 'default' => '', 'desc' => '站点域名地址'],
                    ['name' => 'site_icp', 'default' => '', 'desc' => 'ICP备案号'],
                    ['name' => 'site_beian', 'default' => '', 'desc' => '公安备案号'],
                    ['name' => 'site_copyright', 'default' => '', 'desc' => '版权信息'],
                    ['name' => 'site_status', 'default' => '', 'desc' => '站点状态（1=正常 0=关闭）'],
                    ['name' => 'site_close_reason', 'default' => '', 'desc' => '站点关闭原因说明'],
                    ['name' => 'contact_phone', 'default' => '', 'desc' => '联系电话'],
                    ['name' => 'contact_address', 'default' => '', 'desc' => '联系地址'],
                    ['name' => 'contact_wechat_qrcode', 'default' => '', 'desc' => '微信二维码图片地址'],
                    ['name' => 'guestbook_name', 'default' => '留言板', 'desc' => '留言板页面标题'],
                    ['name' => 'guestbook_url', 'default' => '/guestbook.html', 'desc' => '留言板页面地址'],
                    ['name' => 'guestbook_keywords', 'default' => '', 'desc' => '留言板页面关键词'],
                    ['name' => 'guestbook_description', 'default' => '', 'desc' => '留言板页面描述'],
                    ['name' => 'guestbook_image', 'default' => '', 'desc' => '留言板页面图片'],
                    ['name' => 'page_url', 'default' => '', 'desc' => '当前页面完整URL'],
                ],
                'fields' => [],
                'example' => '{qbcms:site_name}  {qbcms:site_keywords}  {qbcms:site_logo}',
            ],
            'var' => [
                'model'       => 'syntax',
                'category'    => '语法',
                'description' => '变量标签，输出控制器传递给模板的变量；分页时 {var:pagination} 输出分页栏。{raw:xxx} 为不转义原样输出，仅限控制器预渲染的已知安全 HTML 片段，禁止用于用户输入字段。',
                'previewable' => false,
                'previewNote' => '变量标签依赖控制器传入的数据，后台预览环境缺少模板变量上下文，建议在前台页面中直接使用查看效果。',
                'params' => [
                    ['name' => '名称', 'default' => '', 'desc' => '变量名，如 page_title；数组变量用点号：{var:article.title}'],
                    ['name' => 'pagination', 'default' => '', 'desc' => '特殊变量：输出 arclist page="true" 生成的分页栏'],
                    ['name' => '{raw:xxx}', 'default' => '', 'desc' => '⚠ 不转义原样输出，仅限控制器预渲染的安全 HTML（如分页栏、面包屑），禁止用于用户输入字段（如 content、description），否则会导致 XSS 漏洞。'],
                ],
                'fields' => [],
                'example' => '{var:page_title}    {var:pagination}    {var:category.name}',
            ],
            'if' => [
                'model'       => 'syntax',
                'category'    => '语法',
                'description' => '条件分支标签，按变量真值决定输出段落。仅支持 $变量 形式的真值判断。',
                'previewable' => false,
                'previewNote' => '条件标签依赖模板变量值（如 $is_top），后台预览环境缺少控制器传入的数据，建议在前台页面中直接使用查看效果。',
                'params' => [
                    ['name' => '条件', 'default' => '', 'desc' => '$变量名，非空/非0为真；可用 {elseif $var2} 和 {else}'],
                ],
                'fields' => [],
                'example' => '{if $is_top}' . "\n" .
                             '    <span class="flag">置顶</span>' . "\n" .
                             '{elseif $is_recommend}' . "\n" .
                             '    <span class="flag">推荐</span>' . "\n" .
                             '{else}' . "\n" .
                             '    <span>普通</span>' . "\n" .
                             '{/if}',
            ],
            'foreach' => [
                'model'       => 'syntax',
                'category'    => '语法',
                'description' => '循环标签，遍历控制器传递的数组变量，循环体内用 [field:xxx] 取元素字段，[field:_n] 为序号（从1开始）。',
                'previewable' => false,
                'previewNote' => '循环标签依赖控制器传入的数组变量，后台预览环境缺少模板变量上下文，建议在前台页面中直接使用查看效果。',
                'params' => [
                    ['name' => 'list', 'default' => '', 'desc' => '数组变量名（不带$）'],
                    ['name' => 'item', 'default' => '', 'desc' => '循环变量名（不带$），仅用于语义说明'],
                ],
                'fields' => ['元素字段', '_n'],
                'example' => '{foreach $navs as $nav}' . "\n" .
                             '    <a href="[field:url]">[field:name]</a>' . "\n" .
                             '{/foreach}',
            ],
            'raw' => [
                'category'    => '语法',
                'model'       => 'syntax',
                'description' => '不转义原样输出变量，仅限控制器预渲染的已知安全 HTML 片段（如面包屑、侧边栏、分页栏）。禁止用于用户输入字段，否则会导致 XSS 漏洞。',
                'params' => [
                    ['name' => '名称', 'default' => '', 'desc' => '变量名，支持点号访问数组元素：{raw:article.content}'],
                    ['name' => 'breadcrumb', 'default' => '', 'desc' => '面包屑导航 HTML（文章/栏目/单页/专题/留言板/会员中心通用）'],
                    ['name' => 'breadcrumb_schema', 'default' => '', 'desc' => 'Schema.org 结构化面包屑 JSON-LD'],
                    ['name' => 'member_sidebar', 'default' => '', 'desc' => '会员中心侧边栏 HTML（会员中心页）'],
                    ['name' => 'nav_search_form', 'default' => '', 'desc' => '顶部搜索表单 HTML（全局）'],
                    ['name' => 'member_links', 'default' => '', 'desc' => '顶部会员链接 HTML（全局）'],
                ],
                'fields' => [],
                'example' => '{raw:breadcrumb}' . "\n" .
                             '    {raw:member_sidebar}' . "\n" .
                             '    {raw:nav_search_form}',
            ],
            'field' => [
                'category'    => '语法',
                'model'       => 'syntax',
                'description' => '字段占位符，用于循环标签或单条标签体内提取数据字段。支持可选的字数截取参数 length=N。',
                'params' => [
                    ['name' => '字段名', 'default' => '', 'desc' => '字段名，如 title、url、time、thumb_img 等'],
                    ['name' => 'length', 'default' => '', 'desc' => '可选截取字数，如 [field:title length=20] 截取前20字并追加"…"'],
                ],
                'fields' => [],
                'example' => '[field:title]' . "\n" .
                             '    [field:title length=20]' . "\n" .
                             '    [field:url]',
            ],
        ];

        // 合并插件通过 registerTagMeta() 注册的元数据
        if (!empty(self::$pluginTagMeta)) {
            foreach (self::$pluginTagMeta as $name => $meta) {
                $registry[$name] = $meta;
            }
        }

        // 官网专有标签（如 market）不进标签手册、标签查询与生成器（标准版与官网版一致）
        foreach ($registry as $tagName => $tagMeta) {
            if (!empty($tagMeta['official_only'])) {
                unset($registry[$tagName]);
            }
        }

        return $registry;
    }

    /**
     * 设置模板名
     */
    public function setTemplate($name) {
        $this->templateName = $name;
    }

    /**
* 渲染模板
     * @param string $template 模板文件名（不含后缀，如 index、list、article）
     * @param array $data 传递的变量
     * @return string 渲染后的 HTML
     *
     * 查找链：当前主题 → 会员公共模板（member/*）→ 插件自带模板 → default 主题兜底
     */
    public function render($template, $data = []) {
        // 支持子目录路径：如 'member/login' → template/default/member/login.html
        // 同时向后兼容旧式下划线命名：如 'member_login' → template/default/member_login.html
        // 插件模板：'album/album_index' 或显式 '@album/album_index' → app/plugins/album/templates/album_index.html
        $lookupPaths = [];

        // 1. 当前主题 → 父主题链（theme.json 的 parent，最多 6 层，防循环）→ default
        foreach ($this->themeChain() as $themeName) {
            $lookupPaths[] = $this->templateDir . '/' . $themeName . '/' . $template . '.html';
            $lookupPaths[] = $this->templateDir . '/' . $themeName . '/' . str_replace('/', '_', $template) . '.html';
        }

        // 2. 会员模板公共目录（static/member，去掉 member/ 前缀），仅限 member/* 模板
        if (strpos($template, 'member/') === 0 && defined('MEMBER_TEMPLATE_PATH')) {
            $lookupPaths[] = MEMBER_TEMPLATE_PATH . '/' . substr($template, strlen('member/')) . '.html';
        }

// 3. 插件自带模板（仅当该插件确实自带 templates/ 目录时介入）
        //    顺序在主题之后、default 兜底之前：主题可用同名文件覆盖插件模板，
        //    插件未提供时仍回落到 default 主题，插件卸载后不留残留。
        foreach ($this->pluginTemplatePaths($template) as $pluginTemplatePath) {
            $lookupPaths[] = $pluginTemplatePath;
        }

        // 4. 旧 default 主题（子目录 + 下划线命名，向后兼容）
        $lookupPaths[] = $this->templateDir . '/default/' . $template . '.html';
        $lookupPaths[] = $this->templateDir . '/default/' . str_replace('/', '_', $template) . '.html';

        $file = '';
        foreach ($lookupPaths as $candidate) {
            if (file_exists($candidate)) {
                $file = $candidate;
                break;
            }
        }
        if ($file === '') {
            return '<h3 style="color:red;">模板不存在: ' . e($template) . '</h3>';
        }

        // 自动注入公共片段变量（头部会员链接、搜索表单），控制器可自行覆盖
        if (!isset($data['member_links'])) {
            $data['member_links'] = $this->renderMemberLinks();
        }
if (!isset($data['nav_search_form'])) {
            $data['nav_search_form'] = $this->renderNavSearchForm();
        }
        // 当前主题主样式表 URL（供插件自带模板渲染主题样式，避免写死 default 主题）
        if (!isset($data['theme_css'])) {
            $data['theme_css'] = $this->resolveThemeCssUrl();
        }

        // 页面级 SEO 片段（供 head.html 的 {raw:page_meta}）
        // 控制器未提供时回退站点默认；功能页面（专题列表 / 标签云 / 留言板 / 友链）由各自设置页提供。
        if (!isset($data['page_meta'])) {
            $pmSiteName = (string)site_config('site_name', '本站');
            $pmKeys     = (string)site_config('site_keywords', '');
            $pmDesc     = (string)site_config('site_description', '');
            $data['page_meta'] = '<title>' . e($pmSiteName) . '</title>'
                . "\n" . '<meta name="keywords" content="' . e($pmKeys) . '">'
                . "\n" . '<meta name="description" content="' . e($pmDesc) . '">';
        }

        // 主题配置项：注入 theme_settings 数组，并逐项展开为 theme_{key} 标量变量（模板用 {var:theme_xxx}）
        if (!isset($data['theme_settings'])) {
            try {
                $themeSettings = \qbcms\Core\ThemeManager::currentSettings();
            } catch (\Throwable $e) {
                $themeSettings = [];
            }
            $data['theme_settings'] = $themeSettings;
            foreach ($themeSettings as $sk => $sv) {
                if (is_scalar($sv)) {
                    $data['theme_' . $sk] = (string)$sv;
                }
            }
        }

        // 静态生成模式标志（供模板判断是否留空动态区域）
        if (!empty($data['is_static']) || !empty($_GET['_static_generate'])) {
            $data['is_static'] = true;
        }

        $this->currentData = $data;

        // 模板缓存（仅 HTML 渲染结果）：键 = md5(模板+mtime+数据序列化)+页码
        $page = max(1, (int)input('page', 1, 'get'));
        $useCache = site_config('tpl_cache', '0') === '1';
        $cacheKey = '';
        if ($useCache) {
            $cacheKey = md5($file . filemtime($file) . json_encode($data)) . '_page_' . $page;
            // 附加登录态标识，避免登录/游客共用缓存导致片段错乱
            $cacheKey .= $this->cacheUserSuffix();
            $cached = $this->readCache($cacheKey);
            if ($cached !== false) {
                return $cached;
            }
        }

        $html = file_get_contents($file);

        // 1. 处理包含标签 {include:filename}
        $html = $this->parseIncludes($html);

        // 1.5 保护 {qbcms:} 块标签内部内容：块内部可能使用 {foreach}/{if} 引用
        //     块解析时产生的局部数据（如 catlist 内的 $children），顶层数据中没有
        //     这些键，若先被全局 parseIf/parseForeach 消费会整体吞掉，故先替换为
        //     占位符，待顶层 if/foreach 处理完成后再还原交回 parseBlockTags 解析。
        $protected = [];
        $html = $this->protectBlockTags($html, $protected);

        // 2. 处理条件分支 {if}/{elseif}/{else}/{/if}
        $html = $this->parseIf($html, $data);

        // 3. 处理循环 {foreach}/{/foreach}
        $html = $this->parseForeach($html, $data);

        // 3.5 还原被保护的块标签
        $html = $this->restoreBlockTags($html, $protected);

        // 4. 处理 {qbcms:} 块标签（arclist、article、catlist、category、slider 等）
        $html = $this->parseBlockTags($html, $data);

        // 5. 处理站点变量 {qbcms:site_xxx}
        $html = $this->parseSiteVars($html);

        // 6. 处理传递的变量 {var:xxx} 或 {var:array.field}
        $html = $this->parseVars($html, $data);

if ($useCache && $cacheKey !== '') {
            $this->cacheOutput($cacheKey, $html);
        }

        return $html;
    }

    /**
     * 解析插件自带模板的候选路径
     *
     * 两种写法：
     *   1. 约定写法  album/album_index  → 首段命中「已自带 templates/ 目录的插件」时生效
     *   2. 显式写法  @album/album_index → 强制按插件模板解析（不要求插件目录已存在，
     *      以便插件尚未安装时也能定位到预期的模板位置）
     * 文件名同时兼容子目录写法（templates/album/album_index.html）与下划线写法
     * （templates/album_index.html），插件内部可自由组织。
     *
     * @param string $template 模板名
     * @return array 候选绝对路径（不存在时不产出，交由查找链继续回落）
     */
    private function pluginTemplatePaths($template) {
        $paths = [];
        $pluginsRoot = (defined('APP_PATH') ? APP_PATH : dirname(__DIR__, 2) . '/app') . '/plugins';

        $explicit = false;
        $name = (string)$template;
        if (strpos($name, '@') === 0) {
            $explicit = true;
            $name = substr($name, 1);
        }

        $slash  = strpos($name, '/');
        $plugin = $slash === false ? $name : substr($name, 0, $slash);
        $rest   = $slash === false ? '' : substr($name, $slash + 1);

        // 插件名与剩余路径只允许安全字符，避免路径穿越
        if ($plugin === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $plugin)) {
            return $paths;
        }
        if ($rest !== '' && (strpos($rest, '..') !== false || strpos($rest, '\\') !== false)) {
            return $paths;
        }

        $dir = $pluginsRoot . '/' . $plugin . '/templates';
        // 约定写法仅在插件确实自带模板目录时介入，避免影响普通主题子目录模板
        if (!$explicit && !is_dir($dir)) {
            return $paths;
        }

        if ($rest === '') {
            $rest = 'index';
        }

        $paths[] = $dir . '/' . $rest . '.html';
        $paths[] = $dir . '/' . str_replace('/', '_', $rest) . '.html';
        // 兼容「插件名_模板名」整体下划线命名直接平铺在 templates/ 下
        $paths[] = $dir . '/' . str_replace('/', '_', $name) . '.html';

        return array_values(array_unique($paths));
    }

    /**
     * 解析当前主题主样式表的 URL
     *
     * 兼容内置主题的两种资源布局：/css/style.css（default、enterprise）
     * 与 /assets/css/style.css（official）；主题未提供时回落到 default 主题样式。
     * 供插件自带模板引用，避免插件模板写死某一主题。
     *
     * @return string 样式表 URL（以 / 开头）
     */
    private function resolveThemeCssUrl() {
        $candidates = ['css/style.css', 'assets/css/style.css', 'style.css'];
        foreach ($this->themeChain() as $themeName) {
            foreach ($candidates as $rel) {
                if (file_exists($this->templateDir . '/' . $themeName . '/' . $rel)) {
                    $url = '/template/' . $themeName . '/' . $rel;
                    // 带主题版本号：主题升级后浏览器能取到新样式，避免旧 CSS 缓存导致布局错乱
                    $manifest = $this->templateDir . '/' . $themeName . '/theme.json';
                    if (is_file($manifest)) {
                        $meta = json_decode((string)@file_get_contents($manifest), true);
                        $version = is_array($meta) && !empty($meta['version']) ? (string)$meta['version'] : '';
                        if ($version !== '' && preg_match('/^[0-9A-Za-z._-]+$/', $version)) {
                            $url .= '?v=' . rawurlencode($version);
                        }
                    }
                    return $url;
                }
            }
        }
        return '/template/default/css/style.css';
    }

    /**
     * 主题回退链：当前主题 → 父主题（theme.json parent）→ … → default
     *
     * 父主题仅用于「当前主题缺少同名模板/资源时回退」，不改变主题切换与样式归属判断。
     *
     * @return string[]
     */
    private function themeChain()
    {
        $chain = [];
        $seen = [];
        $name = $this->templateName !== '' ? $this->templateName : 'default';
        while ($name !== '' && !isset($seen[$name]) && count($chain) < 6) {
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
                break;
            }
            $chain[] = $name;
            $seen[$name] = true;
            $file = $this->templateDir . '/' . $name . '/theme.json';
            if (!is_file($file)) {
                break;
            }
            $meta = json_decode((string)@file_get_contents($file), true);
            $name = (is_array($meta) && !empty($meta['parent'])) ? (string)$meta['parent'] : '';
        }
        if (!in_array('default', $chain, true)) {
            $chain[] = 'default';
        }
        return $chain;
    }

    /**
     * 处理包含标签
     * {include:header.html} -> 读取 header.html 内容（允许嵌套 include，最多递归 3 层）
     */
    private function parseIncludes($html) {
        $pattern = '/\{include:([^}]+)\}/';
        $depth = 0;
        while (preg_match($pattern, $html) && $depth < 3) {
            $html = preg_replace_callback($pattern, function ($matches) {
                $filename = $this->normalizeIncludeName($matches[1]);
                if ($filename === '') {
                    return '';
                }
                // 按「当前主题 → 父主题链 → default」逐级查找
                $file = null;
                foreach ($this->themeChain() as $themeName) {
                    $file = $this->resolveIncludeFile($this->templateDir . '/' . $themeName . '/' . $filename);
                    if ($file !== null) {
                        break;
                    }
                }
                if ($file !== null) {
                    return file_get_contents($file);
                }
                return '';
            }, $html);
            $depth++;
        }
        return $html;
    }

    /**
     * 规范化 {include:} 文件名：只接受相对路径，禁止绝对路径、上级目录（..）、
     * 反斜杠与空字节，避免模板 include 被用于路径穿越读取任意文件。
     *
     * @param string $raw 原始文件名
     * @return string 合法文件名；不合法返回空串
     */
    private function normalizeIncludeName($raw) {
        $name = trim((string)$raw);
        if ($name === '' || strpos($name, "\0") !== false) {
            return '';
        }
        // 统一分隔符并折叠开头的 ./ 前缀
        $name = str_replace('\\', '/', $name);
        while (strpos($name, './') === 0) {
            $name = substr($name, 2);
        }
        if ($name === '' || $name[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $name)) {
            return '';
        }
        return $name;
    }

    /**
     * 解析 include 目标文件，并确保命中文件真实落在模板根目录内（防穿越）。
     *
     * @param string $path 候选绝对路径
     * @return string|null 命中的绝对路径；不存在或越界返回 null
     */
    private function resolveIncludeFile($path) {
        if (!is_file($path)) {
            return null;
        }
        $real = realpath($path);
        $root = realpath($this->templateDir);
        if ($real === false || $root === false) {
            return null;
        }
        $rootNorm = rtrim(str_replace('\\', '/', $root), '/');
        $realNorm = str_replace('\\', '/', $real);
        if ($realNorm !== $rootNorm && strpos($realNorm, $rootNorm . '/') !== 0) {
            return null;
        }
        return $real;
    }

    /**
     * 保护 {qbcms:} 块标签内部内容，替换为不可匹配占位符
     * 供 render() 在顶层 parseIf/parseForeach 之前调用，避免块内部
     * 的局部变量循环/条件被顶层数据提前消费。正则与 parseBlockTags 一致。
     *
     * @param string $html      模板内容
     * @param array  $protected 输出占位符 => 原始块内容 的映射
     * @return string 替换占位符后的内容
     */
    private function protectBlockTags($html, &$protected = []) {
        $pattern = '/\{qbcms:(\w+)(\s[^}]*)?\}(.*?)\{\/qbcms:\1\}/s';
        $i = 0;
        while (preg_match($pattern, $html)) {
            $html = preg_replace_callback($pattern, function ($m) use (&$protected, &$i) {
                $key = "\x01QBCMS_BLOCK_" . ($i++) . "\x02";
                $protected[$key] = $m[0];
                return $key;
            }, $html);
        }
        return $html;
    }

    /**
     * 还原被 protectBlockTags 保护的块标签占位符
     */
    private function restoreBlockTags($html, $protected = []) {
        if ($protected) {
            $html = strtr($html, $protected);
        }
        return $html;
    }

    private function parseBlockTags($html, $data = []) {
        // 注意：属性部分必须以空白开头（或为空），避免把站点变量 {qbcms:xxx_name}
        // 的后缀误当作属性，导致 (\w+) 回溯后把整页内容吞进块标签
        $pattern = '/\{qbcms:(\w+)(\s[^}]*)?\}(.*?)\{\/qbcms:\1\}/s';

        // 轮次上限：防御异常输入（含片段互相引用）导致的无限替换，正常页面远小于该值
        $rounds = 0;
        while (preg_match($pattern, $html) && $rounds++ < 200) {
            $html = preg_replace_callback($pattern, function ($matches) use ($data) {
                $tag = $matches[1];
                $attrStr = $matches[2];
                $content = $matches[3];
                $attrs = $this->parseAttrs($attrStr);

                switch ($tag) {
                    case 'arclist':
                        return $this->parseArclist($content, $attrs, $data);
                    case 'article':
                        return $this->parseArticle($content, $attrs);
                    case 'catlist':
                        return $this->parseCatlist($content, $attrs, $data);
                    case 'category':
                        return $this->parseCategory($content, $attrs);
                    case 'slider':
                        return $this->parseSlider($content, $attrs);
                    case 'linklist':
                        return $this->parseLinklist($content, $attrs);
                    case 'tagcloud':
                        return $this->parseTagcloud($content, $attrs);
                    case 'topiclist':
                        return $this->parseTopiclist($content, $attrs);
                    case 'topic':
                        return $this->parseTopic($content, $attrs);
                    case 'page':
                        return $this->parsePage($content, $attrs);
                    case 'guestbook':
                        return \qbcms\Core\GuestbookTag::parse($content, $attrs, $this);
                    case 'guestbook_pagination':
                        return \qbcms\Core\GuestbookTag::parsePagination($this);
                    case 'guestbook_form':
                        return \qbcms\Core\GuestbookTag::parseForm($content, $data['form_fields'] ?? [], $this);
                    case 'custom':
                        // 自定义标签（L3）：名字按白名单校验后路由到数据库配置的数据源解析
                        return $this->parseCustomTag($content, $attrs, $data);
                    default:
                        // 自定义标签
                        if (isset(self::$customTags[$tag])) {
                            return call_user_func(self::$customTags[$tag], $content, $attrs, $data);
                        }
                        return $content;
                }
            }, $html);
        }

        // 处理自闭合 slider 标签：{qbcms:slider name="xxx"}
        $pattern = '/\{qbcms:slider(\s[^}]*)\}/';
        $html = preg_replace_callback($pattern, function ($matches) use ($data) {
            $attrs = $this->parseAttrs($matches[1]);
            return $this->parseSlider('', $attrs);
        }, $html);

        // 自闭合自定义标签 {qbcms:custom name="xxx"}（无标签体，循环体从数据库配置读取）
        $html = $this->parseCustomSelfClosing($html, $data);

        // 自闭合自定义标签 {qbcms:name}（无标签体）：仅对 registerTag() 注册过的标签生效，
        // 使自定义标签同时支持块级 {qbcms:name}...{/qbcms:name} 与自闭合两种写法；
        // 未注册的标签（含 {qbcms:site_xxx} 站点变量）原样保留，交由后续解析器处理
        $html = preg_replace_callback('/\{qbcms:(\w+)(\s[^}]*)?\}/', function ($matches) use ($data) {
            $tag = $matches[1];
            if (!isset(self::$customTags[$tag])) {
                return $matches[0];
            }
            $attrs = $this->parseAttrs(isset($matches[2]) ? $matches[2] : '');
            return call_user_func(self::$customTags[$tag], '', $attrs, $data);
        }, $html);

        return $html;
    }

    /**
     * 处理自闭合自定义标签 {qbcms:custom name="xxx"}
     * 与块级形式不同：不携带标签体内容，循环体模板完全取自后台配置（tpl_content）。
     * 若后台未配置循环体则原样保留该标签，交由下游（parseVars）决定。
     */
    private function parseCustomSelfClosing($html, $data = []) {
        // 块级配对标签已在上方 parseBlockTags 主循环消费；此处处理剩余的自调用形式
        $pattern = '/\{qbcms:custom(\s[^}]*)?\}/';

        $maxRounds = 3;
        while ($maxRounds-- > 0 && preg_match($pattern, $html)) {
            $html = preg_replace_callback($pattern, function ($matches) use ($data) {
                $attrStr = $matches[1] ?? '';
                $attrs = $this->parseAttrs($attrStr);
                $name = trim($attrs['name'] ?? '');
                if ($name === '') {
                    return $matches[0];
                }
                $model = new \model\CustomTagModel();
                $tag = $model->getPublicTag($name);
                // 不存在或已停用：输出空，避免前台露出 {qbcms:custom ...} 字面标签
                if (!$tag) {
                    return '';
                }
                if (empty($tag['tpl_content'])) {
                    // 内容片段无内容时静默输出空；数据源型保持原样，交由块级写法或下游处理
                    return (($tag['data_source'] ?? '') === 'html') ? '' : $matches[0];
                }
                // 与块级写法保持一致：输出再经块解析（含嵌套片段），带自引用/深度防护
                $out = $this->parseCustomTag('', $attrs, $data);
                return $this->expandFragment($out, $name, $data);
            }, $html);
        }
        return $html;
    }

    /**
     * 解析自定义标签 {qbcms:custom name="xxx"}（L3）
     * 从 CustomTagModel 读取后台配置（数据源/条件/排序/数量/循环体模板），
     * 映射到内置标签解析器执行；支持标签级文件缓存（cache_time 秒）。
     *
     * @param string $content 标签体内内容（tpl_content 为空时的兜底循环体）
     * @param array  $attrs   标签属性（含 name）
     * @param array  $data    上下文数据
     * @return string 渲染后的 HTML
     */
    private function parseCustomTag($content, $attrs, $data = []) {
        $name = trim($attrs['name'] ?? '');
        if ($name === '') {
            return '';
        }

        $model = new \model\CustomTagModel();
        $tag = $model->getPublicTag($name);
        if (!$tag || empty($tag['data_source'])) {
            return '';
        }

        // 标签级缓存：cache_time > 0 时命中文件缓存直接返回
        $cacheTime = max(0, (int)$tag['cache_time']);
        $cacheFile = CACHE_PATH . '/tag/' . md5('custom_' . $name) . '.html';
        if ($cacheTime > 0 && file_exists($cacheFile) && (time() - filemtime($cacheFile)) <= $cacheTime) {
            return file_get_contents($cacheFile);
        }

        // 构建映射到内置标签的属性（含白名单校验与数量兜底）
        $dsAttrs = \model\CustomTagModel::buildAttrs($tag);
        $dataSource = $tag['data_source'];

        // 循环体优先使用后台配置的模板；留空时回退到标签体内内容
        $loopTpl = !empty($tag['tpl_content']) ? $tag['tpl_content'] : $content;

        switch ($dataSource) {
            case 'article':
                $result = $this->parseArclist($loopTpl, $dsAttrs, $data);
                break;
            case 'category':
                $result = $this->parseCatlist($loopTpl, $dsAttrs, $data);
                break;
            case 'link':
                $result = $this->parseLinklist($loopTpl, $dsAttrs);
                break;
            case 'slider':
                $result = $this->parseSlider($loopTpl, $dsAttrs);
                break;
            case 'topic':
                $result = $this->parseTopiclist($loopTpl, $dsAttrs);
                break;
            case 'content':
                $result = \qbcms\Core\DynamicContentTag::list($loopTpl, $dsAttrs, $data);
                break;
            case 'html':
                // 内容片段（v1.9.1 条目 5）：不绑定数据源、不查库，直接输出后台配置的内容。
                // v1.10.1：片段内允许写系统标签（arclist/catlist/slider 等），经 expandFragment()
                // 受控展开——带自引用栈与最大深度，片段互相引用时不会无限递归；
                // 维护者是后台管理员，与「模板编辑」同级受信输入。
                $result = $this->expandFragment((string)$loopTpl, $name, $data);
                break;
            default:
                return '';
        }

        if ($cacheTime > 0 && $result !== '') {
            $dir = CACHE_PATH . '/tag';
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            @file_put_contents($cacheFile, $result);
        }
        return $result;
    }

    /**
     * 受控展开片段（自定义内容）内的系统标签
     *
     * 片段由后台维护（受信输入），内部允许写 {qbcms:arclist}、{qbcms:catlist} 等系统标签；
     * 这里把片段内容交给块标签解析器展开，并施加两道防护：
     *   - 自引用栈：片段 A 展开期间再引用 A（直接或经由 B 间接引用）直接输出空，杜绝自循环；
     *   - 最大深度：嵌套层数超过 MAX_FRAGMENT_DEPTH 时输出空，避免深层互相引用拖垮渲染。
     *
     * @param string $html 片段内容（或已渲染结果）
     * @param string $name 片段名，用于自引用检测
     * @param array  $data 上下文数据
     * @return string 展开后的 HTML
     */
    private function expandFragment($html, $name, $data = []) {
        if ($html === '') {
            return '';
        }
        if ($this->fragmentDepth >= self::MAX_FRAGMENT_DEPTH) {
            return '';
        }
        if ($name !== '' && isset($this->fragmentStack[$name])) {
            return '';
        }
        if ($name !== '') {
            $this->fragmentStack[$name] = true;
        }
        $this->fragmentDepth++;
        try {
            return $this->parseBlockTags($html, $data);
        } finally {
            $this->fragmentDepth--;
            if ($name !== '') {
                unset($this->fragmentStack[$name]);
            }
        }
    }

    /**
     * 预览渲染一段模板代码（供后台标签生成器/自定义标签预览使用）
     * 复用 render() 的完整解析流水线，不写模板缓存。
     *
     * @param string $code 模板代码片段（可含 {qbcms:} {var:} 等标签）
     * @param array  $data 预览上下文数据
     * @return string 渲染后的 HTML
     */
    public function previewTag($code, $data = []) {
        $this->currentData = $data;
        $html = $this->parseIncludes($code);
        // 与 render() 一致：先保护块标签内部内容，再执行顶层 if/foreach
        $protected = [];
        $html = $this->protectBlockTags($html, $protected);
        $html = $this->parseIf($html, $data);
        $html = $this->parseForeach($html, $data);
        $html = $this->restoreBlockTags($html, $protected);
        $html = $this->parseBlockTags($html, $data);
        $html = $this->parseSiteVars($html);
        $html = $this->parseVars($html, $data);
        return $html;
    }

    /**
     * 解析属性字符串
     * cid="1" num="10" order="desc" -> ['cid'=>1, 'num'=>10, 'order'=>'desc']
     */
    private function parseAttrs($attrStr) {
        $attrs = [];
        $pattern = '/(\w+)="([^"]*)"/';
        if (preg_match_all($pattern, $attrStr, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $attrs[$m[1]] = $m[2];
            }
        }
        return $attrs;
    }

    /**
     * 解析栏目列表标签 {qbcms:catlist}
     * 属性：pid(父栏目ID, 0=顶级, auto=当前栏目) num(条数) status(状态, 1=显示)
     *       with_children(1=为每个栏目附带 children_html 子栏目下拉菜单)
     */
    private function parseCatlist($content, $attrs, $data = []) {
        $pid = isset($attrs['pid']) ? $attrs['pid'] : '0';
        $num = isset($attrs['num']) ? (int)$attrs['num'] : 20;
        $withChildren = isset($attrs['with_children']) && $attrs['with_children'] === '1';

        // 支持 pid="auto" 从控制器数据获取当前栏目 ID
        if ($pid === 'auto') {
            $pid = isset($data['category']['id']) ? (int)$data['category']['id'] : 0;
        } else {
            $pid = (int)$pid;
        }

        // 兼容旧版本数据库：动态检测 is_visible 字段是否存在
        static $hasVisibleCol = null;
        if ($hasVisibleCol === null) {
            try {
                $dbTmp = Database::getInstance();
                $dbTmp->fetch("SELECT is_visible FROM " . DB_PREFIX . "categories LIMIT 1", []);
                $hasVisibleCol = true;
            } catch (\PDOException $e) {
                $hasVisibleCol = false;
            }
        }
        $visibleWhere = $hasVisibleCol ? ' AND is_visible = 1' : '';

        $where = 'parent_id = ? AND status = 1' . $visibleWhere;
        $params = [$pid];

        $sql = "SELECT * FROM " . DB_PREFIX . "categories WHERE {$where} ORDER BY sort_order ASC, id ASC";
        if ($num > 0) {
            $sql .= " LIMIT {$num}";
        }

        $db = Database::getInstance();
        $cats = $db->fetchAll($sql, $params);

        $result = '';
        foreach ($cats as $cat) {
            $row = $this->formatCategory($cat);
            // 查询子栏目（所有栏目均计算，供 has_children / children_count / children 数组使用）
            $children = $db->fetchAll(
                "SELECT * FROM " . DB_PREFIX . "categories WHERE parent_id = ? AND status = 1" . $visibleWhere . " ORDER BY sort_order ASC, id ASC",
                [(int)$cat['id']]
            );
            $row['has_children']     = $children ? 1 : 0;
            $row['children_count']   = count($children);
            foreach ($children as $k => $child) {
                $children[$k] = $this->formatCategory($child);
            }
            $row['children']         = $children;
            // 兼容旧版 with_children 参数（仍生成 children_html 供现有模板过渡使用）
            if ($withChildren) {
                $childrenHtml = '';
                if ($children) {
                    $items = '';
                    foreach ($children as $child) {
                        $childName = e($child['name']);
                        $childUrl  = e($child['url']);
                        $items .= '<li><a href="' . $childUrl . '">' . $childName . '</a></li>';
                    }
                    $childrenHtml = '<ul class="dropdown-menu">' . $items . '</ul>';
                }
                $row['children_html'] = $childrenHtml;
            }
            // 在当前行作用域内解析 {foreach} 和 {if}，再替换外层字段
            // 顺序不可交换：parseForeach 依赖 [field:xxx] 占位符，必须在 replaceFields 之前
            $mergedData = array_merge($data, $row);
            $body = $this->parseForeach($content, $mergedData);
            $body = $this->parseIf($body, $mergedData, $row);
            $body = $this->replaceFields($body, $row);
            $result .= $body;
        }
        return $result;
    }

    /**
     * 解析文章列表标签 {qbcms:arclist}
     * 属性：cid(栏目ID，支持 "1,2,3" 多栏目逗号分隔；auto=当前栏目) tid(专题ID, auto=当前专题) num(条数)
     *       type(类型) order(排序) by(排序字段) page(true=分页)
     */
    private function parseArclist($content, $attrs, $data = []) {
        $cidRaw = isset($attrs['cid']) ? trim((string)$attrs['cid']) : '0';
        $tid = isset($attrs['tid']) ? $attrs['tid'] : '0';
        $num = isset($attrs['num']) ? (int)$attrs['num'] : 10;
        $type = isset($attrs['type']) ? (int)$attrs['type'] : 0;
        $order = isset($attrs['order']) ? $attrs['order'] : 'desc';
        $by = isset($attrs['by']) ? $attrs['by'] : 'time';
        $pageEnabled = isset($attrs['page']) && $attrs['page'] === 'true';

        // 支持 cid="auto" 从控制器传递的数据中获取当前栏目 ID
        if ($cidRaw === 'auto') {
            $cidRaw = isset($data['category']['id']) ? (string)(int)$data['category']['id'] : '0';
        }

        // 解析栏目 ID 列表：支持逗号分隔多栏目（如 cid="1,2,3"）
        // 逐项转正整数（非数字/非正片段自动丢弃）、去重并限制上限（默认 50），
        // 避免构造出超长 IN 条件或触发过多子栏目递归查询；每个元素都以占位符入参，无注入面。
        $cidList = [];
        foreach (explode(',', $cidRaw) as $one) {
            $one = (int)trim($one);
            if ($one > 0) {
                $cidList[] = $one;
            }
        }
        $cidList = array_values(array_unique($cidList));
        if (count($cidList) > 50) {
            $cidList = array_slice($cidList, 0, 50);
        }

        // 支持 tid="auto" 从控制器传递的数据中获取当前专题 ID
        if ($tid === 'auto') {
            $tid = isset($data['topic']['id']) ? (int)$data['topic']['id'] : 0;
        } else {
            $tid = (int)$tid;
        }

        // 安全校验排序字段
        $byMap = ['time' => 'create_time', 'hits' => 'hits', 'id' => 'id', 'order' => 'sort_order'];
        $byField = $byMap[$by] ?? 'create_time';
        $orderDir = strtolower($order) === 'asc' ? 'ASC' : 'DESC';

        $where = 'status = 1';
        $params = [];

        if ($cidList) {
            // 多栏目：逐个展开子栏目后合并去重（与单栏目 cid 的“含子栏目”语义保持一致）。
            // 所有 id 均为 int，最终以 ? 占位符入参，不存在字符串插值。
            $catModel = new \model\CategoryModel();
            $ids = [];
            foreach ($cidList as $one) {
                $ids[] = $one;
                foreach ($catModel->getChildIds($one) as $child) {
                    $ids[] = (int)$child;
                }
            }
            $ids = array_values(array_unique($ids));
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $where .= " AND category_id IN ({$placeholders})";
            $params = $ids;
        }

        // 停用栏目（status=0）的内容不输出；隐藏栏目只影响导航，内容仍可被标签调用。
        $where .= ' AND (category_id IS NULL OR category_id = 0 OR category_id IN ('
            . 'SELECT id FROM ' . DB_PREFIX . 'categories'
            . ' WHERE status = 1))';

        if ($tid > 0) {
            $where .= " AND topic_id = ?";
            $params[] = $tid;
        }

        if ($type > 0) {
            $where .= " AND type = ?";
            $params[] = $type;
        }

        // 未登录用户不显示会员专属文章（与搜索、详情页权限策略一致）
        if (!function_exists('member_is_logged_in') || !member_is_logged_in()) {
            $where .= " AND member_only = 0";
        }

        // 封面图筛选：thumb="1" 只取有封面图，thumb="0" 只取无封面图，不传/留空=不过滤。
        // 与 {qbcms:contentlist} 的 thumb 口径保持一致：必须在 SQL 层过滤，
        // 否则会先按 num 截断再渲染，导致条数不足、分页总数（$countSql 复用 $where）失真。
        // thumb 为 articles 内置列，仅按固定值分支追加常量条件，无注入面。
        $thumbFilter = isset($attrs['thumb']) ? strtolower(trim((string)$attrs['thumb'])) : '';
        if ($thumbFilter === 'yes' || $thumbFilter === 'true') {
            $thumbFilter = '1';
        } elseif ($thumbFilter === 'no' || $thumbFilter === 'false') {
            $thumbFilter = '0';
        }
        if ($thumbFilter === '1') {
            $where .= " AND thumb IS NOT NULL AND TRIM(thumb) <> ''";
        } elseif ($thumbFilter === '0') {
            $where .= " AND (thumb IS NULL OR TRIM(thumb) = '')";
        }

        $db = Database::getInstance();

        // 分页处理
        $offset = 0;
        if ($pageEnabled) {
            $currentPage = max(1, (int)input('page', 1, 'get'));
            $offset = ($currentPage - 1) * $num;

            $countSql = "SELECT COUNT(*) FROM " . DB_PREFIX . "articles WHERE {$where}";
            $total = (int)$db->fetchColumn($countSql, $params);
            $totalPages = $total > 0 ? (int)ceil($total / $num) : 1;

            $this->paginationHtml = $this->generatePagination($currentPage, $totalPages, $cidList, $tid);
        }

        // 排序末尾追加主键兜底：create_time 撞秒时同一排序值的行顺序不稳定，
        // LIMIT/OFFSET 翻页会出现同一篇在多页重复或整篇漏掉。$byField 本身为 id 时不再重复追加。
        $sqlOrderKey = ($byField === 'id') ? '' : ', id DESC';
        $sql = "SELECT * FROM " . DB_PREFIX . "articles WHERE {$where} ORDER BY is_top DESC, {$byField} {$orderDir}{$sqlOrderKey}";
        if ($num > 0) {
            $sql .= " LIMIT {$num}";
        }
        if ($offset > 0) {
            $sql .= " OFFSET {$offset}";
        }

        $articles = $db->fetchAll($sql, $params);

        $result = '';
        foreach ($articles as $article) {
            $row = $this->formatArticle($article);
            $result .= $this->replaceFields($content, $row);
        }
        return $result;
    }

    /**
     * 生成分页 HTML
     * @param int   $current 当前页
     * @param int   $total   总页数
     * @param array $cidList 栏目 ID 列表（空=不限栏目；1 个=单栏目地址；多栏目=以当前页面地址为分页基准）
     * @param int   $tid     专题 ID（>0 时使用专题分页链接）
     */
    private function generatePagination($current, $total, $cidList = [], $tid = 0) {
        if ($total <= 1) return '';

        $html = '';
        // 上一页
        if ($current > 1) {
            $url = $this->pageUrl($current - 1, $cidList, $tid);
            $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">&laquo; 上一页</a>';
        } else {
            $html .= '<span class="disabled">&laquo; 上一页</span>';
        }

        // 页码：10 页窗口 + 首尾页与省略号（与 DynamicContentTag::buildPagination 口径一致）
        $window = 10;
        $start  = max(1, $current - 4);
        $end    = min($total, $start + $window - 1);
        $start  = max(1, $end - $window + 1);

        if ($start > 1) {
            $url = $this->pageUrl(1, $cidList, $tid);
            $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">1</a>';
            if ($start > 2) {
                $html .= '<span class="gap">...</span>';
            }
        }

        for ($i = $start; $i <= $end; $i++) {
            if ($i == $current) {
                $html .= '<span class="current">' . $i . '</span>';
            } else {
                $url = $this->pageUrl($i, $cidList, $tid);
                $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . $i . '</a>';
            }
        }

        if ($end < $total) {
            if ($end < $total - 1) {
                $html .= '<span class="gap">...</span>';
            }
            $url = $this->pageUrl($total, $cidList, $tid);
            $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . $total . '</a>';
        }

        // 下一页
        if ($current < $total) {
            $url = $this->pageUrl($current + 1, $cidList, $tid);
            $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">下一页 &raquo;</a>';
        } else {
            $html .= '<span class="disabled">下一页 &raquo;</span>';
        }

        return $html;
    }

    /**
     * 生成分页单页链接
     * - 首页第 1 页输出纯净地址（不带 page=1），第 2 页起带 page
     * - 单栏目第 1 页输出栏目地址，之后 /list-N.html?page=M
     * - 多栏目（cid="1,2,3"）无唯一栏目地址，以当前页面地址为分页基准，仅替换其中的 page 参数
     * - 专题页同理基于专题地址拼接
     */
    private function pageUrl($page, $cidList = [], $tid = 0) {
        // 兼容历史调用：允许直接传入 int 形式的单个 cid
        if (!is_array($cidList)) {
            $cidList = (int)$cidList > 0 ? [(int)$cidList] : [];
        }
        if ($tid > 0) {
            $base = topic_url($tid);
            return $page <= 1 ? $base : $this->appendQuery($base, ['page' => $page]);
        }
        if (count($cidList) > 1) {
            // 多栏目聚合列表：保留当前 URL 的路径与其它参数，仅改写 page
            return $this->currentUrlWithPage($page);
        }
        if (count($cidList) === 1) {
            $base = list_url($cidList[0]);
            return $page <= 1 ? $base : $this->appendQuery($base, ['page' => $page]);
        }
        // 首页：第 1 页纯净地址
        if ($page <= 1) {
            return url('Home', 'index', []);
        }
        return url('Home', 'index', ['page' => $page]);
    }

    /**
     * 在地址后追加查询参数，兼容「地址本身已含查询串」
     *
     * 动态模式（伪静态关闭）下栏目/专题地址形如 /index.php?c=List&a=index&id=1，
     * 若直接再拼 '?page=' 会得到 ...id=1?page=2——第二个 ? 之后的不是合法参数分隔符，
     * page 不会进入 $_GET，翻页点击后始终停在第 1 页（2026-12-09 修复）。
     *
     * @param string $url
     * @param array  $params
     * @return string
     */
    private function appendQuery($url, array $params = []) {
        if (empty($params)) {
            return $url;
        }
        $qs = http_build_query($params);
        if (strpos($url, '?') === false) {
            return $url . '?' . $qs;
        }
        $last = substr($url, -1);
        if ($last === '?' || $last === '&') {
            return $url . $qs;
        }
        return $url . '&' . $qs;
    }

    /**
     * 基于当前页面地址生成指定页的链接（多栏目聚合列表分页用）
     * 处理：去掉伪静态 /page-N/ 段、去掉查询串中的 page 参数后重新拼接。
     * 返回值为原始 URL，输出到 href 前由调用方 htmlspecialchars 转义。
     */
    private function currentUrlWithPage($page) {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '/';
        // 拆出 path 与 query
        $pos = strpos($uri, '?');
        $path = $pos === false ? $uri : substr($uri, 0, $pos);
        $query = $pos === false ? '' : substr($uri, $pos + 1);

        // 去掉伪静态 /page-N/ 段（可能出现在中间或结尾）
        $path = preg_replace('#/page-\d+/?$#', '/', $path);
        if ($path === '' ) {
            $path = '/';
        }

        // 解析并移除 page 参数
        $params = [];
        if ($query !== '') {
            parse_str($query, $params);
        }
        unset($params['page']);
        if ($page > 1) {
            $params['page'] = (int)$page;
        }

        $qs = http_build_query($params);
        return $qs === '' ? $path : $path . '?' . $qs;
    }

    /**
     * 解析单篇文章标签 {qbcms:article}
     * 属性：id(文章ID)
     */
    private function parseArticle($content, $attrs) {
        $id = isset($attrs['id']) ? (int)$attrs['id'] : 0;
        if ($id <= 0) return '';

        $db = Database::getInstance();
        $article = $db->fetch("SELECT * FROM " . DB_PREFIX . "articles WHERE id = ? AND status = 1", [$id]);
        if (!$article) return '';

        $row = $this->formatArticle($article);
        return $this->replaceFields($content, $row);
    }

    /**
     * 解析栏目标签 {qbcms:category}
     * 属性：id(栏目ID)
     */
    private function parseCategory($content, $attrs) {
        $id = isset($attrs['id']) ? (int)$attrs['id'] : 0;
        if ($id <= 0) return '';

        $db = Database::getInstance();
        $cat = $db->fetch("SELECT * FROM " . DB_PREFIX . "categories WHERE id = ?", [$id]);
        if (!$cat) return '';

        $row = $this->formatCategory($cat);
        return $this->replaceFields($content, $row);
    }

    /**
     * 解析轮播图标签 {qbcms:slider}
* 属性：name(轮播名称，优先) 或 id(轮播ID)
     * 数据 1 小时缓存到 cache/slider/{md5(schema+name)}.json 或 cache/slider/id_{id}_{schema}.json
     * （schema 为 SLIDER_CACHE_SCHEMA，变更时历史缓存自动失效）
     */
    private function parseSlider($content, $attrs) {
        $model = new \model\SliderModel();

        if (!empty($attrs['name'])) {
            $cacheKey = md5(self::SLIDER_CACHE_SCHEMA . '|' . $attrs['name']);
            $slider = $this->getSliderCache($cacheKey, function () use ($model, $attrs) {
                return $model->getPublicSlider($attrs['name']);
            });
        } elseif (!empty($attrs['id'])) {
            $id = (int)$attrs['id'];
            $cacheKey = 'id_' . $id . '_' . self::SLIDER_CACHE_SCHEMA;
            $slider = $this->getSliderCache($cacheKey, function () use ($model, $id) {
                return $this->loadSliderById($model, $id);
            });
        } else {
            return '';
        }

        if (empty($slider) || empty($slider['items'])) return '';

        // 输出轮播配置（效果/自动播放），供模板 JS 读取后初始化 Swiper；
        // 以隐藏元素放在 wrapper 内，模板 JS 初始化前会移除，不影响轮播结构
        $effect = in_array($slider['effect'] ?? '', ['slide', 'fade', 'cube', 'coverflow', 'flip'])
            ? ($slider['effect'] ?? 'slide') : 'slide';
        $autoplay = !empty($slider['autoplay']) ? 'true' : 'false';

        // v1.11.1：把后台「宽度/高度」真正落到前台容器（此前只入库不参与渲染，设了等于没设）
        $width  = (int)($slider['width'] ?? 0);
        $height = (int)($slider['height'] ?? 400);
        $containerStyle = ($width > 0 ? 'width:' . $width . 'px;' : 'width:100%;')
            . ($height > 0 ? 'height:' . $height . 'px;' : '');

        $configHtml = '<div class="slider-config" style="display:none" data-effect="' . $effect
                    . '" data-autoplay="' . $autoplay . '" data-width="' . $width
                    . '" data-height="' . $height . '"></div>';

        // 模板成对写法自带 .swiper 容器，服务端无法改写其标签：输出一段就地执行的小脚本，
        // 向上找到最近的 .swiper 应用尺寸，并让 slide 图片撑满（执行后自移除，不影响结构）。
        $sizeScript = '<script>(function(){var s=document.currentScript;if(!s)return;var c=s;'
            . 'while(c&&!(c.classList&&c.classList.contains("swiper"))){c=c.parentNode;}'
            . 'if(!c||!c.style)return;c.style.width=' . ($width > 0 ? ($width . '+"px"') : '"100%"') . ';'
            . ($height > 0 ? 'c.style.height=' . $height . '+"px";' : '')
            . 'var im=c.querySelectorAll(".swiper-slide img");'
            . 'for(var i=0;i<im.length;i++){im[i].style.width="100%";im[i].style.height="100%";im[i].style.objectFit="cover";}'
            . 's.parentNode.removeChild(s);})();</script>';

        // 自闭合标签（无标签体）：自动生成完整 Swiper 容器
        if (trim($content) === '') {
            $itemsHtml = '';
            foreach ($slider['items'] as $item) {
                $img = !empty($item['image'])
                    ? '<img src="' . e($item['image']) . '" alt="' . e($item['title'] ?? '')
                      . '" style="width:100%;height:100%;object-fit:cover;display:block;">'
                    : '';
                $title = !empty($item['title'])
                    ? '<div class="slide-title">' . e($item['title']) . '</div>'
                    : '';
                $url = !empty($item['link']) ? e($item['link']) : '';
                $inner = $img . $title;
                $itemsHtml .= $url
                    ? '<div class="swiper-slide"><a href="' . $url . '" target="_blank">' . $inner . '</a></div>'
                    : '<div class="swiper-slide">' . $inner . '</div>';
            }
            return '<div class="swiper" style="' . $containerStyle . '">'
                . $configHtml
                . '<div class="swiper-wrapper">' . $itemsHtml . '</div>'
                . '<div class="swiper-pagination"></div>'
                . '<div class="swiper-button-prev"></div><div class="swiper-button-next"></div>'
                . '</div>';
        }

        // 有标签体：按原逻辑循环替换 [field:xxx] 占位符
        $result = '';
        foreach ($slider['items'] as $item) {
            $row = $item;
            $row['image_img'] = !empty($item['image'])
                ? '<img src="' . e($item['image']) . '" alt="' . e($item['title'] ?? '') . '">'
                : '';
            $result .= $this->replaceFields($content, $row);
        }
        return $configHtml . $result . $sizeScript;
    }

    /**
     * 按 id 完整装载轮播（含配置与子项），与 getPublicSlider 逻辑一致
     */
    private function loadSliderById($model, $id) {
        $slider = $model->findById($id);
        if (!$slider || (int)$slider['status'] !== 1) return null;

        $slider['config'] = !empty($slider['config']) ? json_decode($slider['config'], true) : [];

        if ($slider['type'] === 'custom') {
            // v1.11.1：独立轮播按「数量上限」截断（此前全量输出，上限形同虚设）
            $num = (int)($slider['num'] ?? 0);
            $slider['items'] = $model->getItems($slider['id'], $num > 0 ? $num : 0);
        } else {
            $slider['items'] = $model->getArticleItems($slider);
        }
        return $slider;
    }

    /**
     * 轮播数据读写缓存（1 小时过期）
     */
    private function getSliderCache($cacheKey, $loader) {
        $dir = CACHE_PATH . '/slider';
        $file = $dir . '/' . $cacheKey . '.json';

        if (file_exists($file) && (time() - filemtime($file)) < 3600) {
            $data = json_decode(file_get_contents($file), true);
            if (is_array($data)) {
                return $data;
            }
        }

        $data = $loader();
        if (!empty($data)) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE));
        }
        return $data;
    }

    /**
     * 解析友情链接标签 {qbcms:linklist}
     * 属性：gid(分组ID, 0=全部) num(条数)
     */
    private function parseLinklist($content, $attrs) {
        $gid = isset($attrs['gid']) ? (int)$attrs['gid'] : 0;
        $num = isset($attrs['num']) ? (int)$attrs['num'] : 0;

        $model = new \model\LinkModel();
        $links = $model->getPublicLinks($gid);
        if ($num > 0) {
            $links = array_slice($links, 0, $num);
        }

        $result = '';
        foreach ($links as $link) {
            $result .= $this->replaceFields($content, $link);
        }
        return $result;
    }

    /**
     * 解析单个专题标签 {qbcms:topic}
     * 属性：id(专题ID)
     * 字段：[field:title] [field:url] [field:description] [field:image] [field:image_img]
     */
    private function parseTopic($content, $attrs) {
        $id = isset($attrs['id']) ? (int)$attrs['id'] : 0;
        if ($id <= 0) return '';

        $model = new \model\TopicModel();
        $topic = $model->findById($id);
        if (!$topic || (int)$topic['status'] !== 1) return '';

        $row = $topic;
        $row['url'] = topic_url($topic['id']);
        $row['image_img'] = !empty($topic['image'])
            ? '<img src="' . e($topic['image']) . '" alt="' . e($topic['title'] ?? '') . '">'
            : '';
        return $this->replaceFields($content, $row);
    }

    /**
     * 解析单个单页标签 {qbcms:page}
     * 属性：id(单页ID) 或 alias(单页别名)
     * 字段：[field:name] [field:url] [field:keywords] [field:description] [field:image] [field:image_img]
     */
    private function parsePage($content, $attrs) {
        $id = isset($attrs['id']) ? (int)$attrs['id'] : 0;
        $alias = isset($attrs['alias']) ? trim($attrs['alias']) : '';

        $model = new \model\PageModel();
        if ($id > 0) {
            $page = $model->findById($id);
        } elseif ($alias !== '') {
            $page = $model->findByAlias($alias);
        } else {
            return '';
        }

        if (!$page || (int)$page['status'] !== 1) return '';

        $row = $page;
        $row['url'] = page_url($page);
        $row['image_img'] = !empty($page['image'])
            ? '<img src="' . e($page['image']) . '" alt="' . e($page['name'] ?? '') . '">'
            : '';
        return $this->replaceFields($content, $row);
    }

    /**
     * 解析标签云标签 {qbcms:tagcloud}
     * 属性：num(条数)
     * 字段：[field:name] [field:url] [field:size]（字号按热度 12-30px）
     */
    private function parseTagcloud($content, $attrs) {
        $num = isset($attrs['num']) ? (int)$attrs['num'] : 30;

        $model = new \model\TagModel();
        $tags = $model->getAll('count DESC, id DESC', $num > 0 ? $num : 30);

        $maxCount = 1;
        foreach ($tags as $tag) {
            if ((int)$tag['count'] > $maxCount) {
                $maxCount = (int)$tag['count'];
            }
        }

        $result = '';
        foreach ($tags as $tag) {
            $row = $tag;
            $row['url'] = tag_url($tag['name']);
            $row['size'] = round(12 + ((int)$tag['count'] / max(1, $maxCount)) * 18, 1);
            $result .= $this->replaceFields($content, $row);
        }
        return $result;
    }

    /**
     * 解析专题列表标签 {qbcms:topiclist}
     * 属性：num(条数)
     * 字段：[field:url] [field:title] [field:description] [field:image_img] 等
     */
    private function parseTopiclist($content, $attrs) {
        $num = isset($attrs['num']) ? (int)$attrs['num'] : 50;

        $model = new \model\TopicModel();
        $topics = $model->getActiveList();
        if ($num > 0) {
            $topics = array_slice($topics, 0, $num);
        }

        $result = '';
        foreach ($topics as $topic) {
            $row = $topic;
            $row['url'] = topic_url($topic['id']);
            $row['image_img'] = !empty($topic['image'])
                ? '<img src="' . e($topic['image']) . '" alt="' . e($topic['title'] ?? '') . '">'
                : '';
            $result .= $this->replaceFields($content, $row);
        }
        return $result;
    }

    /**
     * 格式化文章数据，添加 url 等计算字段
     */
    private function formatArticle($article) {
        $row = $article;
        $row['url'] = article_url($article['id']);
        $row['time'] = format_time($article['create_time'] ?? 0, 'Y-m-d');
        $row['datetime'] = format_time($article['create_time'] ?? 0, 'Y-m-d H:i:s');
        $row['description'] = !empty($article['description'])
            ? $article['description']
            : truncate($article['content'] ?? '', 200);
        $row['thumb_img'] = !empty($article['thumb'])
            ? '<img src="' . e($article['thumb']) . '" alt="' . e($article['title'] ?? '') . '">'
            : '';
        // 获取栏目名称
        if (!empty($article['category_id'])) {
            $catModel = new \model\CategoryModel();
            $cat = $catModel->findById($article['category_id']);
            $row['cat_name'] = $cat ? ($cat['name'] ?? '') : '';
        } else {
            $row['cat_name'] = '';
        }
        return $row;
    }

    /**
     * 格式化栏目数据
     */
    private function formatCategory($cat) {
        $row = $cat;
        // 按栏目绑定的内容模型生成链接（article/未绑定 -> 栏目别名，行为与旧版一致）
        $row['url'] = function_exists('category_url') ? category_url($cat) : list_url($cat);
        return $row;
    }

    /**
     * 替换 [field:xxx] 占位符
     * 支持字数截取：[field:title length=20]
     */
    private function replaceFields($content, $data) {
        $pattern = '/\[field:(\w+)(?:\s+length=(\d+))?\]/';
        return preg_replace_callback($pattern, function ($matches) use ($data) {
            $field = $matches[1];
            $length = isset($matches[2]) ? (int)$matches[2] : 0;
            $val = $data[$field] ?? '';

            // 详情页封面图 HTML：无封面图时同样输出预置占位图，避免空白
            if ($field === 'thumb_img' && trim((string)$val) === '') {
                $src = function_exists('default_image_url') ? default_image_url() : '/static/images/no-image.png';
                $alt = isset($data['title']) ? (string)$data['title'] : '';
                return '<img src="' . e($src) . '" alt="' . e($alt) . '">';
            }

            // 截取（仅当 length 指定且值非空时）
            if ($length > 0 && is_string($val) && $val !== '') {
                $val = function_exists('truncate') ? truncate($val, $length, '…') : mb_substr($val, 0, $length);
            }

            // 封面图占位兜底：文章未上传封面图但模板调用了封面图时，输出预置占位图
            // （放在截取之后，避免占位图 URL 被 length 截断成无效地址）
            if ($field === 'thumb' && trim((string)$val) === '') {
                $val = function_exists('default_image_url') ? default_image_url() : '/static/images/no-image.png';
            }

            // 富文本字段保留原始 HTML（模板层面已做白名单控制），其余强制转义
            $htmlFields = ['content', 'description', 'body', 'reply', 'thumb_img', 'image_img', 'children_html'];
            if (in_array($field, $htmlFields, true)) {
                // 额外兜底：清洗模板标签防止用户输入中的 {qbcms:...} 在展示时二次解析
                return strip_template_tags($val);
            }
            $safe = is_string($val) || is_numeric($val) ? e(strval($val)) : '';
            // 转义后的纯文本中仍可能含 {qbcms:...}，再清洗一次
            return strip_template_tags($safe);
        }, $content);
    }

    /**
     * 解析条件分支 {if $var}...{elseif $var2}...{else}...{/if}
     * 仅支持 $变量 形式的存在性/真值判断（拒绝非 ASCII 表达式）
     */
    private function parseIf($html, $data, $localData = []) {
        $result = '';
        $pos = 0;
        $len = strlen($html);

        while ($pos < $len) {
            $ifPos = strpos($html, '{if ', $pos);
            if ($ifPos === false) {
                $result .= substr($html, $pos);
                break;
            }

            $result .= substr($html, $pos, $ifPos - $pos);

            $varEnd = strpos($html, '}', $ifPos);
            if ($varEnd === false) {
                $result .= substr($html, $ifPos);
                break;
            }
            $varName = substr($html, $ifPos + 4, $varEnd - $ifPos - 4);

            // 找到匹配的 {/if}，支持嵌套
            $searchPos = $varEnd + 1;
            $depth = 1;
            $matchEnd = false;

            while ($searchPos < $len && $depth > 0) {
                $nextIf = strpos($html, '{if ', $searchPos);
                $nextEndIf = strpos($html, '{/if}', $searchPos);

                if ($nextEndIf === false) break;

                if ($nextIf !== false && $nextIf < $nextEndIf) {
                    $depth++;
                    $searchPos = $nextIf + 4;
                } else {
                    $depth--;
                    if ($depth === 0) {
                        $matchEnd = $nextEndIf;
                        break;
                    }
                    $searchPos = $nextEndIf + 5;
                }
            }

            if ($matchEnd === false) {
                $result .= substr($html, $ifPos);
                break;
            }

            $body = substr($html, $varEnd + 1, $matchEnd - $varEnd - 1);
            $replacement = $this->evalIfBody($varName, $body, $data, $localData);
            // 递归解析返回内容中可能残留的内层 if 标签（如嵌套 if 结构）
            $replacement = $this->parseIf($replacement, $data, $localData);
            $result .= $replacement;
            $pos = $matchEnd + 5;
        }

        return $result;
    }

    /**
     * 求值 if 块主体，处理本层的 elseif/else 分支
     *
     * 采用深度感知的 token 扫描：只有本层（depth === 0）的 {elseif}/{else} 才切分分支，
     * 内层 {if}...{/if} 整段原样保留，交给调用方的递归 parseIf() 处理。
     * 旧实现用正则盲切 {else}/{elseif}，不区分嵌套层：内层 {else} 把本层 body 从中间劈开，
     * 内层 {/if} 被归入后半段而丢弃，返回内容残留一个未闭合的 {if}，
     * 递归 parseIf() 配对失败后走 $matchEnd === false 分支原样吐出标签（嵌套解析缺陷）。
     */
    private function evalIfBody($firstExpr, $body, $data, $localData = []) {
        $chunks = [];
        $expr = $firstExpr;
        $pos = 0;
        $current = '';
        $len = strlen($body);

        // token 长度：'{if ' = 4，'{elseif ' = 8，'{else}' = 6，'{/if}' = 5
        $tokenLen = ['if' => 4, 'elseif' => 8, 'else' => 6, 'endif' => 5];

        while ($pos < $len) {
            $found = [
                'if'     => strpos($body, '{if ', $pos),
                'elseif' => strpos($body, '{elseif ', $pos),
                'else'   => strpos($body, '{else}', $pos),
                'endif'  => strpos($body, '{/if}', $pos),
            ];

            // 取位置最靠前的 token
            $nearest = false;
            $type = '';
            foreach ($found as $name => $at) {
                if ($at !== false && ($nearest === false || $at < $nearest)) {
                    $nearest = $at;
                    $type = $name;
                }
            }

            if ($nearest === false) {
                $current .= substr($body, $pos);
                break;
            }

            if ($type === 'if') {
                // 内层 if：连同其配对 {/if} 整段保留，移交递归 parseIf() 处理
                $depth = 1;
                $scan = $nearest + $tokenLen['if'];
                while ($scan < $len && $depth > 0) {
                    $innerIf = strpos($body, '{if ', $scan);
                    $innerEndIf = strpos($body, '{/if}', $scan);
                    if ($innerEndIf === false) {
                        break; // 内层未闭合：原样保留（容错，不吞文本）
                    }
                    if ($innerIf !== false && $innerIf < $innerEndIf) {
                        $depth++;
                        $scan = $innerIf + $tokenLen['if'];
                    } else {
                        $depth--;
                        $scan = $innerEndIf + $tokenLen['endif'];
                    }
                }
                if ($depth > 0) {
                    $current .= substr($body, $pos);
                    break;
                }
                $current .= substr($body, $pos, $scan - $pos);
                $pos = $scan;
                continue;
            }

            if ($type === 'endif') {
                // 多余的 {/if}（本层已由调用方 parseIf 配对）：原样保留
                $current .= substr($body, $pos, $nearest + $tokenLen['endif'] - $pos);
                $pos = $nearest + $tokenLen['endif'];
                continue;
            }

            if ($type === 'elseif') {
                // 仅识别「{elseif $var}」形式；其它写法视为普通文本（与旧行为一致）
                if (!preg_match('/^\{elseif \$[A-Za-z_][A-Za-z0-9_]*\}/', substr($body, $nearest), $m)) {
                    $current .= substr($body, $pos, $nearest + $tokenLen['elseif'] - $pos);
                    $pos = $nearest + $tokenLen['elseif'];
                    continue;
                }
                $current .= substr($body, $pos, $nearest - $pos);
                $chunks[] = ['expr' => $expr, 'content' => $current];
                $expr = substr($m[0], 8, -1); // 取出 $var 部分
                $current = '';
                $pos = $nearest + strlen($m[0]);
                continue;
            }

            // 本层 {else}：切分本层分支
            $current .= substr($body, $pos, $nearest - $pos);
            $chunks[] = ['expr' => $expr, 'content' => $current];
            $expr = null; // else 分支
            $current = '';
            $pos = $nearest + $tokenLen['else'];
        }

        if ($current !== '') {
            $chunks[] = ['expr' => $expr, 'content' => $current];
        }

        foreach ($chunks as $chunk) {
            if ($chunk['expr'] === null) {
                return $chunk['content']; // else 分支
            }
            if ($this->evalVarExpr($chunk['expr'], $data, $localData)) {
                return $chunk['content'];
            }
        }
        return '';
    }

    /**
     * 求值 $var 表达式（存在且为真）
     */
    private function evalVarExpr($expr, $data, $localData = []) {
        if (!preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)$/', $expr, $m)) {
            return false;
        }
        $key = $m[1];
        $val = $localData[$key] ?? $data[$key] ?? null;
        return !empty($val);
    }

    /**
     * 解析循环 {foreach $list as $item}...{/foreach}
     * 支持 [field:name]、[field:_n]（序号，从 1 开始）；空数组/非数组不输出
     */
    private function parseForeach($html, $data) {
        $pattern = '/\{foreach \$([A-Za-z_][A-Za-z0-9_]*) as \$([A-Za-z_][A-Za-z0-9_]*)\}(.*?)\{\/foreach\}/s';

        while (preg_match($pattern, $html)) {
            $html = preg_replace_callback($pattern, function ($matches) use ($data) {
                $listKey = $matches[1];
                $list = $data[$listKey] ?? [];
                if (!is_array($list) || empty($list)) {
                    return '';
                }
                $out = '';
                $i = 1;
                foreach ($list as $item) {
                    if (!is_array($item) && !is_object($item)) {
                        $item = ['value' => $item];
                    }
                    $item = (array)$item;
                    $item['_n'] = $i;
                    $body = $this->replaceFields($matches[3], $item);
                    $body = $this->parseIf($body, $data, $item);
                    $out .= $body;
                    $i++;
                }
                return $out;
            }, $html);
        }
        return $html;
    }

    /**
     * 解析站点变量 {qbcms:site_xxx}
     * - site_name/site_keywords/site_description 按内容页优先级回退
     *   （article -> topic -> page -> category），非内容页输出站点配置
     * - site_name_global/site_keywords_global/site_description_global 恒为站点配置
     */
    private function parseSiteVars($html) {
        $configs = site_config();
        list($seoTitle, $seoKeywords, $seoDesc) = $this->resolveSeoFields();

        $map = [
            'site_name'        => $seoTitle !== '' ? $seoTitle : ($configs['site_name'] ?? ''),
            'site_keywords'    => $seoKeywords !== '' ? $seoKeywords : ($configs['site_keywords'] ?? ''),
            'site_description' => $seoDesc !== '' ? $seoDesc : ($configs['site_description'] ?? ''),
            'site_name_global'        => $configs['site_name'] ?? '',
            'site_keywords_global'    => $configs['site_keywords'] ?? '',
            'site_description_global' => $configs['site_description'] ?? '',
            // 未设置 logo 时用内置兜底图，避免新装站点首页输出 <img src=""> 破图
            'site_logo'               => trim((string)($configs['site_logo'] ?? '')) !== ''
                ? (string)$configs['site_logo']
                : (function_exists('logo_fallback_url') ? logo_fallback_url() : '/static/images/logo-default.png'),
            'site_stats_code'         => $configs['site_stats_code'] ?? '',
            'site_email'              => $configs['site_email'] ?? '',
            'site_qq'                 => $configs['site_qq'] ?? '',
            'site_wechat'             => $configs['site_wechat'] ?? '',
            'page_url'                => base_url() . ($_SERVER['REQUEST_URI'] ?? '/'),
            'contact_phone'           => $configs['contact_phone'] ?? '',
            'contact_address'         => $configs['contact_address'] ?? '',
            'contact_wechat_qrcode'   => $configs['contact_wechat_qrcode'] ?? '',
            'guestbook_name'        => $configs['guestbook_seo_title'] ?? '留言板',
            // 主题里硬编码的留言入口：已有启用的「留言」栏目时不输出，避免与栏目树重复
            'guestbook_nav'         => $this->guestbookNavHtml($configs),
            'search_url'            => function_exists('url') ? url('Search') : '/search/',
            'link_apply_url'        => function_exists('url') ? url('Link', 'apply') : '/link/apply/',
            'topic_list_url'        => function_exists('topic_list_url') ? topic_list_url() : '/topic/',
            'tag_cloud_url'         => function_exists('tag_cloud_url') ? tag_cloud_url() : '/tag/',
            'guestbook_url'         => function_exists('guestbook_url') ? guestbook_url() : '/guestbook.html',
            'guestbook_keywords'    => $configs['guestbook_seo_keywords'] ?? '',
            'guestbook_description' => $configs['guestbook_seo_description'] ?? '',
            'guestbook_image'       => $configs['guestbook_image'] ?? '',
        ];

        $pattern = '/\{qbcms:(site_\w+|guestbook_\w+|contact_\w+|page_url|search_url|link_apply_url|topic_list_url|tag_cloud_url)\}/';
        return preg_replace_callback($pattern, function ($matches) use ($configs, $map) {
            $key = $matches[1];
            if (isset($map[$key])) {
                return $map[$key];
            }
            return $configs[$key] ?? '';
        }, $html);
    }

    /**
     * 主题内置留言入口 HTML：当站点已有启用的「留言」模型栏目时返回空串（由栏目树接管）
     * @param array $configs 站点配置
     * @return string
     */
    private function guestbookNavHtml($configs) {
        try {
            $db = Database::getInstance();
            $sql = "SELECT COUNT(*) FROM " . DB_PREFIX . "categories WHERE model = 'guestbook' AND status = 1";
            try {
                $n = (int)$db->fetchColumn($sql . " AND (is_visible IS NULL OR is_visible = 1)");
            } catch (\PDOException $e) {
                $n = (int)$db->fetchColumn($sql);
            }
            if ($n > 0) {
                return '';
            }
        } catch (\Throwable $e) {
        }
        $name = (string)($configs['guestbook_seo_title'] ?? '留言板');
        $gbUrl = function_exists('guestbook_url') ? guestbook_url() : '/guestbook.html';
        return '<li><a href="' . $gbUrl . '">' . e($name) . '</a></li>';
    }

    /**
     * SEO 回退字段解析
     * 按 article -> topic -> page -> category 顺序取内容字段，
     * title 优先取 seo_title（后台自定义 SEO 标题），其次取默认标题；
     * 无内容数据时尝试留言板页面级 SEO 设置
     * @return array [title, keywords, description]
     */
    private function resolveSeoFields() {
        $data = $this->currentData;
        $configs = site_config();

        $title = '';
        $keywords = '';
        $desc = '';

        $maps = [
            'article'  => ['title' => ['seo_title', 'title'], 'keywords' => 'keywords', 'description' => 'description'],
            'topic'    => ['title' => ['seo_title', 'title'], 'keywords' => 'keywords', 'description' => 'description'],
            'page'     => ['title' => ['seo_title', 'name'],  'keywords' => 'keywords', 'description' => 'description'],
            'category' => ['title' => ['seo_title', 'name'],  'keywords' => 'keywords', 'description' => 'description'],
        ];

        foreach ($maps as $type => $map) {
            if (!empty($data[$type]) && is_array($data[$type])) {
                $d = $data[$type];
                foreach ((array)$map['title'] as $titleKey) {
                    if (!empty($d[$titleKey])) {
                        $title = trim($d[$titleKey]);
                        break;
                    }
                }
                if (!empty($d[$map['keywords']])) {
                    $keywords = trim($d[$map['keywords']]);
                }
                if (!empty($d[$map['description']])) {
                    $desc = trim($d[$map['description']]);
                }
                break;
            }
        }

        // 非内容页：留言板页面级 SEO 设置
        if ($title === '' && !empty($data['guestbookSettings']) && is_array($data['guestbookSettings'])) {
            $g = $data['guestbookSettings'];
            if (!empty($g['guestbook_seo_title'])) {
                $title = trim($g['guestbook_seo_title']);
            }
            if (!empty($g['guestbook_seo_keywords'])) {
                $keywords = trim($g['guestbook_seo_keywords']);
            }
            if (!empty($g['guestbook_seo_description'])) {
                $desc = trim($g['guestbook_seo_description']);
            }
        }

        // 与站点配置同值时回退为空，便于上层语义一致
        if ($title === ($configs['site_name'] ?? '')) {
            $title = '';
        }

        // Title 长度控制（SEO 建议 60 字符内）
        if ($title !== '' && function_exists('mb_strlen') && mb_strlen($title) > 60) {
            $title = mb_substr($title, 0, 60) . '…';
        }
        return [$title, $keywords, $desc];
    }

    /**
     * 解析传递的变量 {var:xxx} 或 {var:array.field}
     * 支持点号访问数组元素，如 {var:article.title}
     * {raw:xxx} 为不转义原样输出（用于控制器预渲染的 HTML 片段）
     */
    private function parseVars($html, $data) {
        // 先处理 {raw:xxx}（不转义原样输出）
        $html = preg_replace_callback('/\{raw:(\w+)(?:\.(\w+))?\}/', function ($matches) use ($data) {
            $key = $matches[1];
            // 特殊处理：分页（由 arclist page="true" 生成）
            if ($key === 'pagination' && !empty($this->paginationHtml)) {
                return $this->paginationHtml;
            }
            if (!isset($data[$key])) return '';
            $value = $data[$key];
            if (isset($matches[2]) && is_array($value)) {
                return isset($value[$matches[2]]) ? $value[$matches[2]] : '';
            }
            return is_string($value) ? $value : (is_scalar($value) ? strval($value) : '');
        }, $html);

        $pattern = '/\{var:(\w+)(?:\.(\w+))?\}/';
        return preg_replace_callback($pattern, function ($matches) use ($data) {
            $key = $matches[1];

            // 特殊处理：分页（由 arclist page="true" 生成）
            if ($key === 'pagination' && !empty($this->paginationHtml)) {
                return $this->paginationHtml;
            }

            if (!isset($data[$key])) return '';

            $value = $data[$key];

            // 点号访问：{var:article.title}
            if (isset($matches[2]) && is_array($value)) {
                return e(isset($value[$matches[2]]) ? $value[$matches[2]] : '');
            }

            // 简单变量：{var:xxx}
            // H2 修复：默认转义，需要原样输出的字段使用 {raw:xxx}
            return e(is_string($value) ? $value : (is_scalar($value) ? strval($value) : ''));
        }, $html);
    }

    /**
     * 渲染顶部会员链接片段（member_links.html）
     * 数据：is_logged_in / display_name / dashboard_url / profile_url /
     *       logout_url / register_url / login_url
     */
    public function renderMemberLinks() {
        $member = function_exists('member_current') ? member_current() : null;
        $isLogged = !empty($member);
        $isStatic = !empty($this->currentData['is_static']) || !empty($_GET['_static_generate']);

        // 会员注册/登录开关
        $registerEnabled = (site_config('member_register', '1') === '1');
        $loginEnabled    = (site_config('member_login', '1') === '1');

        return $this->renderTemplateFragment('member/links', [
            'is_logged_in'  => $isLogged,
            'is_static'     => $isStatic ? '1' : '0',
            'display_name'  => $isLogged ? ($member['display_name'] ?? $member['username'] ?? '会员') : '',
            'dashboard_url' => member_url('dashboard'),
            'profile_url'   => member_url('profile'),
            'logout_url'    => member_url('logout'),
            'register_url'  => $registerEnabled ? member_url('register') : '',
            'login_url'     => $loginEnabled    ? member_url('login')    : '',
        ]);
    }

    /**
     * 渲染顶部搜索表单片段（nav_search.html）
     * 数据：article_option / author_option / comment_option
     * 按后台 search_article/search_author/search_comment 配置生成 option
     */
    public function renderNavSearchForm() {
        $cfg = site_config();
        $opt = function ($scope, $label) use ($cfg) {
            $key = 'search_' . $scope;
            return ($cfg[$key] ?? '0') === '1'
                ? '<option value="' . $scope . '">' . $label . '</option>'
                : '';
        };

        return $this->renderTemplateFragment('nav_search', [
            'article_option'  => $opt('article', '搜文章'),
            'author_option'   => $opt('author', '搜作者'),
            'comment_option'  => $opt('comment', '搜评论'),
            'guestbook_option'=> $opt('guestbook', '搜留言'),
        ]);
    }

    /**
     * 渲染模板片段（公共片段专用）
     * 处理顺序：条件分支 -> 站点变量 -> 变量替换（不解析块标签）
     */
    public function renderTemplateFragment($name, $data = []) {
        $file = $this->templateDir . '/' . $this->templateName . '/' . $name . '.html';
        // 会员公共模板目录（member/ 前缀 → static/member/，与 render() 查找链一致）
        if (!file_exists($file) && strpos($name, 'member/') === 0 && defined('MEMBER_TEMPLATE_PATH')) {
            $file = MEMBER_TEMPLATE_PATH . '/' . substr($name, strlen('member/')) . '.html';
        }
        if (!file_exists($file)) {
            $file = $this->templateDir . '/default/' . $name . '.html';
        }
        if (!file_exists($file)) {
            return '';
        }

        $html = file_get_contents($file);
        $html = $this->parseIf($html, $data);
        $html = $this->parseForeach($html, $data);
        $html = $this->parseSiteVars($html);
        $html = $this->parseVars($html, $data);
        return $html;
    }

    /**
     * 读取模板缓存
     */
    private function readCache($key) {
        $file = CACHE_PATH . '/tpl/' . $key . '.html';
        if (file_exists($file)) {
            return file_get_contents($file);
        }
        return false;
    }

    /**
     * 写入模板缓存
     */
    private function cacheOutput($key, $html) {
        $dir = CACHE_PATH . '/tpl';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        @file_put_contents($dir . '/' . $key . '.html', $html);
    }

    /**
     * 缓存键附加登录态后缀，避免登录/游客共享缓存
     */
    private function cacheUserSuffix() {
        if (function_exists('member_current')) {
            $member = member_current();
            if (!empty($member['id'])) {
                return '_u' . (int)$member['id'];
            }
        }
        return '';
    }

    /**
     * 扫描模板目录（含子目录），获取可用模板列表
     */
    public function getTemplates() {
        $templates = [];
        $dir = $this->templateDir . '/' . $this->templateName;
        if (is_dir($dir)) {
            foreach (\scan_template_files($dir) as $name) {
                $templates[$name] = $name;
            }
        }
        $defaultDir = $this->templateDir . '/default';
        if (is_dir($defaultDir)) {
            foreach (\scan_template_files($defaultDir) as $name) {
                if (!isset($templates[$name])) {
                    $templates[$name] = $name;
                }
            }
        }
        return $templates;
    }

    /**
     * 渲染轮播预览 HTML（供后台 AJAX 预览接口调用）
     * @param array $slider 轮播数据（含 items）
     * @return string
     */
    public static function renderSlider($slider) {
        if (empty($slider) || empty($slider['items'])) {
            return '<p style="text-align:center;color:#999;">暂无轮播数据</p>';
        }

        $width  = (int)($slider['width'] ?? 0);
        $height = (int)($slider['height'] ?? 400);
        $effect = in_array($slider['effect'] ?? '', ['slide', 'fade', 'cube', 'coverflow', 'flip']) ? ($slider['effect'] ?? 'slide') : 'slide';
        $autoplay = !empty($slider['autoplay']);

        $containerStyle = '';
        if ($width > 0) {
            $containerStyle .= "width:{$width}px;";
        } else {
            $containerStyle .= 'width:100%;';
        }
        if ($height > 0) {
            $containerStyle .= "height:{$height}px;";
        }

        $slides = '';
        foreach ($slider['items'] as $item) {
            $image = $item['image'] ?? '';
            $title = $item['title'] ?? '';
            $link  = $item['link'] ?? '';
            $slideContent = '';
            if ($image !== '') {
                $slideContent .= '<img src="' . e($image) . '" alt="' . e($title) . '" style="width:100%;height:100%;object-fit:cover;">';
            }
            if ($title !== '') {
                $slideContent .= '<div style="position:absolute;bottom:0;left:0;right:0;padding:12px 16px;background:linear-gradient(transparent,rgba(0,0,0,.6));color:#fff;font-size:14px;">' . e($title) . '</div>';
            }
            if ($link !== '' && $slideContent !== '') {
                $slideContent = '<a href="' . e($link) . '" target="_blank" style="display:block;position:relative;width:100%;height:100%;text-decoration:none;">' . $slideContent . '</a>';
            }
            if ($slideContent === '') {
                $slideContent = '<div style="display:flex;align-items:center;justify-content:center;height:100%;color:#999;">无内容</div>';
            }
            $slides .= '<div class="swiper-slide" style="position:relative;overflow:hidden;">' . $slideContent . '</div>';
        }

        $autoplayAttr = $autoplay ? ' data-autoplay="true"' : '';
        $effectAttr   = ' data-effect="' . $effect . '"';

        $html = '<div class="swiper" style="' . $containerStyle . '"' . $autoplayAttr . $effectAttr . '>'
              .   '<div class="swiper-wrapper">' . $slides . '</div>'
              .   '<div class="swiper-pagination"></div>'
              .   '<div class="swiper-button-next"></div>'
              .   '<div class="swiper-button-prev"></div>'
              . '</div>';

        return $html;
    }

    /**
     * 渲染 404 页面并退出
     */
    public function show404() {
        http_response_code(404);
        // 动态读取当前站点配置的模板主题（而非默认主题）
        $this->templateName = site_config('template', DEFAULT_TEMPLATE);
        $file = $this->templateDir . '/' . $this->templateName . '/404.html';
        if (file_exists($file)) {
            echo $this->render('404', []);
        } else {
            echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>404 - 页面未找到</title><style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;background:#f5f7fa;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}.box{background:#fff;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,.06);padding:48px;text-align:center;max-width:400px}.code{font-size:80px;font-weight:700;color:#4A6CF7;line-height:1;margin-bottom:16px}h1{font-size:22px;color:#333;margin:0 0 12px}p{color:#888;font-size:15px;margin:0 0 24px}a{display:inline-block;padding:12px 28px;background:#4A6CF7;color:#fff;text-decoration:none;border-radius:6px;font-size:15px}</style></head><body><div class="box"><div class="code">404</div><h1>抱歉，页面未找到</h1><p>您访问的页面可能已经删除、更名或暂时不可用。</p><a href="/">返回首页</a></div></body></html>';
        }
        exit;
    }
}