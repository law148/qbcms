<?php
/**
 * 相册单图浏览入口控制器（相册插件前台部分）
 *
 * qbcms 核心 Router 对 /photo-{id}.html 的通用格式统一映射为 Photo@index，
 * 因此单图浏览需要独立的控制器类名承载入口；实际逻辑复用 AlbumController::photo()。
 * URL：
 *   /photo-{id}.html 或 index.php?c=Photo&a=index&id={id}
 */
namespace controller;

class PhotoController extends AlbumController
{
    /**
     * 单图浏览入口（继承 photo() 逻辑）
     */
    public function index() {
        $this->photo();
    }
}