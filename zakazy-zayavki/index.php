<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
/** @global CMain $APPLICATION */
/** @global CUser $USER */

if (!$USER->IsAdmin()) {
    require $_SERVER['DOCUMENT_ROOT'] . '/404.php';
    die();
}

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';
$APPLICATION->SetPageProperty('title', 'Заказы и заявки');
$APPLICATION->SetPageProperty('robots', 'noindex, nofollow');
$APPLICATION->SetTitle('Заказы и заявки');
require $_SERVER['DOCUMENT_ROOT'] . '/local/parts/zakazy-zayavki.php';
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
