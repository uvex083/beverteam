<?php

use Bitrix\Main\Loader;

const BT_NO_PHOTO = '/local/templates/beverteam/images/no-photo.svg';

// ID инфоблока по коду: на dev и проде ID разные
function bt_iblock(string $code): int
{
    static $ids = [];
    if (!isset($ids[$code])) {
        Loader::includeModule('iblock');
        $ib = \Bitrix\Iblock\IblockTable::getList([
            'filter' => ['=CODE' => $code],
            'select' => ['ID'],
            'cache' => ['ttl' => 86400],
        ])->fetch();
        $ids[$code] = $ib ? (int)$ib['ID'] : 0;
    }
    return $ids[$code];
}

// Ресайз ядра (не больше $w×$h) + WebP-копия в resize_cache
function bt_img($file, int $w, int $h, int $mode = BX_RESIZE_IMAGE_PROPORTIONAL): string
{
    $src = $file ? (\CFile::ResizeImageGet($file, ['width' => $w, 'height' => $h], $mode)['src'] ?? '') : '';
    return $src !== '' ? bt_webp($src) : '';
}

// iblock:OnAfterIBlockElementAdd/Update: метка «Скидка» = заполнена старая цена, по ней работает фильтр
function bt_sale_badge_sync(array $f): void
{
    $ib = (int)bt_iblock('catalog');
    if ((int)($f['IBLOCK_ID'] ?? 0) !== $ib || empty($f['ID']) || ($f['RESULT'] ?? true) === false) {
        return;
    }
    $sale = (int)(CIBlockPropertyEnum::GetList([], ['IBLOCK_ID' => $ib, 'CODE' => 'BADGES', 'XML_ID' => 'sale'])->Fetch()['ID'] ?? 0);
    if (!$sale) {
        return;
    }
    $old = (float)(CIBlockElement::GetProperty($ib, $f['ID'], [], ['CODE' => 'OLD_PRICE'])->Fetch()['VALUE'] ?? 0);
    $cur = [];
    $r = CIBlockElement::GetProperty($ib, $f['ID'], [], ['CODE' => 'BADGES']);
    while ($x = $r->Fetch()) {
        $x['VALUE'] && $cur[] = (int)$x['VALUE'];
    }
    $want = $old > 0 ? array_unique([...$cur, $sale]) : array_values(array_diff($cur, [$sale]));
    if (count($want) !== count($cur)) {
        CIBlockElement::SetPropertyValuesEx($f['ID'], $ib, ['BADGES' => $want ?: false]);
        CIBlock::clearIblockTagCache($ib);
    }
}

// ИНН: 10 цифр у компании, 12 у ИП, контрольные цифры по алгоритму ФНС
function bt_inn_ok(string $inn): bool
{
    $d = array_map('intval', str_split(preg_replace('/\D/', '', $inn)));
    $k = function (array $w) use ($d): int {
        $s = 0;
        foreach ($w as $i => $x) {
            $s += $x * $d[$i];
        }
        return $s % 11 % 10;
    };
    return count($d) === 10 ? $k([2, 4, 10, 3, 5, 9, 4, 6, 8]) === $d[9]
        : count($d) === 12 && $k([7, 2, 4, 10, 3, 5, 9, 4, 6, 8]) === $d[10] && $k([3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8]) === $d[11];
}

function bt_upload_file_id(string $src): int
{
    if (!preg_match('~^/upload/(.+)/([^/]+)$~', $src, $m)) {
        return 0;
    }
    $f = \Bitrix\Main\FileTable::getList(['filter' => ['=SUBDIR' => $m[1], '=FILE_NAME' => $m[2]], 'select' => ['ID'], 'limit' => 1, 'cache' => ['ttl' => 86400]])->fetch();
    return (int)($f['ID'] ?? 0);
}

// Атрибуты width/height по файлу картинки
function bt_img_wh(string $src): string
{
    $s = $src !== '' ? @getimagesize($_SERVER['DOCUMENT_ROOT'] . $src) : false;
    return $s ? ' width="' . $s[0] . '" height="' . $s[1] . '"' : '';
}

// WebP-копия: /upload/resize_cache/<путь>.webp, создаётся при первом обращении, чистится ядром вместе с resize_cache
function bt_webp(string $src): string
{
    if (!preg_match('~^/upload/(?:resize_cache/)?(.+\.(jpe?g|png))$~i', $src, $m)) {
        return $src;
    }
    $dst = '/upload/resize_cache/' . $m[1] . '.webp';
    $abs = $_SERVER['DOCUMENT_ROOT'] . $dst;
    if (is_file($abs)) {
        return $dst;
    }
    $from = $_SERVER['DOCUMENT_ROOT'] . $src;
    $im = is_file($from) && function_exists('imagewebp') ? @(strtolower($m[2]) === 'png' ? imagecreatefrompng($from) : imagecreatefromjpeg($from)) : false;
    if (!$im) {
        return $src;
    }
    imagepalettetotruecolor($im);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    CheckDirPath($abs);
    $tmp = $abs . '.' . getmypid() . '.tmp';
    $ok = imagewebp($im, $tmp, 82) && rename($tmp, $abs);
    imagedestroy($im);
    @unlink($tmp);
    return $ok ? $dst : $src;
}

// Один элемент ИБ site_contacts — единый источник контактов для шапки, футера и страниц
function bt_contacts(): array
{
    static $co;
    if ($co !== null) {
        return $co;
    }
    $co = [];
    $ibId = bt_iblock('site_contacts');
    if (!$ibId) {
        return $co;
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_contacts', '/bt/contacts')) {
        return $co = $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/contacts');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
    $el = \CIBlockElement::GetList(['SORT' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y'], false, ['nTopCount' => 1], ['ID', 'IBLOCK_ID', 'NAME'])->GetNextElement();
    if ($el) {
        $props = $el->GetProperties();
        foreach ($props as $code => $p) {
            $co[strtolower($code)] = is_array($p['VALUE']) ? $p['VALUE'] : trim((string)$p['VALUE']);
        }
        // описание у телефона – подпись в окне телефонов шапки
        foreach (['phone1', 'phone2', 'phone3'] as $k) {
            $co[$k . '_href'] = 'tel:+' . (bt_phone_digits($co[$k] ?? '') ?: preg_replace('/\D/', '', $co[$k] ?? ''));
            $co[$k . '_label'] = trim((string)($props[strtoupper($k)]['DESCRIPTION'] ?? ''));
        }
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($co);
    return $co;
}

// Соцсети и мессенджеры из ИБ socials: [иконка, название, ссылка, SVG]; без ссылки не выводятся
function bt_messengers(): array
{
    $ibId = bt_iblock('socials');
    if (!$ibId) {
        return [];
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_socials', '/bt/blocks')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/blocks');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
    $list = [];
    $r = \CIBlockElement::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y', '!PROPERTY_LINK' => false], false, false,
        ['ID', 'IBLOCK_ID', 'NAME', 'PROPERTY_LINK', 'PROPERTY_ICON_SET', 'PROPERTY_ICON']);
    while ($x = $r->Fetch()) {
        $code = (string)($x['PROPERTY_ICON_SET_ENUM_ID'] ? (\CIBlockPropertyEnum::GetByID($x['PROPERTY_ICON_SET_ENUM_ID'])['XML_ID'] ?? '') : '');
        $svg = bt_svg((int)$x['PROPERTY_ICON_VALUE']) ?: bt_icon($code);
        $list[] = [$code, $x['NAME'], trim((string)$x['PROPERTY_LINK_VALUE']), $svg ?: '<b>' . htmlspecialcharsbx(mb_substr($x['NAME'], 0, 1)) . '</b>'];
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($list);
    return $list;
}

// Праздничная шапочка на логотипе шапки сайта: ИБ logo_hat, даты активности сверяются при каждом показе
function bt_logo_hat(): string
{
    $ibId = bt_iblock('logo_hat');
    if (!$ibId) {
        return '';
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_logo_hat', '/bt/blocks')) {
        $hat = $cache->getVars();
    } else {
        $cache->startDataCache();
        $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/blocks');
        $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
        $hat = [];
        $r = \CIBlockElement::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y'], false, false,
            ['ID', 'IBLOCK_ID', 'ACTIVE_FROM', 'ACTIVE_TO', 'PROPERTY_KIND', 'PROPERTY_SWING']);
        while ($x = $r->Fetch()) {
            $hat[] = [
                'from' => $x['ACTIVE_FROM'] ? (int)MakeTimeStamp($x['ACTIVE_FROM']) : 0,
                'to' => $x['ACTIVE_TO'] ? (int)MakeTimeStamp($x['ACTIVE_TO']) : 0,
                'kind' => $x['PROPERTY_KIND_ENUM_ID'] ? (string)(\CIBlockPropertyEnum::GetByID($x['PROPERTY_KIND_ENUM_ID'])['XML_ID'] ?? '') : '',
                'swing' => !empty($x['PROPERTY_SWING_VALUE']),
            ];
        }
        $GLOBALS['CACHE_MANAGER']->EndTagCache();
        $cache->endDataCache($hat);
    }
    $now = time();
    foreach ($hat as $h) {
        if (($h['from'] && $h['from'] > $now) || ($h['to'] && $h['to'] < $now)) {
            continue;
        }
        $cap = fn(string $body, string $fold, string $fur) => '<path fill="' . $body . '" d="M6 40C9 21 22 7 38 6c12-1 19 7 21 21l-4 1c-3-9-9-13-14-11-8 4-1 16 13 23Z"/>'
            . '<path fill="' . $fold . '" d="M41 17c-8 4-1 16 13 23h-9C36 34 33 22 41 17Z"/><circle cx="57" cy="29" r="6" fill="' . $fur . '"/>'
            . '<rect x="2" y="35" width="56" height="12" rx="6" fill="' . $fur . '"/>';
        $svg = match ($h['kind']) {
            'lime' => $cap('#D7E85C', '#B5C93A', '#EFEFE9'),
            'beanie' => '<clipPath id="bt-hat-clip"><path d="M9 40C9 22 19 13 32 13s23 9 23 27Z"/></clipPath><g clip-path="url(#bt-hat-clip)"><rect width="64" height="52" fill="#D3322B"/>'
                . '<rect y="21" width="64" height="4" fill="#EFEFE9"/><rect y="29" width="64" height="4" fill="#EFEFE9"/></g><circle cx="32" cy="11" r="7.5" fill="#EFEFE9"/>'
                . '<rect x="5" y="36" width="54" height="12" rx="4" fill="#EFEFE9"/><path stroke="#C2C2B6" stroke-width="1.8" d="M12 38v8M19 38v8M26 38v8M33 38v8M40 38v8M47 38v8M54 38v8"/>',
            default => $cap('#D3322B', '#A52520', '#fff'),
        };
        return '<span class="logo-hat' . ($h['swing'] ? ' logo-hat--swing' : '') . '" aria-hidden="true"><svg viewBox="0 0 64 52" xmlns="http://www.w3.org/2000/svg">' . $svg . '</svg></span>';
    }
    return '';
}

function bt_icon(string $name): string
{
    static $icons;
    $icons ??= include $_SERVER['DOCUMENT_ROOT'] . '/local/templates/beverteam/include/icons.php';
    return $icons[$name] ?? '';
}

function bt_product(string $id): ?array
{
    static $index;
    if ($index === null) {
        $index = [];
        foreach (bt_catalog_data() as $list) {
            foreach ($list as $m) {
                $index[$m['id']] = $m;
            }
        }
    }
    return $index[$id] ?? null;
}

// Неразрывный пробел после коротких предлогов и союзов и в «ООО «…»»
function bt_typo(string $s): string
{
    return preg_replace('/(?<![\p{L}\d])(в|во|и|к|с|у|о|а|на|по|за|из|до|от|ООО) (?=\S)/iu', "$1\u{00A0}", $s);
}

function bt_fmt(float $n): string
{
    return number_format($n, 0, '', "\u{00A0}") . "\u{00A0}₽";
}

function bt_badge(string $b): string
{
    $mod = ['хит' => 'hit', 'скидка' => 'sale', 'распродажа' => 'sale', 'новинка' => 'new', 'топ продаж' => 'top'][mb_strtolower(trim($b))] ?? '';
    return '<span class="badge' . ($mod ? ' badge--' . $mod : '') . '">' . htmlspecialcharsbx($b) . '</span>';
}

// фото страницы товара: поле «Фото для страницы товара», если пусто – детальное фото и дополнительные
function bt_gallery(int $detail, array $props): array
{
    $own = array_filter((array)($props['GALLERY']['VALUE'] ?? []));
    return ['own' => (bool)$own, 'files' => array_values($own ?: array_filter(array_merge([$detail], (array)($props['MORE_PHOTO']['VALUE'] ?? []))))];
}

// Серверная копия BT_card() из ui.js («не в корзине»): разметку менять в обоих местах
function bt_card(array $m, bool $eager = false): string
{
    $e = fn($s) => htmlspecialcharsbx((string)$s);
    $badges = !empty($m['badges']) ? '<div class="pc__badges">' . implode('', array_map('bt_badge', $m['badges'])) . '</div>' : '';
    $scales = !empty($m['sc']) ? '<div class="pc__scales">' . implode('', array_map(fn($x) => '<div class="pc__scale"><span>' . $e($x[0]) . '</span><i style="--v:' . (int)$x[1] . '%"></i></div>', $m['sc'])) . '</div>' : '';
    $packs = '';
    if (!empty($m['bulk'])) {
        $first = $m['bulk'][0]['p'];
        foreach ($m['bulk'] as $t) {
            $pct = $t['p'] < $first ? (int)round((1 - $t['p'] / $first) * 100) : 0;
            $packs .= '<button type="button" data-kg="' . $t['kg'] . '" aria-pressed="' . ($t === $m['bulk'][0] ? 'true' : 'false') . '">' . $t['kg'] . ' кг' . ($pct ? '<s>−' . $pct . '%</s>' : '') . '</button>';
        }
        $packs = '<div class="packs " data-packs="' . $e($m['id']) . '">' . $packs . '</div>';
    }
    $rent = !empty($m['rent']);
    $price = $m['p'] ? bt_fmt($m['p']) : 'По запросу';
    $sub = !empty($m['unit']) ? '<s>' . $e($m['unit']) . '</s>' : (!empty($m['bulk']) ? '<s>' . bt_fmt($m['bulk'][0]['p']) . ' за кг</s>' : (!empty($m['pre']) ? '<s>предзаказ</s>' : ''));
    $old = !empty($m['old']) ? '<span class="price--old">' . bt_fmt($m['old']) . '</span>' : '';
    $ctl = $rent ? '<a class="btn btn--sm" href="/arenda-kofemashin/#calc">Арендовать</a>'
        : '<button class="btn btn--sm" data-add="' . $e($m['id'] . (!empty($m['bulk']) ? ':' . $m['bulk'][0]['kg'] : '')) . '">' . (!empty($m['pre']) ? 'Предзаказ' : 'В корзину') . '</button>';
    $stock = !empty($m['stock']);
    return '<article class="pc" data-pc="' . $e($m['id']) . '" itemscope itemtype="https://schema.org/Product">'
        . '<meta itemprop="name" content="' . $e($m['n']) . '">' . ($m['img'] !== '' ? '<meta itemprop="image" content="' . $e($m['img']) . '">' : '')
        . '<meta itemprop="description" content="' . $e(trim((string)$m['par']) ?: $m['n']) . '">'
        . $badges
        . '<div class="pc__acts"><button class="pc__fav" aria-pressed="false" title="В избранное" aria-label="В избранное">' . bt_icon('heart') . '</button>'
        . ($rent ? '' : '<button class="pc__cmpi" aria-pressed="false" title="Сравнить" aria-label="Сравнить">' . bt_icon('compare') . '</button>') . '</div>'
        . '<a class="pc__ph' . (!empty($m['card']) ? ' pc__ph--full' : '') . '" href="' . $e($m['url']) . '">' . ($m['img'] ? '<img src="' . $e($m['card'] ?? $m['img']) . '" alt="' . $e($m['n']) . '"' . ($eager ? ' fetchpriority="high"' : ' loading="lazy"') . ' decoding="async">' : '') . '</a>'
        . '<div class="pc__meta">' . (!empty($m['rv']) ? '<a class="pc__rv" href="' . $e($m['url']) . '#reviews">' . bt_icon('star') . '<b>' . str_replace('.', ',', (string)$m['rv'][0]) . '</b><span>· ' . $m['rv'][1] . ' '
            . (($m['rv'][1] % 10 === 1 && $m['rv'][1] % 100 !== 11) ? 'отзыв' : (($m['rv'][1] % 10 >= 2 && $m['rv'][1] % 10 <= 4 && ($m['rv'][1] % 100 < 10 || $m['rv'][1] % 100 >= 20)) ? 'отзыва' : 'отзывов')) . '</span></a>' : '')
        . '<span class="pc__stock' . ($stock ? '' : ' pc__stock--no') . '">' . ($stock ? 'В наличии' : 'Под заказ') . '</span></div>'
        . '<div class="pc__t th th3"><a href="' . $e($m['url']) . '" itemprop="url">' . $e($m['n']) . '</a></div>'
        . '<p class="pc__par">' . $e($m['par']) . '</p>'
        . (!empty($m['sp']) ? '<ul class="pc__sp">' . implode('', array_map(fn($x) => '<li><span>' . $e($x[0]) . '</span>' . $e($x[1]) . '</li>', $m['sp'])) . '</ul>' : '')
        . $scales . $packs
        . '<div class="pc__foot" itemprop="offers" itemscope itemtype="https://schema.org/Offer">'
        . '<meta itemprop="priceCurrency" content="RUB">' . ($m['p'] ? '<meta itemprop="price" content="' . $m['p'] . '">' : '')
        . '<link itemprop="availability" href="https://schema.org/' . ($stock ? 'InStock' : 'PreOrder') . '">'
        . '<div>' . $old . '<span class="price">' . $price . $sub . '</span></div>' . $ctl . '</div>'
        . '</article>';
}

// Для ui.js: {items: {ID товара: количество}, sum}
function bt_basket_state(?\Bitrix\Sale\BasketBase $basket = null): array
{
    if (!Loader::includeModule('sale')) {
        return ['items' => [], 'sum' => 0];
    }
    $basket ??= \Bitrix\Sale\Basket::loadItemsForFUser(\Bitrix\Sale\Fuser::getId(), SITE_ID);
    $items = [];
    foreach ($basket as $bi) {
        if ($bi->canBuy() && !$bi->isDelay()) {
            $kg = bt_basket_pack($bi);
            $items[$bi->getProductId() . ($kg ? ':' . $kg : '')] = $kg ? round($bi->getQuantity() / $kg) : (float)$bi->getQuantity();
        }
    }
    return ['items' => (object)$items, 'sum' => (float)$basket->getPrice()];
}

// Фасовка, кг: 20 — упаковка 20 кг, 0 — штучный товар; старые строки без свойства — по 1 кг
function bt_basket_pack(\Bitrix\Sale\BasketItemBase $bi): int
{
    $v = $bi->getPropertyCollection()->getPropertyValues()['PACK']['VALUE'] ?? '';
    return $v !== '' ? (int)$v : (!empty(bt_product((string)$bi->getProductId())['bulk']) ? 1 : 0);
}

// «2 шт × 20 кг» у кофе на развес, «3 шт» у остального
function bt_basket_qty(\Bitrix\Sale\BasketItemBase $bi): string
{
    $kg = bt_basket_pack($bi);
    return $kg === 1 ? (float)$bi->getQuantity() . ' кг' : ($kg ? round($bi->getQuantity() / $kg) . ' шт × ' . $kg . ' кг' : (float)$bi->getQuantity() . ' шт');
}

// «Что дальше» по доставке: у самовывоза и своего курьера трек-номера нет
function bt_delivery_next(string $dCode): string
{
    return match (true) {
        $dCode === 'bt_pickup' => 'Менеджер позвонит, когда заказ будет готов к выдаче.',
        $dCode === 'bt_courier' => 'Менеджер позвонит, чтобы согласовать время доставки.',
        str_starts_with($dCode, 'sdek_') || $dCode === 'bt_cdek' => 'Трек-номер СДЭК пришлём на e‑mail, когда передадим заказ в доставку.',
        default => 'Статус заказа сообщит менеджер.',
    };
}

function bt_track_url(string $dCode, string $num): string
{
    return $num !== '' && (str_starts_with($dCode, 'sdek_') || $dCode === 'bt_cdek') ? 'https://www.cdek.ru/ru/tracking?order_id=' . rawurlencode($num) : '';
}

// ipol.sdek хранит фото сериализованными: элемент — строка-ссылка или ['url' => …]
function bt_pvz_images(string $raw): array
{
    $list = $raw === '' ? [] : @unserialize($raw, ['allowed_classes' => false]);
    $urls = [];
    foreach (is_array($list) ? $list : [] as $i) {
        $u = is_array($i) ? (string)($i['url'] ?? $i['URL'] ?? '') : (string)$i;
        str_starts_with($u, 'https://') and $urls[] = $u;
    }
    return array_slice($urls, 0, 4);
}

// Строка таблицы ipol_sdek_points → данные пункта
function bt_pvz_row(array $p): array
{
    return ['c' => $p['CODE'], 'a' => $p['ADDRESS'], 'w' => (string)$p['WORK_TIME'], 'm' => (string)$p['NEAREST_METRO_STATION'],
        'n' => (string)$p['ADDRESS_COMMENT'], 'lat' => (float)$p['LAT'], 'lon' => (float)$p['LON'], 'kg' => (float)$p['WEIGHT_MAX'],
        'cash' => $p['HAVE_CASH'] === 'Y', 'card' => $p['HAVE_CASHLESS'] === 'Y', 'img' => bt_pvz_images((string)$p['OFFICE_IMAGE_LIST'])];
}

// Закрытые пункты тоже: заказ мог уйти до закрытия пункта
function bt_pvz_point(string $code): ?array
{
    if ($code === '' || !Loader::includeModule('ipol.sdek')) {
        return null;
    }
    $db = \Bitrix\Main\Application::getConnection();
    $p = $db->query("SELECT * FROM ipol_sdek_points WHERE CODE = '" . $db->getSqlHelper()->forSql($code) . "'")->fetch();
    return $p ? bt_pvz_row($p) : null;
}

// Цена без скидки за шт/кг в свойство FULL_PRICE: по нему кабинет и письма показывают скидку
// setProperty заменяет весь набор свойств — PACK передаём вместе с ним
function bt_basket_full_save(\Bitrix\Sale\BasketItemBase $bi): void
{
    $m = bt_product((string)$bi->getProductId());
    $unit = (float)($m['old'] ?? $m['p'] ?? 0);
    if ($unit <= (float)$bi->getPrice() + 0.009) {
        return;
    }
    $props = array_values(array_filter($bi->getPropertyCollection()->getPropertyValues(), fn($p) => ($p['CODE'] ?? '') !== 'FULL_PRICE'));
    $props[] = ['NAME' => 'Цена без скидки', 'CODE' => 'FULL_PRICE', 'VALUE' => (string)round($unit, 2), 'SORT' => 200];
    $bi->getPropertyCollection()->setProperty($props);
}

// Сумма строки без скидки: по FULL_PRICE, без него — по базовой цене
function bt_basket_full(\Bitrix\Sale\BasketItemBase $bi): float
{
    $u = (float)($bi->getPropertyCollection()->getPropertyValues()['FULL_PRICE']['VALUE'] ?? 0);
    return max($u * (float)$bi->getQuantity(), (float)$bi->getBasePrice() * (float)$bi->getQuantity(), (float)$bi->getFinalPrice());
}

// $kg — фасовка (своя строка, количество в кг), $q — штук, $add — прибавить к лежащему; возвращает ошибку или ''
function bt_basket_put(\Bitrix\Sale\BasketBase $basket, int $id, int $kg, float $q, bool $add = false): string
{
    $m = bt_product((string)$id);
    if (!$m || !\Bitrix\Catalog\ProductTable::getById($id)->fetch()) {
        return 'product';
    }
    $packs = array_column($m['bulk'] ?? [], 'kg');
    $kg = $packs ? (int)$packs[0] : 0; // кофе — только пачки по 1 кг, количество в кг
    $item = null;
    foreach ($basket as $bi) {
        if ((int)$bi->getProductId() === $id && bt_basket_pack($bi) === $kg) {
            $item = $bi;
            break;
        }
    }
    $q = $add && $item ? round($item->getQuantity() / ($kg ?: 1)) + $q : $q;
    if ($q <= 0) {
        $item?->delete();
        return '';
    }
    if ($item) {
        $r = $item->setField('QUANTITY', $q * ($kg ?: 1));
        return $r->isSuccess() ? '' : implode('; ', $r->getErrorMessages());
    }
    $item = $basket->createItem('catalog', $id);
    $r = $item->setFields(['QUANTITY' => $q * ($kg ?: 1), 'CURRENCY' => \Bitrix\Currency\CurrencyManager::getBaseCurrency(), 'LID' => SITE_ID,
        'PRODUCT_PROVIDER_CLASS' => \Bitrix\Catalog\Product\CatalogProvider::class]);
    if ($r->isSuccess() && $kg) {
        $item->getPropertyCollection()->setProperty([['NAME' => 'Фасовка', 'CODE' => 'PACK', 'VALUE' => $kg . ' кг', 'SORT' => 100]]);
    }
    return $r->isSuccess() ? '' : implode('; ', $r->getErrorMessages());
}

// Мегаменю «Каталог» в формате CATS из ui.js
function bt_mega_cats(): array
{
    $catId = bt_iblock('catalog');
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_mega_cats', '/bt/catalog')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/catalog');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $catId);
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . bt_iblock('rent'));

    $cats = [];
    $r = \CIBlockSection::GetList(['LEFT_MARGIN' => 'ASC'], ['IBLOCK_ID' => $catId, 'ACTIVE' => 'Y', '<=DEPTH_LEVEL' => 2], false, ['ID', 'NAME', 'DEPTH_LEVEL', 'SECTION_PAGE_URL', 'IBLOCK_SECTION_ID']);
    $roots = [];
    while ($s = $r->GetNext(true, false)) {
        if ($s['DEPTH_LEVEL'] == 1) {
            $roots[$s['ID']] = count($cats);
            // короткое имя в списке меню, полное — в заголовке панели, H1 и хлебных крошках
            $t = ['/catalog/professionalnye-kofemashiny/' => 'Кофемашины'][$s['SECTION_PAGE_URL']] ?? $s['NAME'];
            $cats[] = ['t' => $t, 'n' => $s['NAME'], 'h' => $s['SECTION_PAGE_URL'], 'sub' => [], 'id' => (int)$s['ID']];
        } elseif (isset($roots[$s['IBLOCK_SECTION_ID']])) {
            $cats[$roots[$s['IBLOCK_SECTION_ID']]]['sub'][] = [$s['NAME'], $s['SECTION_PAGE_URL']];
        }
    }
    foreach ($cats as &$c) {
        $el = \CIBlockElement::GetList(['SORT' => 'ASC'], ['IBLOCK_ID' => $catId, 'SECTION_ID' => $c['id'], 'INCLUDE_SUBSECTIONS' => 'Y', 'ACTIVE' => 'Y', '!PREVIEW_PICTURE' => false], false, ['nTopCount' => 1], ['ID'])->Fetch();
        $m = $el ? bt_product((string)$el['ID']) : null;
        if ($m) {
            $c['promo'] = ['img' => $m['th'] ?? $m['img'], 'th' => !empty($m['th']), 'b' => $m['n'], 't' => $m['p'] ? bt_fmt($m['p']) . (!empty($m['bulk']) ? ' за кг' : '') : '', 'h' => $m['url']];
        }
        // у кофемашин подразделов нет — показываем модели
        if (!$c['sub']) {
            foreach (bt_catalog_data()[bt_product_group(\CIBlockSection::GetByID($c['id'])->Fetch()['CODE'])] ?? [] as $m2) {
                $c['sub'][] = [$m2['n'], $m2['url']];
            }
        }
        unset($c['id']);
    }
    unset($c);
    $rent = bt_catalog_data()['rent'];
    $cats[] = ['t' => 'Аренда кофемашин', 'h' => '/arenda-kofemashin/', 'sub' => [['Для офиса', '/arenda-kofemashin/'], ['Для кафе и HoReCa', '/arenda-kofemashin/'], ['На мероприятие', '/arenda-kofemashin/#event'], ['Кофе в офис', '/kofe-v-ofis/']],
        'promo' => $rent ? ['img' => $rent[0]['img'], 'b' => $rent[0]['n'], 't' => 'от ' . bt_fmt(min(array_column($rent, 'p'))) . ' в месяц', 'h' => '/arenda-kofemashin/'] : null];
    // порядок как в макете: Чай, Кофе, Кофемашины, Аренда, Аксессуары
    $acc = array_filter($cats, fn($c) => $c['h'] === '/catalog/aksessuary/');
    $cats = array_values(array_merge(array_filter($cats, fn($c) => $c['h'] !== '/catalog/aksessuary/'), $acc));

    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($cats);
    return $cats;
}

// vals — значения свойств (id => код => текст), names — [[код, название]] свойств с галочкой «Показывать на детальной»
function bt_catalog_specs(): array
{
    $catId = bt_iblock('catalog');
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_catalog_specs2', '/bt/catalog')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/catalog');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $catId);
    $show = (array)\Bitrix\Iblock\Model\PropertyFeature::getDetailPageShowProperties($catId, ['CODE' => 'Y']);
    $specs = ['names' => [], 'vals' => []];
    $types = [];
    $r = \CIBlockProperty::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['IBLOCK_ID' => $catId, 'ACTIVE' => 'Y']);
    while ($p = $r->Fetch()) {
        if (in_array($p['PROPERTY_TYPE'], ['S', 'L', 'N'], true) && !$p['USER_TYPE']) {
            $types[$p['CODE']] = true;
            in_array($p['CODE'], $show, true) && $specs['names'][] = [$p['CODE'], htmlspecialcharsbx($p['NAME'])];
        }
    }
    $r = \CIBlockElement::GetList([], ['IBLOCK_ID' => $catId, 'ACTIVE' => 'Y'], false, false, ['ID', 'IBLOCK_ID']);
    while ($o = $r->GetNextElement()) {
        $f = $o->GetFields();
        foreach ($o->GetProperties() as $code => $p) {
            $v = $p['~VALUE'] ?? '';
            $v = is_array($v) ? implode(', ', $v) : trim((string)$v);
            if (isset($types[$code]) && $v !== '') {
                $specs['vals'][$f['ID']][$code] = htmlspecialcharsbx($v);
            }
        }
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($specs);
    return $specs;
}

function bt_product_group(string $rootCode): string
{
    return ['kofe' => 'coffee', 'chay' => 'tea', 'professionalnye-kofemashiny' => 'machines'][$rootCode] ?? 'acc';
}

// Товары и аренда в формате window.BT_PRODUCTS из ui.js
function bt_catalog_data(): array
{
    $catId = bt_iblock('catalog');
    $rentId = bt_iblock('rent');
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_catalog_data', '/bt/catalog')) {
        return $cache->getVars();
    }
    Loader::includeModule('catalog');
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/catalog');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $catId);
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $rentId);

    $img = fn($fileId) => bt_img($fileId, 480, 340);
    $data = ['coffee' => [], 'tea' => [], 'machines' => [], 'acc' => [], 'rent' => []];

    $root = [];
    $r = \CIBlockSection::GetList([], ['IBLOCK_ID' => $catId], false, ['ID', 'CODE', 'NAME', 'IBLOCK_SECTION_ID', 'DEPTH_LEVEL']);
    $sec = [];
    while ($s = $r->Fetch()) {
        $sec[$s['ID']] = $s;
    }
    // категория для электронной коммерции Метрики: «Кофе/Для эспрессо»
    $path = [];
    foreach ($sec as $id => $s) {
        $names = [$s['NAME']];
        while ($s['IBLOCK_SECTION_ID']) {
            $s = $sec[$s['IBLOCK_SECTION_ID']];
            array_unshift($names, $s['NAME']);
        }
        $root[$id] = $s['CODE'];
        $path[$id] = implode('/', array_slice($names, 0, 5));
    }

    $prices = [];
    $r = \Bitrix\Catalog\PriceTable::getList([
        'filter' => ['=CATALOG_GROUP.BASE' => 'Y', '=PRODUCT.IBLOCK_ELEMENT.IBLOCK_ID' => $catId],
        'select' => ['PRODUCT_ID', 'PRICE', 'QUANTITY_FROM'], 'order' => ['QUANTITY_FROM' => 'ASC'],
    ]);
    while ($p = $r->fetch()) {
        $prices[$p['PRODUCT_ID']][] = ['kg' => (int)($p['QUANTITY_FROM'] ?: 1), 'p' => (float)$p['PRICE']];
    }

    $r = \CIBlockElement::GetList(['SORT' => 'ASC'], ['IBLOCK_ID' => $catId, 'ACTIVE' => 'Y'], false, false,
        ['ID', 'IBLOCK_ID', 'NAME', 'CODE', 'DETAIL_PAGE_URL', 'PREVIEW_PICTURE', 'IBLOCK_SECTION_ID']);
    while ($o = $r->GetNextElement()) {
        $f = $o->GetFields(); // сырые значения — в ключах с «~», экранирует bt_card()
        $pr = $o->GetProperties();
        $pl = $prices[$f['ID']] ?? [['kg' => 1, 'p' => 0]];
        $m = [
            'id' => (string)$f['ID'], 'code' => $f['CODE'], 'url' => $f['~DETAIL_PAGE_URL'], 'img' => $img($f['PREVIEW_PICTURE']) ?: BT_NO_PHOTO,
            'n' => $f['~NAME'], 'p' => $pl[0]['p'], 'par' => (string)$pr['SHORT_DESC']['~VALUE'], 'stock' => 1,
            'cat' => $path[$f['IBLOCK_SECTION_ID']] ?? '',
        ];
        if ($card = bt_img($pr['CARD_PHOTO']['VALUE'] ?? 0, 852, 600)) {
            $m['card'] = $card;
        }
        // квадратная миниатюра для корзины, заказов, поиска и меню
        if ($th = bt_img(((array)($pr['GALLERY']['VALUE'] ?? []))[0] ?? 0, 320, 320)) {
            $m['th'] = $th;
        }
        if ($pr['OLD_PRICE']['VALUE']) {
            $m['old'] = (float)$pr['OLD_PRICE']['VALUE'];
        }
        // «Скидка» — ровно у товаров со старой ценой (в админке метку ставит bt_sale_badge_sync)
        $badges = array_values(array_filter((array)($pr['BADGES']['VALUE'] ?: []), fn($b) => mb_strtolower($b) !== 'скидка'));
        empty($m['old']) || array_unshift($badges, 'Скидка');
        if ($badges) {
            $m['badges'] = $badges;
        }
        if (count($pl) > 1) {
            $m['bulk'] = $pl;
        }
        $sc = [];
        foreach (['DENSITY' => 'Плотность', 'ACIDITY' => 'Кислотность', 'STRENGTH' => 'Крепость', 'AROMA' => 'Аромат'] as $code => $name) {
            if ($pr[$code]['VALUE'] !== '' && $pr[$code]['VALUE'] !== null) {
                $sc[] = [$name, (int)$pr[$code]['VALUE']];
            }
        }
        if ($sc) {
            $m['sc'] = $sc;
        }
        $group = bt_product_group($root[$f['IBLOCK_SECTION_ID']] ?? '');
        // у кофемашин в карточке — главные характеристики, как в карточках аренды
        if ($group === 'machines') {
            foreach (['SCREEN' => 'Экран', 'BEAN_HOPPER' => 'Бункер зерна', 'WATER_SUPPLY' => 'Водопровод', 'TELEMETRY' => 'Онлайн-телеметрия'] as $code => $name) {
                $v = trim(html_entity_decode(implode(', ', (array)($pr[$code]['VALUE'] ?? ''))));
                if ($v !== '' || $code !== 'BEAN_HOPPER') {
                    $m['sp'][] = [$name, $v !== '' ? $v : 'Нет'];
                }
            }
        }
        $data[$group][] = $m;
    }

    $r = \CIBlockElement::GetList(['SORT' => 'ASC'], ['IBLOCK_ID' => $rentId, 'ACTIVE' => 'Y'], false, false,
        ['ID', 'NAME', 'CODE', 'PREVIEW_PICTURE', 'PROPERTY_PRICE_MONTH', 'PROPERTY_AUDIENCE', 'PROPERTY_FEATURE', 'PROPERTY_CUPS_PER_DAY', 'PROPERTY_FREE_FROM_KG', 'PROPERTY_CARD_PHOTO']);
    while ($f = $r->Fetch()) {
        $card = bt_img($f['PROPERTY_CARD_PHOTO_VALUE'] ?? 0, 852, 600);
        $data['rent'][] = ($card ? ['card' => $card] : []) + [
            'id' => 'r' . $f['ID'], 'code' => $f['CODE'], 'url' => '/arenda-kofemashin/#calc', 'img' => $img($f['PREVIEW_PICTURE']),
            'n' => $f['NAME'], 'p' => (float)$f['PROPERTY_PRICE_MONTH_VALUE'], 'unit' => 'в месяц', 'rent' => 1, 'stock' => 1,
            'par' => implode(' · ', array_filter([$f['PROPERTY_AUDIENCE_VALUE'], $f['PROPERTY_FEATURE_VALUE'] ?? '', $f['PROPERTY_CUPS_PER_DAY_VALUE'] ? 'до ' . $f['PROPERTY_CUPS_PER_DAY_VALUE'] . ' чашек/день' : '', $f['PROPERTY_FREE_FROM_KG_VALUE'] ? 'бесплатно от ' . $f['PROPERTY_FREE_FROM_KG_VALUE'] . ' кг кофе' : ''])),
        ];
    }

    // средняя оценка и число отзывов для строки «★ 4,5 · 2 отзыва» в карточке
    if ($revId = bt_iblock('reviews')) {
        $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $revId);
        $rv = [];
        $r = \CIBlockElement::GetList([], ['IBLOCK_ID' => $revId, 'ACTIVE' => 'Y', '!PROPERTY_PRODUCT' => false], false, false, ['ID', 'PROPERTY_PRODUCT', 'PROPERTY_RATING']);
        while ($x = $r->Fetch()) {
            $pid = (string)$x['PROPERTY_PRODUCT_VALUE'];
            $rv[$pid][0] = ($rv[$pid][0] ?? 0) + max(1, min(5, (int)$x['PROPERTY_RATING_VALUE']));
            $rv[$pid][1] = ($rv[$pid][1] ?? 0) + 1;
        }
        foreach ($data as &$list) {
            foreach ($list as &$m) {
                if (isset($rv[$m['id']])) {
                    $m['rv'] = [round($rv[$m['id']][0] / $rv[$m['id']][1], 1), $rv[$m['id']][1]];
                }
            }
            unset($m);
        }
        unset($list);
    }

    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($data);
    return $data;
}

// Блок страницы из одноэлементного ИБ: поля по коду свойства в нижнем регистре
function bt_block(string $code): array
{
    return bt_blocks($code, 1)[0] ?? [];
}

// Элементы ИБ в формате bt_block + название и HTML анонса
function bt_blocks(string $code, int $limit = 0): array
{
    $ibId = bt_iblock($code);
    if (!$ibId) {
        return [];
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_blocks_' . $code . '_' . $limit, '/bt/blocks')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/blocks');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
    $list = [];
    $r = \CIBlockElement::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y'], false, $limit ? ['nTopCount' => $limit] : false,
        ['ID', 'IBLOCK_ID', 'NAME', 'CODE', 'PREVIEW_PICTURE', 'PREVIEW_TEXT', 'PREVIEW_TEXT_TYPE']);
    while ($el = $r->GetNextElement()) {
        $f = $el->GetFields();
        $b = ['id' => (int)$f['ID'], 'name' => $f['~NAME'], 'code' => (string)$f['CODE'],
            'html' => $f['PREVIEW_TEXT_TYPE'] === 'html' ? trim((string)$f['~PREVIEW_TEXT']) : nl2br(htmlspecialcharsbx(trim((string)$f['~PREVIEW_TEXT'])), false)];
        $b['pic'] = bt_img($f['PREVIEW_PICTURE'], 1000, 1000);
        $b['pic_id'] = (int)$f['PREVIEW_PICTURE'];
        foreach ($el->GetProperties() as $pc => $p) {
            $k = strtolower($pc);
            if ($p['PROPERTY_TYPE'] === 'F') {
                $b[$k] = $p['VALUE'] ? \CFile::GetPath($p['VALUE']) : '';
            } elseif ($p['MULTIPLE'] === 'Y') {
                $b[$k] = [];
                foreach ((array)$p['~VALUE'] as $i => $v) {
                    $b[$k][] = [trim((string)$v), trim((string)($p['~DESCRIPTION'][$i] ?? ''))];
                }
            } elseif (($p['USER_TYPE'] ?? '') === 'HTML') {
                $b[$k] = trim((string)($p['~VALUE']['TEXT'] ?? ''));
            } else {
                $b[$k] = trim((string)$p['~VALUE']);
            }
        }
        $list[] = $b;
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($list);
    return $list;
}

// Плашка «Демо» с описанием ИБ (что запросить у клиента); включается опцией bt/demo_notes = Y
function bt_demo_note(string $code, bool $on): string
{
    if (!$on || \Bitrix\Main\Config\Option::get('bt', 'demo_notes', 'N') !== 'Y') {
        return '';
    }
    $d = trim(strip_tags((string)(\CIBlock::GetArrayByID(bt_iblock($code), 'DESCRIPTION') ?? '')));
    return '<div class="demo-note"><b>Демо-данные</b>' . ($d !== '' ? ' ' . htmlspecialcharsbx($d) : '') . '</div>';
}

// Карточки спискового ИБ: название, анонс, картинка, иконка
function bt_list(string $code): array
{
    $ibId = bt_iblock($code);
    if (!$ibId) {
        return [];
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_list_' . $code, '/bt/blocks')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/blocks');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
    $list = [];
    $props = [];
    foreach (['ICON', 'LINK', 'DEMO'] as $pc) {
        if (\CIBlockProperty::GetList([], ['IBLOCK_ID' => $ibId, 'CODE' => $pc])->Fetch()) {
            $props[] = 'PROPERTY_' . $pc;
        }
    }
    $r = \CIBlockElement::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y'], false, false,
        array_merge(['ID', 'IBLOCK_ID', 'NAME', 'PREVIEW_TEXT', 'PREVIEW_TEXT_TYPE', 'PREVIEW_PICTURE'], $props));
    while ($f = $r->GetNext()) {
        $list[] = [
            'name' => $f['~NAME'], 'text' => trim(strip_tags((string)$f['~PREVIEW_TEXT'])),
            'pic' => bt_img($f['PREVIEW_PICTURE'], 1000, 1000),
            'icon' => bt_svg((int)($f['PROPERTY_ICON_VALUE'] ?? 0)),
            'link' => trim((string)($f['~PROPERTY_LINK_VALUE'] ?? '')),
            'demo' => !empty($f['PROPERTY_DEMO_VALUE']),
        ];
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($list);
    return $list;
}

// Своя страница специалиста — только если заполнены код и биография
function bt_experts(): array
{
    $ibId = bt_iblock('about_team');
    if (!$ibId) {
        return [];
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_experts', '/bt/blocks')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/blocks');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
    $list = [];
    $r = \CIBlockElement::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y'], false, false,
        ['ID', 'IBLOCK_ID', 'CODE', 'NAME', 'PREVIEW_TEXT', 'PREVIEW_PICTURE', 'DETAIL_TEXT', 'DETAIL_TEXT_TYPE']);
    while ($o = $r->GetNextElement()) {
        $f = $o->GetFields();
        $p = $o->GetProperties();
        $vals = fn(string $c) => array_values(array_filter(array_map(fn($v) => trim((string)$v), (array)($p[$c]['~VALUE'] ?? [])), 'strlen'));
        $bio = trim((string)$f['~DETAIL_TEXT']);
        $bio = $bio !== '' && $f['DETAIL_TEXT_TYPE'] !== 'html' ? '<p>' . nl2br(htmlspecialcharsbx($bio)) . '</p>' : $bio;
        $code = trim((string)$f['~CODE']);
        $list[(int)$f['ID']] = [
            'id' => (int)$f['ID'], 'name' => $f['~NAME'], 'job' => trim(strip_tags((string)$f['~PREVIEW_TEXT'])),
            'pic' => bt_img($f['PREVIEW_PICTURE'], 1000, 1000), 'bio' => $bio,
            'spec' => $vals('SPECIALIZATION'), 'edu' => trim((string)($p['EDUCATION']['~VALUE']['TEXT'] ?? '')), 'profiles' => $vals('PROFILES'),
            'url' => $code !== '' && $bio !== '' ? '/o-kompanii/komanda/' . $code . '/' : '',
        ];
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($list);
    return $list;
}

// Отзывы о компании; благодарственные письма: картинки — в просмотр, PDF — ссылкой
function bt_reviews(): array
{
    $ibId = bt_iblock('reviews');
    if (!$ibId) {
        return [];
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_reviews', '/bt/blocks')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/blocks');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
    $list = [];
    $r = \CIBlockElement::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y', 'PROPERTY_PRODUCT' => false], false, false, ['ID', 'IBLOCK_ID', 'NAME', 'PREVIEW_TEXT', 'DATE_CREATE']);
    while ($ob = $r->GetNextElement()) {
        $f = $ob->GetFields();
        $p = $ob->GetProperties();
        $ts = ($p['DATE']['VALUE'] ?? '') !== '' ? MakeTimeStamp($p['DATE']['VALUE']) : 0;
        $docs = [];
        foreach ((array)($p['LETTER']['VALUE'] ?? []) as $i => $fid) {
            $file = $fid ? \CFile::GetFileArray($fid) : null;
            if (!$file) {
                continue;
            }
            $pdf = str_ends_with(strtolower($file['FILE_NAME']), '.pdf');
            $docs[] = ['pdf' => $pdf, 'src' => $pdf ? $file['SRC'] : bt_img($fid, 1800, 1800), 'th' => $pdf ? '' : bt_img($fid, 160, 220),
                'cap' => trim((string)($p['LETTER']['DESCRIPTION'][$i] ?? '')) ?: 'Благодарственное письмо'];
        }
        $list[] = [
            'id' => (int)$f['ID'], 'name' => $f['~NAME'], 'text' => trim(strip_tags((string)$f['~PREVIEW_TEXT'])),
            'date' => $ts ? FormatDate('j F Y', $ts) : '', 'iso' => date('Y-m-d', $ts ?: MakeTimeStamp($f['DATE_CREATE'])),
            'company' => trim((string)($p['COMPANY']['VALUE'] ?? '')), 'rating' => (int)($p['RATING']['VALUE'] ?? 0),
            'logo' => bt_img((int)($p['LOGO']['VALUE'] ?? 0), 96, 96),
            'docs' => $docs,
        ];
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($list);
    return $list;
}

// ID элементов с галочкой «Показывать на главной»
function bt_main_ids(string $code): array
{
    $ibId = bt_iblock($code);
    if (!$ibId) {
        return [];
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_main_ids_' . $code, '/bt/blocks')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/blocks');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
    $ids = [];
    $r = \CIBlockElement::GetList([], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y', 'PROPERTY_SHOW_MAIN_VALUE' => 'Да'], false, false, ['ID']);
    while ($x = $r->Fetch()) {
        $ids[] = (int)$x['ID'];
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($ids);
    return $ids;
}

// Без микроданных schema.org — для неглавных карточек на странице (рекомендации к товару)
function bt_nomicro(string $html): string
{
    $html = preg_replace('~<(meta|link)\s+itemprop="[^"]*"[^>]*>~i', '', $html);
    return preg_replace('~\s(itemscope|itemtype="[^"]*"|itemprop="[^"]*"|itemid="[^"]*")~i', '', $html);
}

// Отправка: BT_reviewForm (ui.js) → /local/ajax/review.php, отзыв уходит на проверку
function bt_review_form(array $o = []): string
{
    $e = fn($s) => htmlspecialcharsbx((string)$s);
    $product = (int)($o['product'] ?? 0);
    $pdf = !$product;
    $pick = '';
    foreach (range(1, 5) as $i) {
        $pick .= '<button type="button" class="btn btn--xs' . ($i < 5 ? ' btn--ghost' : '') . '" data-r="' . $i . '">' . $i . '</button>';
    }
    $fileNote = $pdf ? 'до 5 файлов, JPG, PNG или PDF' : 'до 5 файлов, JPG или PNG';
    return '<div class="revform" data-review' . ($product ? ' data-product="' . $product . '"' : '') . '>'
        . '<div class="field"><label>Оценка *</label><div class="rpick" data-rpick>' . $pick . '</div></div>'
        . '<div class="f2"><div class="field"><label>Имя *</label><input name="name" autocomplete="given-name" maxlength="100"></div>'
        . '<div class="field"><label>E-mail</label><input name="email" type="email" autocomplete="email" maxlength="100"><span class="muted" style="font-size:12px">Не публикуется</span></div></div>'
        . ($product ? '<div class="field"><label>На какой машине готовили</label><input name="machine" maxlength="150" placeholder="Например, Jetinno JL15 (VIVA)"></div>'
            : '<div class="field"><label>Компания</label><input name="company" autocomplete="organization" maxlength="150" placeholder="Если пишете от организации"></div>')
        . '<div class="field"><label>' . ($product ? 'Комментарий' : 'Отзыв') . ' *</label><textarea name="text" rows="4" maxlength="3000" placeholder="' . $e($o['placeholder'] ?? 'Что понравилось, что можно улучшить') . '"></textarea></div>'
        . '<div class="field"><label>' . ($pdf ? 'Фото или благодарственное письмо' : 'Фото') . ' <span class="muted" style="font-weight:400;text-transform:none;letter-spacing:0">— ' . $fileNote . '</span></label>'
        . '<label class="drop"><input type="file" accept="image/png,image/jpeg' . ($pdf ? ',application/pdf' : '') . '" multiple hidden>'
        . '<span class="drop__i">' . bt_icon('camera') . '</span><span class="drop__t"><b>Перетащите ' . ($pdf ? 'файлы' : 'фото') . ' сюда</b><small>или нажмите, чтобы выбрать — ' . $fileNote . '</small></span></label>'
        . '<div class="thumbs"></div></div>'
        . '<label class="check check--top" style="margin:4px 0 18px"><input type="checkbox" data-agree> <span>Даю <a class="link" href="/soglasie-na-obrabotku/" target="_blank">согласие на обработку персональных данных</a> и принимаю <a class="link" href="/polzovatelskoe-soglashenie/" target="_blank">пользовательское соглашение</a></span></label>'
        . '<input type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px">'
        . '<button class="btn" type="button" data-send>Отправить отзыв</button><p class="err-form" data-err role="alert"></p></div>';
}

// Одна на все страницы; «Читать полностью» открывает окно (ui.js)
function bt_rev_card(array $r): string
{
    $e = fn($s) => htmlspecialcharsbx((string)$s);
    $av = $r['logo'] !== ''
        ? '<img class="rev__av" src="' . $e($r['logo']) . '" alt="" width="44" height="44" loading="lazy">'
        : '<span class="rev__av" aria-hidden="true">' . $e(mb_substr($r['name'], 0, 1)) . '</span>';
    $docs = '';
    foreach ($r['docs'] as $d) {
        $docs .= $d['pdf']
            ? '<a class="rev__doc rev__doc--pdf" href="' . $e($d['src']) . '" target="_blank" rel="noopener"><span>PDF</span>' . $e($d['cap']) . '</a>'
            : '<a class="rev__doc" href="' . $e($d['src']) . '" data-lbox><img src="' . $e($d['th']) . '" alt="" loading="lazy">' . $e($d['cap']) . '</a>';
    }
    // организация — та же, что в LocalBusiness на всех страницах (itemid = @id)
    $co = bt_contacts();
    $org = '<div hidden itemprop="itemReviewed" itemscope itemtype="https://schema.org/LocalBusiness" itemid="https://beverteam.ru/#org"><meta itemprop="name" content="BEVERTEAM">'
        . (($co['phone1'] ?? '') !== '' ? '<meta itemprop="telephone" content="' . $e($co['phone1']) . '">' : '')
        . '<div itemprop="address" itemscope itemtype="https://schema.org/PostalAddress"><meta itemprop="streetAddress" content="' . $e($co['street'] ?? '') . '">'
        . '<meta itemprop="addressLocality" content="' . $e($co['city'] ?? '') . '"><meta itemprop="postalCode" content="' . $e($co['zip'] ?? '') . '"></div></div>'
        . (($r['rating'] ?? 0) > 0 ? '<div hidden itemprop="reviewRating" itemscope itemtype="https://schema.org/Rating"><meta itemprop="ratingValue" content="' . (int)$r['rating'] . '"><meta itemprop="bestRating" content="5"></div>' : '');
    // без «Даты отзыва» в разметку идёт дата добавления, на странице её не показываем
    $org .= ($r['date'] === '' ? '<meta itemprop="datePublished" content="' . $r['iso'] . '">' : '')
        . (!empty($r['id']) ? '<link itemprop="url" href="https://beverteam.ru/otzyvy-o-nas/#rev' . (int)$r['id'] . '">' : '');
    return '<article class="rev"' . (!empty($r['id']) ? ' id="rev' . (int)$r['id'] . '"' : '') . ' itemscope itemtype="https://schema.org/Review">' . $org
        . '<header class="rev__hd">' . $av . '<div class="rev__who"><b itemprop="author" itemscope itemtype="https://schema.org/Person"><span itemprop="name">' . $e($r['name']) . '</span></b>'
        . ($r['company'] !== '' ? '<span>' . $e($r['company']) . '</span>' : '') . '</div>'
        . ($r['date'] !== '' ? '<time datetime="' . $r['iso'] . '" itemprop="datePublished">' . $e($r['date']) . '</time>' : '') . '</header>'
        . '<div class="rev__txt" itemprop="reviewBody">' . nl2br($e($r['text'])) . '</div>'
        . '<button class="rev__more" type="button" hidden>Читать полностью</button>'
        . ($docs !== '' ? '<div class="rev__docs">' . $docs . '</div>' : '')
        . '</article>';
}

// Строки через <br> (от трёх коротких подряд) — списком, таблицы — в обёртке с прокруткой
function bt_br_list(string $html): string
{
    $list = function (string $chunk): string {
        $items = array_values(array_filter(array_map('trim', preg_split('~<br\s*/?>~i', $chunk)), fn($s) => trim(strip_tags(str_replace('&nbsp;', ' ', $s))) !== ''));
        if (count($items) < 3 || max(array_map(fn($s) => mb_strlen(strip_tags($s)), $items)) > 160) {
            return '';
        }
        return "<ul>\n" . implode("\n", array_map(fn($s) => '<li>' . $s . '</li>', $items)) . "\n</ul>";
    };
    $html = preg_replace_callback('~<p\b[^>]*>((?:(?!</p>).)*?<br\s*/?>(?:(?!</p>).)*)</p>~isu', fn($m) => $list($m[1]) ?: $m[0], $html);
    // текст вообще без абзацев, только строки через <br>
    if (!preg_match('~<(p|ul|ol|table|div|h\d)\b~i', $html) && ($ul = $list($html)) !== '') {
        $html = $ul;
    }
    return preg_replace(['~<table\b~i', '~</table>~i'], ['<div class="tbl"><table', '</table></div>'], $html);
}

// Списки через <br> → <ul>, блок вопросов → аккордеон (FAQPage добавляет bt_faq_ld)
function bt_seo_html(string $html): string
{
    return bt_faq_html(bt_br_list($html));
}

// Вопрос — абзац на «?» (или h3) после заголовка со словом «вопрос»; ответ — блоки до следующего вопроса
function bt_faq_html(string $html): string
{
    return preg_replace_callback('~(<h2\b[^>]*>(?:(?!</h2>).)*вопрос(?:(?!</h2>).)*</h2>)(.*?)(?=<h2\b|$)~isu', function ($m) {
        preg_match_all('~<(p|ul|ol|h3|div|table)\b[^>]*>.*?</\1>~isu', $m[2], $blocks);
        $items = [];
        foreach ($blocks[0] as $i => $b) {
            $text = trim(html_entity_decode(strip_tags($b), ENT_QUOTES, 'UTF-8'));
            if ($text === '') {
                continue;
            }
            if ($blocks[1][$i] === 'h3' || ($blocks[1][$i] === 'p' && str_ends_with($text, '?'))) {
                $items[] = ['q' => $text, 'a' => ''];
            } elseif ($items) {
                $items[array_key_last($items)]['a'] .= $b;
            }
        }
        $items = array_filter($items, fn($x) => $x['a'] !== '');
        if (!$items) {
            return $m[0];
        }
        return $m[1] . '<div class="faq">' . implode('', array_map(fn($x) => '<details><summary>' . htmlspecialcharsbx($x['q']) . '</summary>' . $x['a'] . '</details>', $items)) . '</div>';
    }, $html);
}

// Спрайт иконок разделов, выводится один раз в футере; иконка — <use href="#ico-…">
// viewBox — по границам рисунка плюс половина линии: иконка ровно по центру круга
function bt_cat_sprite(): string
{
    return '<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false"><defs>   <symbol id="ico-tea" viewBox="3.25 3.25 17.5 17.5"><path d="M4 20C4 11 10 5 20 4c-1 10-7 16-16 16z"/><path d="M4 20c3-6 7-9 12-11"/></symbol>   <symbol id="ico-bean" viewBox="4.38 2.9 15.24 18.2"><ellipse cx="12" cy="12" rx="6" ry="9" transform="rotate(-30 12 12)"/><path d="M8.5 6.5c-2 5 6 8 4 12"/></symbol>   <symbol id="ico-machine" viewBox="4.25 2.25 15.5 19.5"><rect x="5" y="3" width="14" height="18" rx="2"/><rect x="8" y="6" width="8" height="4" rx="1"/><path d="M12 13v2M9 18h6"/></symbol>   <symbol id="ico-rent" viewBox="3.25 2.25 20 21"><rect x="4" y="3" width="13" height="16" rx="2"/><rect x="7" y="6" width="7" height="3.5" rx="1"/><circle cx="18" cy="18" r="4.5" class="ico-badge" style="fill:var(--lime)"/><path d="M16.6 20v-4h1.6a1.2 1.2 0 0 1 0 2.4h-2.2M16.2 19.2h2"/></symbol>   <symbol id="ico-cup" viewBox="3.25 7.25 18 13.5"><path d="M5 8h11v6a5.5 5.5 0 0 1-11 0z"/><path d="M16 10h2a2.5 2.5 0 0 1 0 5h-2M4 20h14"/></symbol> </defs></svg>';
}

// «широта,долгота» из контактов → window.BT_CO_COORDS = [долгота, широта]
function bt_map_js(): string
{
    [$lat, $lon] = array_map('floatval', array_pad(explode(',', (string)(bt_contacts()['map'] ?? '')), 2, 0));
    return $lat && $lon ? ';window.BT_CO_COORDS=' . json_encode([$lon, $lat]) : '';
}

// Окно поиска: «Часто ищут», «Предложения», разделы каталога
function bt_search_cfg(): array
{
    $styles = ['Лаймовый' => 'lime', 'Кофейный' => 'esp', 'Чёрный' => 'dark'];
    $promos = [];
    foreach (bt_blocks('search_promos') as $b) {
        $p = !empty($b['product']) ? bt_product((string)$b['product']) : null;
        $promos[] = ['k' => $b['caption'] ?? '', 't' => $b['name'], 's' => $b['text'] ?? '', 'u' => ($b['link'] ?? '') ?: ($p['url'] ?? '/catalog/'),
            'c' => $styles[$b['style'] ?? ''] ?? 'dark', 'img' => $b['pic'] ?: ($p['img'] ?? ''), 'w' => str_starts_with($b['show'] ?? '', 'Рядом') ? 'none' : 'empty'];
    }
    return [
        'hints' => array_column(bt_blocks('search_hints'), 'name'),
        'promos' => $promos,
        'secs' => array_map(fn($t) => ['t' => $t['name'], 'u' => $t['url'], 'i' => $t['icon'] ?? 'cup'], bt_home_tiles()),
        'alias' => bt_search_alias(),
    ];
}

// Написания слова кириллицей и латиницей («джетино» → Jetinno); слова в нижнем регистре, ё = е
function bt_search_alias(): array
{
    return [
        ['jetinno', 'джетинно', 'джетино', 'жетино', 'джитино', 'йетино'],
        ['botanica', 'ботаника', 'botanika'],
        ['delonghi', 'de’longhi', "de'longhi", 'делонги', 'делонжи', 'делонги'],
        ['saeco', 'саеко', 'саэко', 'сайко'],
        ['philips', 'филипс', 'филипс'],
        ['jura', 'юра', 'джура'],
        ['melitta', 'мелитта', 'мелита'],
        ['nivona', 'нивона'],
        ['krups', 'крупс'],
        ['bosch', 'бош'],
        ['puer', 'пуэр', 'пуер'],
        ['oolong', 'улун'],
        ['matcha', 'матча', 'маття'],
        ['earl grey', 'эрл грей', 'эрлгрей'],
        ['drip', 'дрип'],
        ['espresso', 'эспрессо', 'экспрессо'],
        ['cappuccino', 'капучино', 'капуччино'],
        ['latte', 'латте', 'лате'],
    ];
}

// Логика живого поиска из ui.js (paintResults): слова в любом порядке без окончаний, бренды кириллицей и латиницей,
// другая раскладка — если по набранному пусто; название весит больше описания
function bt_search(string $q): array
{
    $norm = fn(string $s) => preg_replace(['/([a-zа-я])(\d)/u', '/(\d)([a-zа-я])/u'], '$1 $2', str_replace('ё', 'е', mb_strtolower($s)));
    $stem = fn(string $w) => mb_strlen($w) >= 7 ? mb_substr($w, 0, -2) : (mb_strlen($w) >= 5 ? mb_substr($w, 0, -1) : $w);
    $alias = bt_search_alias();
    // слово запроса → все его написания (основы)
    $alts = function (string $w) use ($alias, $stem, $norm): array {
        foreach ($alias as $g) {
            foreach ($g as $a) {
                if (str_starts_with($norm($a), $w) || str_starts_with($w, $stem($norm($a)))) {
                    return array_map(fn($x) => $stem($norm($x)), $g);
                }
            }
        }
        return [$stem($w)];
    };
    $run = function (string $q) use ($norm, $alts): array {
        $words = array_values(array_filter(preg_split('/[\s,.;:!?«»"()\-]+/u', $norm($q))));
        if (!$words) {
            return [[], [], []];
        }
        $ws = array_map($alts, $words);
        $hit = fn(string $h) => !array_filter($ws, fn($alt) => !array_filter($alt, fn($a) => str_contains($h, $a)));
        // 0 — название = запрос, 1 — начинается с него, 2 — слова запроса отдельными словами («кофе», не «кофемашина»),
        // 3 — внутри слов названия, 4 — совпало только описание
        $rank = function (string $title) use ($norm, $q, $ws): int {
            $t = $norm($title);
            $qq = $norm(trim($q));
            if ($t === $qq) {
                return 0;
            }
            if (str_starts_with($t, $qq)) {
                return 1;
            }
            $tw = preg_split('/[^a-zа-я0-9]+/u', $t);
            $whole = fn(array $alt) => array_filter($tw, fn($x) => array_filter($alt, fn($a) => str_starts_with($x, $a) && mb_strlen($x) - mb_strlen($a) <= 3));
            if (!array_filter($ws, fn($alt) => !$whole($alt))) {
                return 2;
            }
            return !array_filter($ws, fn($alt) => !array_filter($alt, fn($a) => str_contains($t, $a))) ? 3 : 4;
        };
        $pick = function (array $items, callable $title, callable $hay) use ($hit, $rank, $norm): array {
            $out = [];
            foreach ($items as $i => $it) {
                if ($hit($norm($hay($it)))) {
                    $out[] = [$rank($title($it)), $i, $it];
                }
            }
            usort($out, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            return array_column($out, 2);
        };
        // группа товара — частью названия: «кофе» находит сорта BOTANICA раньше кофемашин
        $group = ['coffee' => 'кофе в зернах', 'tea' => 'чай', 'machines' => 'кофемашина', 'acc' => 'аксессуары', 'rent' => 'аренда кофемашины'];
        $prods = [];
        foreach (bt_catalog_data() as $g => $list) {
            foreach ($list as $m) {
                $prods[$m['code']] ??= $m + ['_g' => $group[$g] ?? ''];
            }
        }
        return [
            $pick(array_values($prods), fn($m) => $m['_g'] . ' ' . $m['n'], fn($m) => $m['_g'] . ' ' . $m['n'] . ' ' . $m['par'] . ' ' . $m['code']),
            $pick(bt_search_pages(), fn($p) => $p['t'], fn($p) => $p['t'] . ' ' . $p['d'] . ' ' . $p['k']),
            $pick(bt_posts(), fn($p) => $p['t'], fn($p) => $p['t'] . ' ' . $p['lead'] . ' ' . $p['cat'] . ' ' . implode(' ', $p['tags'] ?? [])),
        ];
    };
    $res = $run($q);
    $used = $q;
    if (!array_filter($res) && ($fixed = bt_layout_swap($q)) !== '') {
        $alt = $run($fixed);
        if (array_filter($alt)) {
            [$res, $used] = [$alt, $fixed];
        }
    }
    return ['q' => $used, 'fixed' => $used !== $q, 'prod' => $res[0], 'pages' => $res[1], 'posts' => $res[2]];
}

// «rjat» → «кофе», «ощеттщ» → «jetinno»; '' — если переключать нечего
function bt_layout_swap(string $q): string
{
    $en = str_split('qwertyuiop[]asdfghjkl;\'zxcvbnm,.`');
    $ru = mb_str_split('йцукенгшщзхъфывапролджэячсмитьбюё');
    $lower = mb_strtolower($q);
    $toRu = preg_match('/[a-z]/', $lower) && !preg_match('/[а-яё]/u', $lower);
    $toEn = !$toRu && preg_match('/[а-яё]/u', $lower) && !preg_match('/[a-z]/', $lower);
    if (!$toRu && !$toEn) {
        return '';
    }
    return strtr($lower, $toRu ? array_combine($en, $ru) : array_combine($ru, $en));
}

// Иконка из файла: SVG встраиваем (цвет — от родителя через currentColor), PNG — картинкой
function bt_svg(int $fileId): string
{
    $path = $fileId ? (string)\CFile::GetPath($fileId) : '';
    if ($path === '') {
        return '';
    }
    if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'svg') {
        return '<img src="' . htmlspecialcharsbx($path) . '" alt="" width="24" height="24">';
    }
    $svg = (string)@file_get_contents($_SERVER['DOCUMENT_ROOT'] . $path);
    $svg = preg_replace(['/<\?xml.*?\?>|<!--.*?-->|<script.*?<\/script>/si', '/\son\w+="[^"]*"/i'], '', $svg);
    $svg = preg_replace('/\s(fill|stroke)="(?!none|currentColor)[^"]*"/i', ' $1="currentColor"', $svg);
    return preg_replace('/<svg\b/i', '<svg aria-hidden="true" focusable="false"', trim($svg), 1);
}

// Ссылка #zayavka открывает попап заявки, тема = текст кнопки
function bt_btn(string $text, string $link, string $cls = 'btn', string $attrs = ''): string
{
    if ($text === '') {
        return '';
    }
    $e = fn($s) => htmlspecialcharsbx($s);
    if ($link === '#zayavka') {
        return '<a class="' . $cls . '" href="/kontakty/#form" data-lead="' . $e($text) . '"' . $attrs . '>' . $e($text) . '</a>';
    }
    return '<a class="' . $cls . '" href="' . $e($link ?: '#') . '"' . $attrs . '>' . $e($text) . '</a>';
}

// Переносы строк из поля, выделенная часть — в теге $tag
function bt_title(string $title, string $mark = '', string $tag = 'em'): string
{
    $h = nl2br(htmlspecialcharsbx($title), false);
    if ($mark !== '') {
        $m = htmlspecialcharsbx($mark);
        $pos = mb_strpos($h, $m);
        if ($pos !== false) {
            $h = mb_substr($h, 0, $pos) . "<$tag>" . $m . "</$tag>" . mb_substr($h, $pos + mb_strlen($m));
        }
    }
    return $h;
}

// Материалы журнала в формате BT_POSTS из ui.js
function bt_posts(): array
{
    $ibId = bt_iblock('journal');
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_posts', '/bt/journal')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/journal');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
    $posts = [];
    $r = \CIBlockElement::GetList(['ACTIVE_FROM' => 'DESC', 'SORT' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y', 'ACTIVE_DATE' => 'Y'], false, false,
        ['ID', 'IBLOCK_ID', 'IBLOCK_SECTION_ID', 'NAME', 'CODE', 'TAGS', 'ACTIVE_FROM', 'DATE_CREATE', 'PREVIEW_TEXT', 'PREVIEW_PICTURE', 'DETAIL_PAGE_URL', 'PROPERTY_KIND', 'PROPERTY_RUBRIC', 'PROPERTY_READ_TIME']);
    while ($f = $r->GetNext()) {
        $posts[] = bt_post_data($f);
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($posts);
    return $posts;
}

// Ждёт выборку с IBLOCK_SECTION_ID и PROPERTY_KIND/RUBRIC/READ_TIME; рубрика — раздел ИБ
function bt_post_data(array $f): array
{
    $kind = 'article';
    if (!empty($f['PROPERTY_KIND_ENUM_ID'])) {
        $kind = \CIBlockPropertyEnum::GetByID($f['PROPERTY_KIND_ENUM_ID'])['XML_ID'] ?? 'article';
    }
    $date = $f['ACTIVE_FROM'] ?: $f['DATE_CREATE'];
    return [
        'id' => $f['CODE'], 'kind' => $kind, 'cat' => bt_blog_rubrics()[(int)($f['IBLOCK_SECTION_ID'] ?? 0)]['name'] ?? (($f['~PROPERTY_RUBRIC_VALUE'] ?? '') ?: ($kind === 'news' ? 'Новости' : 'Статьи')),
        'rub' => bt_blog_rubrics()[(int)($f['IBLOCK_SECTION_ID'] ?? 0)]['url'] ?? '',
        'tags' => bt_tags_split((string)($f['~TAGS'] ?? $f['TAGS'] ?? '')),
        'd' => $date ? date('Y-m-d', MakeTimeStamp($date)) : '', 't' => $f['~NAME'], 'lead' => trim(strip_tags((string)$f['~PREVIEW_TEXT'])),
        'min' => (int)($f['PROPERTY_READ_TIME_VALUE'] ?? 0), 'url' => $f['~DETAIL_PAGE_URL'],
        'img' => bt_img($f['PREVIEW_PICTURE'], 1040, 650, BX_RESIZE_IMAGE_EXACT),
    ];
}

function bt_date_ru(string $iso): string
{
    $m = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
    $t = strtotime($iso);
    return $t ? date('j', $t) . ' ' . $m[date('n', $t) - 1] . ' ' . date('Y', $t) : '';
}

// Карточка под оглавлением статьи: своя для рубрики, иначе общая
// #PRICE# — «от N ₽» по разделу из ссылки; без картинки — фото самого дешёвого товара раздела
function bt_journal_promo(int $sectionId): ?array
{
    $all = bt_blocks('journal_promo');
    $b = null;
    foreach ($all as $x) {
        $rub = array_filter(array_map(fn($v) => (int)$v[0], $x['rubrics'] ?? []));
        if ($rub ? in_array($sectionId, $rub, true) : !$b) {
            $b = $x;
            if ($rub) {
                break;
            }
        }
    }
    if (!$b || ($b['btn_link'] ?? '') === '') {
        return null;
    }
    $link = $b['btn_link'];
    $group = ['/catalog/kofe/' => 'coffee', '/catalog/chay/' => 'tea', '/catalog/professionalnye-kofemashiny/' => 'machines', '/catalog/aksessuary/' => 'acc', '/arenda-kofemashin/' => 'rent', '/servis/remont-kofemashin/' => 'machines'];
    $items = bt_catalog_data()[$group[strtok($link, '?#')] ?? ''] ?? [];
    usort($items, fn($a, $c) => $a['p'] <=> $c['p']);
    $text = (string)($b['text'] ?? '');
    $text = trim(str_contains($text, '#PRICE#') ? ($items ? str_replace('#PRICE#', 'от ' . bt_fmt((float)$items[0]['p']), $text) : preg_replace('~,?\s*#PRICE#~u', '', $text)) : $text);
    return ['title' => ($b['title'] ?? '') ?: $b['name'], 'text' => strip_tags($text), 'btn' => ($b['btn_text'] ?? '') ?: 'Подробнее', 'link' => $link,
        'img' => bt_img($b['pic_id'], 160, 160) ?: ($items[0]['img'] ?? '')];
}

// Серверная копия BT_postCard() из ui.js; без фото — заглушка (рисует BT_phFit)
function bt_post_card(array $p): string
{
    $e = fn($s) => htmlspecialcharsbx((string)$s);
    $img = $p['img'] ? '<img src="' . $e($p['img']) . '" alt="' . $e($p['t']) . '" loading="lazy" width="520" height="293">'
        : '<img src="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==" data-ph="' . $e($p['cat']) . '" data-ph-t="' . $e($p['t']) . '" alt="' . $e($p['t']) . '" width="520" height="293">';
    return '<a class="ncard" href="' . $e($p['url']) . '"><span class="ncard__ph">' . $img . '<span class="tag ncard__cat">' . $e($p['cat']) . '</span></span>'
        . '<div class="ncard__b"><div class="ncard__m"><time datetime="' . $e($p['d']) . '">' . bt_date_ru($p['d']) . '</time>'
        . ($p['kind'] === 'news' && $p['cat'] !== 'Новости' ? '<span class="tag tag--n">Новость</span>' : '')
        . (!empty($p['draft']) ? '<span class="tag tag--draft">Черновик</span>' : '') . '</div>'
        . '<div class="ncard__t th th3"><span>' . $e($p['t']) . '</span></div><p>' . $e($p['lead']) . '</p></div></a>';
}

// Метки #RENT_…# в текстах — по активным моделям аренды
// Без кеша Битрикса: вызывается из обработчика буфера, а кеш открывает свой буфер — фатальная ошибка
function bt_rent_tokens(): array
{
    if (!Loader::includeModule('iblock')) {
        return [];
    }
    $price = $kg = $names = $desc = [];
    $lc = fn($s) => mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    $r = \CIBlockElement::GetList(['SORT' => 'ASC'], ['IBLOCK_CODE' => 'rent', 'ACTIVE' => 'Y'], false, false,
        ['ID', 'NAME', 'PROPERTY_PRICE_MONTH', 'PROPERTY_FREE_FROM_KG', 'PROPERTY_AUDIENCE', 'PROPERTY_CUPS_PER_DAY', 'PROPERTY_FEATURE']);
    while ($f = $r->Fetch()) {
        $price[] = (float)$f['PROPERTY_PRICE_MONTH_VALUE'];
        (int)$f['PROPERTY_FREE_FROM_KG_VALUE'] > 0 and $kg[] = (int)$f['PROPERTY_FREE_FROM_KG_VALUE'];
        $names[] = $n = trim(preg_replace('/^(Аренда\s+)?(кофемашины\s+)?(Jetinno\s+)?/iu', '', $f['NAME']));
        $cups = (int)$f['PROPERTY_CUPS_PER_DAY_VALUE'];
        $desc[] = 'Jetinno ' . $n . ' — ' . implode(', ', array_filter([$lc((string)$f['PROPERTY_AUDIENCE_VALUE']),
            $cups ? 'до ' . $cups . ' чашек в день' : '', $lc((string)($f['PROPERTY_FEATURE_VALUE'] ?? ''))]));
    }
    if (!$price) {
        return [];
    }
    $last = array_pop($names);
    return [
        '#RENT_FROM#' => bt_fmt(min($price)),
        '#RENT_FREE_KG#' => $kg ? (string)min($kg) : '',
        '#RENT_MODELS#' => 'Jetinno ' . ($names ? implode(', ', $names) . ' и ' : '') . $last,
        '#RENT_MODELS_DESC#' => implode('. ', $desc) . '.',
    ];
}

// main:OnEndBufferContent: метки #RENT_…# → значения
function bt_tokens_buffer(&$content): void
{
    if (defined('ADMIN_SECTION') || !str_contains($content, '#RENT_')) {
        return;
    }
    $content = strtr($content, bt_rent_tokens());
}

// main:OnEndBufferContent: скрипт шаблона с defer — встроенные скрипты страниц ждут DOMContentLoaded
function bt_defer_buffer(&$content): void
{
    if (!defined('ADMIN_SECTION')) {
        $content = preg_replace('#<script\s+src="(/bitrix/cache/js/' . SITE_ID . '/beverteam/template_[^"]+)"></script>#', '<script defer src="$1"></script>', $content, 1);
    }
}

// main:OnEndBufferContent: неразрывные пробелы в числах, суммах и датах («8 000 ₽», «до 17:00»)
// Только текст между тегами HTML-страниц: скрипты, стили, атрибуты и не-HTML не трогаем
function bt_nbsp_buffer(&$content): void
{
    if (defined('ADMIN_SECTION') || stripos(substr($content, 0, 300), '<html') === false && stripos(substr($content, 0, 300), '<!doctype') === false) {
        return;
    }
    static $re = null;
    $re ??= (function () {
        $mon = 'января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря';
        return [
            '/(?<=\d) (?=\d{3}(?!\d))/u' => "\u{A0}",                                   // 8 000
            '/(?<=\d) (?=[\p{L}₽%°])/u' => "\u{A0}",                                    // 8 000 ₽, 250 г, 20 октября, 2 рабочих дня
            '/(?<=' . $mon . ') (?=\d{4})/u' => "\u{A0}",                               // октября 2026
            '/(?<![\p{L}\d])(с|со|до|от|по|в|во|на|за|из|к|у|о|об|около|после|через|более|менее|свыше|всего|№) (?=[\d+])/iu' => "$1\u{A0}", // до 17:00
            '/(?<=\+\d) (?=\d)/u' => "\u{A0}",                                          // +7 995
            '/(?<=\S) (?=—)/u' => "\u{A0}",                                             // тире не начинает строку
        ];
    })();
    $content = preg_replace_callback('~(<(script|style|textarea|pre|code)\b.*?</\2\s*>|<!--.*?-->|<[^>]*>)|([^<]+)~is',
        fn($m) => isset($m[3]) && $m[3] !== '' && preg_match('/\d|—/u', $m[3]) ? preg_replace(array_keys($re), $re, $m[3]) : $m[0], $content) ?? $content;
}

// title/description — из вкладки SEO первого блока страницы, иначе переданные по умолчанию
function bt_page_seo(string $blockCode, string $title, string $description): void
{
    global $APPLICATION;
    $b = bt_block($blockCode);
    $seo = $b ? (new \Bitrix\Iblock\InheritedProperty\ElementValues(bt_iblock($blockCode), $b['id']))->getValues() : [];
    $APPLICATION->SetPageProperty('title', ($seo['ELEMENT_META_TITLE'] ?? '') ?: $title);
    $APPLICATION->SetPageProperty('description', ($seo['ELEMENT_META_DESCRIPTION'] ?? '') ?: $description);
}

function bt_rent_models(): array
{
    $ibId = bt_iblock('rent');
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_rent_models', '/bt/catalog')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/catalog');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
    $list = [];
    $r = \CIBlockElement::GetList(['SORT' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y'], false, false,
        ['ID', 'NAME', 'PREVIEW_PICTURE', 'PROPERTY_PRICE_MONTH', 'PROPERTY_AUDIENCE', 'PROPERTY_FEATURE', 'PROPERTY_CUPS_PER_DAY', 'PROPERTY_FREE_FROM_KG', 'PROPERTY_SHORT_KG_FEE', 'PROPERTY_MACHINE']);
    while ($f = $r->Fetch()) {
        $m = $f['PROPERTY_MACHINE_VALUE'] ? bt_product((string)$f['PROPERTY_MACHINE_VALUE']) : null;
        $list[] = [
            'id' => 'r' . $f['ID'], 'name' => $f['NAME'], 'url' => $m['url'] ?? '', 'buy' => $m['p'] ?? 0,
            'model' => trim(preg_replace('/^Кофемашина\s+|\s+Аренда$/u', '', $m['n'] ?? $f['NAME'])),
            'price' => (float)$f['PROPERTY_PRICE_MONTH_VALUE'], 'audience' => (string)$f['PROPERTY_AUDIENCE_VALUE'], 'feature' => (string)($f['PROPERTY_FEATURE_VALUE'] ?? ''),
            'cups' => (int)$f['PROPERTY_CUPS_PER_DAY_VALUE'], 'kg' => (int)$f['PROPERTY_FREE_FROM_KG_VALUE'], 'fee' => (float)($f['PROPERTY_SHORT_KG_FEE_VALUE'] ?? 0),
            'img' => $f['PREVIEW_PICTURE'] ? bt_img($f['PREVIEW_PICTURE'], 480, 340) : ($m['img'] ?? ''),
        ];
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($list);
    return $list;
}

// Страница модели в аренду: /arenda-kofemashin/<код товара каталога>/
function bt_rent_url(array $m): string
{
    $code = basename(rtrim((string)$m['url'], '/'));
    return $code !== '' ? '/arenda-kofemashin/' . $code . '/' : '/arenda-kofemashin/';
}

function bt_rent_by_code(string $code): ?array
{
    foreach (bt_rent_models() as $m) {
        if ($code !== '' && basename(rtrim((string)$m['url'], '/')) === $code) {
            return $m;
        }
    }
    return null;
}

// Установки «Наши клиенты»; ссылка модели — на аренду, если модель в аренде
function bt_clients(): array
{
    $ibId = bt_iblock('clients');
    if (!$ibId) {
        return [];
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_clients', '/bt/blocks')) {
        $list = $cache->getVars();
    } else {
        $cache->startDataCache();
        $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/blocks');
        $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
        $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . bt_iblock('catalog')); // названия моделей берутся из каталога
        $list = [];
        $r = \CIBlockElement::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y'], false, false, ['ID', 'IBLOCK_ID', 'NAME', 'PREVIEW_TEXT']);
        while ($el = $r->GetNextElement()) {
            $f = $el->GetFields();
            $p = $el->GetProperties();
            $photos = [];
            foreach (array_filter((array)$p['PHOTOS']['VALUE']) as $fid) {
                $photos[] = ['t' => bt_img($fid, 800, 800, BX_RESIZE_IMAGE_EXACT), 'b' => bt_img($fid, 1920, 1920)];
            }
            $list[] = [
                'id' => (int)$f['ID'], 'name' => $f['~NAME'], 'why' => trim((string)$f['~PREVIEW_TEXT']), 'city' => trim((string)$p['CITY']['~VALUE']),
                'seg' => (string)$p['SEGMENT']['VALUE_XML_ID'], 'segn' => (string)$p['SEGMENT']['~VALUE'], 'segs' => (int)($p['SEGMENT']['VALUE_SORT'] ?? 0),
                'machine' => (string)$p['MACHINE']['VALUE'], 'cups' => (int)$p['CUPS']['VALUE'], 'tone' => (string)($p['TONE']['VALUE_XML_ID'] ?? ''), 'demo' => $p['DEMO']['VALUE_XML_ID'] === 'Y', 'photos' => $photos,
            ];
        }
        $GLOBALS['CACHE_MANAGER']->EndTagCache();
        $cache->endDataCache($list);
    }
    foreach ($list as &$c) {
        $m = $c['machine'] !== '' ? bt_product($c['machine']) : null;
        $rent = $m ? bt_rent_by_code((string)$m['code']) : null;
        $c['model'] = $m ? ['n' => trim(preg_replace(['/^Кофемашина\s+/u', '/\bJl\b/u', '/\bJL\s*(\d)/u'], ['', 'JL', "JL\u{00A0}$1"], $m['n'])), 'code' => (string)$m['code'], 'img' => (string)($m['img'] ?? ''),
            'url' => $rent ? bt_rent_url($rent) : $m['url'], 'rent' => (bool)$rent] : null;
    }
    unset($c);
    return $list;
}

// [код раздела => [name, url, subs => [название подраздела => [товары bt_product]]]]
function bt_price_list(): array
{
    $catId = bt_iblock('catalog');
    if (!$catId) {
        return [];
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_price_list', '/bt/catalog')) {
        [$tree, $map] = $cache->getVars();
    } else {
        $cache->startDataCache();
        $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/catalog');
        $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $catId);
        $tree = $parent = [];
        $r = \CIBlockSection::GetList(['LEFT_MARGIN' => 'ASC'], ['IBLOCK_ID' => $catId, 'ACTIVE' => 'Y', 'GLOBAL_ACTIVE' => 'Y', '<=DEPTH_LEVEL' => 2], false,
            ['ID', 'NAME', 'CODE', 'DEPTH_LEVEL', 'IBLOCK_SECTION_ID', 'SECTION_PAGE_URL']);
        while ($s = $r->GetNext()) {
            if ((int)$s['DEPTH_LEVEL'] === 1) {
                $tree[$s['CODE']] = ['name' => $s['~NAME'], 'url' => $s['~SECTION_PAGE_URL'], 'subs' => []];
                $parent[$s['ID']] = [$s['CODE'], ''];
            } else {
                $code = $parent[$s['IBLOCK_SECTION_ID']][0] ?? '';
                $parent[$s['ID']] = [$code, $s['~NAME']];
                $code !== '' and $tree[$code]['subs'][$s['~NAME']] = [];
            }
        }
        $map = [];
        $r = \CIBlockElement::GetList(['SORT' => 'ASC', 'NAME' => 'ASC'], ['IBLOCK_ID' => $catId, 'ACTIVE' => 'Y'], false, false, ['ID', 'IBLOCK_SECTION_ID']);
        while ($f = $r->Fetch()) {
            isset($parent[$f['IBLOCK_SECTION_ID']]) and $map[] = [(string)$f['ID'], $parent[$f['IBLOCK_SECTION_ID']]];
        }
        $GLOBALS['CACHE_MANAGER']->EndTagCache();
        $cache->endDataCache([$tree, $map]);
    }
    foreach ($map as [$id, [$code, $sub]]) {
        ($m = bt_product($id)) and $tree[$code]['subs'][$sub][] = $m;
    }
    foreach ($tree as $code => &$t) {
        $t['subs'] = array_filter($t['subs']);
        $t['cnt'] = array_sum(array_map('count', $t['subs']));
    }
    unset($t);
    return array_filter($tree, fn($t) => $t['cnt'] > 0);
}

// Скидки от суммы — правила корзины с XML_ID bt_sum_* (правятся в админке): [['from' => 20000, 'pct' => 5], …] по возрастанию
function bt_sum_discounts(): array
{
    if (!\Bitrix\Main\Loader::includeModule('sale')) {
        return [];
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(3600, 'bt_sum_discounts', '/bt/sale')) {
        return $cache->getVars();
    }
    $out = [];
    $r = \Bitrix\Sale\Internals\DiscountTable::getList(['filter' => ['=ACTIVE' => 'Y', '%=XML_ID' => 'bt_sum_%'], 'select' => ['ID', 'CONDITIONS_LIST', 'ACTIONS_LIST']]);
    while ($d = $r->fetch()) {
        $from = 0;
        foreach ((array)($d['CONDITIONS_LIST']['CHILDREN'] ?? []) as $c) {
            ($c['CLASS_ID'] ?? '') === 'CondBsktAmtGroup' && ($c['DATA']['logic'] ?? '') === 'EqGr' and $from = (float)$c['DATA']['Value'];
        }
        $pct = 0;
        foreach ((array)($d['ACTIONS_LIST']['CHILDREN'] ?? []) as $a) {
            ($a['CLASS_ID'] ?? '') === 'ActSaleBsktGrp' && ($a['DATA']['Unit'] ?? '') === 'Perc' and $pct = (float)$a['DATA']['Value'];
        }
        $from > 0 && $pct > 0 and $out[] = ['from' => $from, 'pct' => $pct];
    }
    usort($out, fn($a, $b) => $a['from'] <=> $b['from']);
    $cache->startDataCache();
    $cache->endDataCache($out);
    return $out;
}

// Агент раз в час: письмо подписчикам прайса после 2 часов без правок цен (пачка правок = одно письмо)
function bt_price_notify_agent(): string
{
    $ts = bt_price_date();
    if ($ts > (int)\Bitrix\Main\Config\Option::get('bt', 'price_notified', '0') && time() - $ts >= 7200) {
        bt_price_notify_send($ts);
    }
    return 'bt_price_notify_agent();';
}

// Ставит отметку, чтобы агент не повторил; возвращает число писем
function bt_price_notify_send(int $ts): int
{
    $n = 0;
    if ($ib = bt_iblock('price_subs')) {
        $r = \CIBlockElement::GetList([], ['IBLOCK_ID' => $ib, 'ACTIVE' => 'Y'], false, false, ['ID', 'NAME', 'PROPERTY_TOKEN']);
        while ($s = $r->Fetch()) {
            if (check_email($s['NAME'], true) && $s['PROPERTY_TOKEN_VALUE']) {
                \CEvent::Send('BT_PRICE_CHANGED', 's1', ['EMAIL_TO' => $s['NAME'], 'TOKEN' => $s['PROPERTY_TOKEN_VALUE'], 'DATE' => FormatDate('j F Y', $ts)]);
                $n++;
            }
        }
    }
    \Bitrix\Main\Config\Option::set('bt', 'price_notified', (string)max($ts, bt_price_date()));
    return $n;
}

// Адрес попадает в journal_subs выключенным, включается по ссылке из письма BT_JOURNAL_CONFIRM
function bt_journal_subscribe(string $email): bool
{
    if (!($ib = bt_iblock('journal_subs'))) {
        return false;
    }
    $email = mb_strtolower($email);
    $el = \CIBlockElement::GetList([], ['IBLOCK_ID' => $ib, '=NAME' => $email], false, false, ['ID', 'ACTIVE', 'PROPERTY_TOKEN'])->Fetch();
    if ($el && $el['ACTIVE'] === 'Y') {
        return true;
    }
    $token = (string)($el['PROPERTY_TOKEN_VALUE'] ?? '');
    if (!$el) {
        $token = md5(random_bytes(16));
        if (!(new \CIBlockElement())->Add(['IBLOCK_ID' => $ib, 'NAME' => $email, 'ACTIVE' => 'N', 'PROPERTY_VALUES' => ['TOKEN' => $token]])) {
            return false;
        }
    } elseif ($token === '') {
        $token = md5(random_bytes(16));
        \CIBlockElement::SetPropertyValuesEx($el['ID'], $ib, ['TOKEN' => $token]);
    }
    \CEvent::Send('BT_JOURNAL_CONFIRM', 's1', ['EMAIL_TO' => $email, 'TOKEN' => $token]);
    return true;
}

// Агент раз в сутки: 1-го числа подборка, если с прошлой вышло не меньше bt/journal_digest_min материалов
function bt_journal_digest_agent(): string
{
    if ((int)date('j') === 1 && \Bitrix\Main\Config\Option::get('bt', 'journal_digest_month') !== date('Y-m')) {
        \Bitrix\Main\Config\Option::set('bt', 'journal_digest_month', date('Y-m'));
        bt_journal_digest_send();
    }
    return 'bt_journal_digest_agent();';
}

// $to — тестовая отправка: только ему, без порога и без сдвига отметки «прошлая подборка»
function bt_journal_digest_send(string $to = ''): int
{
    $opt = fn(string $k, string $d = '') => \Bitrix\Main\Config\Option::get('bt', $k, $d);
    $posts = [];
    $r = \CIBlockElement::GetList(['ACTIVE_FROM' => 'DESC'], ['IBLOCK_ID' => bt_iblock('journal'), 'ACTIVE' => 'Y', 'ACTIVE_DATE' => 'Y',
        '>DATE_ACTIVE_FROM' => ConvertTimeStamp((int)$opt('journal_digest_last', '0'), 'FULL')], false, false,
        ['ID', 'IBLOCK_ID', 'IBLOCK_SECTION_ID', 'NAME', 'CODE', 'TAGS', 'ACTIVE_FROM', 'DATE_CREATE', 'PREVIEW_TEXT', 'PREVIEW_PICTURE', 'DETAIL_PAGE_URL', 'PROPERTY_KIND', 'PROPERTY_RUBRIC', 'PROPERTY_READ_TIME']);
    while ($f = $r->GetNext()) {
        $posts[] = bt_post_data($f);
    }
    if ($to !== '' && !$posts) {
        $posts = array_slice(bt_posts(), 0, 5);
    }
    if (!$posts || ($to === '' && count($posts) < max(1, (int)$opt('journal_digest_min', '5')))) {
        return 0;
    }
    $html = bt_journal_digest_html(array_slice($posts, 0, 10), bt_mail_host('s1'));
    $n = 0;
    $r = \CIBlockElement::GetList([], ['IBLOCK_ID' => bt_iblock('journal_subs'), 'ACTIVE' => 'Y'] + ($to !== '' ? ['=NAME' => mb_strtolower($to)] : []),
        false, false, ['ID', 'NAME', 'PROPERTY_TOKEN']);
    while ($s = $r->Fetch()) {
        if (check_email($s['NAME'], true) && $s['PROPERTY_TOKEN_VALUE']) {
            \CEvent::Send('BT_JOURNAL_DIGEST', 's1', ['EMAIL_TO' => $s['NAME'], 'TOKEN' => $s['PROPERTY_TOKEN_VALUE'], 'POSTS' => $html]);
            $n++;
        }
    }
    if ($to === '') {
        \Bitrix\Main\Config\Option::set('bt', 'journal_digest_last', (string)time());
    }
    return $n;
}

function bt_journal_digest_html(array $posts, string $host): string
{
    $e = fn($s) => htmlspecialcharsbx($s);
    $font = 'font-family:Manrope,Arial,Helvetica,sans-serif;';
    $out = '';
    foreach ($posts as $p) {
        $url = $e($host . $p['url']);
        $lead = mb_strlen($p['lead']) > 180 ? rtrim(mb_substr($p['lead'], 0, 180), ' ,.;:') . '…' : $p['lead'];
        // в письме JPG, а не WebP: почтовые клиенты WebP показывают не все
        $img = $p['img'];
        if (preg_match('~^/upload/resize_cache/(.+\.(?:jpe?g|png))\.webp$~i', $img, $m)) {
            $img = is_file($_SERVER['DOCUMENT_ROOT'] . '/upload/resize_cache/' . $m[1]) ? '/upload/resize_cache/' . $m[1] : '/upload/' . $m[1];
        }
        $img = $img === '' ? '' : (str_starts_with($img, 'http') ? $img : $host . $img);
        $out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 26px"><tr><td>'
            . ($img !== '' ? '<a href="' . $url . '" style="display:block;margin:0 0 12px"><img src="' . $e($img) . '" width="520" alt="" style="display:block;width:100%;max-width:520px;height:auto;border:0;border-radius:12px"></a>' : '')
            . '<div style="' . $font . 'font-size:12px;font-weight:700;color:#6C6C64;margin:0 0 6px">' . $e($p['cat']) . '</div>'
            . '<a href="' . $url . '" style="' . $font . 'font-size:18px;line-height:1.3;font-weight:800;color:#0E0E0C;text-decoration:none">' . $e($p['t']) . '</a>'
            . ($lead !== '' ? '<p style="margin:8px 0 0;' . $font . 'font-size:14px;line-height:1.55;color:#3A3A35">' . $e($lead) . '</p>' : '')
            . '</td></tr></table>';
    }
    return $out;
}

// Правка цен на странице прайса: право каталога «Изменение цен» (администраторам — всегда)
function bt_price_editor(): bool
{
    global $USER;
    return is_object($USER) && $USER->IsAuthorized() && $USER->CanDoOperation('catalog_price');
}

// Последнее изменение товаров или цен — для «Цены актуальны на …»
function bt_price_date(): int
{
    $catId = bt_iblock('catalog');
    $el = \CIBlockElement::GetList(['TIMESTAMP_X' => 'DESC'], ['IBLOCK_ID' => $catId], false, ['nTopCount' => 1], ['ID', 'TIMESTAMP_X'])->Fetch();
    $ts = $el ? MakeTimeStamp($el['TIMESTAMP_X']) : 0;
    if (\Bitrix\Main\Loader::includeModule('catalog')) {
        $p = \Bitrix\Catalog\PriceTable::getList(['select' => ['TIMESTAMP_X'], 'order' => ['TIMESTAMP_X' => 'DESC'], 'limit' => 1])->fetch();
        $p && $p['TIMESTAMP_X'] instanceof \Bitrix\Main\Type\DateTime and $ts = max($ts, $p['TIMESTAMP_X']->getTimestamp());
    }
    return $ts ?: time();
}

// Общая область городов в родительном падеже («Свердловской области»); разные области или не найдены — ''
function bt_cities_region(array $cities): string
{
    $cities = array_values(array_unique(array_filter($cities)));
    if (!$cities || !\Bitrix\Main\Loader::includeModule('sale')) {
        return '';
    }
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400 * 7, 'bt_cities_region_' . md5(implode('|', $cities)), '/bt/loc')) {
        return $cache->getVars();
    }
    $common = null;
    foreach ($cities as $city) {
        $ids = array_column(\Bitrix\Sale\Location\LocationTable::getList(['filter' => ['=NAME.NAME' => $city, '=NAME.LANGUAGE_ID' => 'ru', '>REGION_ID' => 0],
            'select' => ['REGION_ID']])->fetchAll(), 'REGION_ID');
        $common = $common === null ? $ids : array_intersect($common, $ids);
    }
    $out = '';
    if (count(array_unique((array)$common)) === 1) {
        $name = (string)(\Bitrix\Sale\Location\LocationTable::getList(['filter' => ['=ID' => reset($common), '=NAME.LANGUAGE_ID' => 'ru'], 'select' => ['N' => 'NAME.NAME']])->fetch()['N'] ?? '');
        $gen = preg_replace(['/ая область$/u', '/ий край$/u', '/ой край$/u'], ['ой области', 'ого края', 'ого края'], $name);
        $out = $gen !== $name ? $gen : '';
    }
    $cache->startDataCache();
    $cache->endDataCache($out);
    return $out;
}

// Плитка разделов (главная и каталог): корневые разделы + аренда
function bt_home_tiles(): array
{
    $catId = bt_iblock('catalog');
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_home_tiles', '/bt/catalog')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/catalog');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $catId);
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . bt_iblock('rent'));
    $plural = fn(int $n, array $w) => $n . ' ' . $w[($n % 10 === 1 && $n % 100 !== 11) ? 0 : (($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20)) ? 1 : 2)];
    $tiles = [];
    $r = \CIBlockSection::GetList(['SORT' => 'ASC'], ['IBLOCK_ID' => $catId, 'ACTIVE' => 'Y', 'DEPTH_LEVEL' => 1, 'CNT_ACTIVE' => 'Y'], true, ['ID', 'CODE', 'NAME', 'PICTURE', 'SECTION_PAGE_URL', 'LEFT_MARGIN', 'RIGHT_MARGIN']);
    // иконка — по символьному коду раздела; новый раздел получит чашку
    $icons = ['chay' => 'tea', 'kofe' => 'bean', 'professionalnye-kofemashiny' => 'machine', 'aksessuary' => 'cup'];
    while ($s = $r->GetNext()) {
        $subs = (int)(($s['RIGHT_MARGIN'] - $s['LEFT_MARGIN'] - 1) / 2);
        $tiles[] = [
            'id' => (int)$s['ID'], 'name' => $s['~NAME'], 'url' => $s['~SECTION_PAGE_URL'],
            'img' => bt_img($s['PICTURE'], 852, 600), 'icon' => $icons[$s['CODE']] ?? 'cup',
            'note' => $subs ? $plural($subs, ['категория', 'категории', 'категорий']) : $plural((int)$s['ELEMENT_CNT'], ['модель', 'модели', 'моделей']),
        ];
    }
    $rent = bt_rent_models();
    if ($rent) {
        // аренда — после кофемашин, как в меню; картинка — поле «Изображение» инфоблока аренды
        $rentPic = bt_img(\CIBlock::GetArrayByID(bt_iblock('rent'), 'PICTURE'), 852, 600);
        array_splice($tiles, min(3, count($tiles)), 0, [[
            'id' => 0, 'name' => 'Аренда кофемашин', 'url' => '/arenda-kofemashin/', 'img' => $rentPic ?: $rent[0]['img'], 'icon' => 'rent',
            'note' => 'от ' . bt_fmt(min(array_column($rent, 'price'))) . '/мес',
        ]]);
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($tiles);
    return $tiles;
}

// Защита от ботов: не больше $max записей $type с IP за $sec сек по журналу событий; админам не мешает
function bt_ip_flood(string $type, int $max, int $sec): bool
{
    return !(($GLOBALS['USER'] ?? null) instanceof CUser && $GLOBALS['USER']->IsAdmin())
        && \Bitrix\Main\EventLog\Internal\EventLogTable::getCount(['=AUDIT_TYPE_ID' => $type, '=REMOTE_ADDR' => (string)$_SERVER['REMOTE_ADDR'],
            '>=TIMESTAMP_X' => \Bitrix\Main\Type\DateTime::createFromTimestamp(time() - $sec)]) >= $max;
}

function bt_ip_hit(string $type, string $item = ''): void
{
    CEventLog::Add(['SEVERITY' => 'SECURITY', 'AUDIT_TYPE_ID' => $type, 'MODULE_ID' => 'main', 'ITEM_ID' => $item, 'DESCRIPTION' => '']);
}

// Начало захода и число страниц — в сессии; запросы скриптов за страницей (fetch) не считаем
function bt_visit_track(): void
{
    if (defined('ADMIN_SECTION') || PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== ''
        || !in_array($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document', ['document', 'iframe'], true)) {
        return;
    }
    $v = $_SESSION['BT_VISIT'] ?? ['t' => (float)$_SERVER['REQUEST_TIME_FLOAT'], 'n' => 0];
    $v['n']++;
    $_SESSION['BT_VISIT'] = $v;
}

// мс от первой страницы захода по часам сервера; пусто — захода в сессии нет
function bt_visit_ms(): string
{
    $t = (float)($_SESSION['BT_VISIT']['t'] ?? 0);
    return $t > 0 ? (string)max(1, (int)round((microtime(true) - $t) * 1000)) : '';
}

// Поведение посетителя для карточки заявки: $act — счётчики из ui.js, $t — мс от захода по часам браузера
function bt_lead_behavior(string $act, string $t): string
{
    $server = bt_visit_ms();
    $s = intdiv((int)($server ?: $t), 1000);
    $out = $server === '' && $t === '' ? 'Время на сайте неизвестно' : "На сайте $s с";
    if ($server !== '' && $t !== '' && abs((int)$server - (int)$t) > 10000) {
        $out .= ' (по часам браузера ' . intdiv((int)$t, 1000) . ' с)';
    }
    $out .= ', страниц: ' . (int)($_SESSION['BT_VISIT']['n'] ?? 0) . '. ';
    if (!preg_match('/^m(\d{1,5})\.c(\d{1,5})\.h(\d{1,5})\.s(\d{1,5})\.k(\d{1,5})\.p(\d{1,5})\.w([01])\.f(\d{1,5})$/D', $act, $m)) {
        return $out . 'Действия на странице не переданы';
    }
    return $out . "Форму заполнял $m[8] с: набрано знаков $m[5], вставок и автозаполнений $m[6]. "
        . "На странице с формой: движений мыши $m[1], кликов $m[2], касаний $m[3], прокруток $m[4]." . ($m[7] ? ' Браузером управляет программа' : '');
}

// похоже на бота: форма на главной, прямой заход и e-mail вида «слово + цифры + пара букв» либо пустой текст и отправка быстрее 15 с
function bt_lead_suspect(string $form, string $email, string $message, string $ms): bool
{
    return $form === 'contact' && !\Bt\Attr\current()
        && (preg_match('/^[a-z._-]{4,}\d+[a-z]{1,4}@/i', $email) || $message === '' && $ms !== '' && (int)$ms < 15000);
}

// Сомнения для менеджера: строки в начало письма о заявке
function bt_lead_warn(string $form, string $message, string $ms, string $name, string $phone): array
{
    $warn = [];
    if ($form === 'contact' && !\Bt\Attr\current() && $message === '' && $ms !== '' && (int)$ms < 60000) {
        $s = intdiv((int)$ms, 1000);
        $warn[] = 'От захода на сайт до отправки заявки ' . match ($s % 10) {
            1 => "прошла <b>$s секунда</b>",
            2, 3, 4 => "прошло <b>$s секунды</b>",
            default => "прошло <b>$s секунд</b>",
        };
    }
    if ($phone !== '' && $name !== '') {
        $norm = fn(string $v) => str_replace('ё', 'е', mb_strtolower(trim($v)));
        $res = CIBlockElement::GetList(['ID' => 'DESC'], ['IBLOCK_ID' => bt_iblock('form_requests'), '=PROPERTY_PHONE' => $phone], false, ['nTopCount' => 20], ['ID', 'DATE_CREATE', 'PROPERTY_CLIENT_NAME']);
        while ($r = $res->Fetch()) {
            $was = trim((string)$r['PROPERTY_CLIENT_NAME_VALUE']);
            // «Анна» и «Анна Иванова» — одно имя
            if ($was !== '' && !str_contains($norm($was), $norm($name)) && !str_contains($norm($name), $norm($was))) {
                $warn[] = 'С этого телефона уже писали под другим именем: <b>' . htmlspecialcharsbx($was) . '</b>, заявка от ' . ConvertDateTime($r['DATE_CREATE'], 'DD.MM.YYYY');
                break;
            }
        }
    }
    return $warn;
}

// Хвост формы заявки: sessid, ловушка для ботов, согласие, кнопка
function bt_form_tail(string $btn = 'Отправить заявку'): string
{
    return '<input type="hidden" name="sessid" value="' . bitrix_sessid() . '">'
        . '<div class="hp" aria-hidden="true"><input name="website" tabindex="-1" autocomplete="off"></div>'
        . '<label class="check check--top" style="margin-bottom:16px"><input type="checkbox" name="agree" value="Y"> <span>Даю <a class="link" href="/soglasie-na-obrabotku/" target="_blank">согласие на обработку персональных данных</a> и принимаю <a class="link" href="/polzovatelskoe-soglashenie/" target="_blank">пользовательское соглашение</a></span></label>'
        . '<button class="btn btn--block" type="submit">' . htmlspecialcharsbx($btn) . '</button>';
}

// Выводятся в конце сборки страницы, когда цепочка уже полная
function bt_crumbs(): void
{
    global $APPLICATION;
    $APPLICATION->AddBufferContent([$APPLICATION, 'GetNavChain'], false, 0, SITE_TEMPLATE_PATH . '/components/bitrix/breadcrumb/bt/template.php', true, false);
}

// Телефон → 11 цифр с 7 в начале, иначе пустая строка
function bt_phone_digits(string $s): string
{
    $d = preg_replace('/\D/', '', $s);
    if (strlen($d) === 10) {
        $d = '7' . $d;
    } elseif (strlen($d) === 11 && $d[0] === '8') {
        $d = '7' . substr($d, 1);
    }
    return strlen($d) === 11 && $d[0] === '7' ? $d : '';
}

// первая буква строчной внутри фразы: «при получении», но «СБП» и «SberPay» как есть
function bt_lcfirst(string $s): string
{
    return preg_match('/^[А-ЯЁ][а-яё]/u', $s) ? mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1) : $s;
}

// +7 (904) 384-13-88 — как маска полей телефона
function bt_phone_fmt(string $s): string
{
    $d = bt_phone_digits($s);
    return $d ? '+7 (' . substr($d, 1, 3) . ') ' . substr($d, 4, 3) . '-' . substr($d, 7, 2) . '-' . substr($d, 9, 2) : $s;
}

// Номера в профилях записаны по-разному — сравниваем цифры
function bt_user_by_phone(string $digits): ?array
{
    $r = \Bitrix\Main\UserTable::getList([
        'filter' => [['LOGIC' => 'OR', '%PERSONAL_PHONE' => substr($digits, -2), '%PERSONAL_MOBILE' => substr($digits, -2)]],
        'select' => ['ID', 'EMAIL', 'ACTIVE', 'PERSONAL_PHONE', 'PERSONAL_MOBILE'], 'order' => ['ID' => 'ASC'],
    ]);
    while ($u = $r->fetch()) {
        if (in_array($digits, [bt_phone_digits((string)$u['PERSONAL_PHONE']), bt_phone_digits((string)$u['PERSONAL_MOBILE'])], true)) {
            return $u;
        }
    }
    return null;
}

// Логин = e-mail, пароль случайный (вход по коду); возвращает ID или текст ошибки
function bt_user_create(string $email, string $name, string $phone = ''): int|string
{
    $rnd = \Bitrix\Main\Security\Random::class;
    $pass = $rnd::getStringByAlphabet(12, $rnd::ALPHABET_ALPHALOWER | $rnd::ALPHABET_ALPHAUPPER | $rnd::ALPHABET_NUM) . $rnd::getStringByAlphabet(4, $rnd::ALPHABET_SPECIAL);
    $login = $email;
    while (\Bitrix\Main\UserTable::getList(['filter' => ['=LOGIN' => $login], 'select' => ['ID']])->fetch()) {
        $login = $email . '_' . random_int(100, 999);
    }
    $groups = array_filter(array_map('intval', explode(',', COption::GetOptionString('main', 'new_user_registration_def_group', ''))));
    [$first, $last] = array_pad(preg_split('/\s+/u', trim($name), 2), 2, '');
    $d = bt_phone_digits($phone);
    $u = new CUser();
    $id = (int)$u->Add(['LOGIN' => $login, 'EMAIL' => $email, 'NAME' => $first, 'LAST_NAME' => $last, 'PERSONAL_PHONE' => $d ? '+' . $d : '',
        'PASSWORD' => $pass, 'CONFIRM_PASSWORD' => $pass, 'ACTIVE' => 'Y', 'LID' => SITE_ID, 'GROUP_ID' => $groups ?: [2]]);
    return $id ?: strip_tags((string)$u->LAST_ERROR);
}

// window.BT_USER для ui.js; гостю — null
function bt_user_js(): ?array
{
    global $USER;
    if (!is_object($USER) || !$USER->IsAuthorized()) {
        return null;
    }
    $u = \Bitrix\Main\UserTable::getList(['filter' => ['=ID' => (int)$USER->GetID()], 'select' => ['NAME', 'LAST_NAME', 'EMAIL', 'LOGIN', 'PERSONAL_PHONE', 'PERSONAL_MOBILE', 'PERSONAL_PHOTO']])->fetch();
    $phone = (string)($u['PERSONAL_PHONE'] ?: $u['PERSONAL_MOBILE']);
    return $u ? ['name' => trim($u['NAME'] . ' ' . $u['LAST_NAME']), 'email' => (string)($u['EMAIL'] ?: $u['LOGIN']),
        'phone' => $phone !== '' ? bt_phone_fmt($phone) : '', 'priceEdit' => bt_price_editor(),
        'photo' => $u['PERSONAL_PHOTO'] ? (string)(CFile::ResizeImageGet($u['PERSONAL_PHOTO'], ['width' => 96, 'height' => 96], BX_RESIZE_IMAGE_EXACT)['src'] ?? '') : ''] : null;
}

// Кнопки входа через сервисы: только включённые в «Социальных сервисах» и с ключами
function bt_idp(): array
{
    return Loader::includeModule('socialservices') ? BtOAuth::buttons() : [];
}

// Ошибка входа через сервис ['msg', 'email'] — отдаётся один раз, для окна входа после возврата
function bt_idp_error(): array
{
    $e = (array)($_SESSION['BT_OAUTH_ERR'] ?? []);
    unset($_SESSION['BT_OAUTH_ERR']);
    return $e;
}

// Профили покупателя (UR — реквизиты юрлиц, FIZ — адреса доставки): [id, name, v => значения по коду свойства]
function bt_profiles(int $userId, string $ptCode): array
{
    \Bitrix\Main\Loader::includeModule('sale');
    $pt = (int)(\Bitrix\Sale\Internals\PersonTypeTable::getList(['filter' => ['=CODE' => $ptCode, '=LID' => SITE_ID], 'select' => ['ID']])->fetch()['ID'] ?? 0);
    $list = [];
    $r = \Bitrix\Sale\Internals\UserPropsTable::getList(['filter' => ['=USER_ID' => $userId, '=PERSON_TYPE_ID' => $pt], 'select' => ['ID', 'NAME'], 'order' => ['ID' => 'ASC']]);
    while ($p = $r->fetch()) {
        $list[(int)$p['ID']] = ['id' => (int)$p['ID'], 'name' => $p['NAME'], 'v' => []];
    }
    if ($list) {
        $r = \Bitrix\Sale\Internals\UserPropsValueTable::getList(['filter' => ['@USER_PROPS_ID' => array_keys($list)],
            'select' => ['USER_PROPS_ID', 'VALUE', 'CODE' => 'PROPERTY.CODE']]);
        while ($v = $r->fetch()) {
            $list[(int)$v['USER_PROPS_ID']]['v'][$v['CODE']] = (string)$v['VALUE'];
        }
    }
    return array_values($list);
}

// Город и область по коду местоположения — для подсказки
function bt_loc(string $code): array
{
    if ($code === '' || !\Bitrix\Main\Loader::includeModule('sale')) {
        return ['n' => '', 'r' => ''];
    }
    $l = \Bitrix\Sale\Location\LocationTable::getList(['filter' => ['=CODE' => $code, '=NAME.LANGUAGE_ID' => 'ru', '=PARENT.NAME.LANGUAGE_ID' => 'ru'],
        'select' => ['N' => 'NAME.NAME', 'R' => 'PARENT.NAME.NAME', 'RT' => 'PARENT.TYPE.CODE']])->fetch();
    return $l ? ['n' => $l['N'], 'r' => in_array($l['RT'], ['REGION', 'SUBREGION']) ? $l['R'] : ''] : ['n' => '', 'r' => ''];
}

// Адреса доставки покупателя, основной — первым
function bt_addresses(int $userId): array
{
    $main = (int)CUserOptions::GetOption('bt', 'main_addr', 0, $userId);
    $list = [];
    foreach (bt_profiles($userId, 'FIZ') as $p) {
        $v = $p['v'];
        $list[] = ['id' => $p['id'], 'tag' => $p['name'], 'loc' => $v['LOCATION'] ?? '', 'city' => bt_loc($v['LOCATION'] ?? '')['n'], 'street' => $v['ADDRESS'] ?? '',
            'flat' => $v['FLAT'] ?? '', 'entr' => $v['ENTRANCE'] ?? '', 'who' => $v['FIO'] ?? '', 'tel' => $v['PHONE'] ?? '', 'main' => $p['id'] === $main];
    }
    if ($list && !array_filter(array_column($list, 'main'))) {
        $list[0]['main'] = true;
    }
    usort($list, fn($a, $b) => $b['main'] <=> $a['main']);
    return $list;
}

// Адрес из заказа — в кабинет и основным; дубль (город, улица и дом, квартира) не добавляем
function bt_address_remember(int $userId, string $loc, string $street, string $flat, string $entr, string $who, string $tel): void
{
    if ($userId <= 0 || $loc === '' || trim($street) === '' || !Loader::includeModule('sale')) {
        return;
    }
    $norm = fn(string $s) => preg_replace('/[^\p{L}\p{N}]+/u', '', preg_replace('/(^|[\s.,])(ул|улица|д|дом|кв|офис|г)(?=[\s.,]|$)/u', ' ', str_replace('ё', 'е', mb_strtolower($s))));
    $key = $loc . '|' . $norm($street) . '|' . $norm($flat);
    foreach (bt_addresses($userId) as $a) {
        if ($a['loc'] . '|' . $norm($a['street']) . '|' . $norm($a['flat']) === $key) {
            return;
        }
    }
    $ptId = (int)(\Bitrix\Sale\Internals\PersonTypeTable::getList(['filter' => ['=CODE' => 'FIZ', '=LID' => SITE_ID], 'select' => ['ID']])->fetch()['ID'] ?? 0);
    $r = $ptId ? \Bitrix\Sale\Internals\UserPropsTable::add(['NAME' => 'Адрес', 'USER_ID' => $userId, 'PERSON_TYPE_ID' => $ptId, 'DATE_UPDATE' => new \Bitrix\Main\Type\DateTime()]) : null;
    if (!$r || !$r->isSuccess()) {
        return;
    }
    $values = ['LOCATION' => $loc, 'ADDRESS' => $street, 'FLAT' => $flat, 'ENTRANCE' => $entr, 'FIO' => $who, 'PHONE' => $tel];
    $props = \Bitrix\Sale\Internals\OrderPropsTable::getList(['filter' => ['=PERSON_TYPE_ID' => $ptId, '@CODE' => array_keys($values)], 'select' => ['ID', 'CODE', 'NAME']]);
    while ($p = $props->fetch()) {
        \Bitrix\Sale\Internals\UserPropsValueTable::add(['USER_PROPS_ID' => $r->getId(), 'ORDER_PROPS_ID' => $p['ID'], 'NAME' => $p['NAME'], 'VALUE' => $values[$p['CODE']]]);
    }
    CUserOptions::SetOption('bt', 'main_addr', (int)$r->getId(), false, $userId);
}

// ipol.sdek:onFormation — модуль берёт имя получателя из одного свойства FIO, у юрлица имя в CONTACT_PERSON
function bt_cdek_formation(array &$f, $orderId, $descr): void
{
    if (empty($f['name']) && !empty($descr['properties']['CONTACT_PERSON'])) {
        $f['name'] = $descr['properties']['CONTACT_PERSON'];
    }
}

// Один этап на бейдж, шкалу, список и профиль; $o: STATUS_ID, CANCELED, PAYED, BILL, PICKUP/SHIPPED из bt_order_ship_info()
function bt_order_stage(array $o): string
{
    $st = (string)($o['STATUS_ID'] ?? '');
    return match (true) {
        ($o['CANCELED'] ?? 'N') === 'Y' => 'cancel',
        $st === 'F' => 'done',
        // «Готов к выдаче» и «Передан в доставку» — один шаг: у самовывоза он называется по-своему
        in_array($st, ['R', 'S'], true) || !empty($o['SHIPPED']) => 'ship',
        // по счёту «Подтверждён» без оплаты — ждём деньги
        $st === 'C' && !empty($o['BILL']) && ($o['PAYED'] ?? 'N') !== 'Y' => 'wait',
        in_array($st, ['C', 'P'], true) || ($o['PAYED'] ?? 'N') === 'Y' => 'build',
        default => 'acc',
    };
}

// [текст, css-класс] для кабинета
function bt_order_status(array $o): array
{
    return match (bt_order_stage($o)) {
        'cancel' => ['Отменён', 'st-cancel'],
        'done' => ['Выполнен', 'st-done'],
        'ship' => [!empty($o['PICKUP']) ? 'Готов к выдаче' : 'Передан в доставку', 'st-ship'],
        'wait' => ['Ждёт оплаты', 'st-new'],
        'build' => ['Собираем', 'st-paid'],
        default => ['Принят', 'st-new'],
    };
}

// sale:OnSaleOrderBeforeSaved: оплата ставит P только неотправленному заказу — штатный sale.status_on_paid откатывал отправленный назад
// трек-номер СДЭК, отгрузка или галочка «Отгружено» → S; R — только у самовывоза, S — только у доставки
function bt_order_ship_guard(\Bitrix\Main\Event $e): void
{
    $order = $e->getParameter('ENTITY');
    if (!$order instanceof \Bitrix\Sale\Order || $order->isNew() || $order->isCanceled()) {
        return;
    }
    $st = (string)$order->getField('STATUS_ID');
    if (($order->getFields()->getOriginalValues()['PAYED'] ?? '') === 'N' && $order->isPaid() && in_array($st, ['N', 'C'], true)) {
        $order->setField('STATUS_ID', $st = 'P');
    }
    $pickup = $sent = false;
    foreach ($order->getShipmentCollection() as $s) {
        if ($s->isSystem()) {
            continue;
        }
        $pickup = (\Bitrix\Sale\Delivery\Services\Table::getById($s->getDeliveryId())->fetch()['XML_ID'] ?? '') === 'bt_pickup';
        $sent = trim((string)$s->getField('TRACKING_NUMBER')) !== '' || $s->getField('DEDUCTED') === 'Y' || in_array($s->getField('STATUS_ID'), ['DS', 'DF'], true);
    }
    $to = match (true) {
        $st === 'R' && !$pickup => 'S',
        $st === 'S' && $pickup => 'R',
        in_array($st, ['N', 'C', 'P'], true) && $sent && !$pickup => 'S',
        default => $st,
    };
    $to !== $st && $order->setField('STATUS_ID', $to);
}

// [ID => [DCODE, PICKUP, TRACK, SHIPPED]]; отправлен — отметка «Отгружен» или статус отгрузки, у СДЭК — трек-номер
function bt_order_ship_info(array $ids): array
{
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids) {
        return [];
    }
    \Bitrix\Main\Loader::includeModule('sale');
    $codes = array_column(\Bitrix\Sale\Delivery\Services\Table::getList(['select' => ['ID', 'XML_ID']])->fetchAll(), 'XML_ID', 'ID');
    $out = [];
    $r = \Bitrix\Sale\Internals\ShipmentTable::getList(['filter' => ['@ORDER_ID' => $ids, '=SYSTEM' => 'N'], 'select' => ['ORDER_ID', 'DELIVERY_ID', 'TRACKING_NUMBER', 'STATUS_ID', 'DEDUCTED']]);
    while ($s = $r->fetch()) {
        $code = (string)($codes[$s['DELIVERY_ID']] ?? '');
        $track = trim((string)$s['TRACKING_NUMBER']);
        $out[(int)$s['ORDER_ID']] = ['DCODE' => $code, 'PICKUP' => $code === 'bt_pickup', 'TRACK' => $track,
            'SHIPPED' => $code !== 'bt_pickup' && ($s['DEDUCTED'] === 'Y' || in_array($s['STATUS_ID'], ['DS', 'DF'], true) || $track !== '')];
    }
    return $out;
}

// Оплата по счёту (или другим способом: cash — при получении)
function bt_order_by_bill(int $orderId, string $action = 'bill'): bool
{
    $ps = array_column(\Bitrix\Sale\Internals\PaySystemActionTable::getList(['filter' => ['=ACTION_FILE' => $action], 'select' => ['ID']])->fetchAll(), 'ID');
    return $ps && (bool)\Bitrix\Sale\Internals\PaymentTable::getList(['filter' => ['=ORDER_ID' => $orderId, '@PAY_SYSTEM_ID' => $ps], 'select' => ['ID'], 'limit' => 1])->fetch();
}

// Гостю — приглашение войти (окно откроется само); true — можно выводить страницу
function bt_acc_guard(): bool
{
    global $USER;
    if ($USER->IsAuthorized()) {
        return true;
    }
    echo '<div class="wrap accp"><div class="cmp__empty acc-guest" data-auth-open>'
        . '<p class="display h3" style="margin:0 0 10px">Войдите в личный кабинет</p>'
        . '<p class="muted" style="margin:0 0 20px">Здесь заказы, адреса доставки и реквизиты компании. Пароль не нужен — пришлём код на e-mail.</p>'
        . '<button class="btn" type="button" data-auth>Войти или зарегистрироваться</button></div></div>';
    return false;
}

// Начало страницы кабинета: крошки, заголовок, меню; $head — готовый HTML заголовка
function bt_acc_start(string $cur, string $head, string $sub = ''): void
{
    global $USER;
    $u = bt_user_js() ?? ['name' => '', 'email' => ''];
    $e = fn($s) => htmlspecialcharsbx((string)$s);
    \Bitrix\Main\Loader::includeModule('sale');
    $cnt = \Bitrix\Sale\Internals\OrderTable::getCount(['=USER_ID' => (int)$USER->GetID(), '=LID' => SITE_ID]);
    $nav = [['profile', '/personal/', 'Профиль', ''], ['orders', '/personal/orders/', 'Заказы', $cnt ? '<span class="cnt">' . $cnt . '</span>' : ''],
        ['addr', '/personal/addresses/', 'Адреса доставки', ''], ['docs', '/personal/docs/', 'Счета и документы', ''],
        ['sub', '/personal/podpiska/', 'Поставки кофе', '']];
    // «Счета и документы» — только юрлицам и ИП: есть сохранённая организация или заказ по счёту
    $bill = array_column(\Bitrix\Sale\Internals\PaySystemActionTable::getList(['filter' => ['=ACTION_FILE' => 'bill'], 'select' => ['ID']])->fetchAll(), 'ID');
    $b2b = $cur === 'docs' || bt_profiles((int)$USER->GetID(), 'UR')
        || ($bill && \Bitrix\Sale\Internals\PaymentTable::getList(['filter' => ['@PAY_SYSTEM_ID' => $bill, '=ORDER.USER_ID' => (int)$USER->GetID()], 'select' => ['ID'], 'limit' => 1])->fetch());
    $b2b or $nav = array_values(array_filter($nav, fn($n) => $n[0] !== 'docs'));
    echo '<div class="wrap accp">';
    bt_crumbs();
    echo '<div class="pagehead">' . $head . ($sub !== '' ? '<p class="sub">' . $sub . '</p>' : '') . '</div><div class="acc-l"><aside class="acc-nav">'
        . '<div class="u"><i>' . (!empty($u['photo']) ? '<img src="' . $e($u['photo']) . '" alt="">' : $e(mb_strtoupper(mb_substr($u['name'] ?: $u['email'], 0, 1)))) . '</i><div><b>' . $e(explode(' ', $u['name'])[0] ?: 'Покупатель') . '</b><small>' . $e($u['email']) . '</small></div></div>';
    foreach ($nav as [$code, $href, $text, $extra]) {
        echo '<a href="' . $href . '"' . ($code === $cur ? ' class="cur" aria-current="page"' : '') . '>' . $text . ' ' . $extra . '</a>';
    }
    echo '<button class="out" type="button" data-logout>Выйти</button></aside><div class="acc-c">';
    $GLOBALS['bt_acc_cur'] = $cur;
}

function bt_acc_end(): void
{
    // на телефоне «Выйти» не во вкладках, а внизу профиля
    echo ($GLOBALS['bt_acc_cur'] ?? '') === 'profile' ? '<button class="btn btn--ghost btn--block acc-out-m" type="button" data-logout>Выйти из кабинета</button>' : '';
    echo '</div></div></div>';
}

// main:OnEpilog: SEO-описание из ИБ уже экранировано, а ShowHead экранирует ещё раз
function bt_desc_unescape(): void
{
    global $APPLICATION;
    $d = (string)$APPLICATION->GetPageProperty('description');
    if (str_contains($d, '&')) {
        $APPLICATION->SetPageProperty('description', htmlspecialchars_decode($d, ENT_QUOTES));
    }
}

// Open Graph и canonical — через AddBufferContent, после выполнения страницы; страница задаёт og_type / og_image
function bt_og(): string
{
    global $APPLICATION;
    // SEO-значения инфоблоков приходят уже экранированными — снимаем, чтобы не было &amp;quot;
    $e = fn($s) => htmlspecialcharsbx(trim(htmlspecialchars_decode(strip_tags((string)$s), ENT_QUOTES)));
    $host = 'https://beverteam.ru';
    $title = $APPLICATION->GetPageProperty('title') ?: $APPLICATION->GetTitle();
    // посадочная страница (в т.ч. страница фильтра) — canonical на себя, иначе поисковик склеит её с чистым адресом
    $url = $host . (function_exists('bt_landing') && bt_landing() ? bt_url_key((string)$_SERVER['REQUEST_URI']) : $APPLICATION->GetCurPage(false));
    // картинки и адрес для соцсетей — с текущего домена: на тестовом нет файлов боевого сайта
    $self = 'https://' . preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? 'beverteam.ru');
    $img = $APPLICATION->GetPageProperty('og_image') ?: '/local/templates/beverteam/images/og-logo.png';
    $img = str_starts_with($img, 'http') ? $img : $self . bt_og_card($img);
    $html = '<meta property="og:type" content="' . $e($APPLICATION->GetPageProperty('og_type') ?: 'website') . '"><meta property="og:site_name" content="BEVERTEAM">'
        . '<meta property="og:locale" content="ru_RU"><meta property="og:title" content="' . $e($title) . '">'
        . '<meta property="og:description" content="' . $e($APPLICATION->GetPageProperty('description')) . '">'
        . '<meta property="og:url" content="' . $e($self . $APPLICATION->GetCurPage(false)) . '"><meta property="og:image" content="' . $e($img) . '"><meta property="og:image:alt" content="' . $e($title) . '"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">'
        . '<meta property="og:logo" content="' . $self . '/local/templates/beverteam/images/og-logo.png"><meta name="twitter:image" content="' . $e($img) . '">'
        . '<meta name="twitter:card" content="summary_large_image">' . $APPLICATION->GetPageProperty('og_extra');
    // страницы фильтра, сортировки и поиска склеиваем с чистым адресом; у товара canonical ставит сам компонент
    if (!$APPLICATION->GetPageProperty('canonical') && !str_contains((string)$APPLICATION->GetPageProperty('robots'), 'noindex')) {
        $html .= '<link rel="canonical" href="' . $e($url) . '">';
    }
    return $html;
}

// JSON-LD организации из контактов сайта, на всех страницах
function bt_org_ld(): string
{
    $co = bt_contacts();
    $host = 'https://beverteam.ru/';
    $sameAs = array_values(array_filter(array_map(fn($m) => $m[2], bt_messengers())));
    $ld = ['@context' => 'https://schema.org', '@type' => 'LocalBusiness', '@id' => $host . '#org',
        'name' => 'BEVERTEAM', 'alternateName' => 'Бэвертим', 'legalName' => $co['legal'] ?? '', 'url' => $host,
        'logo' => $host . 'local/templates/beverteam/images/og-logo.png', 'image' => $host . 'local/templates/beverteam/images/og-logo.png',
        'description' => 'Кофе BOTANICA, чай, кофемашины Jetinno: продажа, аренда, ремонт и сервис в Екатеринбурге.',
        'email' => $co['email'] ?? '', 'telephone' => array_values(array_filter([$co['phone1'] ?? '', $co['phone2'] ?? ''])),
        'priceRange' => '₽₽', 'taxID' => $co['inn'] ?? '', 'foundingDate' => '2010',
        'areaServed' => ['@type' => 'City', 'name' => 'Екатеринбург'],
        // магазин возит по всей России (СДЭК), поэтому зона обслуживания у контакта — страна
        'contactPoint' => ['@type' => 'ContactPoint', 'telephone' => $co['phone1'] ?? '', 'email' => $co['email'] ?? '',
            'contactType' => 'customer service', 'availableLanguage' => 'ru', 'areaServed' => 'RU'],
        'knowsAbout' => ['кофе в зёрнах', 'чай', 'аренда кофемашин', 'ремонт кофемашин', 'кофемашины Jetinno', 'вендинг', 'HoReCa'],
        'address' => ['@type' => 'PostalAddress', 'postalCode' => $co['zip'] ?? '', 'addressLocality' => $co['city'] ?? '',
            'streetAddress' => $co['street'] ?? '', 'addressCountry' => 'RU'],
        'openingHoursSpecification' => [['@type' => 'OpeningHoursSpecification',
            'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'opens' => '10:00', 'closes' => '17:00']]];
    if ($sameAs) {
        $ld['sameAs'] = $sameAs;
    }
    return '<script type="application/ld+json">' . json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>';
}

// OnEndBufferContent: JSON-LD FAQPage из блоков .faq (details/summary) готовой страницы
function bt_faq_ld(&$content): void
{
    if (defined('ADMIN_SECTION') || !str_contains($content, 'faq') || str_contains($content, '"FAQPage"') || !str_contains($content, '</head>')) {
        return;
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $content, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp = new \DOMXPath($doc);
    $qs = [];
    foreach ($xp->query('//*[contains(concat(" ", normalize-space(@class), " "), " faq ")]//details') as $d) {
        $q = $xp->query('./summary', $d)->item(0);
        if (!$q) {
            continue;
        }
        $a = [];
        foreach ($d->childNodes as $n) {
            if ($n !== $q) {
                $a[] = trim(preg_replace('/\s+/u', ' ', $n->textContent));
            }
        }
        $a = trim(implode(' ', array_filter($a)));
        if ($a !== '') {
            $qs[] = ['@type' => 'Question', 'name' => trim(preg_replace('/\s+/u', ' ', $q->textContent)), 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $a]];
        }
    }
    if ($qs) {
        $ld = '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $qs], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>';
        $content = preg_replace('~</head>~', $ld . '</head>', $content, 1);
    }
}

// «Наши клиенты» скрыты (404, без ссылок и sitemap, админу видна); включить — Option bt/clients_page = Y
function bt_clients_on(): bool
{
    return \Bitrix\Main\Config\Option::get('bt', 'clients_page', 'N') === 'Y';
}

// Только на боевом домене: заходы с dev не портят статистику клиента
function bt_metrika(): string
{
    if (!preg_match('/^(www\.)?beverteam\.ru$/i', $_SERVER['HTTP_HOST'] ?? '')) {
        return '';
    }
    return <<<'HTML'
<script>(function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};m[i].l=1*new Date();
for(var j=0;j<document.scripts.length;j++){if(document.scripts[j].src===r){return;}}
k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})(window,document,"script","https://mc.yandex.ru/metrika/tag.js","ym");
window.dataLayer=window.dataLayer||[];ym(116847958,"init",{clickmap:true,trackLinks:true,accurateTrackBounce:true,webvisor:true,ecommerce:"dataLayer"});window.BT_YM=116847958;</script>
<noscript><div><img src="https://mc.yandex.ru/watch/116847958" style="position:absolute;left:-9999px" alt=""></div></noscript>
HTML;
}

// Агент раз в сутки: страницы, разделы и товары каталога, статьи, бренды ремонта
function bt_sitemap_build(): string
{
    Loader::includeModule('iblock');
    $host = 'https://beverteam.ru';
    $urls = ['/', '/catalog/', '/arenda-kofemashin/', '/kofe-v-ofis/', '/servis/', '/servis/remont-kofemashin/', '/podbor-kofe/', '/blog/',
        '/o-kompanii/', '/otzyvy-o-nas/', '/nashi-klienty/', '/kontakty/', '/oplata-i-dostavka/', '/vozvrat-i-obmen/', '/politika-konfidencialnosti/',
        '/polzovatelskoe-soglashenie/', '/soglasie-na-obrabotku/', '/sitemap/'];
    bt_clients_on() || $urls = array_values(array_diff($urls, ['/nashi-klienty/']));
    $r = \CIBlockSection::GetList(['LEFT_MARGIN' => 'ASC'], ['IBLOCK_ID' => bt_iblock('catalog'), 'ACTIVE' => 'Y', 'GLOBAL_ACTIVE' => 'Y'], false, ['ID', 'SECTION_PAGE_URL']);
    while ($s = $r->GetNext()) {
        $urls[] = $s['SECTION_PAGE_URL'];
    }
    foreach (bt_blog_rubrics() as $rub) {
        $urls[] = $rub['url'];
    }
    foreach (bt_rent_models() as $m) {
        $urls[] = bt_rent_url($m);
    }
    foreach (bt_experts() as $x) {
        $x['url'] !== '' and $urls[] = $x['url'];
    }
    // посадочные страницы SEO: ссылок на них может не быть, робот находит их по карте
    if ($lid = bt_iblock('seo_landings')) {
        $r = \CIBlockElement::GetList([], ['IBLOCK_ID' => $lid, 'ACTIVE' => 'Y', 'ACTIVE_DATE' => 'Y'], false, false, ['ID', 'PROPERTY_URL']);
        while ($l = $r->Fetch()) {
            ($u = (string)parse_url(trim((string)$l['PROPERTY_URL_VALUE']), PHP_URL_PATH)) !== '' and $urls[] = $u;
        }
    }
    foreach (['catalog', 'journal'] as $code) {
        $r = \CIBlockElement::GetList(['SORT' => 'ASC'], ['IBLOCK_ID' => bt_iblock($code), 'ACTIVE' => 'Y', 'ACTIVE_DATE' => 'Y'], false, false, ['ID', 'IBLOCK_ID', 'DETAIL_PAGE_URL', 'TIMESTAMP_X']);
        while ($e = $r->GetNext()) {
            $urls[] = [$e['DETAIL_PAGE_URL'], date('Y-m-d', MakeTimeStamp($e['TIMESTAMP_X']))];
        }
    }
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach (array_unique($urls, SORT_REGULAR) as $u) {
        [$loc, $mod] = is_array($u) ? $u : [$u, null];
        $xml .= '<url><loc>' . htmlspecialcharsbx($host . $loc) . '</loc>' . ($mod ? '<lastmod>' . $mod . '</lastmod>' : '') . "</url>\n";
    }
    file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/sitemap.xml', $xml . '</urlset>' . "\n");
    return 'bt_sitemap_build();';
}

// Агент раз в сутки: llms.txt — описание магазина для ИИ-ассистентов; цены, модели, разделы и статьи из инфоблоков
function bt_llms_build(): string
{
    Loader::includeModule('iblock');
    $host = 'https://beverteam.ru';
    $tok = bt_rent_tokens();
    $plain = fn(string $s) => trim(preg_replace('/\s+/u', ' ', str_replace("\u{A0}", ' ', $s)));
    $seo = function (string $code) use ($tok, $plain): string {
        $b = bt_block($code);
        $v = $b ? (new \Bitrix\Iblock\InheritedProperty\ElementValues(bt_iblock($code), $b['id']))->getValues() : [];
        return $plain(strtr((string)($v['ELEMENT_META_DESCRIPTION'] ?? ''), $tok));
    };
    $li = fn(string $title, string $url, string $desc = '') => '- [' . $plain($title) . '](' . $host . $url . ')' . ($desc !== '' ? ': ' . $plain($desc) : '');
    $co = bt_contacts();

    $t = ['# BEVERTEAM (Бэвертим)', '',
        '> ' . ($seo('main_hero') ?: 'Кофе BOTANICA и кофемашины Jetinno в Екатеринбурге: аренда, продажа и сервис кофемашин, кофе в офис.'), '',
        '## Контакты', ''];
    foreach ([['Адрес', trim(($co['city'] ?? '') . ', ' . ($co['street'] ?? ''), ', ')], ['Телефон', implode(', ', array_filter([$co['phone1'] ?? '', $co['phone2'] ?? '']))],
                 ['E-mail', $co['email'] ?? ''], ['Часы работы', $co['hours'] ?? ''], ['Сервис', $co['hours_service'] ?? '']] as [$k, $v]) {
        is_string($v) && $v !== '' and $t[] = '- ' . $k . ': ' . $plain($v);
    }
    $t[] = $li('Контакты и схема проезда', '/kontakty/');

    $t = array_merge($t, ['', '## Аренда кофемашин', '']);
    ($d = $seo('rent_top')) !== '' and array_push($t, $d, '');
    $t[] = $li('Аренда кофемашин: условия и калькулятор', '/arenda-kofemashin/');
    foreach (bt_rent_models() as $m) {
        $t[] = $li('Аренда Jetinno ' . preg_replace('/^Jetinno\s+/iu', '', $m['model']), bt_rent_url($m), implode('; ', array_filter([
            $m['price'] > 0 ? bt_fmt($m['price']) . ' в месяц' : '', $m['cups'] ? 'до ' . $m['cups'] . ' чашек в день' : '', bt_lcfirst($m['audience']), bt_lcfirst($m['feature']),
            $m['kg'] ? 'бесплатно при заказе кофе от ' . $m['kg'] . ' кг в месяц' : ''])));
    }

    $t = array_merge($t, ['', '## Каталог', '']);
    foreach (bt_mega_cats() as $c) {
        isset($c['n']) and $t[] = $li($c['n'], $c['h'], implode(', ', array_column($c['sub'], 0)));
    }

    $t = array_merge($t, ['', '## Услуги и покупателям', '',
        $li('Кофе в офис', '/kofe-v-ofis/', $seo('sub_head') ?: 'кофе для офиса и кафе с доставкой по графику, оплата по счёту'),
        $li('Сервис кофемашин', '/servis/'), $li('Ремонт кофемашин', '/servis/remont-kofemashin/'), $li('Подбор кофе', '/podbor-kofe/'),
        $li('Оплата и доставка', '/oplata-i-dostavka/'), $li('Возврат и обмен', '/vozvrat-i-obmen/'),
        $li('О компании', '/o-kompanii/'), $li('Отзывы', '/otzyvy-o-nas/')]);

    if ($posts = array_slice(bt_posts(), 0, 15)) {
        $t = array_merge($t, ['', '## Журнал', '', $li('Все статьи', '/blog/')]);
        foreach ($posts as $p) {
            $t[] = $li($p['t'], $p['url'], mb_strimwidth($plain($p['lead']), 0, 180, '…'));
        }
    }
    $t = array_merge($t, ['', '## Optional', '', $li('Карта сайта', '/sitemap.xml'), '']);

    $f = $_SERVER['DOCUMENT_ROOT'] . '/llms.txt';
    file_put_contents($f . '.tmp', implode("\n", $t)) and rename($f . '.tmp', $f);
    return 'bt_llms_build();';
}

// Паролей у покупателей нет: по паролю входят только администраторы (группа 1)
function bt_is_admin_login(string $login): bool
{
    $u = \Bitrix\Main\UserTable::getList(['filter' => ['=LOGIN' => $login], 'select' => ['ID'], 'limit' => 1])->fetch();
    return $u && in_array(1, \CUser::GetUserGroup((int)$u['ID']), false);
}

function bt_password_login_guard(array &$fields): bool
{
    if (bt_is_admin_login((string)($fields['LOGIN'] ?? ''))) {
        return true;
    }
    $GLOBALS['APPLICATION']->ThrowException('Вход по паролю отключён. Войдите на сайте по коду из письма.');
    return false;
}

function bt_password_change_guard(array &$fields): bool
{
    if (bt_is_admin_login((string)($fields['LOGIN'] ?? ''))) {
        return true;
    }
    $GLOBALS['APPLICATION']->ThrowException('Пароли на сайте не используются. Войдите по коду из письма.');
    return false;
}

// Разделы и услуги для поиска: страницы сайта, направления сервиса, модели в аренду; k — слова для поиска
function bt_search_pages(): array
{
    $dirs = bt_iblock('servis_dirs');
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_search_pages', '/bt/blocks')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/blocks');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $dirs);
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . bt_iblock('rent'));
    $pages = [
        ['t' => 'Услуги и сервис', 'u' => '/servis/', 'd' => 'Аренда, продажа, ремонт и обслуживание кофемашин', 'k' => 'услуги сервис обслуживание'],
        ['t' => 'Ремонт и обслуживание кофемашин', 'u' => '/servis/remont-kofemashin/', 'd' => 'Любые марки · выезд инженера · сервисный центр Jetinno', 'k' => 'ремонт кофемашины сервис обслуживание починка неисправность диагностика инженер накипь чистка jetinno delonghi saeco philips jura melitta'],
        ['t' => 'Аренда кофемашин', 'u' => '/arenda-kofemashin/', 'd' => 'Для дома, офиса и кафе', 'k' => 'аренда прокат кофемашина офис кафе'],
        ['t' => 'Кофе в офис', 'u' => '/kofe-v-ofis/', 'd' => 'Регулярная доставка зерна для офиса и кафе', 'k' => 'кофе в офис доставка кофе регулярно подписка'],
        ['t' => 'Подбор кофе', 'u' => '/podbor-kofe/', 'd' => '5 вопросов — сорт BOTANICA с ценой', 'k' => 'подбор кофе тест выбрать'],
        ['t' => 'Оплата и доставка', 'u' => '/oplata-i-dostavka/', 'd' => 'Способы оплаты, доставка и самовывоз', 'k' => 'оплата доставка самовывоз курьер'],
        ['t' => 'Возврат и обмен', 'u' => '/vozvrat-i-obmen/', 'd' => 'Условия возврата товара', 'k' => 'возврат обмен гарантия'],
        ['t' => 'О компании', 'u' => '/o-kompanii/', 'd' => 'BEVERTEAM с 2010 года', 'k' => 'о компании beverteam'],
        ['t' => 'Отзывы', 'u' => '/otzyvy-o-nas/', 'd' => 'Что говорят клиенты', 'k' => 'отзывы'],
        ['t' => 'Наши клиенты', 'u' => '/nashi-klienty/', 'd' => 'Установки кофемашин Jetinno в офисах, кафе и бизнес-центрах', 'k' => 'наши клиенты установки объекты'],
        ['t' => 'Журнал', 'u' => '/blog/', 'd' => 'Статьи и новости', 'k' => 'журнал статьи новости блог'],
        ['t' => 'Контакты', 'u' => '/kontakty/', 'd' => 'Екатеринбург, ул. Колокольная, 31А', 'k' => 'контакты адрес телефон склад самовывоз'],
    ];
    bt_clients_on() || $pages = array_values(array_filter($pages, fn($x) => $x['u'] !== '/nashi-klienty/'));
    $known = array_column($pages, 'u');
    $r = \CIBlockElement::GetList(['SORT' => 'ASC'], ['IBLOCK_ID' => $dirs, 'ACTIVE' => 'Y'], false, false, ['ID', 'NAME', 'PREVIEW_TEXT', 'PROPERTY_LINK']);
    while ($f = $r->Fetch()) {
        $u = (string)$f['PROPERTY_LINK_VALUE'];
        if ($u !== '' && !in_array($u, $known, true)) {
            $pages[] = ['t' => $f['NAME'], 'u' => $u, 'd' => 'Услуга · ' . trim(strip_tags((string)$f['PREVIEW_TEXT'])), 'k' => 'услуги'];
        }
    }
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . bt_iblock('journal'));
    foreach (bt_blog_rubrics() as $rb) {
        $pages[] = ['t' => $rb['name'], 'u' => $rb['url'], 'd' => 'Журнал · статьи: ' . $rb['cnt'], 'k' => 'журнал статьи советы'];
    }
    foreach (bt_rent_models() as $m) {
        $pages[] = ['t' => $m['name'], 'u' => '/arenda-kofemashin/', 'd' => 'Аренда · ' . bt_fmt($m['price']) . ' в месяц · ' . $m['audience'], 'k' => 'аренда ' . $m['model']];
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($pages);
    return $pages;
}

// Рубрики журнала с числом активных материалов; пустые не показываем
function bt_blog_rubrics(): array
{
    $ibId = bt_iblock('journal');
    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'bt_blog_rubrics', '/bt/journal')) {
        return $cache->getVars();
    }
    $cache->startDataCache();
    $GLOBALS['CACHE_MANAGER']->StartTagCache('/bt/journal');
    $GLOBALS['CACHE_MANAGER']->RegisterTag('iblock_id_' . $ibId);
    $list = [];
    $r = \CIBlockSection::GetList(['SORT' => 'ASC', 'NAME' => 'ASC'], ['IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y', 'CNT_ACTIVE' => 'Y'], true, ['ID', 'NAME', 'CODE', 'SECTION_PAGE_URL']);
    while ($s = $r->GetNext()) {
        if ($s['ELEMENT_CNT'] > 0) {
            $list[(int)$s['ID']] = ['name' => $s['~NAME'], 'code' => $s['CODE'], 'url' => $s['~SECTION_PAGE_URL'], 'cnt' => (int)$s['ELEMENT_CNT']];
        }
    }
    $GLOBALS['CACHE_MANAGER']->EndTagCache();
    $cache->endDataCache($list);
    return $list;
}

// Кеш компонента меню без тегов, а меню строятся из ИБ — сбрасываем при их правке
function bt_menu_cache_reset($fields): void
{
    static $done = false;
    $ib = (int)(is_array($fields) ? ($fields['IBLOCK_ID'] ?? 0) : 0);
    if ($done || !in_array($ib, [bt_iblock('catalog'), bt_iblock('journal'), bt_iblock('rent'), bt_iblock('socials')], true)) {
        return;
    }
    $done = true;
    \CBitrixComponent::clearComponentCache('bitrix:menu');
}

// Только заполненные поля ИБ «Контакты и реквизиты», по порядку карточки предприятия
function bt_requisites(): array
{
    $co = bt_contacts();
    $addr = trim(implode(', ', array_filter([$co['zip'] ?? '', $co['city'] ?? '', $co['street'] ?? ''])));
    $rows = [
        ['Полное наименование', $co['legal'] ?? ''],
        ['ИНН', $co['inn'] ?? ''],
        ['ОГРНИП', $co['ogrnip'] ?? ''],
        ['Юридический адрес', $co['legal_address'] ?? ''],
        ['Фактический адрес', $addr],
        ['Банк', $co['bank'] ?? ''],
        ['БИК', $co['bik'] ?? ''],
        ['Расчётный счёт', $co['rs'] ?? ''],
        ['Корреспондентский счёт', $co['ks'] ?? ''],
        ['Телефон', $co['phone1'] ?? ''],
        ['E-mail', $co['email'] ?? ''],
        ['Сайт', 'beverteam.ru'],
    ];
    return array_values(array_filter($rows, fn($r) => trim((string)$r[1]) !== ''));
}

function bt_tags_split(string $tags): array
{
    return array_values(array_unique(array_filter(array_map(fn($t) => trim($t), explode(',', $tags)), 'strlen')));
}

function bt_blog_tags(): array
{
    $cnt = [];
    foreach (bt_posts() as $p) {
        foreach ($p['tags'] ?? [] as $t) {
            $cnt[$t] = ($cnt[$t] ?? 0) + 1;
        }
    }
    uksort($cnt, fn($a, $b) => [$cnt[$b], $a] <=> [$cnt[$a], $b]);
    return $cnt;
}

function bt_tag_url(string $tag): string
{
    return '/blog/?tag=' . rawurlencode($tag);
}

// Картинка 1200×630 для соцсетей: фото вписывается целиком на фирменный фон, кеш — /upload/bt_og/
function bt_og_card(string $src): string
{
    $root = $_SERVER['DOCUMENT_ROOT'];
    $file = $root . parse_url($src, PHP_URL_PATH);
    if (!is_file($file) || !function_exists('imagecreatetruecolor')) {
        return $src;
    }
    $out = '/upload/bt_og/' . md5($src . filemtime($file)) . '.jpg';
    if (is_file($root . $out)) {
        return $out;
    }
    $im = @imagecreatefromstring((string)file_get_contents($file));
    if (!$im) {
        return $src;
    }
    [$W, $H, $pad] = [1200, 630, 40];
    $w = imagesx($im);
    $h = imagesy($im);
    $k = min(($W - 2 * $pad) / $w, ($H - 2 * $pad) / $h);
    $nw = (int)round($w * $k);
    $nh = (int)round($h * $k);
    $card = imagecreatetruecolor($W, $H);
    imagefill($card, 0, 0, imagecolorallocate($card, 0xEF, 0xEF, 0xE9));
    imagecopyresampled($card, $im, (int)(($W - $nw) / 2), (int)(($H - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
    \Bitrix\Main\IO\Directory::createDirectory($root . '/upload/bt_og');
    imagejpeg($card, $root . $out, 86);
    return $out;
}
