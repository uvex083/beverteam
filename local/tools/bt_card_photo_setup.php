<?php
// Поле «Фото для карточки» у товаров и моделей аренды; картинка анонса и галерея не меняются.
// Запуск: ~/beverteam.na4u.ru/bin/php local/tools/bt_card_photo_setup.php [show|apply] [папка с файлами <ID>.jpg]
if (PHP_SAPI !== 'cli') {
    die();
}
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__, 2);
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
CModule::IncludeModule('iblock');

$apply = ($argv[1] ?? 'show') === 'apply';
$dir = rtrim($argv[2] ?? '', '/');
$hint = 'Горизонтальное фото 1530×900 на светлом фоне, товар по центру, по высоте не больше 80% кадра. Показывается в списках товаров на всю ширину карточки. Пусто – берётся картинка анонса.';
$say = fn($s) => print(($apply ? '' : '[show] ') . $s . "\n");

foreach (['catalog', 'rent'] as $code) {
    $ibId = (int)bt_iblock($code) or die("нет ИБ $code\n");
    $prop = CIBlockProperty::GetList([], ['IBLOCK_ID' => $ibId, 'CODE' => 'CARD_PHOTO'])->Fetch();
    if ($prop && $prop['HINT'] !== $hint) {
        $say("$code: обновить подсказку поля");
        $apply && (new CIBlockProperty())->Update($prop['ID'], ['HINT' => $hint]);
    }
    if (!$prop) {
        $say("$code: создать свойство «Фото для карточки»");
        if ($apply) {
            $p = new CIBlockProperty();
            $p->Add(['IBLOCK_ID' => $ibId, 'CODE' => 'CARD_PHOTO', 'NAME' => 'Фото для карточки', 'PROPERTY_TYPE' => 'F', 'FILE_TYPE' => 'jpg, jpeg, png, webp', 'SORT' => 115, 'ACTIVE' => 'Y',
                'HINT' => $hint]) or die($p->LAST_ERROR . "\n");
        }
    }
    $n = $same = 0;
    $none = [];
    $r = CIBlockElement::GetList(['ID' => 'ASC'], ['IBLOCK_ID' => $ibId], false, false, ['ID', 'IBLOCK_ID', 'NAME']);
    while ($dir !== '' && ($f = $r->Fetch())) {
        $file = "$dir/{$f['ID']}.jpg";
        if (!is_file($file)) {
            $none[] = $f['ID'];
            continue;
        }
        $old = (int)(CIBlockElement::GetProperty($ibId, $f['ID'], [], ['CODE' => 'CARD_PHOTO'])->Fetch()['VALUE'] ?? 0);
        if ($old && (int)(CFile::GetFileArray($old)['FILE_SIZE'] ?? 0) === filesize($file)) {
            $same++;
            continue;
        }
        $n++;
        $apply && CIBlockElement::SetPropertyValuesEx($f['ID'], $ibId, ['CARD_PHOTO' => ['VALUE' => CFile::MakeFileArray($file)]]);
    }
    $say("$code: загрузить $n, без изменений $same, нет файла: " . (implode(', ', $none) ?: '–'));
    $apply && CIBlock::clearIblockTagCache($ibId);
}
