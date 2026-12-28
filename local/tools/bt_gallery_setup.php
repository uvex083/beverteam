<?php
// Поле «Фото для страницы товара» и загрузка фото: bt_gallery_setup.php [show|apply] [папка с <ID товара>/<01..>.jpg]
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
$say = fn($s) => print(($apply ? '' : '[show] ') . $s . "\n");
$ibId = (int)bt_iblock('catalog') or die("нет ИБ catalog\n");

if (!CIBlockProperty::GetList([], ['IBLOCK_ID' => $ibId, 'CODE' => 'GALLERY'])->Fetch()) {
    $say('создать поле «Фото для страницы товара»');
    if ($apply) {
        $p = new CIBlockProperty();
        $p->Add(['IBLOCK_ID' => $ibId, 'CODE' => 'GALLERY', 'NAME' => 'Фото для страницы товара', 'PROPERTY_TYPE' => 'F', 'MULTIPLE' => 'Y', 'FILE_TYPE' => 'jpg, jpeg, png, webp', 'SORT' => 116, 'ACTIVE' => 'Y',
            'HINT' => 'Квадратные фото 1200×1200 на светлом фоне, показываются на всю рамку в этом порядке. Если поле заполнено, детальная картинка и дополнительные фото на странице не выводятся. Пусто – выводятся они.']) or die($p->LAST_ERROR . "\n");
    }
}

$n = $files = $same = 0;
$none = [];
$r = CIBlockElement::GetList(['ID' => 'ASC'], ['IBLOCK_ID' => $ibId], false, false, ['ID', 'IBLOCK_ID']);
while ($dir !== '' && ($f = $r->Fetch())) {
    $new = glob("$dir/{$f['ID']}/*.jpg");
    if (!$new) {
        $none[] = $f['ID'];
        continue;
    }
    $old = [];
    $v = CIBlockElement::GetProperty($ibId, $f['ID'], ['sort' => 'asc', 'id' => 'asc'], ['CODE' => 'GALLERY']);
    while ($x = $v->Fetch()) {
        $x['VALUE'] && $old[] = (int)(CFile::GetFileArray($x['VALUE'])['FILE_SIZE'] ?? 0);
    }
    if ($old === array_map('filesize', $new)) {
        $same++;
        continue;
    }
    $n++;
    $files += count($new);
    $values = [];
    foreach ($new as $i => $file) {
        $values["n$i"] = ['VALUE' => CFile::MakeFileArray($file), 'DESCRIPTION' => ''];
    }
    $apply && CIBlockElement::SetPropertyValuesEx($f['ID'], $ibId, ['GALLERY' => $values]);
}
$say("товаров загрузить $n (фото $files), без изменений $same, нет папки: " . (implode(', ', $none) ?: '–'));
$apply && CIBlock::clearIblockTagCache($ibId);
