<?php
// Картинки разделов каталога и аренды: блок «Каталог» на главной.
// Запуск: ~/beverteam.na4u.ru/bin/php local/tools/bt_tiles_setup.php [show|apply] <папка с файлами <код раздела>.jpg и rent.jpg>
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
$same = fn($id, $file) => $id && (int)(CFile::GetFileArray($id)['FILE_SIZE'] ?? 0) === filesize($file);

$catId = (int)bt_iblock('catalog');
$r = CIBlockSection::GetList(['SORT' => 'ASC'], ['IBLOCK_ID' => $catId, 'DEPTH_LEVEL' => 1], false, ['ID', 'CODE', 'NAME', 'PICTURE']);
while ($s = $r->Fetch()) {
    $file = "$dir/{$s['CODE']}.jpg";
    if (!is_file($file) || $same($s['PICTURE'], $file)) {
        $say("{$s['NAME']}: " . (is_file($file) ? 'без изменений' : 'нет файла'));
        continue;
    }
    $say("{$s['NAME']}: новая картинка");
    $o = new CIBlockSection();
    $apply && ($o->Update($s['ID'], ['PICTURE' => CFile::MakeFileArray($file)]) or die($o->LAST_ERROR . "\n"));
}

$rentId = (int)bt_iblock('rent');
$file = "$dir/rent.jpg";
if (!is_file($file) || $same(CIBlock::GetArrayByID($rentId, 'PICTURE'), $file)) {
    $say('Аренда: ' . (is_file($file) ? 'без изменений' : 'нет файла'));
} else {
    $say('Аренда: новая картинка');
    $o = new CIBlock();
    $apply && ($o->Update($rentId, ['PICTURE' => CFile::MakeFileArray($file)]) or die($o->LAST_ERROR . "\n"));
}
if ($apply) {
    CIBlock::clearIblockTagCache($catId);
    CIBlock::clearIblockTagCache($rentId);
}
