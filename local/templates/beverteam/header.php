<?php if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

use Bitrix\Main\Page\Asset;
use Bitrix\Main\Page\AssetLocation;
use Bitrix\Main\Web\Json;

/** @global CMain $APPLICATION */
$co = bt_contacts();
$asset = Asset::getInstance();
// данные для ui.js — до подключения скриптов
$asset->addString('<script>window.BT_DATA=' . Json::encode(bt_catalog_data()) . ';window.BT_CATS=' . Json::encode(bt_mega_cats()) . ';window.BT_SUMDISC=' . Json::encode(bt_sum_discounts()) . ';window.BT_BASKET=' . Json::encode(bt_basket_state()) . ';window.BT_POSTS=' . Json::encode(bt_posts()) . ';window.BT_SRCH=' . Json::encode(bt_search_cfg()) . bt_map_js() . ';window.BT_PAGES=' . Json::encode(bt_search_pages())
    . ';window.BT_UTP=' . Json::encode(array_map(fn($u) => [$u['icon'], $u['name'], $u['text']], bt_list('main_utp_items'))) . ';window.BT_USER=' . Json::encode(bt_user_js()) . ';window.BT_IDP=' . Json::encode(bt_idp()) . ';window.BT_SID=' . Json::encode(bitrix_sessid())
    . ';window.BT_YMAPS_KEY=' . Json::encode(\Bitrix\Main\Config\Option::get('fileman', 'yandex_map_api_key', ''))
    . ';window.BT_YGEO_KEY=' . Json::encode(\Bitrix\Main\Config\Option::get('bt', 'ymaps_geo_key', ''))
    . (isset($_GET['auth_service_error']) ? ';window.BT_AUTH_ERR=' . Json::encode(bt_idp_error()) : '') . ';</script>', false, AssetLocation::AFTER_CSS);
$asset->addCss(SITE_TEMPLATE_PATH . '/vendor/swiper-bundle.min.css');
$asset->addCss(SITE_TEMPLATE_PATH . '/css/ui.css');
$asset->addJs(SITE_TEMPLATE_PATH . '/vendor/swiper-bundle.min.js');
$asset->addJs(SITE_TEMPLATE_PATH . '/js/ui.js');

$msgr = function (string $cls = '') {
    $html = '';
    foreach (bt_messengers() as [, $name, $href, $svg]) {
        $html .= '<a href="' . htmlspecialcharsbx($href) . '" title="' . htmlspecialcharsbx($name) . '" aria-label="' . htmlspecialcharsbx($name) . '" rel="nofollow noopener" target="_blank">' . $svg . '</a>';
    }
    return '<div class="msgr ' . $cls . '">' . $html . '</div>';
};
$logo = '<img src="' . SITE_TEMPLATE_PATH . '/brand/logo-bevertim-white.svg" width="162" height="34" alt="Бэвертим">' . bt_logo_hat();
$home = $APPLICATION->GetCurPage(false) === '/';
?><!DOCTYPE html>
<html lang="ru" prefix="og: https://ogp.me/ns# product: https://ogp.me/ns/product#">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="theme-color" content="#0E0E0C">
<title><?php $APPLICATION->ShowTitle() ?></title>
<link rel="preload" href="<?= SITE_TEMPLATE_PATH ?>/fonts/Unbounded-3959e2.woff2" as="font" type="font/woff2" crossorigin><link rel="preload" href="<?= SITE_TEMPLATE_PATH ?>/fonts/Manrope-e5e254.woff2" as="font" type="font/woff2" crossorigin>
<link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" href="/favicon.svg" type="image/svg+xml"><link rel="apple-touch-icon" href="<?= SITE_TEMPLATE_PATH ?>/brand/apple-touch-icon.png"><link rel="manifest" href="<?= SITE_TEMPLATE_PATH ?>/brand/site.webmanifest">
<meta name="yandex-verification" content="36480871fc540413">
<meta name="yandex-verification" content="3fc98f4356c041a5">
<?php $APPLICATION->AddBufferContent('bt_og') ?><?= bt_org_ld() ?>
<?php $APPLICATION->ShowHead() ?>
<?= bt_metrika() ?>
</head>
<body>
<?php $APPLICATION->ShowPanel() ?>
<div id="app">
<header class="hdr" id="hdr">
  <div class="wrap hdr__top">
    <button class="burger" id="burger" aria-label="Меню" aria-expanded="false" aria-controls="drawer"><?= bt_icon('burger') . bt_icon('close') ?></button>
    <?php if ($home): ?><span class="brand" title="Чай и кофе для дома и бизнеса BEVERTEAM"><?= $logo ?></span><?php else: ?><a class="brand" href="/" title="Чай и кофе для дома и бизнеса BEVERTEAM" aria-label="Чай и кофе для дома и бизнеса BEVERTEAM — на главную"><?= $logo ?></a><?php endif ?>
    <button class="catbtn" id="catbtn" aria-expanded="false" aria-controls="mega"><span class="catbtn__i"><?= bt_icon('cat') . bt_icon('close') ?></span><span class="lbl">Каталог</span></button>
    <div class="hdr__msgr"><?= $msgr() ?><a class="hdr__tel" href="<?= $co['phone1_href'] ?? '' ?>"><?= $co['phone1'] ?? '' ?></a><button class="hdr__telmore" type="button" aria-label="Все телефоны" aria-expanded="false" aria-controls="telpop"></button></div>
    <div class="hdr__acts">
      <button class="hact" id="srchBtn" aria-label="Поиск по сайту" aria-haspopup="dialog"><?= bt_icon('search') ?><span>Поиск</span></button>
      <button class="hact hact--tel" type="button" aria-label="Позвонить или написать" aria-expanded="false" aria-controls="telpop"><?= bt_icon('phone') ?><span>Связаться</span></button>
      <a class="hact hact--m" href="/personal/"><?= bt_icon('user') ?><span>Кабинет</span></a>
      <a class="hact hact--m" href="/personal/favorites/"><?= bt_icon('heart') ?><span>Избранное</span></a>
      <a class="hact hact--cmp hact--m" href="/catalog/compare/" aria-label="Сравнение товаров"><?= bt_icon('compare') ?><span class="cnt" hidden>0</span><span>Сравнение</span></a>
      <a class="hact" href="/personal/cart/" aria-label="Корзина"><?= bt_icon('cart') ?><span class="cnt" hidden>0</span><span>Корзина</span></a>
    </div>
  </div>
  <div class="telpop" id="telpop" hidden>
    <?php foreach (['phone1', 'phone3', 'phone2'] as $i => $k): if (!empty($co[$k])): ?>
    <div class="telpop__row"><?php if (!empty($co[$k . '_label'])): ?><span class="telpop__lbl"><?= htmlspecialcharsbx($co[$k . '_label']) ?></span><?php endif ?><a class="telpop__tel<?= $i ? '2' : '' ?>" href="<?= $co[$k . '_href'] ?>"><?= $co[$k] ?></a></div>
    <?php endif; endforeach ?>
    <span class="telpop__h"><?= $co['hours'] ?? '' ?></span>
    <?= $msgr('msgr--lg') ?>
    <a class="btn btn--block" href="/kontakty/#form" data-lead="Оставить заявку">Заказать звонок</a>
  </div>
  <div class="wrap hdr__nav">
    <?php $APPLICATION->IncludeComponent('bitrix:menu', 'bt_top', [
        'ROOT_MENU_TYPE' => 'top', 'MAX_LEVEL' => 1, 'USE_EXT' => 'Y',
        'MENU_CACHE_TYPE' => 'A', 'MENU_CACHE_TIME' => 3600, 'MENU_CACHE_USE_GROUPS' => 'N', 'DELAY' => 'N', 'ALLOW_MULTI_SELECT' => 'N',
    ], false, ['HIDE_ICONS' => 'Y']) ?>
    <span class="r"><b><?= $co['city'] ?? '' ?></b>, <?= $co['street'] ?? '' ?> · <?= $co['hours'] ?? '' ?></span>
  </div>
  <div class="mega" id="mega"><div class="wrap mega__in">
    <div class="mega__cats" id="megaCats"></div>
    <div class="mega__panel" id="megaPanel"></div>
  </div></div>
</header>
<div class="drawer" id="drawer" aria-label="Меню">
  <div class="drawer__p">
    <?php $APPLICATION->IncludeComponent('bitrix:menu', 'bt_drawer', [
        'ROOT_MENU_TYPE' => 'drawer', 'MAX_LEVEL' => 1, 'USE_EXT' => 'Y',
        'MENU_CACHE_TYPE' => 'A', 'MENU_CACHE_TIME' => 3600, 'MENU_CACHE_USE_GROUPS' => 'N', 'DELAY' => 'N', 'ALLOW_MULTI_SELECT' => 'N',
    ], false, ['HIDE_ICONS' => 'Y']) ?>
  </div>
</div>
<?php if ($APPLICATION->GetDirProperty('bt_layout') === 'info'): ?>
<div class="wrap infop">
  <?php $APPLICATION->AddBufferContent([$APPLICATION, 'GetNavChain'], false, 0, SITE_TEMPLATE_PATH . '/components/bitrix/breadcrumb/bt/template.php', true, false) ?>
  <div class="pagehead"><h1 class="display h1"><?php $APPLICATION->ShowTitle(false) ?></h1></div>
  <div class="info-l">
    <?php $APPLICATION->IncludeComponent('bitrix:menu', 'bt_info', [
        'ROOT_MENU_TYPE' => 'info', 'MAX_LEVEL' => 1, 'USE_EXT' => 'N',
        'MENU_CACHE_TYPE' => 'A', 'MENU_CACHE_TIME' => 3600, 'MENU_CACHE_USE_GROUPS' => 'N', 'DELAY' => 'N', 'ALLOW_MULTI_SELECT' => 'N',
    ], false, ['HIDE_ICONS' => 'Y']) ?>
    <div class="prose">
<?php endif ?>
