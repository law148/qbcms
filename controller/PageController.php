<?php
namespace controller;

use qbcms\Core\Controller;

/**
 * 前台单页控制器
 * URL: /page/alias.html（别名寻址，兼容旧地址 /page/alias/）
 *      /page/{id}.html（数字 ID 寻址，等价访问）
 *      /index.php?c=Page&a=show&alias=xxx 或 &id=N (回退)
 */
class PageController extends Controller
{
    /**
     * 栏目层传入的模板覆盖
     * 由 ListController 在「单页模型栏目已绑定单页」分派时设置，
     * 使 /{栏目别名}/ 渲染时优先使用栏目模板，其次才是单页自身模板。
     * @var string|null
     */
    public static $templateOverride = null;

    /**
     * 单页详情页（支持别名与数字 ID 两种寻址）
     */
    public function show() {
        $alias = input('alias', '', 'get');
        $id    = (int)input('id', 0, 'get');

        if (empty($alias) && $id <= 0) {
            redirect('/');
        }

        $pageModel = $this->model('Page');

        $page = null;

        // 优先按别名查找
        if ($alias !== '') {
            $page = $pageModel->findByAlias($alias);
            // 伪静态直接注入 alias 时（如 /page/1.html -> alias=1），纯数字按 ID 处理
            if (!$page && ctype_digit((string)$alias)) {
                $id = (int)$alias;
            }
        }

        // 未命中或按 ID 访问时，回退按 ID 查找
        if (!$page && $id > 0) {
            $page = $pageModel->findById($id);
        }

        if (!$page || $page['status'] != 1) {
            $this->show404();
        }

        $catModel = $this->model('Category');
        $navCats = $catModel->getChildren(0);

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>' . e($page['name']) . '</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => $page['name'], 'url' => page_url($page['id'], $page)],
        ];

        // 确定模板（保留子目录相对路径，仅去除 .html 后缀）
        // 栏目别名入口传入的栏目模板优先于单页自身模板
        if (self::$templateOverride !== null && self::$templateOverride !== '') {
            $template = preg_replace('/\.html$/i', '', (string)self::$templateOverride);
        } else {
            $template = !empty($page['template']) ? preg_replace('/\.html$/i', '', $page['template']) : 'about';
        }

        $this->display($template, [
            'page' => $page,
            'breadcrumb' => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }
}
