<?php
// Телефоны с подписями для окна телефонов в шапке: описание у PHONE1–PHONE3 и третий номер.
// Запуск: ~/beverteam.na4u.ru/bin/php local/tools/bt_phones_setup.php [show|apply]

if (PHP_SAPI !== 'cli') {
    die('cli only');
}
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__, 2);
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
CModule::IncludeModule('iblock');

$apply = ($argv[1] ?? 'show') === 'apply';
$ibId = bt_iblock('site_contacts');
$hint = ', в описании – подпись, например Офис)';
$props = [
    ['PHONE1', 'Телефон основной (в шапке и подвале' . $hint, 10],
    ['PHONE3', 'Телефон ещё один (вторым в окне телефонов' . $hint, 15],
    ['PHONE2', 'Телефон дополнительный (в подвале, третьим в окне телефонов' . $hint, 20],
];
foreach ($props as [$code, $name, $sort]) {
    $f = ['IBLOCK_ID' => $ibId, 'CODE' => $code, 'NAME' => $name, 'PROPERTY_TYPE' => 'S', 'SORT' => $sort, 'ACTIVE' => 'Y', 'WITH_DESCRIPTION' => 'Y'];
    $old = CIBlockProperty::GetList([], ['IBLOCK_ID' => $ibId, 'CODE' => $code])->Fetch();
    if ($old && $old['WITH_DESCRIPTION'] === 'Y' && $old['NAME'] === $name && (int)$old['SORT'] === $sort) {
        continue;
    }
    echo ($apply ? '' : '[show] ') . ($old ? 'подпись у' : 'новое свойство') . " {$code}\n";
    if ($apply) {
        $p = new CIBlockProperty();
        ($old ? $p->Update($old['ID'], $f) : $p->Add($f)) ?: die($p->LAST_ERROR . "\n");
    }
}
$apply and CIBlock::clearIblockTagCache($ibId);
echo "done\n";
