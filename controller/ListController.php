<?php
namespace controller;

use qbcms\Core\Controller;

/**
 * 前台列表页控制器
 * URL: /list-1.html 或 index.php?c=List&a=index&id=1
 */
class ListController extends Controller
{
    public function index() {
        $id = (int)input('id', 0, 'get');
        $alias = input('alias', '', 'get');

        $catModel = $this->model('Category');

        // 优先用别名查找
        if ($id <= 0 && !empty($alias)) {
            $cat = $catModel->find('alias = ? AND status = 1', [$alias]);
            if ($cat) {
                $id = (int)$cat['id'];
            }
        }

        if ($id <= 0) {
            redirect(url('Home'));
        }

        $category = $catModel->findById($id);

        if (!$category) {
            $this->show404();
        }

        // 获取面包屑（HTML + JSON-LD）
        $breadcrumb = $catModel->getBreadcrumb($id);
        $breadcrumbHtml = '<a href="/">首页</a> &raquo; ';
        $schemaItems = [['name' => '首页', 'url' => '/']];
        foreach ($breadcrumb as $cat) {
            $breadcrumbHtml .= '<a href="' . list_url($cat['id']) . '">' . e($cat['name']) . '</a>';
            $schemaItems[] = ['name' => $cat['name'], 'url' => list_url($cat['id'])];
            if ($cat['id'] != $id) {
                $breadcrumbHtml .= ' &raquo; ';
            }
        }

        // 获取导航栏目
        $navCats = $catModel->getChildren(0);

        // 确定模板
        $template = !empty($category['template']) ? $category['template'] : 'list';

        $this->display($template, [
            'category'            => $category,
            'breadcrumb'          => $breadcrumbHtml,
            'breadcrumb_schema'   => breadcrumb_schema($schemaItems),
            'navCats'             => $navCats,
        ]);
    }
}
