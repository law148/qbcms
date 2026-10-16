<?php
namespace controller;

use qbcms\Core\Controller;

/**
 * 前台单页控制器
 * URL: /page/alias/ (单页详情)
 *      /index.php?c=Page&a=show&alias=xxx (回退)
 */
class PageController extends Controller
{
    /**
     * 单页详情页
     */
    public function show() {
        $alias = input('alias', '', 'get');

        if (empty($alias)) {
            redirect('/');
        }

        $pageModel = $this->model('Page');
        $page = $pageModel->findByAlias($alias);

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
        $template = !empty($page['template']) ? preg_replace('/\.html$/i', '', $page['template']) : 'about';

        $this->display($template, [
            'page' => $page,
            'breadcrumb' => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }
}
