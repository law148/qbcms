<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\View;

/**
 * 轮播图管理控制器
 */
class SliderController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 轮播列表
     */
    public function index() {
        $sliderModel = $this->model('Slider');

        $page = (int)input('page', 1, 'get');
        $keyword = input('keyword', '', 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('slider'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('slider');
        }

        $result = $sliderModel->getList($page, $pageSize, $keyword);

        $this->adminDisplay('slider_index', [
            'list'       => $result['list'],
            'total'      => $result['total'],
            'totalPages' => $result['totalPages'],
            'page'       => $result['page'],
            'pageSize'   => $result['pageSize'],
            'keyword'    => $keyword,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 添加/编辑表单
     */
    public function create() {
        $this->form(0);
    }

    public function edit() {
        $id = (int)input('id', 0, 'get');
        $this->form($id);
    }

    private function form($id) {
        $sliderModel = $this->model('Slider');
        $catModel = $this->model('Category');

        $slider = $id > 0 ? $sliderModel->findById($id) : [];
        $categories = $catModel->getChildren(0, false);

        // 如果是文章轮播，加载栏目树
        $catTree = [];
        foreach ($categories as $cat) {
            $catTree[] = $cat;
            $children = $catModel->getChildren($cat['id'], false);
            foreach ($children as $child) {
                $child['name'] = '　└ ' . $child['name'];
                $catTree[] = $child;
            }
        }

        // 当前子项（独立轮播）
        $items = [];
        if ($id > 0 && ($slider['type'] ?? 'custom') === 'custom') {
            $items = $sliderModel->getItems($id);
        }

        $this->adminDisplay('slider_form', [
            'slider'     => $slider,
            'items'      => $items,
            'categories' => $catTree,
            'isEdit'     => $id > 0,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 保存轮播配置
     */
    public function save() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Slider'));
        }

        $id = (int)input('id', 0, 'post');
        $data = [
            'name'     => input('name', '', 'post'),
            'type'     => input('type', 'custom', 'post'),
            'width'    => (int)input('width', 0, 'post'),
            'height'   => (int)input('height', 400, 'post'),
            'num'      => (int)input('num', 5, 'post'),
            'status'   => (int)input('status', 1, 'post'),
            'effect'   => input('effect', 'slide', 'post'),
            'autoplay' => (int)input('autoplay', 1, 'post'),
        ];

        // 文章轮播配置
        if ($data['type'] === 'article') {
            $data['cids']   = input('cids', [], 'post');
            $data['filter'] = input('filter', 'all', 'post');
            $data['order']  = input('order', 'time', 'post');
        }

        $sliderModel = $this->model('Slider');
        $sliderModel->saveSlider($data, $id);

        // 保存独立轮播子项
        if ($data['type'] === 'custom') {
            $items = input('items', [], 'post');
            if ($id > 0) {
                $sliderModel->saveItems($id, $items);
            }
        }

        // 清除缓存（同时清除 name 和 id 两种缓存键）
        $this->clearSliderCache($data['name'], $id);

        redirect(admin_url('Slider', 'index', ['saved' => 1]));
    }

    /**
     * 删除轮播
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Slider'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id > 0) {
            $sliderModel = $this->model('Slider');
            $slider = $sliderModel->findById($id);
            if ($slider) {
                $this->clearSliderCache($slider['name']);
                $sliderModel->deleteSlider($id);
            }
        }
        redirect(admin_url('Slider', 'index', ['deleted' => 1]));
    }

    /**
     * AJAX 预览接口
     */
    public function preview() {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            json_output(['success' => false, 'message' => '参数错误']);
        }

        $sliderModel = $this->model('Slider');
        $slider = $sliderModel->findById($id);
        if (!$slider) {
            json_output(['success' => false, 'message' => '轮播不存在']);
        }

        // 获取渲染数据
        $publicSlider = $sliderModel->getPublicSlider($slider['name']);
        if (!$publicSlider || empty($publicSlider['items'])) {
            json_output(['success' => false, 'message' => '暂无数据']);
        }

        $html = \qbcms\Core\View::renderSlider($publicSlider);

        json_output(['success' => true, 'html' => $html, 'width' => $slider['width'], 'height' => $slider['height']]);
    }

    /**
     * 清除轮播缓存（同时清除 name 和 id 两种缓存键）
     */
    private function clearSliderCache($name, $id = 0) {
        $files = [
            CACHE_PATH . '/slider/' . md5($name) . '.json',
        ];
        if ($id > 0) {
            $files[] = CACHE_PATH . '/slider/id_' . $id . '.json';
        }
        foreach ($files as $f) {
            if (file_exists($f)) {
                @unlink($f);
            }
        }
    }
}
