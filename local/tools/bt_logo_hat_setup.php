<?php
// Инфоблок «Шапочка на логотипе» (тип «Сайт: общие блоки»): праздничная шапочка на логотипе в шапке сайта.
// Запуск: ~/beverteam.na4u.ru/bin/php local/tools/bt_logo_hat_setup.php [show|apply]

if (PHP_SAPI !== 'cli') {
    die('cli only');
}
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__, 2);
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
CModule::IncludeModule('iblock');

$apply = ($argv[1] ?? 'show') === 'apply';
$say = fn(string $s) => print(($apply ? '' : '[show] ') . $s . "\n");
$fail = fn(string $s) => die("ERROR: $s\n");
$cId = bt_iblock('site_contacts') or $fail('нет ИБ site_contacts');
$type = CIBlock::GetArrayByID($cId, 'IBLOCK_TYPE_ID');

$code = 'logo_hat';
$id = bt_iblock($code);
if (!$id) {
    $say("создать ИБ $code «Шапочка на логотипе»");
    if ($apply) {
        $o = new CIBlock();
        $id = (int)$o->Add(['CODE' => $code, 'NAME' => 'Шапочка на логотипе', 'IBLOCK_TYPE_ID' => $type, 'SORT' => 50, 'SITE_ID' => ['s1'], 'ACTIVE' => 'Y',
            'GROUP_ID' => ['2' => 'R'], 'VERSION' => 2, 'INDEX_ELEMENT' => 'N', 'WORKFLOW' => 'N',
            'DESCRIPTION' => 'Праздничная шапочка на логотипе в шапке сайта. Показать или убрать — галочка «Активность» у элемента. '
                . 'Чтобы шапочка появилась и убралась сама, заполните «Начало активности» и «Окончание активности». Вид шапочки и покачивание — в свойствах элемента.'])
            or $fail($o->LAST_ERROR);
    }
}
$props = [
    'KIND' => ['Вид шапочки', 'L', ['IS_REQUIRED' => 'Y', 'LIST_TYPE' => 'L', 'VALUES' => [
        ['VALUE' => 'Красный колпак', 'XML_ID' => 'santa', 'SORT' => 10, 'DEF' => 'Y'],
        ['VALUE' => 'Колпак в цветах сайта', 'XML_ID' => 'lime', 'SORT' => 20],
        ['VALUE' => 'Вязаная шапка с помпоном', 'XML_ID' => 'beanie', 'SORT' => 30],
    ]]],
    'SWING' => ['Покачивание', 'L', ['LIST_TYPE' => 'C', 'HINT' => 'Шапочка слегка покачивается', 'VALUES' => [['VALUE' => 'Y', 'XML_ID' => 'Y', 'SORT' => 10]]]],
];
$have = [];
if ($id) {
    $r = CIBlockProperty::GetList([], ['IBLOCK_ID' => $id]);
    while ($p = $r->Fetch()) {
        $have[$p['CODE']] = (int)$p['ID'];
    }
}
$sort = 100;
foreach ($props as $pc => [$name, $pt, $extra]) {
    $sort += 10;
    if (isset($have[$pc])) {
        continue;
    }
    $say("  свойство $pc «{$name}»");
    if ($apply) {
        $bp = new CIBlockProperty();
        $have[$pc] = (int)$bp->Add(['IBLOCK_ID' => $id, 'CODE' => $pc, 'NAME' => $name, 'SORT' => $sort, 'PROPERTY_TYPE' => $pt, 'ACTIVE' => 'Y'] + $extra)
            or $fail("prop $pc: {$bp->LAST_ERROR}");
    }
}

$name = 'Новогодняя шапочка';
if (!$id || !CIBlockElement::GetList([], ['IBLOCK_ID' => $id], false, ['nTopCount' => 1], ['ID'])->Fetch()) {
    $say("  + $name (красный колпак, без дат — показывается сразу)");
    if ($apply) {
        $santa = (int)(CIBlockPropertyEnum::GetList([], ['PROPERTY_ID' => $have['KIND'], 'XML_ID' => 'santa'])->Fetch()['ID'] ?? 0) or $fail('нет значения santa');
        $o = new CIBlockElement();
        $eid = (int)$o->Add(['IBLOCK_ID' => $id, 'NAME' => $name, 'SORT' => 10, 'ACTIVE' => 'Y']) or $fail($o->LAST_ERROR);
        CIBlockElement::SetPropertyValuesEx($eid, $id, ['KIND' => $santa]);
    }
}
if ($apply && $id) {
    CIBlock::clearIblockTagCache($id);
}
echo "done\n";
