<?php
namespace controller;

use qbcms\Core\Controller;

/**
 * 前台首页控制器
 */
class HomeController extends Controller
{
    public function index() {
        // 获取导航栏目
        $catModel = $this->model('Category');
        $navCats = $catModel->getChildren(0);

        $this->display('index', [
            'navCats' => $navCats,
            'breadcrumb_schema' => '',
        ]);
    }
}
