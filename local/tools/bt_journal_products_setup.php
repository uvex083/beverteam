<?php
// Товары внутри статей журнала: поля «заголовок блока» и «показать перед подзаголовком», подборка по статьям.
// Запуск: ~/beverteam.na4u.ru/bin/php local/tools/bt_journal_products_setup.php [show|apply]

if (PHP_SAPI !== 'cli') {
    die('cli only');
}
$_SERVER['DOCUMENT_ROOT'] = getenv('BT_ROOT') ?: dirname(__DIR__, 2);
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

\Bitrix\Main\Loader::includeModule('iblock');
$apply = ($argv[1] ?? 'show') === 'apply';
$say = fn(string $s) => print(($apply ? '' : '[show] ') . $s . "\n");
$fail = fn(string $s) => die("ERROR: $s\n");
$ibId = bt_iblock('journal') or $fail('нет ИБ journal');

$props = [];
$r = CIBlockProperty::GetList([], ['IBLOCK_ID' => $ibId]);
while ($p = $r->Fetch()) {
    $props[$p['CODE']] = $p;
}
isset($props['PRODUCTS']) or $fail('нет свойства PRODUCTS');
$new = [
    'PRODUCTS_TITLE' => ['Товары: заголовок блока', 'Если пусто, заголовок «Товары из статьи»'],
    'PRODUCTS_BEFORE' => ['Товары: показать перед подзаголовком', 'Текст подзаголовка статьи, перед которым встанет блок. Если пусто или не найден, блок внизу статьи'],
];
$sort = (int)$props['PRODUCTS']['SORT'];
foreach ($new as $code => [$name, $hint]) {
    if (isset($props[$code])) {
        continue;
    }
    $say("свойство $code «{$name}»");
    if ($apply) {
        $bp = new CIBlockProperty();
        $bp->Add(['IBLOCK_ID' => $ibId, 'CODE' => $code, 'NAME' => $name, 'HINT' => $hint, 'SORT' => ++$sort, 'ACTIVE' => 'Y', 'PROPERTY_TYPE' => 'S']) or $fail("$code: {$bp->LAST_ERROR}");
    }
}

// Бразилия 322, Оромия 323, Сидамо 324, Эспрессо 325, Милк 326, Вендинг 327; щётки 369/370; воронка 374; пуэр 365; чайники 330/329; улуны 381/378/341
$data = [
    'kak-vybrat-zernovoj-kofe-dlya-avtomaticheskoj-kofemashiny' => ['Зерно для автоматической кофемашины', 'Свежесть важнее всего', [322, 325, 326]],
    'arabika-i-robusta-v-chem-raznica' => ['Арабика и смеси BOTANICA', 'Арабика или робуста: что лучше', [322, 325, 327]],
    'chistka-kofemashiny-ot-kofeynyh-masel' => ['Щётка для чистки группы', 'Как часто нужна чистка кофемашины', [370]],
    'espresso-i-amerikano-raznica' => ['Зерно для эспрессо', 'Вопросы и ответы', [325, 322, 323]],
    'kak-hranit-kofe-v-zernah' => ['Свежая обжарка BOTANICA', 'Вопросы и ответы', [325, 326, 322]],
    'kak-zavarivat-puer' => ['Пуэр и чайники', 'Как заваривать пуэр в термосе', [365, 330, 329]],
    'kak-zavarivat-ulun' => ['Улуны из статьи', 'Вопросы и ответы', [381, 378, 341]],
    'kofemashina-ne-melet-zerno' => ['Зерно без масляного блеска', 'Вопросы и ответы', [325, 326, 322]],
    'kofemashina-ne-vzbivaet-moloko' => ['Зерно для капучино и латте', 'Когда пора к мастеру', [326, 322, 325]],
    'kofeynya-samoobsluzhivaniya' => ['Зерно для кофейных автоматов', 'Обслуживание и санитария', [327, 326, 325]],
    'obzharka-kofe-kakuyu-vybrat' => ['Светлая и средняя обжарка BOTANICA', 'Арабика: обжарка и происхождение', [324, 325, 326]],
    'pomol-kofe-kakoy-nuzhen' => ['Зерно и воронка', 'Вопросы и ответы', [325, 324, 374]],
    'flet-uayt-kapuchino-latte-raf-otlichiya' => ['Зерно под молоко', 'Что выбрать для офиса', [326, 325, 322]],
    'kak-svarit-kofe-v-turke' => ['Зерно для турки', 'Пропорции кофе в турке', [322, 324]],
    'kak-vzbit-moloko-dlya-kapuchino' => ['Зерно для капучино', 'Вопросы и ответы', [326, 325, 322]],
    'purover-kak-zavarit-kofe-v-voronke' => ['Для пуровера', 'Вопросы и ответы', [374, 324, 323]],
    'recepty-kofe-v-domashnih-usloviyah' => ['Зерно под разные способы', 'Вопросы и ответы', [324, 326, 374]],
    'skolko-stoit-chashka-kofe-v-ofise' => ['Зерно из расчёта', 'Сколько стоит американо, капучино и латте', [327, 325, 326]],
];

$norm = fn($s) => mb_strtolower(trim(preg_replace('~[\s\x{00A0}]+~u', ' ', html_entity_decode(strip_tags((string)$s)))));
$backup = [];
foreach ($data as $code => [$title, $before, $ids]) {
    $el = CIBlockElement::GetList([], ['IBLOCK_ID' => $ibId, '=CODE' => $code], false, false, ['ID', 'IBLOCK_ID', 'DETAIL_TEXT'])->GetNextElement();
    $el or $fail("нет статьи $code");
    $f = $el->GetFields();
    preg_match_all('~<h2\b[^>]*>(.*?)</h2>~si', (string)$f['~DETAIL_TEXT'], $hm);
    count(array_filter($hm[1], fn($h) => $norm($h) === $norm($before))) === 1 or $fail("$code: подзаголовок «{$before}» не найден ровно один раз");
    foreach ($ids as $id) {
        bt_product((string)$id) or $fail("$code: товара $id нет в каталоге");
    }
    $cur = $el->GetProperties();
    $backup[$code] = ['PRODUCTS' => $cur['PRODUCTS']['VALUE'] ?? [], 'PRODUCTS_TITLE' => $cur['PRODUCTS_TITLE']['VALUE'] ?? '', 'PRODUCTS_BEFORE' => $cur['PRODUCTS_BEFORE']['VALUE'] ?? ''];
    $say("$code: «{$title}» перед «{$before}»: " . implode(', ', array_map(fn($id) => bt_product((string)$id)['n'], $ids)));
    if ($apply) {
        CIBlockElement::SetPropertyValuesEx((int)$f['ID'], $ibId, ['PRODUCTS' => $ids, 'PRODUCTS_TITLE' => $title, 'PRODUCTS_BEFORE' => $before]);
    }
}
if ($apply) {
    $dir = getenv('HOME') . '/bt_backups';
    is_dir($dir) || mkdir($dir);
    file_put_contents($dir . '/journal_products_' . date('Ymd_His') . '.json', json_encode($backup, JSON_UNESCAPED_UNICODE));
    CIBlock::clearIblockTagCache($ibId);
}
$say('готово');
